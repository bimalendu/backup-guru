<?php
/**
 * Backup step: validate and record the environment.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Job\Steps;

use BackupGuru\Archive\Archive;
use BackupGuru\Job\Deadline;
use BackupGuru\Job\Job;
use BackupGuru\Job\Step;
use BackupGuru\Storage\BackupDir;

/**
 * Prepare.
 */
class Prepare implements Step {

	const LOW_DISK_MB = 100; // Warn below this much free space.

	/**
	 * {@inheritDoc}
	 *
	 * @param Job      $job      Job.
	 * @param Deadline $deadline Deadline.
	 * @throws \RuntimeException When the format cannot be written.
	 */
	public function run( Job $job, Deadline $deadline ) {
		global $wp_version;
		$format = $job->data['format'];
		if ( ! Archive::can_write( $format ) ) {
			throw new \RuntimeException( sprintf( 'This server cannot create %s archives (missing PHP extension: %s).', $format, Archive::missing_extension( $format ) ) );
		}
		$job->data['archive_name'] = $job->data['backup_id'] . '.' . Archive::extension( $format );
		$job->data['archive_path'] = BackupDir::backups() . '/' . $job->data['archive_name'] . '.part';
		$job->work_dir();

		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( BackupDir::backups() ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$job->log(
			sprintf(
				'Backup %s started: parts %s, format %s, destinations %s. WordPress %s, PHP %s%s.',
				$job->data['backup_id'],
				implode( ', ', $job->data['parts'] ),
				$format,
				implode( ', ', $job->data['destinations'] ),
				$wp_version,
				PHP_VERSION,
				false !== $free ? ', ' . size_format( $free ) . ' free disk space' : ''
			)
		);
		if ( false !== $free && $free < self::LOW_DISK_MB * MB_IN_BYTES ) {
			$job->log( sprintf( 'Less than %d MB of free disk space. The backup may fail.', self::LOW_DISK_MB ), 'warning' );
		}
		return true;
	}
}
