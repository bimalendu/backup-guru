<?php
/**
 * Restore step: make the archive available locally.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Job\Steps;

use BackupGuru\Destinations\Destinations;
use BackupGuru\Job\Deadline;
use BackupGuru\Job\Job;
use BackupGuru\Job\Step;
use BackupGuru\Storage\BackupDir;

/**
 * Downloads the archive from a remote destination (resumable) into the local
 * backups directory, or checks that the local file exists.
 */
class Fetch implements Step {

	/**
	 * {@inheritDoc}
	 *
	 * @param Job      $job      Job.
	 * @param Deadline $deadline Deadline.
	 * @throws \RuntimeException When the archive is missing.
	 */
	public function run( Job $job, Deadline $deadline ) {
		$name  = basename( $job->data['archive'] );
		$final = BackupDir::backups() . '/' . $name;

		if ( 'local' === $job->data['source'] || is_file( $final ) ) {
			if ( ! is_file( $final ) ) {
				throw new \RuntimeException( sprintf( 'The backup file %s does not exist on this server.', $name ) );
			}
			$job->data['archive_path'] = $final;
			$job->data['downloaded']   = false;
			return true;
		}

		$dest  = Destinations::get( $job->data['source'] );
		$state = $job->cursor;
		if ( empty( $state ) ) {
			$job->log( sprintf( 'Downloading %s from %s.', $name, $dest->label() ) );
		}
		$done        = $dest->download( $name, $final . '.part', $state, $deadline );
		$job->cursor = $state;
		if ( isset( $state['size'] ) && $state['size'] > 0 ) {
			$job->step_progress = min( 1, $state['offset'] / $state['size'] );
			$job->message       = sprintf( '%s of %s', size_format( $state['offset'] ), size_format( $state['size'] ) );
		}
		if ( ! $done ) {
			return false;
		}
		rename( $final . '.part', $final ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		$job->data['archive_path'] = $final;
		$job->data['downloaded']   = true;
		$job->log( sprintf( 'Downloaded %s.', size_format( (int) filesize( $final ) ) ) );
		return true;
	}
}
