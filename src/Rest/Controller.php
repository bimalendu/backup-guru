<?php
/**
 * REST API (namespace backup-guru/v1).
 *
 * @package BackupGuru
 */

namespace BackupGuru\Rest;

use BackupGuru\Archive\Archive;
use BackupGuru\BackupRepository;
use BackupGuru\BackupService;
use BackupGuru\Destinations\Destinations;
use BackupGuru\Job\Job;
use BackupGuru\Job\JobRunner;
use BackupGuru\Plugin;
use BackupGuru\Storage\BackupDir;

/**
 * Routes used by the admin screen. Every route needs the plugin capability.
 * The cookie nonce is checked by WordPress core.
 */
class Controller {

	const NS = 'backup-guru/v1';

	const RECENT_JOBS = 15; // Jobs listed in the admin activity panel.

	/**
	 * Register routes.
	 */
	public static function register() {
		$admin = array( __CLASS__, 'can_manage' );

		register_rest_route(
			self::NS,
			'/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'status' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			self::NS,
			'/backups',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'list_backups' ),
					'permission_callback' => $admin,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'create_backup' ),
					'permission_callback' => $admin,
					'args'                => array(
						'parts'        => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'format'       => array( 'type' => 'string' ),
						'destinations' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/backups/remote',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'list_remote' ),
				'permission_callback' => $admin,
				'args'                => array(
					'destination' => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => Destinations::ids(),
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/backups/(?P<id>[a-z0-9_-]+)',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( __CLASS__, 'delete_backup' ),
				'permission_callback' => $admin,
				'args'                => array(
					'destinations' => array(
						'type'  => 'array',
						'items' => array(
							'type' => 'string',
							'enum' => Destinations::ids(),
						),
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/restores',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'create_restore' ),
				'permission_callback' => $admin,
				'args'                => array(
					'source'  => array(
						'type'     => 'string',
						'required' => true,
					),
					'archive' => array(
						'type'     => 'string',
						'required' => true,
					),
					'parts'   => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/jobs',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'recent_jobs' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			self::NS,
			'/jobs/(?P<id>' . Job::ID_PATTERN . ')/cancel',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'cancel_job' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			self::NS,
			'/destinations/(?P<type>s3|gdrive|ftp|sftp|local)/test',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'test_destination' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			self::NS,
			'/uploads',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'upload_chunk' ),
				'permission_callback' => $admin,
				'args'                => array(
					'upload_id' => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^[a-f0-9]{16,32}$',
					),
					'name'      => array(
						'type'     => 'string',
						'required' => true,
					),
					'offset'    => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 0,
					),
					'total'     => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
				),
			)
		);
	}

	/**
	 * Permission check.
	 *
	 * @return bool
	 */
	public static function can_manage() {
		return current_user_can( Plugin::capability() );
	}

	/**
	 * Active job, server capabilities and available destinations.
	 *
	 * @return \WP_REST_Response
	 */
	public static function status() {
		return rest_ensure_response( Plugin::client_state() );
	}

	/**
	 * Local catalog.
	 *
	 * @return \WP_REST_Response
	 */
	public static function list_backups() {
		return rest_ensure_response( array_map( array( __CLASS__, 'present' ), BackupRepository::all() ) );
	}

	/**
	 * Backups found on a destination.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function list_remote( \WP_REST_Request $request ) {
		try {
			return rest_ensure_response( BackupRepository::remote( $request['destination'] ) );
		} catch ( \Exception $e ) {
			return new \WP_Error( 'bguru_remote', $e->getMessage(), array( 'status' => 502 ) );
		}
	}

	/**
	 * Start a backup.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function create_backup( \WP_REST_Request $request ) {
		try {
			$job = BackupService::start_backup(
				array(
					'parts'        => (array) $request['parts'],
					'format'       => (string) $request['format'],
					'destinations' => (array) $request['destinations'],
					'trigger'      => 'manual',
				)
			);
		} catch ( \Exception $e ) {
			return self::error( $e );
		}
		return rest_ensure_response( self::job_payload( $job ) );
	}

	/**
	 * Start a restore.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function create_restore( \WP_REST_Request $request ) {
		try {
			$job = BackupService::start_restore(
				array(
					'source'  => (string) $request['source'],
					'archive' => (string) $request['archive'],
					'parts'   => null !== $request['parts'] ? (array) $request['parts'] : null,
				)
			);
		} catch ( \Exception $e ) {
			return self::error( $e );
		}
		return rest_ensure_response( self::job_payload( $job ) );
	}

	/**
	 * Delete a backup.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function delete_backup( \WP_REST_Request $request ) {
		$destinations = null !== $request['destinations'] ? (array) $request['destinations'] : null;
		$errors       = BackupRepository::delete( $request['id'], $destinations );
		if ( $errors ) {
			return new \WP_Error( 'bguru_delete', implode( ' ', $errors ), array( 'status' => 502 ) );
		}
		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * Recent jobs.
	 *
	 * @return \WP_REST_Response
	 */
	public static function recent_jobs() {
		return rest_ensure_response(
			array_map(
				static function ( Job $job ) {
					return $job->to_array( false );
				},
				Job::recent( self::RECENT_JOBS )
			)
		);
	}

	/**
	 * Cancel a job.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function cancel_job( \WP_REST_Request $request ) {
		$job = Job::load( $request['id'] );
		if ( ! $job ) {
			return new \WP_Error( 'bguru_not_found', __( 'Job not found.', 'backup-guru' ), array( 'status' => 404 ) );
		}
		if ( ! JobRunner::cancel( $job ) ) {
			return new \WP_Error( 'bguru_cancel', __( 'This job can no longer be cancelled.', 'backup-guru' ), array( 'status' => 409 ) );
		}
		return rest_ensure_response( Job::load( $job->id )->to_array() );
	}

	/**
	 * Test a destination.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 * @throws \RuntimeException Caught and returned as WP_Error.
	 */
	public static function test_destination( \WP_REST_Request $request ) {
		$type    = $request['type'];
		$missing = Destinations::missing_requirement( $type );
		if ( '' !== $missing ) {
			return new \WP_Error( 'bguru_test', $missing, array( 'status' => 400 ) );
		}
		try {
			$dest = Destinations::get( $type );
			if ( ! $dest->is_configured() ) {
				throw new \RuntimeException( __( 'Fill in and save the settings first.', 'backup-guru' ) );
			}
			$dest->test();
		} catch ( \Exception $e ) {
			return new \WP_Error( 'bguru_test', $e->getMessage(), array( 'status' => 400 ) );
		}
		return rest_ensure_response(
			array(
				/* translators: %s: destination name */
				'message' => sprintf( __( 'Connected to %s and wrote a test file successfully.', 'backup-guru' ), $dest->label() ),
			)
		);
	}

	/**
	 * Receive one chunk of an uploaded backup archive.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function upload_chunk( \WP_REST_Request $request ) {
		// Strip Safari's download suffix first: sanitize_file_name() would mangle "x.zip.bguru".
		$name   = sanitize_file_name( Archive::strip_download_suffix( wp_basename( (string) $request['name'] ) ) );
		$format = Archive::format_from_name( $name );
		if ( null === $format ) {
			return new \WP_Error( 'bguru_upload', __( 'Only .zip, .tar.gz and .tar.bz2 backup files (optionally ending in .bguru) can be uploaded.', 'backup-guru' ), array( 'status' => 400 ) );
		}
		$files = $request->get_file_params();
		if ( empty( $files['chunk']['tmp_name'] ) || ! is_uploaded_file( $files['chunk']['tmp_name'] ) ) {
			return new \WP_Error( 'bguru_upload', __( 'No data received. The chunk may exceed upload_max_filesize.', 'backup-guru' ), array( 'status' => 400 ) );
		}
		$part   = BackupDir::incoming() . '/' . $request['upload_id'] . '.part';
		$offset = (int) $request['offset'];
		$have   = is_file( $part ) ? (int) filesize( $part ) : 0;
		if ( $have !== $offset ) {
			return new \WP_Error( 'bguru_upload_offset', __( 'Upload out of sync.', 'backup-guru' ), array( 'status' => 409, 'expected' => $have ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		}
		$in  = fopen( $files['chunk']['tmp_name'], 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$out = fopen( $part, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		stream_copy_to_stream( $in, $out );
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		clearstatcache( true, $part );
		$size = (int) filesize( $part );

		if ( $size < (int) $request['total'] ) {
			return rest_ensure_response( array( 'received' => $size ) );
		}

		// Complete: validate and move into the backups directory.
		$manifest = Archive::read_manifest( $format, $part );
		if ( null === $manifest || ! preg_match( BackupRepository::ID_PATTERN, (string) $manifest['id'] ) ) {
			unlink( $part ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			return new \WP_Error( 'bguru_upload', __( 'This file is not a Backup Guru backup, or it is damaged.', 'backup-guru' ), array( 'status' => 400 ) );
		}
		$archive = $manifest['id'] . '.' . $format;
		$target  = BackupDir::backups() . '/' . $archive;
		if ( file_exists( $target ) ) {
			unlink( $part ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		} else {
			rename( $part, $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		}
		$item = BackupRepository::get( $manifest['id'] );
		if ( ! $item ) {
			$item = array_merge(
				$manifest,
				array(
					'archive'      => $archive,
					'size'         => (int) filesize( $target ),
					'local'        => true,
					'destinations' => array(),
					'trigger'      => 'upload',
				)
			);
		} else {
			$item['local'] = true;
		}
		BackupRepository::save( $item );
		return rest_ensure_response(
			array(
				'received' => $size,
				'backup'   => self::present( BackupRepository::get( $manifest['id'] ) ),
			)
		);
	}

	/**
	 * Job payload including the signature the browser uses for polling.
	 *
	 * @param Job $job Job.
	 * @return array
	 */
	public static function job_payload( Job $job ) {
		return array(
			'job' => $job->to_array(),
			'sig' => $job->signature(),
		);
	}

	/**
	 * Catalog entry for the UI (no table list).
	 *
	 * @param array $item Sidecar.
	 * @return array
	 */
	private static function present( $item ) {
		unset( $item['tables'] );
		// Raw URL, not wp_nonce_url(): that one HTML-escapes "&" to "&amp;", which the
		// browser keeps literally when admin.js sets it as href, so id and nonce get lost.
		$item['download'] = $item['local']
			? add_query_arg(
				array(
					'action'   => 'bguru_download',
					'id'       => rawurlencode( $item['id'] ),
					'_wpnonce' => wp_create_nonce( 'bguru_download_' . $item['id'] ),
				),
				admin_url( 'admin-post.php' )
			)
			: '';
		return $item;
	}

	/**
	 * Exception to WP_Error.
	 *
	 * @param \Exception $e Exception.
	 * @return \WP_Error
	 */
	private static function error( \Exception $e ) {
		$status = $e instanceof \InvalidArgumentException ? 400 : 409;
		return new \WP_Error( 'bguru_error', $e->getMessage(), array( 'status' => $status ) );
	}
}
