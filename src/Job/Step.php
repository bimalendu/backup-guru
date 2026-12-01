<?php
/**
 * Job step contract.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Job;

/**
 * One resumable unit of work. run() does work until it finishes or the deadline
 * passes, keeping its position in $job->cursor. It may set $job->step_progress
 * (0..1) and $job->message for the UI.
 */
interface Step {

	/**
	 * Do work.
	 *
	 * @param Job      $job      Job.
	 * @param Deadline $deadline Time budget.
	 * @return bool True when the step is complete.
	 */
	public function run( Job $job, Deadline $deadline );
}
