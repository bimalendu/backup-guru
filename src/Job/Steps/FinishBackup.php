<?php
/**
 * Backup step: clean up and notify.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Job\Steps;

use BackupGuru\BackupRepository;
use BackupGuru\Job\Deadline;
use BackupGuru\Job\Job;
use BackupGuru\Job\Step;
use BackupGuru\Notifier;
use BackupGuru\Settings;
use BackupGuru\Storage\BackupDir;

/**
 * FinishBackup.
 */
class FinishBackup implements Step {

	/**
	 * {@inheritDoc}
	 *
	 * @param Job      $job      Job.
	 * @param Deadline $deadline Deadline.
	 */
	public function run( Job $job, Deadline $deadline ) {
		BackupDir::rrmdir( $job->work_dir( false ) );

		$uploaded   = isset( $job->data['uploaded'] ) ? $job->data['uploaded'] : array();
		$keep_local = Settings::value( 'keep_local' ) || empty( array_diff( $job->data['destinations'], array( 'local' ) ) );
		if ( ! $keep_local ) {
			if ( ! empty( $uploaded ) ) {
				unlink( $job->data['archive_path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				$item = BackupRepository::get( $job->data['backup_id'] );
				if ( $item ) {
					$item['local'] = false;
					BackupRepository::save( $item );
				}
				$job->log( 'Local copy removed (stored remotely only).' );
			} else {
				$job->log( 'Keeping the local copy because no remote upload succeeded.', 'warning' );
			}
		}

		if ( ! empty( $job->data['upload_errors'] ) ) {
			$job->data['completed_with_errors'] = true;
		}
		$job->log( sprintf( 'Backup complete: %s (%s).', $job->data['archive_name'], size_format( (int) $job->data['archive_size'] ) ) );
		$job->status = Job::COMPLETED;
		Notifier::job_finished( $job );
		return true;
	}
}
