<?php
/**
 * Scheduled backups.
 *
 * @package BackupGuru
 */

namespace BackupGuru;

/**
 * One recurring WP-Cron event runs the configured backup. WP-Cron fires on site
 * traffic; for exact timing, disable it and run wp-cron.php from a real cron job.
 */
class Scheduler {

	const HOOK = 'bguru_scheduled_backup';

	/**
	 * Register hooks.
	 */
	public static function register() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
	}

	/**
	 * Add a monthly interval.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function cron_schedules( $schedules ) {
		if ( ! isset( $schedules['monthly'] ) ) {
			$schedules['bguru_monthly'] = array(
				'interval' => 30 * DAY_IN_SECONDS,
				'display'  => __( 'Once a month', 'backup-guru' ),
			);
		}
		return $schedules;
	}

	/**
	 * Re-create the cron event from the saved schedule.
	 */
	public static function reschedule() {
		wp_clear_scheduled_hook( self::HOOK );
		$schedule = Settings::schedule();
		if ( empty( $schedule['enabled'] ) ) {
			return;
		}
		$recurrence = array(
			'daily'   => 'daily',
			'weekly'  => 'weekly',
			'monthly' => isset( wp_get_schedules()['monthly'] ) ? 'monthly' : 'bguru_monthly',
		);
		wp_schedule_event( self::next_run( $schedule['time'] ), $recurrence[ $schedule['frequency'] ], self::HOOK );
	}

	/**
	 * Next occurrence of HH:MM in the site's timezone.
	 *
	 * @param string $time HH:MM.
	 * @return int Unix timestamp.
	 */
	public static function next_run( $time ) {
		list( $h, $m ) = array_map( 'intval', explode( ':', $time ) );
		$now           = new \DateTimeImmutable( 'now', wp_timezone() );
		$next          = $now->setTime( $h, $m, 0 );
		if ( $next <= $now ) {
			$next = $next->modify( '+1 day' );
		}
		return $next->getTimestamp();
	}

	/**
	 * Cron handler.
	 */
	public static function run() {
		$schedule = Settings::schedule();
		if ( empty( $schedule['enabled'] ) ) {
			return;
		}
		$available    = Destinations\Destinations::available();
		$destinations = array_values( array_intersect( $schedule['destinations'], $available ) );
		try {
			BackupService::start_backup(
				array(
					'parts'        => $schedule['parts'],
					'format'       => $schedule['format'],
					'destinations' => $destinations,
					'trigger'      => 'schedule',
				)
			);
		} catch ( \Exception $e ) {
			$job         = new Job\Job();
			$job->type   = 'backup';
			$job->status = Job\Job::FAILED;
			$job->error  = sprintf( /* translators: %s: error */ __( 'The scheduled backup could not start: %s', 'backup-guru' ), $e->getMessage() );
			$job->log( $job->error, 'error' );
			Notifier::job_finished( $job );
		}
	}
}
