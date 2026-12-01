<?php
/**
 * Backup step: upload to remote destinations.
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

/**
 * Uploads the archive to each selected remote destination in turn. A failing
 * destination is retried a few times and then skipped: the backup still
 * completes (with a warning), because the local copy exists.
 */
class Upload implements Step {

	const MAX_RETRIES   = 4;
	const RETRY_BACKOFF = 2;  // Seconds to wait per failed attempt.
	const MAX_BACKOFF   = 10; // Longest wait in seconds.

	/**
	 * {@inheritDoc}
	 *
	 * @param Job      $job      Job.
	 * @param Deadline $deadline Deadline.
	 */
	public function run( Job $job, Deadline $deadline ) {
		$remotes = array_values( array_diff( $job->data['destinations'], array( 'local' ) ) );
		$c       = $job->cursor + array(
			'index'   => 0,
			'state'   => array(),
			'retries' => 0,
		);
		if ( ! isset( $job->data['uploaded'] ) ) {
			$job->data['uploaded']      = array();
			$job->data['upload_errors'] = array();
		}

		$remote_count = count( $remotes );
		$moved        = 0; // At least one destination call per tick, however short the budget.
		while ( $c['index'] < $remote_count ) {
			if ( $moved++ > 0 && $deadline->passed() ) {
				break;
			}
			$id = $remotes[ $c['index'] ];
			try {
				$dest         = Destinations::get( $id );
				$job->message = sprintf( 'Uploading to %s', $dest->label() );
				$state        = $c['state'];
				$done         = $dest->upload( $job->data['archive_path'], $job->data['archive_name'], $state, $deadline );
				$c['state']   = $state;
				if ( ! $done ) {
					break;
				}
				$job->data['uploaded'][] = $id;
				if ( ! empty( $state['part_size'] ) && ! empty( $state['parts'] ) ) {
					$job->log( sprintf( 'Uploaded to %s in %d parts (part size %s).', $dest->label(), $state['parts'], size_format( $state['part_size'] ) ) );
				} else {
					$job->log( sprintf( 'Uploaded to %s.', $dest->label() ) );
				}
				$this->next( $c );
			} catch ( \Throwable $e ) {
				if ( isset( $state ) ) {
					$c['state'] = $state;
				}
				++$c['retries'];
				if ( $c['retries'] < self::MAX_RETRIES ) {
					$job->log( sprintf( 'Upload to %s failed (attempt %d of %d): %s', $id, $c['retries'], self::MAX_RETRIES, $e->getMessage() ), 'warning' );
					sleep( min( self::MAX_BACKOFF, self::RETRY_BACKOFF * $c['retries'] ) );
					break;
				}
				$job->log( sprintf( 'Giving up on %s: %s', $id, $e->getMessage() ), 'error' );
				$job->data['upload_errors'][ $id ] = $e->getMessage();
				if ( 's3' === $id && isset( $dest ) && $dest instanceof S3 ) {
					$dest->abort( $job->data['archive_name'], $c['state'] );
				}
				$this->next( $c );
			}
			unset( $state );
		}

		$job->cursor        = $c;
		$size               = max( 1, (int) $job->data['archive_size'] );
		$within             = isset( $c['state']['offset'] ) ? min( 1, $c['state']['offset'] / $size ) : 0;
		$job->step_progress = count( $remotes ) ? ( $c['index'] + $within ) / count( $remotes ) : 1;

		if ( $c['index'] < count( $remotes ) ) {
			return false;
		}
		$item = BackupRepository::get( $job->data['backup_id'] );
		if ( $item ) {
			$item['destinations'] = $job->data['uploaded'];
			$item['warnings']     = array_values( $job->data['upload_errors'] );
			BackupRepository::save( $item );
		}
		return true;
	}

	/**
	 * Move to the next destination.
	 *
	 * @param array $c Cursor.
	 */
	private function next( array &$c ) {
		++$c['index'];
		$c['state']   = array();
		$c['retries'] = 0;
	}

	/**
	 * Abort an unfinished S3 multipart upload of a job that is being cancelled
	 * or has failed, so the parts do not keep using storage.
	 *
	 * @param Job $job Job.
	 */
	public static function abort_pending( Job $job ) {
		$current = isset( $job->steps[ $job->step ] ) ? $job->steps[ $job->step ] : '';
		$c       = $job->cursor;
		if ( 'upload' !== $current || empty( $c['state']['upload_id'] ) || empty( $job->data['destinations'] ) ) {
			return;
		}
		$remotes = array_values( array_diff( $job->data['destinations'], array( 'local' ) ) );
		$index   = isset( $c['index'] ) ? (int) $c['index'] : 0;
		if ( ! isset( $remotes[ $index ] ) || 's3' !== $remotes[ $index ] ) {
			return;
		}
		$dest = Destinations::get( 's3' );
		if ( $dest instanceof S3 ) {
			$dest->abort( $job->data['archive_name'], $c['state'] );
			$job->log( 'Aborted the unfinished S3 multipart upload.' );
		}
	}
}
