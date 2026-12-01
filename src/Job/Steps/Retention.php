<?php
/**
 * Backup step: delete old backups beyond the retention count.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Job\Steps;

use BackupGuru\BackupRepository;
use BackupGuru\Destinations\Destinations;
use BackupGuru\Destinations\S3;
use BackupGuru\Job\Deadline;
use BackupGuru\Job\Job;
use BackupGuru\Job\Step;
use BackupGuru\Settings;

/**
 * Keeps the newest N backups of this site in each destination this backup was
 * stored in. Backups of other sites sharing a bucket or folder are never touched.
 */
class Retention implements Step {

	/**
	 * {@inheritDoc}
	 *
	 * @param Job      $job      Job.
	 * @param Deadline $deadline Deadline.
	 */
	public function run( Job $job, Deadline $deadline ) {
		$site = BackupRepository::site_slug();
		if ( in_array( 's3', isset( $job->data['uploaded'] ) ? $job->data['uploaded'] : array(), true ) ) {
			try {
				$s3 = Destinations::get( 's3' );
				if ( $s3 instanceof S3 ) {
					$aborted = $s3->abort_stale( $site . '_', DAY_IN_SECONDS );
					if ( $aborted > 0 ) {
						$job->log( sprintf( 'Aborted %d abandoned S3 multipart uploads.', $aborted ) );
					}
				}
			} catch ( \Throwable $e ) {
				$job->log( 'Could not check for abandoned S3 multipart uploads: ' . $e->getMessage(), 'warning' );
			}
		}

		$keep = (int) Settings::value( 'retain' );
		if ( $keep <= 0 ) {
			return true;
		}
		$destinations = array_merge( array( 'local' ), isset( $job->data['uploaded'] ) ? $job->data['uploaded'] : array() );

		foreach ( $destinations as $dest ) {
			try {
				if ( 'local' === $dest ) {
					$ids = array();
					foreach ( BackupRepository::all() as $item ) {
						if ( $item['local'] && preg_match( BackupRepository::ID_PATTERN, $item['id'], $m ) && $m[1] === $site ) {
							$ids[] = $item['id'];
						}
					}
				} else {
					$ids = array();
					foreach ( BackupRepository::remote( $dest ) as $item ) {
						if ( $item['site'] === $site ) {
							$ids[] = $item['id'];
						}
					}
				}
				rsort( $ids ); // Ids embed the UTC timestamp, so this is newest first.
				foreach ( array_slice( $ids, $keep ) as $old ) {
					if ( $old === $job->data['backup_id'] ) {
						continue;
					}
					$errors = BackupRepository::delete( $old, array( $dest ) );
					if ( $errors ) {
						$job->log( implode( '; ', $errors ), 'warning' );
					} else {
						$job->log( sprintf( 'Removed old backup %s from %s.', $old, Destinations::get( $dest )->label() ) );
					}
				}
			} catch ( \Throwable $e ) {
				$job->log( sprintf( 'Could not apply retention on %s: %s', $dest, $e->getMessage() ), 'warning' );
			}
		}
		return true;
	}
}
