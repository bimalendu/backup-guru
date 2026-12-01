<?php
/**
 * Backup step: list files to include.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Job\Steps;

use BackupGuru\Archive\Manifest;
use BackupGuru\Files\FileScanner;
use BackupGuru\Job\Deadline;
use BackupGuru\Job\Job;
use BackupGuru\Job\Step;
use BackupGuru\Settings;
use BackupGuru\Storage\BackupDir;
use BackupGuru\Util\PathMatcher;

/**
 * ScanFiles.
 */
class ScanFiles implements Step {

	const MAX_ESTIMATE = 0.95; // Progress is estimated from directories left, so stop short of the end.

	/**
	 * Absolute directory for each file part.
	 *
	 * @return array Part id => directory.
	 */
	public static function part_dirs() {
		$uploads = wp_upload_dir( null, false );
		return array(
			'media'   => $uploads['basedir'],
			'plugins' => WP_PLUGIN_DIR,
			'themes'  => get_theme_root(),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Job      $job      Job.
	 * @param Deadline $deadline Deadline.
	 */
	public function run( Job $job, Deadline $deadline ) {
		$dirs  = self::part_dirs();
		$roots = array();
		foreach ( Manifest::FILE_PARTS as $part => $folder ) {
			if ( in_array( $part, $job->data['parts'], true ) ) {
				$roots[ $folder ] = $dirs[ $part ];
			}
		}
		$list = $job->work_dir() . '/files.ndjson';
		if ( empty( $roots ) ) {
			file_put_contents( $list, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$job->data['file_count'] = 0;
			$job->data['file_bytes'] = 0;
			return true;
		}

		$cursor  = $job->cursor;
		$matcher = new PathMatcher( Settings::exclusion_patterns() );
		$max     = (int) Settings::value( 'max_file_size_mb' ) * MB_IN_BYTES;
		$skip    = array( BackupDir::base(), WP_CONTENT_DIR . '/upgrade', WP_CONTENT_DIR . '/upgrade-temp-backup' );
		$done    = FileScanner::run( $list, $roots, $matcher, $skip, $max, $cursor, $deadline );

		$job->cursor        = $cursor;
		$job->message       = sprintf( '%s files found (%s)', number_format_i18n( $cursor['files'] ), size_format( $cursor['bytes'] ) );
		$job->step_progress = $done ? 1 : min( self::MAX_ESTIMATE, $cursor['dirs_done'] / max( 1, $cursor['dirs_done'] + count( $cursor['queue'] ) ) );
		if ( $done ) {
			$job->data['file_count'] = $cursor['files'];
			$job->data['file_bytes'] = $cursor['bytes'];
			$job->log( sprintf( 'Found %s files (%s).', number_format_i18n( $cursor['files'] ), size_format( $cursor['bytes'] ) ) );
			if ( $cursor['skipped'] > 0 ) {
				$job->log( sprintf( 'Skipped %d unreadable files, symlinks or files over the size limit.', $cursor['skipped'] ), 'warning' );
			}
		}
		return $done;
	}
}
