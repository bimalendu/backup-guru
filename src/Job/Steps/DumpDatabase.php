<?php
/**
 * Backup step: export the database.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Job\Steps;

use BackupGuru\Database\Exporter;
use BackupGuru\Job\Deadline;
use BackupGuru\Job\Job;
use BackupGuru\Job\Step;
use BackupGuru\Settings;

/**
 * DumpDatabase.
 */
class DumpDatabase implements Step {

	/**
	 * {@inheritDoc}
	 *
	 * @param Job      $job      Job.
	 * @param Deadline $deadline Deadline.
	 */
	public function run( Job $job, Deadline $deadline ) {
		if ( ! in_array( 'db', $job->data['parts'], true ) ) {
			return true;
		}
		if ( ! isset( $job->data['tables'] ) ) {
			$job->data['tables'] = Exporter::tables( (bool) Settings::value( 'all_tables' ) );
			$job->log( sprintf( 'Exporting %d tables.', count( $job->data['tables'] ) ) );
		}
		$tables      = $job->data['tables'];
		$cursor      = $job->cursor;
		$done        = Exporter::run( $job->work_dir() . '/database.sql', $tables, $cursor, $deadline, (int) Settings::value( 'db_batch_rows' ) );
		$job->cursor = $cursor;

		$total              = max( 1, array_sum( array_column( $tables, 'rows' ) ) );
		$job->step_progress = $done ? 1 : min( Job::MAX_PARTIAL, $cursor['rows_done'] / $total );
		$current            = isset( $tables[ $cursor['table'] ] ) ? $tables[ $cursor['table'] ]['name'] : '';
		$job->message       = $done ? '' : sprintf( 'Table %d of %d: %s', $cursor['table'] + 1, count( $tables ), $current );
		if ( $done ) {
			$job->data['db_size'] = (int) $cursor['committed'];
			$job->log( sprintf( 'Database exported (%s, %d rows).', size_format( $cursor['committed'] ), $cursor['rows_done'] ) );
		}
		return $done;
	}
}
