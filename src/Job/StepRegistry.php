<?php
/**
 * Step ids, classes, labels and progress weights.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Job;

use BackupGuru\Job\Steps;

/**
 * Maps step ids (stored in job state) to implementations.
 */
class StepRegistry {

	/**
	 * Step id => [class, label, weight]. Weights are relative shares of the
	 * job's progress bar (roughly how long each step takes), not percentages.
	 *
	 * @return array
	 */
	private static function map() {
		return array(
			// Backup.
			'prepare'        => array( Steps\Prepare::class, __( 'Preparing', 'backup-guru' ), 1 ),
			'dump_db'        => array( Steps\DumpDatabase::class, __( 'Exporting database', 'backup-guru' ), 20 ),
			'scan_files'     => array( Steps\ScanFiles::class, __( 'Scanning files', 'backup-guru' ), 5 ),
			'archive'        => array( Steps\CreateArchive::class, __( 'Creating archive', 'backup-guru' ), 45 ),
			'upload'         => array( Steps\Upload::class, __( 'Uploading', 'backup-guru' ), 25 ),
			'retention'      => array( Steps\Retention::class, __( 'Removing old backups', 'backup-guru' ), 1 ),
			'finish_backup'  => array( Steps\FinishBackup::class, __( 'Finishing', 'backup-guru' ), 1 ),
			// Restore.
			'fetch'          => array( Steps\Fetch::class, __( 'Downloading backup', 'backup-guru' ), 15 ),
			'verify'         => array( Steps\Verify::class, __( 'Verifying backup', 'backup-guru' ), 1 ),
			'extract'        => array( Steps\Extract::class, __( 'Extracting archive', 'backup-guru' ), 30 ),
			'maintenance_on' => array( Steps\MaintenanceOn::class, __( 'Enabling maintenance mode', 'backup-guru' ), 1 ),
			'import_db'      => array( Steps\ImportDatabase::class, __( 'Importing database', 'backup-guru' ), 30 ),
			'swap_tables'    => array( Steps\SwapTables::class, __( 'Activating restored database', 'backup-guru' ), 2 ),
			'restore_files'  => array( Steps\RestoreFiles::class, __( 'Restoring files', 'backup-guru' ), 10 ),
			'finish_restore' => array( Steps\FinishRestore::class, __( 'Finishing', 'backup-guru' ), 1 ),
		);
	}

	/**
	 * Instantiate a step.
	 *
	 * @param string $id Step id.
	 * @return Step
	 * @throws \InvalidArgumentException For unknown ids.
	 */
	public static function make( $id ) {
		$map = self::map();
		if ( ! isset( $map[ $id ] ) ) {
			throw new \InvalidArgumentException( sprintf( 'Unknown step %s.', $id ) );
		}
		$class = $map[ $id ][0];
		return new $class();
	}

	/**
	 * Label for a step.
	 *
	 * @param string $id Step id.
	 * @return string
	 */
	public static function label( $id ) {
		$map = self::map();
		return isset( $map[ $id ] ) ? $map[ $id ][1] : $id;
	}

	/**
	 * Weights for a list of steps.
	 *
	 * @param string[] $ids Step ids.
	 * @return int[]
	 */
	public static function weights( array $ids ) {
		$map = self::map();
		$out = array();
		foreach ( $ids as $id ) {
			$out[] = isset( $map[ $id ] ) ? $map[ $id ][2] : 1;
		}
		return $out;
	}
}
