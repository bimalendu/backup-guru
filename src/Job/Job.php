<?php
/**
 * Persistent job state.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Job;

use BackupGuru\Storage\BackupDir;

/**
 * A backup or restore job: an ordered list of step ids, the index of the current
 * step, that step's resume cursor, shared data and a log.
 *
 * State is saved as JSON files in the backup directory, not in the database,
 * because a restore replaces the database while the job is running.
 */
class Job {

	const RUNNING   = 'running';
	const COMPLETED = 'completed';
	const FAILED    = 'failed';
	const CANCELLED = 'cancelled';

	const ID_PATTERN    = '\d{14}-[a-z0-9]{8}'; // YmdHis-random (no delimiters: also used in REST routes).
	const ID_RANDOM_LEN = 8;
	const SECRET_LENGTH = 40;
	const KEEP_DAYS     = 30; // Finished job files are pruned after this many days.

	// Past LOG_MAX entries, the log keeps the first LOG_HEAD and the last LOG_TAIL.
	const LOG_MAX       = 500;
	const LOG_HEAD      = 50;
	const LOG_TAIL      = 400;
	const LOG_IN_STATUS = 200; // Entries sent to the admin page.

	const MAX_PARTIAL = 0.99; // Highest step_progress reported before a step finishes.

	/**
	 * Job id.
	 *
	 * @var string
	 */
	public $id;

	/**
	 * 'backup' or 'restore'.
	 *
	 * @var string
	 */
	public $type;

	/**
	 * Status.
	 *
	 * @var string
	 */
	public $status = self::RUNNING;

	/**
	 * Step ids.
	 *
	 * @var string[]
	 */
	public $steps = array();

	/**
	 * Current step index.
	 *
	 * @var int
	 */
	public $step = 0;

	/**
	 * Current step's resume cursor.
	 *
	 * @var array
	 */
	public $cursor = array();

	/**
	 * Data shared between steps (options, paths, results).
	 *
	 * @var array
	 */
	public $data = array();

	/**
	 * Progress within the current step, 0..1.
	 *
	 * @var float
	 */
	public $step_progress = 0.0;

	/**
	 * Human-readable status line.
	 *
	 * @var string
	 */
	public $message = '';

	/**
	 * Log entries: [time, level, message].
	 *
	 * @var array
	 */
	public $log = array();

	/**
	 * Error message when failed.
	 *
	 * @var string
	 */
	public $error = '';

	/**
	 * Secret used to sign loopback/poll requests for this job.
	 *
	 * @var string
	 */
	public $secret = '';

	/**
	 * Created timestamp.
	 *
	 * @var int
	 */
	public $created = 0;

	/**
	 * Last saved timestamp.
	 *
	 * @var int
	 */
	public $updated = 0;

	/**
	 * Create and persist a new job, marking it active.
	 *
	 * @param string   $type  Type.
	 * @param string[] $steps Step ids.
	 * @param array    $data  Initial data.
	 * @return Job
	 */
	public static function create( $type, array $steps, array $data ) {
		$job          = new self();
		$job->id      = gmdate( 'YmdHis' ) . '-' . strtolower( wp_generate_password( self::ID_RANDOM_LEN, false, false ) );
		$job->type    = $type;
		$job->steps   = array_values( $steps );
		$job->data    = $data;
		$job->secret  = wp_generate_password( self::SECRET_LENGTH, false, false );
		$job->created = time();
		$job->save();
		file_put_contents( self::active_file(), $job->id ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return $job;
	}

	/**
	 * Load a job by id.
	 *
	 * @param string $id Job id.
	 * @return Job|null
	 */
	public static function load( $id ) {
		if ( ! is_string( $id ) || ! preg_match( '/^' . self::ID_PATTERN . '$/', $id ) ) {
			return null;
		}
		$file = BackupDir::jobs() . '/' . $id . '.json';
		if ( ! is_file( $file ) ) {
			return null;
		}
		$raw = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$job = new self();
		foreach ( get_object_vars( $job ) as $key => $default ) {
			if ( array_key_exists( $key, $raw ) ) {
				$job->$key = $raw[ $key ];
			}
		}
		return $job;
	}

	/**
	 * The currently active job, if any.
	 *
	 * @return Job|null
	 */
	public static function active() {
		$file = self::active_file();
		if ( ! is_file( $file ) ) {
			return null;
		}
		$job = self::load( trim( (string) file_get_contents( $file ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return ( $job && self::RUNNING === $job->status ) ? $job : null;
	}

	/**
	 * Recent jobs, newest first.
	 *
	 * @param int $limit Max.
	 * @return Job[]
	 */
	public static function recent( $limit = 10 ) {
		$files = glob( BackupDir::jobs() . '/*.json' );
		rsort( $files );
		$out = array();
		foreach ( array_slice( $files, 0, $limit ) as $file ) {
			$job = self::load( basename( $file, '.json' ) );
			if ( $job ) {
				$out[] = $job;
			}
		}
		return $out;
	}

	/**
	 * Delete job state files older than $days.
	 *
	 * @param int $days Age.
	 */
	public static function prune( $days = self::KEEP_DAYS ) {
		foreach ( glob( BackupDir::jobs() . '/*.json' ) as $file ) {
			if ( filemtime( $file ) < time() - $days * DAY_IN_SECONDS ) {
				$job = self::load( basename( $file, '.json' ) );
				if ( $job && self::RUNNING !== $job->status ) {
					BackupDir::rrmdir( $job->work_dir( false ) );
					unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				}
			}
		}
	}

	/**
	 * Path of the "active job" pointer file.
	 *
	 * @return string
	 */
	private static function active_file() {
		return BackupDir::jobs() . '/active';
	}

	/**
	 * Persist atomically.
	 */
	public function save() {
		$this->updated = time();
		$file          = BackupDir::jobs() . '/' . $this->id . '.json';
		$tmp           = $file . '.' . getmypid() . '.tmp';
		file_put_contents( $tmp, wp_json_encode( get_object_vars( $this ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		rename( $tmp, $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
	}

	/**
	 * Work directory for intermediate files.
	 *
	 * @param bool $create Create if missing.
	 * @return string
	 */
	public function work_dir( $create = true ) {
		$dir = BackupDir::jobs() . '/' . $this->id;
		if ( $create ) {
			BackupDir::ensure( $dir );
		}
		return $dir;
	}

	/**
	 * Add a log line.
	 *
	 * @param string $message Message.
	 * @param string $level   info|warning|error.
	 */
	public function log( $message, $level = 'info' ) {
		$this->log[] = array( time(), $level, $message );
		if ( count( $this->log ) > self::LOG_MAX ) {
			$this->log = array_merge( array_slice( $this->log, 0, self::LOG_HEAD ), array( array( time(), 'info', '…' ) ), array_slice( $this->log, -self::LOG_TAIL ) );
		}
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			if ( 'warning' === $level ) {
				\WP_CLI::warning( $message );
			} elseif ( 'error' !== $level ) {
				\WP_CLI::log( $message );
			}
		}
	}

	/**
	 * Overall progress percentage.
	 *
	 * @return int
	 */
	public function percent() {
		if ( self::COMPLETED === $this->status ) {
			return 100;
		}
		$weights = StepRegistry::weights( $this->steps );
		$total   = array_sum( $weights );
		if ( $total <= 0 ) {
			return 0;
		}
		$done = array_sum( array_slice( $weights, 0, $this->step ) );
		if ( isset( $weights[ $this->step ] ) ) {
			$done += $weights[ $this->step ] * max( 0, min( 1, (float) $this->step_progress ) );
		}
		return (int) floor( 100 * $done / $total );
	}

	/**
	 * Signature authorizing tick/status requests for this job.
	 *
	 * @return string
	 */
	public function signature() {
		return hash_hmac( 'sha256', 'bguru-job|' . $this->id, $this->secret );
	}

	/**
	 * Public representation for the UI and REST.
	 *
	 * @param bool $with_log Include log.
	 * @return array
	 */
	public function to_array( $with_log = true ) {
		$step = isset( $this->steps[ $this->step ] ) ? $this->steps[ $this->step ] : '';
		$out  = array(
			'id'        => $this->id,
			'type'      => $this->type,
			'status'    => $this->status,
			'step'      => $step,
			'stepLabel' => $step ? StepRegistry::label( $step ) : '',
			'percent'   => $this->percent(),
			'message'   => $this->message,
			'error'     => $this->error,
			'created'   => $this->created,
			'updated'   => $this->updated,
			'backupId'  => isset( $this->data['backup_id'] ) ? $this->data['backup_id'] : '',
			'trigger'   => isset( $this->data['trigger'] ) ? $this->data['trigger'] : '',
		);
		if ( $with_log ) {
			$out['log'] = array_slice( $this->log, -self::LOG_IN_STATUS );
		}
		return $out;
	}
}
