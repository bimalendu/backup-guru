<?php
/**
 * Restore step: validate the backup and plan the restore.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Job\Steps;

use BackupGuru\Archive\Archive;
use BackupGuru\Archive\Manifest;
use BackupGuru\BackupRepository;
use BackupGuru\Database\Db;
use BackupGuru\Database\UrlRewriter;
use BackupGuru\Job\Deadline;
use BackupGuru\Job\Job;
use BackupGuru\Job\Step;

/**
 * Reads the manifest, checks compatibility and disk space, and works out the
 * final and temporary name of every table.
 */
class Verify implements Step {

	const SHORT_HASH_LEN   = 24;  // Hex digits used for over-long temporary table names.
	const EXTRACT_OVERHEAD = 1.1; // Free space needed per byte of backup content.
	const EXTRACT_RESERVE  = 50;  // Extra free space in MB.

	/**
	 * {@inheritDoc}
	 *
	 * @param Job      $job      Job.
	 * @param Deadline $deadline Deadline.
	 * @throws \RuntimeException When the backup cannot be restored.
	 */
	public function run( Job $job, Deadline $deadline ) {
		$path     = $job->data['archive_path'];
		$format   = Archive::format_from_name( $path );
		$manifest = $this->load_manifest( $path, $format );

		$parts = array_values( array_intersect( $job->data['parts'], (array) $manifest['parts'] ) );
		if ( empty( $parts ) ) {
			throw new \RuntimeException( 'The backup does not contain any of the selected parts.' );
		}
		$missing = array_diff( $job->data['parts'], $parts );
		if ( $missing ) {
			$job->log( sprintf( 'The backup does not include: %s. Those parts are skipped.', implode( ', ', $missing ) ), 'warning' );
		}
		$job->data['parts']    = $parts;
		$job->data['format']   = $format;
		$job->data['manifest'] = array_diff_key( $manifest, array( 'tables' => true ) );

		$this->check_site( $job, $manifest );
		$this->check_disk_space( $job, $manifest );
		if ( in_array( 'db', $parts, true ) ) {
			$this->map_tables( $job, $manifest );
		}
		$this->register_imported( $job, $manifest, $path, $format );

		$job->log( sprintf( 'Restoring %s from backup %s (created %s).', implode( ', ', $parts ), $manifest['id'], gmdate( 'Y-m-d H:i', (int) $manifest['created'] ) . ' UTC' ) );
		return true;
	}

	/**
	 * Read and validate the archive's manifest.
	 *
	 * @param string      $path   Archive path.
	 * @param string|null $format Format, or null when unknown.
	 * @return array
	 * @throws \RuntimeException When the archive cannot be restored.
	 */
	private function load_manifest( $path, $format ) {
		if ( null === $format ) {
			throw new \RuntimeException( 'Unknown archive format.' );
		}
		if ( ! Archive::can_read( $format ) ) {
			throw new \RuntimeException( sprintf( 'This server cannot extract %s archives (missing PHP extension: %s).', $format, Archive::missing_extension( $format ) ) );
		}
		$manifest = Archive::read_manifest( $format, $path );
		if ( null === $manifest ) {
			throw new \RuntimeException( 'This file is not a Backup Guru backup, or it is damaged.' );
		}
		if ( (int) $manifest['format_version'] > Manifest::FORMAT_VERSION ) {
			throw new \RuntimeException( 'This backup was made by a newer version of Backup Guru. Update the plugin first.' );
		}
		return $manifest;
	}

	/**
	 * Compare the backup's site with this one: warn on differences that the
	 * restore tolerates, refuse a single site / multisite mismatch.
	 *
	 * @param Job   $job      Job.
	 * @param array $manifest Manifest.
	 * @throws \RuntimeException On a single site / multisite mismatch.
	 */
	private function check_site( Job $job, array $manifest ) {
		global $wp_version;
		$this->plan_url_rewrite( $job, $manifest );
		if ( version_compare( $manifest['wp_version'], $wp_version, '>' ) ) {
			$job->log( sprintf( 'The backup was made with WordPress %s, newer than this site (%s).', $manifest['wp_version'], $wp_version ), 'warning' );
		}
		$this->check_php_version( $job, $manifest );
		if ( ! empty( $manifest['multisite'] ) !== is_multisite() ) {
			throw new \RuntimeException( 'A multisite backup can only be restored to a multisite installation (and a single site backup to a single site).' );
		}
	}

	/**
	 * Warn when restored plugins and themes come from a newer PHP than this
	 * server's: code written for it can fail here (or, as with some PHP 8.2
	 * builds on macOS, crash php-fpm and answer 502).
	 *
	 * @param Job   $job      Job.
	 * @param array $manifest Manifest.
	 */
	private function check_php_version( Job $job, array $manifest ) {
		if ( empty( $manifest['php_version'] ) || ! array_intersect( array( 'plugins', 'themes' ), $job->data['parts'] ) ) {
			return;
		}
		$backup = self::major_minor( (string) $manifest['php_version'] );
		$here   = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
		if ( '' !== $backup && version_compare( $backup, $here, '>' ) ) {
			$job->log( sprintf( 'The backup was made on PHP %1$s, but this server runs PHP %2$s. Restored plugins and themes may need the newer PHP: switch this site to PHP %1$s if pages fail to load after the restore.', $backup, $here ), 'warning' );
		}
	}

	/**
	 * "8.5" from "8.5.3" ('' if the version does not parse).
	 *
	 * @param string $version PHP version.
	 * @return string
	 */
	private static function major_minor( $version ) {
		return preg_match( '/^(\d+\.\d+)/', $version, $m ) ? $m[1] : '';
	}

	/**
	 * When the backup comes from another site, record which URLs the database
	 * import changes to this site's (see UrlRewriter). This runs before the
	 * swap, so home_url() and site_url() are still this site's.
	 *
	 * @param Job   $job      Job.
	 * @param array $manifest Manifest.
	 */
	private function plan_url_rewrite( Job $job, array $manifest ) {
		$old_home = untrailingslashit( (string) $manifest['home_url'] );
		$old_site = untrailingslashit( (string) $manifest['site_url'] );
		$new_home = untrailingslashit( home_url() );
		$new_site = untrailingslashit( site_url() );
		if ( $old_home === $new_home && $old_site === $new_site ) {
			return;
		}
		if ( ! in_array( 'db', $job->data['parts'], true ) ) {
			$job->log( sprintf( 'This backup was made on %s, but this site is %s. Only files are restored, so no URLs are changed.', $old_home, $new_home ), 'warning' );
			return;
		}
		$charset = strtolower( isset( $manifest['db_charset'] ) ? (string) $manifest['db_charset'] : 'utf8mb4' );
		if ( ! in_array( $charset, UrlRewriter::CHARSETS, true ) ) {
			$job->log( sprintf( 'This backup was made on %s, but this site is %s. URLs are not changed in a %s database.', $old_home, $new_home, $charset ), 'warning' );
			return;
		}
		// Home last: when the backup's two URLs are the same, content links follow home.
		$job->data['url_map'] = array(
			$old_site => $new_site,
			$old_home => $new_home,
		);
		$job->log( sprintf( 'This backup was made on %s. Its URLs in the database are changed to %s.', $old_home, $new_home ) );
		if ( is_multisite() ) {
			$job->log( 'Network domains (the domain columns of the blogs and site tables) are not changed.', 'warning' );
		}
	}

	/**
	 * Make sure the archive fits in the staging folder it is extracted to.
	 *
	 * @param Job   $job      Job.
	 * @param array $manifest Manifest.
	 * @throws \RuntimeException When there is not enough free space.
	 */
	private function check_disk_space( Job $job, array $manifest ) {
		$need = (int) $manifest['file_bytes'] + (int) $manifest['db_size'];
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $job->work_dir() ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false !== $free && $free < $need * self::EXTRACT_OVERHEAD + self::EXTRACT_RESERVE * MB_IN_BYTES ) {
			throw new \RuntimeException( sprintf( 'Not enough disk space: %s needed for extraction, %s free.', size_format( $need ), size_format( $free ) ) );
		}
	}

	/**
	 * Plan the table names: each backed-up table is imported under a temporary
	 * bgt_ name, and the live table it replaces moves aside to a bgo_ name.
	 *
	 * @param Job   $job      Job.
	 * @param array $manifest Manifest.
	 */
	private function map_tables( Job $job, array $manifest ) {
		global $wpdb;
		$old_prefix = (string) $manifest['db_prefix'];
		$new_prefix = $wpdb->base_prefix;
		$map        = array();
		foreach ( (array) $manifest['tables'] as $t ) {
			$name         = $t['name'];
			$final        = ( '' !== $old_prefix && 0 === strpos( $name, $old_prefix ) ) ? $new_prefix . substr( $name, strlen( $old_prefix ) ) : $name;
			$map[ $name ] = array(
				'final' => $final,
				'temp'  => self::short_name( 'bgt_', $final ),
				'old'   => self::short_name( 'bgo_', $final ),
				'type'  => $t['type'],
			);
		}
		$job->data['table_map']  = $map;
		$job->data['old_prefix'] = $old_prefix;
		if ( $old_prefix !== $new_prefix ) {
			$job->log( sprintf( 'Table prefix will change from %s to %s.', $old_prefix, $new_prefix ) );
		}
	}

	/**
	 * List an uploaded or downloaded backup in the backups list, if it is not there yet.
	 *
	 * @param Job    $job      Job.
	 * @param array  $manifest Manifest.
	 * @param string $path     Archive path.
	 * @param string $format   Format.
	 */
	private function register_imported( Job $job, array $manifest, $path, $format ) {
		if ( BackupRepository::get( $manifest['id'] ) || basename( $path ) !== $manifest['id'] . '.' . $format ) {
			return;
		}
		BackupRepository::save(
			array_merge(
				$manifest,
				array(
					'archive'      => basename( $path ),
					'size'         => (int) filesize( $path ),
					'local'        => true,
					'destinations' => 'local' === $job->data['source'] ? array() : array( $job->data['source'] ),
					'trigger'      => 'imported',
				)
			)
		);
	}

	/**
	 * Prefixed table name within MySQL's 64-character limit.
	 *
	 * @param string $prefix Prefix.
	 * @param string $name   Name.
	 * @return string
	 */
	private static function short_name( $prefix, $name ) {
		$full = $prefix . $name;
		return strlen( $full ) <= Db::MAX_IDENTIFIER ? $full : $prefix . substr( md5( $name ), 0, self::SHORT_HASH_LEN );
	}
}
