<?php
/**
 * Restore step: import the dump into temporary tables.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Job\Steps;

use BackupGuru\Database\Db;
use BackupGuru\Database\Exporter;
use BackupGuru\Database\Importer;
use BackupGuru\Database\UrlRewriter;
use BackupGuru\Job\Deadline;
use BackupGuru\Job\Job;
use BackupGuru\Job\Step;
use BackupGuru\Maintenance;

/**
 * Imports into bgt_* tables. The live tables are not touched; if anything fails
 * here, the temporary tables are dropped and the site is unchanged.
 */
class ImportDatabase implements Step {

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
		Maintenance::enable(); // Refresh the flag's timestamp.
		$file = $job->work_dir() . '/staging/database.sql';
		if ( empty( $job->cursor ) ) {
			self::drop_temp_tables( $job ); // Leftovers from an earlier failed attempt.
		}
		$map = array();
		foreach ( $job->data['table_map'] as $orig => $t ) {
			if ( 'table' === $t['type'] ) {
				$map[ $orig ] = $t['temp'];
			}
		}
		$cursor   = $job->cursor;
		$urls     = empty( $job->data['url_map'] ) ? null : new UrlRewriter( $job->data['url_map'] );
		$importer = new Importer( $map, $urls );
		$done     = $importer->run( $file, $cursor, $deadline, isset( $job->data['manifest']['db_charset'] ) ? $job->data['manifest']['db_charset'] : 'utf8mb4' );

		$job->cursor        = $cursor;
		$size               = max( 1, (int) filesize( $file ) );
		$job->step_progress = $done ? 1 : min( Job::MAX_PARTIAL, $cursor['offset'] / $size );
		$job->message       = sprintf( '%s of %s', size_format( $cursor['offset'] ), size_format( $size ) );
		if ( $done ) {
			// The position table stays until SwapTables, so a re-run of this step after a
			// crash finds the import finished instead of replaying it.
			$job->data['views'] = $cursor['views'];
			$job->log( sprintf( 'Imported %s statements into temporary tables.', number_format_i18n( $cursor['statements'] ) ) );
		}
		return $done;
	}

	/**
	 * Drop the temporary tables of a restore job.
	 *
	 * @param Job $job Job.
	 */
	public static function drop_temp_tables( Job $job ) {
		Importer::exec_raw( 'DROP TABLE IF EXISTS ' . Exporter::quote_id( Importer::state_table() ) ); // Import position.
		if ( empty( $job->data['table_map'] ) || ! empty( $job->data['swapped'] ) ) {
			return;
		}
		$names = array();
		foreach ( $job->data['table_map'] as $t ) {
			if ( 'table' === $t['type'] ) {
				$names[] = Exporter::quote_id( $t['temp'] );
			}
		}
		foreach ( array_chunk( $names, Db::DROP_BATCH ) as $chunk ) {
			Importer::exec_raw( 'SET foreign_key_checks = 0' );
			Importer::exec_raw( 'DROP TABLE IF EXISTS ' . implode( ', ', $chunk ) );
		}
	}
}
