<?php
/**
 * E2E job driver, run with: wp eval-file drive.php <command> [args...]
 *
 * Drives jobs tick by tick from the CLI, so tests can stop a job at an exact
 * point (crash, cancel) and then continue it in a new PHP process, the way
 * the loopback/cron drivers would after a request was killed.
 *
 *   backup <format> <destinations,csv>   Start a backup; prints the job id.
 *   restore <archive> <source> [parts]   Start a restore; prints the job id.
 *   until <job> <step> [min_parts]       Tick until the job reaches <step> (and,
 *                                        for upload, has min_parts S3 parts).
 *   finish <job>                         Tick until the job ends; prints (last line)
 *                                        "<status>|<backup id>|<log lines>".
 *   cancel <job>                         Cancel; prints "cancelled" or "refused".
 *   uploads                              Number of in-progress S3 multipart
 *                                        uploads of this site.
 *   remote-size <destination> <name>     Size of a file on a destination.
 *   download <destination> <name> <path> Download a file from a destination.
 *
 * @package BackupGuru
 */

use BackupGuru\BackupRepository;
use BackupGuru\BackupService;
use BackupGuru\Destinations\Destinations;
use BackupGuru\Destinations\S3;
use BackupGuru\Job\Deadline;
use BackupGuru\Job\Job;
use BackupGuru\Job\JobRunner;

$command = isset( $args[0] ) ? $args[0] : '';

/**
 * Current step id.
 *
 * @param Job $job Job.
 * @return string
 */
function bguru_e2e_step( Job $job ) {
	return isset( $job->steps[ $job->step ] ) ? $job->steps[ $job->step ] : '';
}

switch ( $command ) {
	case 'backup':
		$job = BackupService::start_backup(
			array(
				'parts'        => array( 'db', 'media', 'plugins', 'themes' ),
				'format'       => $args[1],
				'destinations' => explode( ',', $args[2] ),
			)
		);
		echo $job->id; // phpcs:ignore WordPress.Security.EscapeOutput
		break;

	case 'restore':
		wp_set_current_user( 1 );
		$job = BackupService::start_restore(
			array(
				'source'  => $args[2],
				'archive' => $args[1],
				'parts'   => isset( $args[3] ) ? explode( ',', $args[3] ) : array( 'db', 'media', 'plugins', 'themes' ),
			)
		);
		echo $job->id; // phpcs:ignore WordPress.Security.EscapeOutput
		break;

	case 'until':
		$min = isset( $args[3] ) ? (int) $args[3] : 0;
		for ( $i = 0; $i < 100000; $i++ ) {
			$job = Job::load( $args[1] );
			if ( Job::RUNNING !== $job->status ) {
				break;
			}
			if ( bguru_e2e_step( $job ) === $args[2] ) {
				$etags = isset( $job->cursor['state']['etags'] ) ? count( (array) $job->cursor['state']['etags'] ) : 0;
				if ( $etags >= $min ) {
					break;
				}
			}
			JobRunner::tick( $args[1] );
		}
		echo $job->status . ' ' . bguru_e2e_step( $job ); // phpcs:ignore WordPress.Security.EscapeOutput
		break;

	case 'finish':
		for ( $i = 0; $i < 100000; $i++ ) {
			$job = JobRunner::tick( $args[1] );
			if ( Job::RUNNING !== $job->status ) {
				break;
			}
		}
		$job   = Job::load( $args[1] );
		$lines = array();
		foreach ( $job->log as $entry ) {
			$lines[] = $entry[2];
		}
		echo $job->status . '|' . ( isset( $job->data['backup_id'] ) ? $job->data['backup_id'] : '' ) . '|' . implode( ' / ', $lines ) . '|' . $job->error; // phpcs:ignore WordPress.Security.EscapeOutput
		break;

	case 'cancel':
		echo JobRunner::cancel( Job::load( $args[1] ) ) ? 'cancelled' : 'refused';
		break;

	case 'uploads':
		echo count( ( new S3() )->list_uploads( BackupRepository::site_slug() . '_' ) );
		break;

	case 'remote-size':
		foreach ( Destinations::get( $args[1] )->list_files() as $file ) {
			if ( $file['name'] === $args[2] ) {
				echo (int) $file['size'];
			}
		}
		break;

	case 'download':
		$state = array();
		$dest  = Destinations::get( $args[1] );
		while ( ! $dest->download( $args[2], $args[3], $state, new Deadline( 60 ) ) ) {
			// Continue until done.
		}
		echo 'ok';
		break;

	default:
		WP_CLI::error( "Unknown command: {$command}" );
}
