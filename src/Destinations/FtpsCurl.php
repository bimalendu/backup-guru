<?php
/**
 * FTPS through libcurl.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Destinations;

/**
 * Explicit FTPS (AUTH TLS) transfers through ext/curl.
 *
 * PHP's ftp extension reuses the control connection's TLS session on every
 * data connection (php-src GH-9348). With TLS 1.3 that session is often not
 * available yet, and ftp_fput()/ftp_fget() fail with "failed to retrieve the
 * existing SSL session". libcurl handles TLS 1.3 session resumption on FTP
 * data connections, so FTPS uses it whenever ext/curl is available.
 *
 * Paths are absolute (as with ext/ftp): the URL path starts with %2F.
 * One easy handle is reused, so libcurl keeps the control connection open
 * between calls.
 */
class FtpsCurl {

	const TRANSFER_TIMEOUT = 600; // Seconds for one transfer (one slice of at most Ftp::CHUNK).
	const MLSD_TIME_LEN    = 14;  // MLSD modify fact: YYYYMMDDHHMMSS, optional fraction dropped.

	/**
	 * Destination config.
	 *
	 * @var array
	 */
	private $config;

	/**
	 * Curl handle.
	 *
	 * @var resource|\CurlHandle|null
	 */
	private $handle = null;

	/**
	 * Constructor.
	 *
	 * @param array $config Destination config (host, port, username, password, passive).
	 */
	public function __construct( array $config ) {
		$this->config = $config;
	}

	/**
	 * Close the handle.
	 */
	public function __destruct() {
		$this->handle = null; // Frees the handle (curl_close() is a no-op since PHP 8 and deprecated in 8.5).
	}

	/**
	 * Whether this transport can be used.
	 *
	 * @return bool
	 */
	public static function available() {
		if ( ! function_exists( 'curl_init' ) || ! function_exists( 'curl_version' ) ) {
			return false;
		}
		$v = curl_version(); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_version
		return in_array( 'ftp', isset( $v['protocols'] ) ? (array) $v['protocols'] : array(), true ) && ! empty( $v['ssl_version'] );
	}

	/**
	 * Upload $length bytes from $stream to $remote, replacing it or appending.
	 *
	 * @param string   $remote Absolute remote path.
	 * @param resource $stream Readable stream positioned at the data.
	 * @param int      $length Bytes.
	 * @param bool     $append Append (APPE) instead of replace (STOR).
	 * @throws \RuntimeException On failure.
	 */
	public function upload( $remote, $stream, $length, $append ) {
		$this->exec(
			$remote,
			array(
				CURLOPT_UPLOAD                  => true,
				CURLOPT_INFILE                  => $stream,
				CURLOPT_INFILESIZE              => (int) $length,
				CURLOPT_APPEND                  => (bool) $append,
				CURLOPT_FTP_CREATE_MISSING_DIRS => CURLFTP_CREATE_DIR,
			)
		);
	}

	/**
	 * Download bytes [$from, $to] of $remote into $fh.
	 *
	 * @param string   $remote Absolute remote path.
	 * @param resource $fh     Writable handle at the right position.
	 * @param int      $from   First byte.
	 * @param int      $to     Last byte (inclusive).
	 * @throws \RuntimeException On failure.
	 */
	public function download( $remote, $fh, $from, $to ) {
		// A write callback (not CURLOPT_FILE): libcurl would write to the stream's
		// underlying FILE*, bypassing PHP's stream position and buffers.
		$this->exec(
			$remote,
			array(
				CURLOPT_RANGE         => (int) $from . '-' . (int) $to,
				CURLOPT_WRITEFUNCTION => static function ( $ch, $data ) use ( $fh ) {
					return (int) fwrite( $fh, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				},
			)
		);
	}

	/**
	 * Whole file contents, or null if it does not exist.
	 *
	 * @param string $remote Absolute remote path.
	 * @return string|null
	 */
	public function get( $remote ) {
		try {
			return $this->exec( $remote, array( CURLOPT_RETURNTRANSFER => true ) );
		} catch ( \RuntimeException $e ) {
			return null;
		}
	}

	/**
	 * Write a whole file.
	 *
	 * @param string $remote Absolute remote path.
	 * @param string $data   Data.
	 * @throws \RuntimeException On failure.
	 */
	public function put( $remote, $data ) {
		$tmp = fopen( 'php://memory', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $tmp, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		rewind( $tmp );
		try {
			$this->upload( $remote, $tmp, strlen( $data ), false );
		} finally {
			fclose( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
	}

	/**
	 * File size, or -1.
	 *
	 * @param string $remote Absolute remote path.
	 * @return int
	 */
	public function size( $remote ) {
		try {
			$this->exec(
				$remote,
				array(
					CURLOPT_NOBODY   => true,
					CURLOPT_FILETIME => true,
				)
			);
			$size = curl_getinfo( $this->handle, CURLINFO_CONTENT_LENGTH_DOWNLOAD ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo
			return $size >= 0 ? (int) $size : -1;
		} catch ( \RuntimeException $e ) {
			return -1;
		}
	}

	/**
	 * Delete a file (errors ignored).
	 *
	 * @param string $remote Absolute remote path.
	 */
	public function delete( $remote ) {
		try {
			$this->exec(
				'/',
				array(
					CURLOPT_NOBODY => true,
					CURLOPT_QUOTE  => array( 'DELE ' . $remote ),
				)
			);
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}
	}

	/**
	 * Files in a directory (MLSD), creating the directory if needed.
	 *
	 * @param string $dir Absolute remote directory ('' for the root).
	 * @return array[] Each: name, size, time.
	 * @throws \RuntimeException On failure.
	 */
	public function list_files( $dir ) {
		$body = $this->exec(
			rtrim( $dir, '/' ) . '/',
			array(
				CURLOPT_RETURNTRANSFER          => true,
				CURLOPT_CUSTOMREQUEST           => 'MLSD',
				CURLOPT_FTP_CREATE_MISSING_DIRS => CURLFTP_CREATE_DIR,
			)
		);
		return self::parse_mlsd( (string) $body );
	}

	/**
	 * Parse MLSD output into files.
	 *
	 * @param string $body MLSD lines.
	 * @return array[]
	 */
	public static function parse_mlsd( $body ) {
		$out = array();
		foreach ( preg_split( '/\r?\n/', $body ) as $line ) {
			$space = strpos( $line, ' ' );
			if ( false === $space ) {
				continue;
			}
			$facts = array();
			foreach ( explode( ';', substr( $line, 0, $space ) ) as $fact ) {
				$eq = strpos( $fact, '=' );
				if ( false !== $eq ) {
					$facts[ strtolower( substr( $fact, 0, $eq ) ) ] = substr( $fact, $eq + 1 );
				}
			}
			if ( ! isset( $facts['type'] ) || 'file' !== strtolower( $facts['type'] ) ) {
				continue;
			}
			$out[] = array(
				'name' => substr( $line, $space + 1 ),
				'size' => isset( $facts['size'] ) ? (int) $facts['size'] : 0,
				'time' => isset( $facts['modify'] ) ? (int) strtotime( substr( $facts['modify'], 0, self::MLSD_TIME_LEN ) . ' UTC' ) : 0,
			);
		}
		return $out;
	}

	/**
	 * Run one transfer.
	 *
	 * @param string $remote Absolute remote path ('/' for the root).
	 * @param array  $opts   Extra curl options.
	 * @return string|bool Body (empty for uploads, or when a write callback is set).
	 * @throws \RuntimeException On failure.
	 */
	private function exec( $remote, array $opts ) {
		if ( null === $this->handle ) {
			$this->handle = curl_init(); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init
		} else {
			curl_reset( $this->handle ); // Keeps the connection cache.
		}
		$port     = (int) $this->config['port'] ? (int) $this->config['port'] : Ftp::DEFAULT_PORT;
		$segments = array_map( 'rawurlencode', explode( '/', ltrim( $remote, '/' ) ) );
		$url      = 'ftp://' . $this->config['host'] . ':' . $port . '/%2F' . implode( '/', $segments );
		$base     = array(
			CURLOPT_URL              => $url,
			CURLOPT_USERNAME         => (string) $this->config['username'],
			CURLOPT_PASSWORD         => (string) $this->config['password'],
			CURLOPT_USE_SSL          => CURLUSESSL_ALL,
			// Same as ext/ftp FTPS: encrypted, but self-signed server certificates are accepted.
			CURLOPT_SSL_VERIFYPEER   => false,
			CURLOPT_SSL_VERIFYHOST   => 0,
			CURLOPT_CONNECTTIMEOUT   => Ftp::CONNECT_TIMEOUT,
			CURLOPT_TIMEOUT          => self::TRANSFER_TIMEOUT,
			CURLOPT_FTP_SKIP_PASV_IP => true, // Use the control connection address (NAT-friendly).
			CURLOPT_NOSIGNAL         => true,
			CURLOPT_RETURNTRANSFER   => true, // Never print anything (this can run inside an AJAX request).
		);
		if ( empty( $this->config['passive'] ) ) {
			$base[ CURLOPT_FTPPORT ] = '-';
		}
		// Base first, then per-call options: a later CURLOPT_RETURNTRANSFER would
		// override an earlier CURLOPT_WRITEFUNCTION.
		curl_setopt_array( $this->handle, $base ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array
		curl_setopt_array( $this->handle, $opts ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array
		$result = curl_exec( $this->handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec
		if ( false === $result ) {
			throw new \RuntimeException( curl_error( $this->handle ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_error
		}
		return $result;
	}
}
