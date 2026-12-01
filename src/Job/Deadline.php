<?php
/**
 * Per-request time budget.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Job;

/**
 * A point in time after which steps should save their cursor and return.
 */
class Deadline {

	/**
	 * End time (microtime).
	 *
	 * @var float
	 */
	private $end;

	/**
	 * Constructor.
	 *
	 * @param float $seconds Budget in seconds.
	 */
	public function __construct( $seconds ) {
		$this->end = microtime( true ) + (float) $seconds;
	}

	/**
	 * Whether the budget is used up.
	 *
	 * @return bool
	 */
	public function passed() {
		return microtime( true ) >= $this->end;
	}

	/**
	 * Seconds left (may be negative).
	 *
	 * @return float
	 */
	public function remaining() {
		return $this->end - microtime( true );
	}
}
