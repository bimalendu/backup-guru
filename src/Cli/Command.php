<?php
/**
 * WP-CLI commands.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Cli;

use BackupGuru\BackupRepository;
use BackupGuru\BackupService;
use BackupGuru\Destinations\Destinations;
use BackupGuru\Job\Job;
use BackupGuru\Job\JobRunner;
use BackupGuru\Settings;
use WP_CLI;

/**
 * Back up and restore the site with Backup Guru.
 *
 * ## EXAMPLES
 *
 *     wp backup-guru backup --parts=db,media --format=tar.gz --destinations=local,s3
 *     wp backup-guru list
 *     wp backup-guru restore example-com_20261130-031500_ab12cd --yes
 */
class Command {

	/**
	 * Create a backup and wait for it to finish.
	 *
	 * ## OPTIONS
	 *
	 * [--parts=<parts>]
	 * : Comma-separated: db, media, plugins, themes. Default: the saved default.
	 *
	 * [--format=<format>]
	 * : zip, tar.gz or tar.bz2. Default: the saved default.
	 *
	 * [--destinations=<destinations>]
	 * : Comma-separated: local, s3, gdrive, ftp, sftp. Default: local.
	 *
	 * [--porcelain]
	 * : Output only the backup id.
	 *
	 * ## EXAMPLES
	 *
	 *     wp backup-guru backup
	 *     wp backup-guru backup --parts=db --format=tar.bz2 --destinations=local,sftp
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Options.
	 */
	public function backup( $args, $assoc_args ) {
		$parts = isset( $assoc_args['parts'] ) ? self::csv( $assoc_args['parts'] ) : (array) Settings::value( 'default_parts' );
		try {
			$job = BackupService::start_backup(
				array(
					'parts'        => $parts,
					'format'       => isset( $assoc_args['format'] ) ? $assoc_args['format'] : Settings::value( 'default_format' ),
					'destinations' => isset( $assoc_args['destinations'] ) ? self::csv( $assoc_args['destinations'] ) : array( 'local' ),
					'trigger'      => 'cli',
				)
			);
		} catch ( \Exception $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		$job = $this->run( $job, ! empty( $assoc_args['porcelain'] ) );
		if ( ! empty( $assoc_args['porcelain'] ) ) {
			WP_CLI::line( $job->data['backup_id'] );
			return;
		}
		WP_CLI::success( sprintf( 'Backup %s created (%s).', $job->data['archive_name'], size_format( (int) $job->data['archive_size'] ) ) );
	}

	/**
	 * List backups.
	 *
	 * ## OPTIONS
	 *
	 * [--destination=<destination>]
	 * : List what is stored on a destination instead of the local catalog.
	 *
	 * [--format=<format>]
	 * : table, json, csv, yaml or ids.
	 * ---
	 * default: table
	 * ---
	 *
	 * @subcommand list
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Options.
	 */
	public function list_( $args, $assoc_args ) {
		try {
			if ( ! empty( $assoc_args['destination'] ) ) {
				$items  = BackupRepository::remote( $assoc_args['destination'] );
				$rows   = array_map(
					static function ( $i ) {
						return array(
							'id'      => $i['id'],
							'created' => gmdate( 'Y-m-d H:i:s', $i['created'] ),
							'format'  => $i['format'],
							'size'    => size_format( $i['size'] ),
							'site'    => $i['site'],
						);
					},
					$items
				);
				$fields = array( 'id', 'created', 'format', 'size', 'site' );
			} else {
				$rows   = array_map(
					static function ( $i ) {
						return array(
							'id'      => $i['id'],
							'created' => gmdate( 'Y-m-d H:i:s', $i['created'] ),
							'parts'   => implode( ',', $i['parts'] ),
							'format'  => $i['format'],
							'size'    => size_format( $i['size'] ),
							'stored'  => implode( ',', array_merge( $i['local'] ? array( 'local' ) : array(), $i['destinations'] ) ),
						);
					},
					BackupRepository::all()
				);
				$fields = array( 'id', 'created', 'parts', 'format', 'size', 'stored' );
			}
		} catch ( \Exception $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		if ( 'ids' === $assoc_args['format'] ) {
			WP_CLI::line( implode( ' ', wp_list_pluck( $rows, 'id' ) ) );
			return;
		}
		WP_CLI\Utils\format_items( $assoc_args['format'], $rows, $fields );
	}

	/**
	 * Restore a backup.
	 *
	 * ## OPTIONS
	 *
	 * <backup>
	 * : Backup id, or an archive file name in the backup directory or on the destination.
	 *
	 * [--destination=<destination>]
	 * : Where to fetch the backup from. Default: local, or the first destination holding it.
	 *
	 * [--parts=<parts>]
	 * : Comma-separated parts to restore. Default: everything in the backup.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Options.
	 */
	public function restore( $args, $assoc_args ) {
		$ref    = $args[0];
		$item   = BackupRepository::get( $ref );
		$source = isset( $assoc_args['destination'] ) ? $assoc_args['destination'] : null;
		if ( $item ) {
			$archive = $item['archive'];
			if ( null === $source ) {
				$source = $item['local'] ? 'local' : ( isset( $item['destinations'][0] ) ? $item['destinations'][0] : 'local' );
			}
		} else {
			$archive = $ref;
			if ( null === BackupRepository::parse_name( $archive ) && null !== $source ) {
				foreach ( BackupRepository::remote( $source ) as $remote ) {
					if ( $remote['id'] === $ref ) {
						$archive = $remote['archive'];
					}
				}
			}
			$source = null !== $source ? $source : 'local';
		}
		$parts = isset( $assoc_args['parts'] ) ? self::csv( $assoc_args['parts'] ) : Settings::PARTS;

		WP_CLI::confirm( sprintf( 'Restore %s (%s) from %s over this site?', $archive, implode( ', ', $parts ), $source ), $assoc_args );
		try {
			$job = BackupService::start_restore(
				array(
					'source'  => $source,
					'archive' => $archive,
					'parts'   => $parts,
					'trigger' => 'cli',
				)
			);
		} catch ( \Exception $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		$this->run( $job );
		WP_CLI::success( 'Restore complete.' );
	}

	/**
	 * Delete a backup.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Backup id.
	 *
	 * [--destination=<destination>]
	 * : Only delete the copy on this destination.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Options.
	 */
	public function delete( $args, $assoc_args ) {
		WP_CLI::confirm( sprintf( 'Delete backup %s?', $args[0] ), $assoc_args );
		$errors = BackupRepository::delete( $args[0], isset( $assoc_args['destination'] ) ? array( $assoc_args['destination'] ) : null );
		if ( $errors ) {
			WP_CLI::error( implode( "\n", $errors ) );
		}
		WP_CLI::success( 'Deleted.' );
	}

	/**
	 * Test a destination's connection.
	 *
	 * ## OPTIONS
	 *
	 * <destination>
	 * : local, s3, gdrive, ftp or sftp.
	 *
	 * @param array $args Positional args.
	 * @throws \RuntimeException Caught and reported through WP_CLI::error().
	 */
	public function test( $args ) {
		try {
			$dest    = Destinations::get( $args[0] );
			$missing = Destinations::missing_requirement( $args[0] );
			if ( '' !== $missing ) {
				throw new \RuntimeException( $missing );
			}
			if ( ! $dest->is_configured() ) {
				throw new \RuntimeException( 'Not configured. Fill in the settings under Backup Guru > Destinations.' );
			}
			$dest->test();
		} catch ( \Exception $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		WP_CLI::success( sprintf( '%s works.', $dest->label() ) );
	}

	/**
	 * Show the status of the running or most recent job.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Options.
	 */
	public function status( $args, $assoc_args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WP-CLI signature.
		$job = Job::active();
		if ( ! $job ) {
			$recent = Job::recent( 1 );
			$job    = $recent ? $recent[0] : null;
		}
		if ( ! $job ) {
			WP_CLI::line( 'No jobs yet.' );
			return;
		}
		$a = $job->to_array();
		WP_CLI::line( sprintf( '%s %s: %s %d%% %s %s', $a['type'], $a['id'], $a['status'], $a['percent'], $a['stepLabel'], $a['error'] ) );
	}

	/**
	 * Run a job in this process with a progress bar.
	 *
	 * @param Job  $job   Job.
	 * @param bool $quiet No progress output.
	 * @return Job
	 */
	private function run( Job $job, $quiet = false ) {
		$bar  = $quiet ? null : WP_CLI\Utils\make_progress_bar( 'backup' === $job->type ? 'Backing up' : 'Restoring', 100 );
		$last = 0;
		$job  = JobRunner::run_to_completion(
			$job,
			static function ( $j ) use ( $bar, &$last ) {
				if ( $bar && $j ) {
					$pct = $j->percent();
					if ( $pct > $last ) {
						$bar->tick( $pct - $last );
						$last = $pct;
					}
				}
			}
		);
		if ( $bar ) {
			$bar->finish();
		}
		if ( Job::COMPLETED !== $job->status ) {
			WP_CLI::error( $job->error ? $job->error : 'The job did not complete.' );
		}
		return $job;
	}

	/**
	 * Split a comma-separated option.
	 *
	 * @param string $value Value.
	 * @return string[]
	 */
	private static function csv( $value ) {
		return array_values( array_filter( array_map( 'trim', explode( ',', (string) $value ) ) ) );
	}
}
