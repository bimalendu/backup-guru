<?php
/**
 * Email notifications.
 *
 * @package BackupGuru
 */

namespace BackupGuru;

use BackupGuru\Job\Job;

/**
 * Sends an email when a job finishes, according to the "notify on" setting.
 */
class Notifier {

	const LOG_LINES = 40; // Last log entries included in the email.

	/**
	 * Notify about a finished job.
	 *
	 * @param Job $job Job.
	 */
	public static function job_finished( Job $job ) {
		$when   = Settings::value( 'notify_on' );
		$failed = Job::COMPLETED !== $job->status || ! empty( $job->data['completed_with_errors'] );
		if ( 'never' === $when || ( 'failure' === $when && ! $failed ) || Job::CANCELLED === $job->status ) {
			return;
		}
		$to = array_filter( array_map( 'trim', explode( ',', (string) Settings::value( 'notify_emails' ) ) ), 'is_email' );
		if ( empty( $to ) ) {
			return;
		}

		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$kind = 'backup' === $job->type ? __( 'Backup', 'backup-guru' ) : __( 'Restore', 'backup-guru' );
		if ( Job::COMPLETED !== $job->status ) {
			/* translators: 1: site name, 2: Backup/Restore */
			$subject = sprintf( __( '[%1$s] %2$s failed', 'backup-guru' ), $site, $kind );
		} elseif ( $failed ) {
			/* translators: 1: site name, 2: Backup/Restore */
			$subject = sprintf( __( '[%1$s] %2$s completed with warnings', 'backup-guru' ), $site, $kind );
		} else {
			/* translators: 1: site name, 2: Backup/Restore */
			$subject = sprintf( __( '[%1$s] %2$s completed', 'backup-guru' ), $site, $kind );
		}

		$lines   = array();
		$lines[] = sprintf( '%s: %s', __( 'Site', 'backup-guru' ), home_url() );
		$lines[] = sprintf( '%s: %s', __( 'Status', 'backup-guru' ), $job->status );
		if ( '' !== $job->error ) {
			$lines[] = sprintf( '%s: %s', __( 'Error', 'backup-guru' ), $job->error );
		}
		if ( 'backup' === $job->type && Job::COMPLETED === $job->status ) {
			$lines[] = sprintf( '%s: %s (%s)', __( 'Archive', 'backup-guru' ), $job->data['archive_name'], size_format( (int) $job->data['archive_size'] ) );
			$lines[] = sprintf( '%s: %s', __( 'Stored in', 'backup-guru' ), implode( ', ', array_merge( Settings::value( 'keep_local' ) ? array( 'local' ) : array(), isset( $job->data['uploaded'] ) ? $job->data['uploaded'] : array() ) ) );
		}
		$lines[] = '';
		$lines[] = __( 'Log:', 'backup-guru' );
		foreach ( array_slice( $job->log, -self::LOG_LINES ) as $entry ) {
			$lines[] = gmdate( 'H:i:s', $entry[0] ) . ' [' . $entry[1] . '] ' . $entry[2];
		}
		wp_mail( $to, $subject, implode( "\n", $lines ) );
	}
}
