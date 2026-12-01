<?php
/**
 * Amazon S3 and S3-compatible storage.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Destinations;

use BackupGuru\Destinations\S3\SigV4;
use BackupGuru\Job\Deadline;
use BackupGuru\Settings;
use BackupGuru\Util\Size;

/**
 * Talks to the S3 REST API directly (SigV4, no SDK). A custom endpoint plus
 * path-style addressing covers Wasabi, Backblaze B2, DigitalOcean Spaces,
 * Cloudflare R2, MinIO and others.
 */
class S3 implements Destination {

	const DEFAULT_THRESHOLD   = 8 * Size::MB;  // Larger files use multipart upload.
	const DEFAULT_PART        = 8 * Size::MB;
	const MIN_PART            = 5 * Size::MB;  // S3 minimum for every part but the last.
	const MAX_PART            = 5 * Size::GB;
	const MAX_PARTS           = 10000;
	const MAX_OBJECT          = 5 * Size::TB;
	const MAX_IN_FLIGHT       = 64 * Size::MB; // Bytes of part bodies held in memory at once.
	const DEFAULT_CONCURRENCY = 3;             // Parts sent in parallel (filter: bguru_s3_concurrency).
	const COMPLETE_ATTEMPTS   = 3;             // CompleteMultipartUpload tries on transient errors.

	/**
	 * Config.
	 *
	 * @var array
	 */
	private $config;

	/**
	 * Constructor.
	 *
	 * @param array|null $config Config (defaults to saved settings).
	 */
	public function __construct( $config = null ) {
		$this->config = null !== $config ? $config : Settings::destination( 's3' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function id() {
		return 's3';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return __( 'Amazon S3 / S3-compatible', 'backup-guru' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_configured() {
		return '' !== $this->config['access_key'] && '' !== $this->config['secret_key'] && '' !== $this->config['bucket'];
	}

	/**
	 * {@inheritDoc}
	 */
	public function test() {
		$this->request(
			'GET',
			'',
			array(
				'list-type' => '2',
				'max-keys'  => '1',
				'prefix'    => $this->key( '' ),
			)
		);
		$this->put_contents( '.backup-guru-test', 'ok' );
		$this->delete( '.backup-guru-test' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * Files up to the multipart threshold go up in one PUT. Larger files use a
	 * multipart upload: parts are sent several at a time (curl_multi), each
	 * with Content-MD5, and recorded by part number so a request that dies
	 * mid-batch only resends the parts S3 did not acknowledge. Before
	 * completing, ListParts is checked against the expected part layout.
	 *
	 * @param string   $local    Local.
	 * @param string   $name     Name.
	 * @param array    $state    State.
	 * @param Deadline $deadline Deadline.
	 * @throws \RuntimeException On API errors.
	 */
	public function upload( $local, $name, array &$state, Deadline $deadline ) {
		$size = (int) filesize( $local );
		$key  = $this->key( $name );

		if ( empty( $state['upload_id'] ) && $size <= self::threshold() ) {
			$body = (string) file_get_contents( $local ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$this->request( 'PUT', $key, array(), $body, $this->storage_headers() + array( 'content-md5' => base64_encode( md5( $body, true ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			$state = array(
				'parts'  => 1,
				'offset' => $size,
			);
			return true;
		}

		$adopted = false;
		if ( empty( $state['upload_id'] ) ) {
			$part_size = self::part_size( $size, (int) apply_filters( 'bguru_s3_part_size', self::DEFAULT_PART ) );
			// A request that died right after starting the upload never saved its id.
			// Archive names are unique per backup, so an in-progress upload for this
			// exact key is ours: adopt the newest (keeping its parts) and abort the rest.
			$upload_id = $this->adopt_upload( $key );
			$adopted   = null !== $upload_id;
			if ( ! $adopted ) {
				list( , , $body ) = $this->request( 'POST', $key, array( 'uploads' => '' ), '', $this->storage_headers() );
				$xml              = $this->xml( $body );
				if ( empty( $xml->UploadId ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					throw new \RuntimeException( 'S3 did not return an upload id.' );
				}
				$upload_id = (string) $xml->UploadId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			}
			$state = array(
				'upload_id' => $upload_id,
				'part_size' => $part_size,
				'size'      => $size,
				'etags'     => array(),
				'offset'    => 0,
			);
		}
		$state = self::normalize_state( $state, $size );
		$total = self::part_count( $size, $state['part_size'] );
		if ( $adopted ) {
			$this->reconcile( $key, $state, $size, $total ); // Keep the parts that are already there.
		}

		$fh = fopen( $local, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $fh ) {
			throw new \RuntimeException( 'Cannot read the backup archive.' );
		}
		try {
			$moved = 0; // At least one unit of progress per call, however short the budget.
			while ( true ) {
				$missing = array();
				for ( $n = 1; $n <= $total; $n++ ) {
					if ( ! isset( $state['etags'][ $n ] ) ) {
						$missing[] = $n;
					}
				}
				if ( empty( $missing ) ) {
					if ( $this->reconcile( $key, $state, $size, $total ) ) {
						break; // Every part is on the server with the expected size.
					}
					continue; // reconcile() dropped parts that must be resent.
				}
				if ( $moved++ > 0 && $deadline->passed() ) {
					return false;
				}
				$batch = array_slice( $missing, 0, $this->batch_size( $state, $deadline ) );
				$this->upload_parts( $fh, $key, $batch, $state, $size );
			}
		} finally {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		$this->complete( $key, $state, $size );
		$state['parts'] = $total;
		return true;
	}

	/**
	 * Multipart threshold in bytes.
	 *
	 * @return int
	 */
	public static function threshold() {
		return max( self::MIN_PART, (int) apply_filters( 'bguru_s3_multipart_threshold', self::DEFAULT_THRESHOLD ) );
	}

	/**
	 * Part size for a file: the preferred size, grown (in whole MiB) when the
	 * file would otherwise need more than 10,000 parts.
	 *
	 * @param int $size      File size.
	 * @param int $preferred Preferred part size.
	 * @return int
	 * @throws \RuntimeException When the file exceeds the S3 object size limit.
	 */
	public static function part_size( $size, $preferred ) {
		if ( $size > self::MAX_OBJECT ) {
			throw new \RuntimeException( sprintf( 'The backup is larger than %d TiB, the maximum size of an S3 object.', self::MAX_OBJECT / Size::TB ) );
		}
		$part   = min( self::MAX_PART, max( self::MIN_PART, (int) $preferred ) );
		$needed = (int) ceil( $size / self::MAX_PARTS );
		if ( $needed > $part ) {
			$part = (int) min( self::MAX_PART, ceil( $needed / Size::MB ) * Size::MB );
		}
		return $part;
	}

	/**
	 * Number of parts.
	 *
	 * @param int $size      File size.
	 * @param int $part_size Part size.
	 * @return int
	 */
	public static function part_count( $size, $part_size ) {
		return max( 1, (int) ceil( $size / $part_size ) );
	}

	/**
	 * Byte range [offset, length] of part $n (1-based).
	 *
	 * @param int $n         Part number.
	 * @param int $size      File size.
	 * @param int $part_size Part size.
	 * @return int[]
	 */
	public static function part_range( $n, $size, $part_size ) {
		$offset = ( $n - 1 ) * $part_size;
		return array( $offset, (int) max( 0, min( $part_size, $size - $offset ) ) );
	}

	/**
	 * CompleteMultipartUpload body from part number => ETag.
	 *
	 * @param array $etags Part number => ETag.
	 * @return string
	 */
	public static function complete_xml( array $etags ) {
		ksort( $etags, SORT_NUMERIC );
		$xml = '<CompleteMultipartUpload>';
		foreach ( $etags as $n => $etag ) {
			$xml .= '<Part><PartNumber>' . (int) $n . '</PartNumber><ETag>' . htmlspecialchars( (string) $etag, ENT_XML1 | ENT_QUOTES, 'UTF-8' ) . '</ETag></Part>';
		}
		return $xml . '</CompleteMultipartUpload>';
	}

	/**
	 * Bring an upload state into the current shape. States from 1.0.0 keep
	 * ETags as a 0-based list and have no 'size'.
	 *
	 * @param array $state State.
	 * @param int   $size  File size.
	 * @return array
	 */
	public static function normalize_state( array $state, $size ) {
		$etags = isset( $state['etags'] ) ? (array) $state['etags'] : array();
		if ( isset( $etags[0] ) ) {
			$etags = array_combine( range( 1, count( $etags ) ), array_values( $etags ) );
		}
		$state['etags'] = array();
		foreach ( $etags as $n => $etag ) {
			$state['etags'][ (int) $n ] = (string) $etag;
		}
		$state['size']   = (int) $size;
		$state['offset'] = 0;
		foreach ( array_keys( $state['etags'] ) as $n ) {
			$state['offset'] += self::part_range( $n, $size, $state['part_size'] )[1];
		}
		return $state;
	}

	/**
	 * How many parts to send in the next batch: limited by the concurrency
	 * filter, by memory, and by the observed throughput so a batch fits in
	 * the time left.
	 *
	 * @param array    $state    State.
	 * @param Deadline $deadline Deadline.
	 * @return int
	 */
	private function batch_size( array $state, Deadline $deadline ) {
		$max = max( 1, min( (int) apply_filters( 'bguru_s3_concurrency', self::DEFAULT_CONCURRENCY ), intdiv( self::MAX_IN_FLIGHT, $state['part_size'] ) ) );
		if ( empty( $state['bps'] ) ) {
			return 1; // Measure throughput with a single part first.
		}
		$fits = (int) floor( max( 0, $deadline->remaining() ) * $state['bps'] / $state['part_size'] );
		return max( 1, min( $max, $fits ) );
	}

	/**
	 * Send a batch of parts concurrently and record their ETags.
	 *
	 * @param resource $fh    Archive handle.
	 * @param string   $key   Object key.
	 * @param int[]    $parts Part numbers.
	 * @param array    $state State (modified).
	 * @param int      $size  File size.
	 * @throws \RuntimeException When a part fails.
	 */
	private function upload_parts( $fh, $key, array $parts, array &$state, $size ) {
		$requests = array();
		$lengths  = array();
		foreach ( $parts as $n ) {
			list( $offset, $length ) = self::part_range( $n, $size, $state['part_size'] );
			fseek( $fh, $offset );
			$body = (string) fread( $fh, $length ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( strlen( $body ) !== $length ) {
				throw new \RuntimeException( 'The backup archive changed while it was being uploaded.' );
			}
			$requests[ $n ] = $this->prepare(
				'PUT',
				$key,
				array(
					'partNumber' => (string) $n,
					'uploadId'   => $state['upload_id'],
				),
				$body,
				array( 'content-md5' => base64_encode( md5( $body, true ) ) ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			);
			$lengths[ $n ]  = $length;
		}

		$started   = microtime( true );
		$responses = Http::request_multiple( $requests );
		$elapsed   = max( 0.001, microtime( true ) - $started );

		$error = null;
		$sent  = 0;
		foreach ( $responses as $n => $response ) {
			if ( $response instanceof \Exception ) {
				$error = $response->getMessage();
				continue;
			}
			list( $code, $headers, $body ) = $response;
			if ( $code < 200 || $code >= 300 || empty( $headers['etag'] ) ) {
				if ( false !== strpos( $body, 'NoSuchUpload' ) ) {
					// The upload was aborted or expired: start a new one on the next attempt.
					$state = array();
					throw new \RuntimeException( 'S3 no longer knows this multipart upload (NoSuchUpload); it will be restarted.' );
				}
				$error = sprintf( 'S3 error for part %d (HTTP %d): %s', $n, $code, $this->error_message( $body ) );
				continue;
			}
			$state['etags'][ $n ] = $headers['etag'];
			$state['offset']     += $lengths[ $n ];
			$sent                += $lengths[ $n ];
		}
		if ( $sent > 0 ) {
			$state['bps'] = (int) ( $sent / $elapsed );
		}
		/**
		 * Fires after a batch of multipart parts was sent.
		 *
		 * @param int[] $parts Part numbers in the batch.
		 * @param array $state Upload state (ETags by part number so far).
		 */
		do_action( 'bguru_s3_parts_uploaded', $parts, $state );
		if ( null !== $error ) {
			throw new \RuntimeException( $error );
		}
	}

	/**
	 * Compare the server's part list with the expected layout. Parts that are
	 * missing or have the wrong size are dropped from the state (to be resent);
	 * ETags are taken from the server.
	 *
	 * @param string $key   Object key.
	 * @param array  $state State (modified).
	 * @param int    $size  File size.
	 * @param int    $total Expected part count.
	 * @return bool True when every part is present.
	 */
	private function reconcile( $key, array &$state, $size, $total ) {
		$server = array();
		$marker = null;
		do {
			$query = array( 'uploadId' => $state['upload_id'] );
			if ( null !== $marker ) {
				$query['part-number-marker'] = (string) $marker;
			}
			list( , , $body ) = $this->request( 'GET', $key, $query );
			$xml              = $this->xml( $body );
			foreach ( $xml->Part as $part ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$server[ (int) $part->PartNumber ] = array( (string) $part->ETag, (int) $part->Size ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			}
			$marker = 'true' === (string) $xml->IsTruncated ? (int) $xml->NextPartNumberMarker : null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		} while ( null !== $marker && $marker > 0 );

		$ok = true;
		for ( $n = 1; $n <= $total; $n++ ) {
			$expect = self::part_range( $n, $size, $state['part_size'] )[1];
			if ( isset( $server[ $n ] ) && $server[ $n ][1] === $expect ) {
				$state['etags'][ $n ] = $server[ $n ][0];
			} else {
				unset( $state['etags'][ $n ] );
				$ok = false;
			}
		}
		$state = self::normalize_state( $state, $size );
		return $ok;
	}

	/**
	 * CompleteMultipartUpload, with retries for transient errors.
	 *
	 * @param string $key   Object key.
	 * @param array  $state State.
	 * @param int    $size  File size.
	 * @throws \RuntimeException When the upload cannot be completed.
	 */
	private function complete( $key, array &$state, $size ) {
		$xml = self::complete_xml( $state['etags'] );
		for ( $attempt = 1; ; $attempt++ ) {
			$body = '';
			try {
				// S3 can answer 200 and still report an error in the body.
				list( , , $body ) = $this->request( 'POST', $key, array( 'uploadId' => $state['upload_id'] ), $xml, array( 'content-type' => 'application/xml' ) );
				if ( false === strpos( $body, '<Error>' ) ) {
					return;
				}
				$message = $this->error_message( $body );
			} catch ( \RuntimeException $e ) {
				$message = $e->getMessage();
			}
			if ( false !== strpos( $message, 'NoSuchUpload' ) ) {
				// A previous attempt may have completed it already.
				try {
					list( , $headers ) = $this->request( 'HEAD', $key );
					if ( isset( $headers['content-length'] ) && (int) $headers['content-length'] === (int) $size ) {
						return;
					}
				} catch ( \RuntimeException $e ) {
					unset( $e );
				}
				$state = array();
				throw new \RuntimeException( 'S3 could not complete the upload (NoSuchUpload); it will be restarted.' );
			}
			if ( $attempt >= self::COMPLETE_ATTEMPTS || ! preg_match( '/InternalError|SlowDown|ServiceUnavailable|timed out|HTTP 5\d\d/i', $message ) ) {
				throw new \RuntimeException( 'S3 could not complete the upload: ' . $message );
			}
			sleep( $attempt );
		}
	}

	/**
	 * In-progress multipart uploads whose file name starts with $name_prefix.
	 *
	 * @param string $name_prefix File name prefix.
	 * @return array[] Each: key, upload_id, initiated (timestamp).
	 */
	public function list_uploads( $name_prefix ) {
		$out   = array();
		$query = array(
			'uploads' => '',
			'prefix'  => $this->key( $name_prefix ),
		);
		do {
			list( , , $body ) = $this->request( 'GET', '', $query );
			$xml              = $this->xml( $body );
			foreach ( $xml->Upload as $upload ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$out[] = array(
					'key'       => (string) $upload->Key, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					'upload_id' => (string) $upload->UploadId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					'initiated' => (int) strtotime( (string) $upload->Initiated ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				);
			}
			$more = 'true' === (string) $xml->IsTruncated; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			if ( $more ) {
				$query['key-marker']       = (string) $xml->NextKeyMarker; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$query['upload-id-marker'] = (string) $xml->NextUploadIdMarker; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			}
		} while ( $more );
		return $out;
	}

	/**
	 * Id of the newest in-progress upload for exactly $key, aborting any older
	 * ones for the same key; null if there is none.
	 *
	 * @param string $key Object key.
	 * @return string|null
	 */
	private function adopt_upload( $key ) {
		$prefix = $this->key( '' );
		$mine   = array();
		foreach ( $this->list_uploads( substr( $key, strlen( $prefix ) ) ) as $upload ) {
			if ( $upload['key'] === $key ) {
				$mine[] = $upload;
			}
		}
		if ( empty( $mine ) ) {
			return null;
		}
		usort(
			$mine,
			static function ( $a, $b ) {
				return $b['initiated'] - $a['initiated'];
			}
		);
		foreach ( array_slice( $mine, 1 ) as $old ) {
			try {
				$this->request( 'DELETE', $key, array( 'uploadId' => $old['upload_id'] ) );
			} catch ( \RuntimeException $e ) {
				unset( $e ); // Best effort; retention cleans up later.
			}
		}
		return $mine[0]['upload_id'];
	}

	/**
	 * Abort in-progress multipart uploads of this site that are older than
	 * $max_age seconds (left behind by jobs that were killed).
	 *
	 * @param string $name_prefix File name prefix (the site slug plus "_").
	 * @param int    $max_age     Seconds.
	 * @return int Number of uploads aborted.
	 */
	public function abort_stale( $name_prefix, $max_age ) {
		$aborted = 0;
		foreach ( $this->list_uploads( $name_prefix ) as $upload ) {
			if ( $upload['initiated'] && time() - $upload['initiated'] > $max_age ) {
				$this->request( 'DELETE', $upload['key'], array( 'uploadId' => $upload['upload_id'] ) );
				++$aborted;
			}
		}
		return $aborted;
	}

	/**
	 * Abort a multipart upload left by a failed job.
	 *
	 * @param string $name  Name.
	 * @param array  $state Upload state.
	 */
	public function abort( $name, array $state ) {
		if ( ! empty( $state['upload_id'] ) ) {
			try {
				$this->request( 'DELETE', $this->key( $name ), array( 'uploadId' => $state['upload_id'] ) );
			} catch ( \Exception $e ) {
				unset( $e ); // Best effort.
			}
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string   $name     Name.
	 * @param string   $local    Local.
	 * @param array    $state    State.
	 * @param Deadline $deadline Deadline.
	 * @throws \RuntimeException On API errors.
	 */
	public function download( $name, $local, array &$state, Deadline $deadline ) {
		$key = $this->key( $name );
		if ( ! isset( $state['size'] ) ) {
			list( , $headers ) = $this->request( 'HEAD', $key );
			$state             = array(
				'size'   => (int) ( isset( $headers['content-length'] ) ? $headers['content-length'] : 0 ),
				'offset' => 0,
			);
		}
		$fh = fopen( $local, 'c+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		try {
			ftruncate( $fh, $state['offset'] );
			fseek( $fh, $state['offset'] );
			$moved = 0; // At least one unit of progress per call, however short the budget.
			while ( $state['offset'] < $state['size'] ) {
				if ( $moved++ > 0 && $deadline->passed() ) {
					return false;
				}
				$end              = min( $state['size'], $state['offset'] + Http::DOWNLOAD_RANGE ) - 1;
				list( , , $body ) = $this->request( 'GET', $key, array(), '', array( 'range' => 'bytes=' . $state['offset'] . '-' . $end ) );
				fwrite( $fh, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				$state['offset'] += strlen( $body );
				if ( '' === $body ) {
					throw new \RuntimeException( 'S3 returned an empty response while downloading.' );
				}
			}
		} finally {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function list_files() {
		$out    = array();
		$prefix = $this->key( '' );
		$token  = null;
		do {
			$query = array(
				'list-type' => '2',
				'prefix'    => $prefix,
			);
			if ( $token ) {
				$query['continuation-token'] = $token;
			}
			list( , , $body ) = $this->request( 'GET', '', $query );
			$xml              = $this->xml( $body );
			foreach ( $xml->Contents as $item ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$name = substr( (string) $item->Key, strlen( $prefix ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				if ( '' === $name || false !== strpos( $name, '/' ) ) {
					continue;
				}
				$out[] = array(
					'name' => $name,
					'size' => (int) $item->Size, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					'time' => (int) strtotime( (string) $item->LastModified ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				);
			}
			$token = 'true' === (string) $xml->IsTruncated ? (string) $xml->NextContinuationToken : null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		} while ( $token );
		return $out;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $name Name.
	 * @throws \RuntimeException On errors other than "not found".
	 */
	public function get_contents( $name ) {
		try {
			list( , , $body ) = $this->request( 'GET', $this->key( $name ) );
			return $body;
		} catch ( \RuntimeException $e ) {
			if ( 404 === $e->getCode() ) {
				return null;
			}
			throw $e;
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $name Name.
	 * @param string $data Data.
	 */
	public function put_contents( $name, $data ) {
		$this->request( 'PUT', $this->key( $name ), array(), $data, $this->storage_headers() );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $name Name.
	 */
	public function delete( $name ) {
		$this->request( 'DELETE', $this->key( $name ) );
	}

	/**
	 * Object key for a file name.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	private function key( $name ) {
		$prefix = trim( (string) $this->config['prefix'], '/' );
		return ( '' === $prefix ? '' : $prefix . '/' ) . $name;
	}

	/**
	 * Storage class header.
	 *
	 * @return array
	 */
	private function storage_headers() {
		$class = strtoupper( (string) $this->config['storage_class'] );
		return ( '' !== $class && 'STANDARD' !== $class ) ? array( 'x-amz-storage-class' => $class ) : array();
	}

	/**
	 * Build a signed request.
	 *
	 * @param string $method  Method.
	 * @param string $key     Object key ('' for the bucket).
	 * @param array  $query   Query.
	 * @param string $body    Body.
	 * @param array  $headers Extra headers.
	 * @return array{method:string,url:string,headers:array,body:string}
	 */
	private function prepare( $method, $key, array $query = array(), $body = '', array $headers = array() ) {
		$region   = '' !== $this->config['region'] ? $this->config['region'] : 'us-east-1';
		$endpoint = (string) $this->config['endpoint'];
		$bucket   = $this->config['bucket'];

		if ( '' === $endpoint ) {
			$scheme = 'https';
			$host   = 'us-east-1' === $region ? 's3.amazonaws.com' : 's3.' . $region . '.amazonaws.com';
			$base   = '';
		} else {
			$parts  = wp_parse_url( $endpoint );
			$scheme = isset( $parts['scheme'] ) ? $parts['scheme'] : 'https';
			$host   = $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
			$base   = isset( $parts['path'] ) ? rtrim( $parts['path'], '/' ) : '';
		}
		$path_style = ! empty( $this->config['path_style'] ) || ( false !== strpos( $bucket, '.' ) && '' === $endpoint );
		if ( $path_style ) {
			$path = $base . '/' . $bucket . '/' . $key;
		} else {
			$host = $bucket . '.' . $host;
			$path = $base . '/' . $key;
		}
		$encoded = SigV4::encode_path( $path );

		$headers['host'] = $host;
		if ( '' !== $body ) {
			$headers['content-length'] = (string) strlen( $body );
		}
		$signed = SigV4::sign( $method, $encoded, $query, $headers, '' === $body ? SigV4::EMPTY_HASH : hash( 'sha256', $body ), $this->config['access_key'], $this->config['secret_key'], $region, time() );
		unset( $signed['host'], $signed['content-length'] );

		$url = $scheme . '://' . $host . $encoded;
		if ( ! empty( $query ) ) {
			$url .= '?' . SigV4::canonical_query( $query );
		}
		return array(
			'method'  => $method,
			'url'     => $url,
			'headers' => $signed,
			'body'    => $body,
		);
	}

	/**
	 * Signed request.
	 *
	 * @param string $method  Method.
	 * @param string $key     Object key ('' for the bucket).
	 * @param array  $query   Query.
	 * @param string $body    Body.
	 * @param array  $headers Extra headers.
	 * @return array{0:int,1:array,2:string}
	 * @throws \RuntimeException On non-2xx responses (code = HTTP status).
	 */
	private function request( $method, $key, array $query = array(), $body = '', array $headers = array() ) {
		$r = $this->prepare( $method, $key, $query, $body, $headers );

		list( $code, $resp_headers, $resp_body ) = Http::request( $r['method'], $r['url'], $r['headers'], $r['body'] );
		if ( $code < 200 || $code >= 300 ) {
			if ( 301 === $code || 307 === $code || ( 400 === $code && false !== strpos( $resp_body, 'AuthorizationHeaderMalformed' ) ) ) {
				throw new \RuntimeException( 'S3: the bucket is in a different region. Check the region setting. ' . $this->error_message( $resp_body ), $code );
			}
			throw new \RuntimeException( sprintf( 'S3 error (HTTP %d): %s', $code, $this->error_message( $resp_body ) ), $code );
		}
		return array( $code, $resp_headers, $resp_body );
	}

	/**
	 * Parse XML.
	 *
	 * @param string $body Body.
	 * @return \SimpleXMLElement
	 * @throws \RuntimeException On invalid XML.
	 */
	private function xml( $body ) {
		$prev = libxml_use_internal_errors( true );
		$xml  = simplexml_load_string( $body, 'SimpleXMLElement', LIBXML_NONET );
		libxml_use_internal_errors( $prev );
		if ( false === $xml ) {
			throw new \RuntimeException( 'S3 returned an invalid response.' );
		}
		return $xml;
	}

	/**
	 * Extract an error message from an S3 error body.
	 *
	 * @param string $body Body.
	 * @return string
	 */
	private function error_message( $body ) {
		if ( preg_match( '#<Code>(.*?)</Code>.*?<Message>(.*?)</Message>#s', $body, $m ) ) {
			return $m[1] . ': ' . html_entity_decode( $m[2] );
		}
		return Http::error_excerpt( $body );
	}
}
