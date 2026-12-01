<?php
/**
 * Creates backup and restore jobs.
 *
 * @package BackupGuru
 */

namespace BackupGuru;

use BackupGuru\Archive\Archive;
use BackupGuru\Destinations\Destinations;
use BackupGuru\Job\Job;
use BackupGuru\Job\JobRunner;

/**
 * Validates requests from the UI, REST, WP-CLI and the scheduler, and starts jobs.
 */
class BackupService {

	const BACKUP_STEPS  = array( 'prepare', 'dump_db', 'scan_files', 'archive', 'upload', 'retention', 'finish_backup' );
	const RESTORE_STEPS = array( 'fetch', 'verify', 'extract', 'maintenance_on', 'import_db', 'swap_tables', 'restore_files', 'finish_restore' );

	/**
	 * Start a backup.
	 *
	 * @param array $args parts, format, destinations, trigger.
	 * @return Job
	 * @throws \InvalidArgumentException On invalid input (and \RuntimeException when another job is running).
	 */
	public static function start_backup( array $args ) {
		self::ensure_idle();
		$parts = Settings::sanitize_parts( isset( $args['parts'] ) ? (array) $args['parts'] : array() );
		if ( empty( $parts ) ) {
			throw new \InvalidArgumentException( __( 'Select at least one thing to back up.', 'backup-guru' ) );
		}
		$format = isset( $args['format'] ) ? (string) $args['format'] : 'zip';
		if ( ! in_array( $format, Settings::FORMATS, true ) || ! Archive::can_write( $format ) ) {
			throw new \InvalidArgumentException( sprintf( /* translators: %s: format */ __( 'The %s format is not available on this server.', 'backup-guru' ), $format ) );
		}
		$destinations = Settings::sanitize_destinations( isset( $args['destinations'] ) ? (array) $args['destinations'] : array( 'local' ) );
		$available    = Destinations::available();
		foreach ( $destinations as $dest ) {
			if ( ! in_array( $dest, $available, true ) ) {
				throw new \InvalidArgumentException( sprintf( /* translators: %s: destination */ __( 'The destination "%s" is not enabled or not configured.', 'backup-guru' ), $dest ) );
			}
		}

		$job = Job::create(
			'backup',
			self::BACKUP_STEPS,
			array(
				'backup_id'    => BackupRepository::new_id(),
				'parts'        => $parts,
				'format'       => $format,
				'destinations' => $destinations,
				'trigger'      => isset( $args['trigger'] ) ? sanitize_key( $args['trigger'] ) : 'manual',
			)
		);
		JobRunner::start( $job );
		return $job;
	}

	/**
	 * Start a restore.
	 *
	 * @param array $args source (local or destination id), archive (file name), parts.
	 * @return Job
	 * @throws \InvalidArgumentException On invalid input (and \RuntimeException when another job is running).
	 */
	public static function start_restore( array $args ) {
		global $wpdb;
		self::ensure_idle();
		$source = isset( $args['source'] ) ? (string) $args['source'] : 'local';
		if ( ! in_array( $source, Destinations::ids(), true ) || ( 'local' !== $source && ! in_array( $source, Destinations::available(), true ) ) ) {
			throw new \InvalidArgumentException( __( 'Unknown or unconfigured backup source.', 'backup-guru' ) );
		}
		$archive = isset( $args['archive'] ) ? basename( (string) $args['archive'] ) : '';
		$format  = Archive::format_from_name( $archive );
		if ( null === $format ) {
			throw new \InvalidArgumentException( __( 'Not a backup archive.', 'backup-guru' ) );
		}
		if ( ! Archive::can_read( $format ) ) {
			throw new \InvalidArgumentException( sprintf( /* translators: %s: PHP extension */ __( 'This server cannot extract this format (missing PHP extension: %s).', 'backup-guru' ), Archive::missing_extension( $format ) ) );
		}
		$parts = Settings::sanitize_parts( isset( $args['parts'] ) ? (array) $args['parts'] : Settings::PARTS );
		if ( empty( $parts ) ) {
			throw new \InvalidArgumentException( __( 'Select at least one thing to restore.', 'backup-guru' ) );
		}

		$user     = wp_get_current_user();
		$sessions = $user->ID ? $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = 'session_tokens'", $user->ID ) ) : null; // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$job = Job::create(
			'restore',
			self::RESTORE_STEPS,
			array(
				'source'  => $source,
				'archive' => $archive,
				'parts'   => $parts,
				'trigger' => isset( $args['trigger'] ) ? sanitize_key( $args['trigger'] ) : 'manual',
				'user'    => array(
					'id'       => (int) $user->ID,
					'login'    => $user->ID ? $user->user_login : '',
					'sessions' => $sessions,
				),
			)
		);
		JobRunner::start( $job );
		return $job;
	}

	/**
	 * Throw if a job is running. Jobs with no progress for an hour are considered dead.
	 *
	 * @throws \RuntimeException When busy.
	 */
	private static function ensure_idle() {
		$active = Job::active();
		if ( ! $active ) {
			return;
		}
		if ( time() - (int) $active->updated > HOUR_IN_SECONDS ) {
			JobRunner::fail( $active, __( 'The job stopped making progress and was abandoned.', 'backup-guru' ) );
			return;
		}
		throw new \RuntimeException( __( 'Another backup or restore is already running.', 'backup-guru' ) );
	}
}
