<?php
/**
 * Restore step: enable maintenance mode.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Job\Steps;

use BackupGuru\Job\Deadline;
use BackupGuru\Job\Job;
use BackupGuru\Job\Step;
use BackupGuru\Maintenance;

/**
 * MaintenanceOn.
 */
class MaintenanceOn implements Step {

	/**
	 * {@inheritDoc}
	 *
	 * @param Job      $job      Job.
	 * @param Deadline $deadline Deadline.
	 */
	public function run( Job $job, Deadline $deadline ) {
		Maintenance::enable();
		$job->log( 'Maintenance mode enabled for visitors.' );
		return true;
	}
}
