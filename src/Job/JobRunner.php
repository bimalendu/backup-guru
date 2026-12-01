<?php
/**
 * Drives jobs forward in time-boxed ticks.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Job;

use BackupGuru\Notifier;
use BackupGuru\Storage\BackupDir;

/**
 * Three drivers call tick(), so a job keeps going even when one of them is unavailable:
 *  1. a self-chaining, non-blocking loopback request to admin-ajax.php;
 *  2. the admin page polling while it is open;
 *  3. a once-a-minute WP-Cron watchdog.
 * A global flock() makes sure only one tick runs at a time.
 */
class JobRunner {

	const AJAX_TICK   = 'bguru_tick';
	const AJAX_STATUS = 'bguru_status';
	const CRON_HOOK   = 'bguru_watchdog';

	// Tick budget (seconds). See budget().
	const TIME_LIMIT      = 120;  // max_execution_time requested when it is lower.
	const MAX_BUDGET      = 20.0; // Longest tick.
	const BUDGET_HEADROOM = 10;   // Seconds left for saving state before max_execution_time.
	const MIN_HEADROOM    = 3.0;  // Smallest budget derived from a low max_execution_time.
	const MIN_BUDGET      = 2.0;  // Floor after crash shrinking.
	const CLI_BUDGET      = 30.0; // WP-CLI ticks (no web server timeout).

	const MAX_CRASHES   = 4;      // Consecutive interrupted ticks before the job fails.
	const CANCEL_WAIT   = 30;     // Seconds cancel() waits for a running tick to finish.
	const LOCK_POLL     = 250000; // Microseconds between lock attempts.
	const STALL_SECONDS = 45;     // The watchdog restarts a job not updated for this long.

	const LOOPBACK_TIMEOUT = 0.5; // Seconds: the loopback request is fire-and-forget.

	/**
	 * Lock handle held during a tick.
	 *
	 * @var resource|null
	 */
	private static $lock = null;

	/**
	 * Whether the last tick() call could not get the lock.
	 *
	 * @var bool
	 */
	private static $locked_out = false;

	/**
	 * Whether the shutdown handler is registered.
	 *
	 * @var bool
	 */
	private static $shutdown_registered = false;

	/**
	 * Job id being ticked (for the shutdown handler).
	 *
	 * @var string|null
	 */
	private static $ticking = null;

	/**
	 * Register hooks.
	 */
	public static function register() {
		add_action( 'wp_ajax_' . self::AJAX_TICK, array( __CLASS__, 'ajax_tick' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX_TICK, array( __CLASS__, 'ajax_tick' ) );
		add_action( 'wp_ajax_' . self::AJAX_STATUS, array( __CLASS__, 'ajax_status' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX_STATUS, array( __CLASS__, 'ajax_status' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'watchdog' ) );
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval
	}

	/**
	 * Add the one-minute watchdog interval.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function cron_schedules( $schedules ) {
		$schedules['bguru_every_minute'] = array(
			'interval' => MINUTE_IN_SECONDS,
			'display'  => __( 'Every minute (Backup Guru watchdog)', 'backup-guru' ),
		);
		return $schedules;
	}

	/**
	 * Kick off a freshly created job.
	 *
	 * @param Job $job Job.
	 */
	public static function start( Job $job ) {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'bguru_every_minute', self::CRON_HOOK );
		}
		if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			self::dispatch( $job );
		}
	}

	/**
	 * Fire a non-blocking loopback request that runs the next tick.
	 *
	 * @param Job $job Job.
	 */
	public static function dispatch( Job $job ) {
		if ( apply_filters( 'bguru_disable_loopback', false ) ) {
			return;
		}
		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => self::LOOPBACK_TIMEOUT,
				'blocking'  => false,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				'body'      => array(
					'action' => self::AJAX_TICK,
					'job'    => $job->id,
					'sig'    => $job->signature(),
				),
			)
		);
	}

	/**
	 * Per-tick time budget in seconds.
	 *
	 * @param int $crashes Consecutive interrupted ticks (shrinks the budget).
	 * @return float
	 */
	public static function budget( $crashes = 0 ) {
		$max = (int) ini_get( 'max_execution_time' );
		if ( function_exists( 'set_time_limit' ) && ( 0 === $max || $max < self::TIME_LIMIT ) ) {
			@set_time_limit( self::TIME_LIMIT ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$max = (int) ini_get( 'max_execution_time' );
		}
		$budget = self::MAX_BUDGET;
		if ( $max > 0 ) {
			$budget = min( $budget, max( self::MIN_HEADROOM, $max - self::BUDGET_HEADROOM ) );
		}
		$budget = $budget / ( 1 + max( 0, (int) $crashes ) );
		return (float) apply_filters( 'bguru_tick_budget', max( self::MIN_BUDGET, $budget ) );
	}

	/**
	 * Run one tick of a job if no other tick is running.
	 *
	 * @param string     $job_id Job id.
	 * @param float|null $budget Budget override (seconds).
	 * @return Job|null The job after the tick, or null if it does not exist.
	 */
	public static function tick( $job_id, $budget = null ) {
		$job = Job::load( $job_id );
		if ( ! $job || Job::RUNNING !== $job->status ) {
			return $job;
		}
		self::$locked_out = false;
		if ( ! self::acquire_lock() ) {
			self::$locked_out = true;
			return $job;
		}
		try {
			// Reload under the lock: another tick may have just finished.
			$job = Job::load( $job_id );
			if ( Job::RUNNING !== $job->status ) {
				return $job;
			}

			// Detect ticks that died without saving (fatal error, killed by a time limit).
			$crashes = isset( $job->data['_crashes'] ) ? (int) $job->data['_crashes'] : 0;
			if ( ! empty( $job->data['_in_tick'] ) ) {
				++$crashes;
				$job->log( sprintf( 'The previous run was interrupted by the server (attempt %d). Retrying with a shorter time slice.', $crashes ), 'warning' );
				if ( $crashes >= self::MAX_CRASHES ) {
					self::fail( $job, __( 'The server repeatedly stopped the backup process (likely a PHP memory or time limit). Check the PHP error log.', 'backup-guru' ) );
					return $job;
				}
			}
			$job->data['_crashes'] = $crashes;
			$job->data['_in_tick'] = true;
			$job->save();

			wp_raise_memory_limit( 'admin' );
			self::$ticking = $job->id;
			if ( ! self::$shutdown_registered ) {
				register_shutdown_function( array( __CLASS__, 'on_shutdown' ) );
				self::$shutdown_registered = true;
			}

			$deadline = new Deadline( null !== $budget ? $budget : self::budget( $crashes ) );
			self::run_steps( $job, $deadline );

			self::$ticking         = null;
			$job->data['_in_tick'] = false;
			$job->data['_crashes'] = 0;
			$job->save();
		} finally {
			self::release_lock();
		}
		return $job;
	}

	/**
	 * Run steps until the deadline passes, the job ends, or a step asks to yield.
	 *
	 * @param Job      $job      Job.
	 * @param Deadline $deadline Deadline.
	 */
	private static function run_steps( Job $job, Deadline $deadline ) {
		$calls = 0;
		// At least one step call per tick, even if loading the site used up the budget.
		while ( Job::RUNNING === $job->status && ( 0 === $calls++ || ! $deadline->passed() ) ) {
			if ( ! isset( $job->steps[ $job->step ] ) ) {
				$job->status        = Job::COMPLETED;
				$job->step_progress = 1;
				break;
			}
			$id = $job->steps[ $job->step ];
			try {
				$done = StepRegistry::make( $id )->run( $job, $deadline );
			} catch ( \Throwable $e ) {
				self::fail( $job, $e->getMessage() );
				break;
			}
			if ( $done ) {
				++$job->step;
				$job->cursor        = array();
				$job->step_progress = 0;
				if ( $job->step >= count( $job->steps ) ) {
					$job->status        = Job::COMPLETED;
					$job->step_progress = 1;
				}
			}
			$job->save();
			if ( ! empty( $job->data['_yield'] ) ) {
				// Start the next step in a fresh request (e.g. after the database was swapped).
				$job->data['_yield'] = false;
				break;
			}
		}
	}

	/**
	 * Run a job to completion in this process (WP-CLI).
	 *
	 * @param Job           $job      Job.
	 * @param callable|null $progress Called after each tick with the job.
	 * @return Job
	 */
	public static function run_to_completion( Job $job, $progress = null ) {
		while ( $job && Job::RUNNING === $job->status ) {
			$job = self::tick( $job->id, (float) apply_filters( 'bguru_cli_tick_budget', self::CLI_BUDGET ) );
			if ( $progress ) {
				call_user_func( $progress, $job );
			}
			if ( self::$locked_out ) {
				sleep( 1 ); // Another process (loopback or cron) holds the lock.
			}
		}
		return $job;
	}

	/**
	 * Mark a job failed and clean up.
	 *
	 * @param Job    $job     Job.
	 * @param string $message Error.
	 */
	public static function fail( Job $job, $message ) {
		$job->status = Job::FAILED;
		$job->error  = $message;
		$job->log( $message, 'error' );
		$job->data['_in_tick'] = false;
		self::cleanup_after_failure( $job );
		$job->save();
		Notifier::job_finished( $job );
	}

	/**
	 * Cancel a running job.
	 *
	 * @param Job $job Job.
	 * @return bool False if the job can no longer be cancelled.
	 */
	public static function cancel( Job $job ) {
		if ( Job::RUNNING !== $job->status ) {
			return false;
		}
		// Once the restored database is live, finishing is safer than stopping halfway.
		$current = isset( $job->steps[ $job->step ] ) ? $job->steps[ $job->step ] : '';
		if ( 'restore' === $job->type && in_array( $current, array( 'swap_tables', 'restore_files', 'finish_restore' ), true ) ) {
			return false;
		}
		if ( ! self::acquire_lock( self::CANCEL_WAIT ) ) {
			return false;
		}
		try {
			$job = Job::load( $job->id );
			if ( Job::RUNNING !== $job->status ) {
				return false;
			}
			$job->status = Job::CANCELLED;
			$job->error  = __( 'Cancelled by user.', 'backup-guru' );
			$job->log( $job->error, 'warning' );
			self::cleanup_after_failure( $job );
			$job->save();
		} finally {
			self::release_lock();
		}
		return true;
	}

	/**
	 * Undo partial work of a failed or cancelled job.
	 *
	 * @param Job $job Job.
	 */
	private static function cleanup_after_failure( Job $job ) {
		try {
			if ( 'backup' === $job->type ) {
				Steps\Upload::abort_pending( $job );
				if ( ! empty( $job->data['archive_path'] ) ) {
					foreach ( array( $job->data['archive_path'], $job->data['archive_path'] . '.cd' ) as $file ) {
						if ( is_file( $file ) ) {
							unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
						}
					}
				}
				BackupDir::rrmdir( $job->work_dir( false ) );
			} else {
				Steps\ImportDatabase::drop_temp_tables( $job );
				\BackupGuru\Maintenance::disable();
				if ( empty( $job->data['files_restore_started'] ) ) {
					BackupDir::rrmdir( $job->work_dir( false ) );
				} else {
					$job->log( sprintf( 'Original files that were replaced are kept in %s for manual recovery.', $job->work_dir( false ) . '/old' ), 'warning' );
				}
			}
		} catch ( \Throwable $e ) {
			$job->log( 'Cleanup error: ' . $e->getMessage(), 'warning' );
		}
	}

	/**
	 * Record fatal errors that kill a tick.
	 */
	public static function on_shutdown() {
		if ( null === self::$ticking ) {
			return;
		}
		$error = error_get_last();
		if ( $error && in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ), true ) ) {
			$job = Job::load( self::$ticking );
			if ( $job ) {
				$job->log( sprintf( 'PHP fatal error: %s in %s:%d', $error['message'], $error['file'], $error['line'] ), 'error' );
				$job->save(); // _in_tick stays true, so the next tick counts this as a crash.
			}
		}
		self::release_lock();
	}

	/**
	 * Loopback / browser tick endpoint.
	 */
	public static function ajax_tick() {
		$job = self::job_from_request();
		if ( ! $job ) {
			wp_send_json_error( array( 'message' => 'Invalid job signature.' ), 403 );
		}
		ignore_user_abort( true );
		$job = self::tick( $job->id );
		if ( $job && Job::RUNNING === $job->status ) {
			self::dispatch( $job );
		}
		wp_send_json_success( $job ? $job->to_array() : null );
	}

	/**
	 * Status endpoint (signed, so it keeps working while a restore swaps users).
	 */
	public static function ajax_status() {
		$job = self::job_from_request();
		if ( ! $job ) {
			wp_send_json_error( array( 'message' => 'Invalid job signature.' ), 403 );
		}
		wp_send_json_success( $job->to_array() );
	}

	/**
	 * Load the job named in a signed request.
	 *
	 * @return Job|null
	 */
	private static function job_from_request() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended -- authenticated by the per-job HMAC signature.
		$id  = isset( $_REQUEST['job'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['job'] ) ) : '';
		$sig = isset( $_REQUEST['sig'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['sig'] ) ) : '';
		// phpcs:enable
		$job = Job::load( $id );
		if ( ! $job || '' === $sig || ! hash_equals( $job->signature(), $sig ) ) {
			return null;
		}
		return $job;
	}

	/**
	 * WP-Cron watchdog: restart stalled jobs, unschedule when idle.
	 */
	public static function watchdog() {
		$job = Job::active();
		if ( ! $job ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
			Job::prune();
			return;
		}
		if ( time() - (int) $job->updated >= self::STALL_SECONDS ) {
			$job = self::tick( $job->id );
			if ( $job && Job::RUNNING === $job->status ) {
				self::dispatch( $job );
			}
		}
	}

	/**
	 * Acquire the global tick lock.
	 *
	 * @param int $wait Seconds to wait (0 = don't wait).
	 * @return bool
	 */
	private static function acquire_lock( $wait = 0 ) {
		if ( null !== self::$lock ) {
			return false; // Re-entrant ticks are not allowed.
		}
		$fh = fopen( BackupDir::jobs() . '/tick.lock', 'c' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $fh ) {
			return false;
		}
		$until = microtime( true ) + $wait;
		do {
			if ( flock( $fh, LOCK_EX | LOCK_NB ) ) {
				self::$lock = $fh;
				return true;
			}
			if ( $wait > 0 ) {
				usleep( self::LOCK_POLL );
			}
		} while ( microtime( true ) < $until );
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return false;
	}

	/**
	 * Release the tick lock.
	 */
	private static function release_lock() {
		if ( null !== self::$lock ) {
			flock( self::$lock, LOCK_UN );
			fclose( self::$lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			self::$lock = null;
		}
	}
}
