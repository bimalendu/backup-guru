<?php
/**
 * Restore step: flush caches, leave maintenance mode, clean up.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Job\Steps;

use BackupGuru\BackupRepository;
use BackupGuru\Database\Importer;
use BackupGuru\Job\Deadline;
use BackupGuru\Job\Job;
use BackupGuru\Job\Step;
use BackupGuru\Maintenance;
use BackupGuru\Notifier;
use BackupGuru\Settings;
use BackupGuru\Storage\BackupDir;

/**
 * FinishRestore.
 */
class FinishRestore implements Step {

	/**
	 * {@inheritDoc}
	 *
	 * @param Job      $job      Job.
	 * @param Deadline $deadline Deadline.
	 */
	public function run( Job $job, Deadline $deadline ) {
		global $wpdb;
		if ( in_array( 'db', $job->data['parts'], true ) ) {
			// Transients and rewrite rules from the backup may not match this server; let WordPress rebuild them.
			Importer::exec_raw( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_site\\_transient\\_%' OR option_name = 'rewrite_rules'" );
		}
		wp_cache_flush();
		Maintenance::disable();
		BackupDir::rrmdir( $job->work_dir( false ) );

		if ( ! empty( $job->data['downloaded'] ) && ! Settings::value( 'keep_local' ) ) {
			@unlink( $job->data['archive_path'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			$item = BackupRepository::get( $job->data['manifest']['id'] );
			if ( $item ) {
				$item['local'] = false;
				BackupRepository::save( $item );
			}
		}

		$job->log( 'Restore complete.' );
		$job->status = Job::COMPLETED;
		Notifier::job_finished( $job );
		return true;
	}
}
