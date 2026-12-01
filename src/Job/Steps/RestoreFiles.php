<?php
/**
 * Restore step: move restored files into place.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Job\Steps;

use BackupGuru\Archive\Manifest;
use BackupGuru\Files\Fs;
use BackupGuru\Job\Deadline;
use BackupGuru\Job\Job;
use BackupGuru\Job\Step;
use BackupGuru\Maintenance;

/**
 * Works one top-level item at a time (a plugin folder, a theme folder, an uploads
 * year folder). The live item is moved aside to {work}/old, then the staged copy
 * is moved into place. Items that exist on the site but not in the backup are
 * left alone. This plugin's own folder is never replaced while it runs.
 */
class RestoreFiles implements Step {

	/**
	 * {@inheritDoc}
	 *
	 * @param Job      $job      Job.
	 * @param Deadline $deadline Deadline.
	 */
	public function run( Job $job, Deadline $deadline ) {
		$targets = array();
		$dirs    = ScanFiles::part_dirs();
		foreach ( Manifest::FILE_PARTS as $part => $folder ) {
			if ( in_array( $part, $job->data['parts'], true ) ) {
				$targets[ $folder ] = $dirs[ $part ];
			}
		}
		if ( empty( $targets ) ) {
			return true;
		}
		Maintenance::enable();
		$staging = $job->work_dir() . '/staging/' . rtrim( Manifest::FILES_PREFIX, '/' );
		$old     = $job->work_dir() . '/old';

		if ( ! isset( $job->cursor['queue'] ) ) {
			$queue = array();
			foreach ( $targets as $folder => $unused ) {
				foreach ( (array) @scandir( $staging . '/' . $folder ) as $child ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					if ( '.' !== $child && '..' !== $child && '' !== (string) $child ) {
						$queue[] = array( $folder, $child );
					}
				}
			}
			$job->cursor = array(
				'queue' => $queue,
				'total' => count( $queue ),
			);
		}

		$self  = basename( BGURU_DIR );
		$moved = 0; // At least one item per call, however short the budget.
		while ( ! empty( $job->cursor['queue'] ) ) {
			if ( $moved++ > 0 && $deadline->passed() ) {
				break;
			}
			list( $folder, $child ) = $job->cursor['queue'][0];
			if ( 'plugins' === $folder && $self === $child ) {
				$job->log( 'Skipped restoring Backup Guru itself (it is running the restore).' );
			} else {
				$src                                = $staging . '/' . $folder . '/' . $child;
				$dst                                = $targets[ $folder ] . '/' . $child;
				$job->data['files_restore_started'] = true;
				if ( file_exists( $dst ) || is_link( $dst ) ) {
					$aside = $old . '/' . $folder . '/' . $child;
					if ( ! file_exists( $aside ) ) {
						Fs::move( $dst, $aside );
					}
				}
				if ( file_exists( $src ) ) {
					Fs::move( $src, $dst );
				}
			}
			array_shift( $job->cursor['queue'] );
		}

		$total              = max( 1, $job->cursor['total'] );
		$job->step_progress = 1 - count( $job->cursor['queue'] ) / $total;
		if ( ! empty( $job->cursor['queue'] ) ) {
			return false;
		}
		$job->log( sprintf( 'Restored %d top-level folders and files.', $job->cursor['total'] ) );
		return true;
	}
}
