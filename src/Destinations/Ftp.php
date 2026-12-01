<?php
/**
 * FTP / FTPS storage.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Destinations;

use BackupGuru\Job\Deadline;
use BackupGuru\Settings;
use BackupGuru\Util\Size;

/**
 * Uses PHP's ftp extension. Uploads go in 16 MB slices (STOR for the first,
 * then REST+STOR or APPE), so they can resume in a later request. FTPS means
 * explicit TLS (AUTH TLS). It goes through libcurl when ext/curl is available
 * (see FtpsCurl: ext/ftp's data-channel TLS session reuse fails with TLS 1.3),
 * otherwise through ftp_ssl_connect().
 */
class Ftp implements Destination {

	const CHUNK           = 16 * Size::MB; // Bytes per transfer slice.
	const DEFAULT_PORT    = 21;
	const CONNECT_TIMEOUT = 30;            // Seconds.
	const IO_TIMEOUT      = 90;            // Seconds without data before a transfer fails.
	const MEMORY_SLACK    = 64 * Size::KB; // Keeps a full slice in php://temp memory (no temp file).

	/**
	 * Config.
	 *
	 * @var array
	 */
	private $config;

	/**
	 * Connection.
	 *
	 * @var resource|\FTP\Connection|null
	 */
	private $conn = null;

	/**
	 * FTPS transport through libcurl, when used.
	 *
	 * @var FtpsCurl|null|false False until decided.
	 */
	private $curl = false;

	/**
	 * Constructor.
	 *
	 * @param array|null $config Config.
	 */
	public function __construct( $config = null ) {
		$this->config = null !== $config ? $config : Settings::destination( 'ftp' );
	}

	/**
	 * Close the connection.
	 */
	public function __destruct() {
		$this->close();
	}

	/**
	 * {@inheritDoc}
	 */
	public function id() {
		return 'ftp';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return __( 'FTP / FTPS', 'backup-guru' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_configured() {
		return function_exists( 'ftp_connect' ) && '' !== $this->config['host'] && '' !== $this->config['username'];
	}

	/**
	 * The curl FTPS transport, or null to use ext/ftp.
	 *
	 * @return FtpsCurl|null
	 */
	private function curl() {
		if ( false === $this->curl ) {
			$use        = ! empty( $this->config['ssl'] ) && FtpsCurl::available() && apply_filters( 'bguru_ftps_use_curl', true );
			$this->curl = $use ? new FtpsCurl( $this->config ) : null;
		}
		return $this->curl;
	}

	/**
	 * {@inheritDoc}
	 */
	public function test() {
		if ( null === $this->curl() ) {
			$this->connect();
		}
		$this->put_contents( '.backup-guru-test', 'ok' );
		$this->delete( '.backup-guru-test' );
	}

	/**
	 * Resumable upload through libcurl (FTPS).
	 *
	 * @param FtpsCurl $curl     Transport.
	 * @param string   $local    Local file.
	 * @param string   $remote   Remote path.
	 * @param array    $state    State (offset).
	 * @param Deadline $deadline Deadline.
	 * @return bool
	 * @throws \RuntimeException On failure.
	 */
	private function upload_curl( FtpsCurl $curl, $local, $remote, array &$state, Deadline $deadline ) {
		$size = (int) filesize( $local );
		$fh   = fopen( $local, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		try {
			$moved = 0; // At least one unit of progress per call, however short the budget.
			do {
				if ( $moved++ > 0 && $deadline->passed() ) {
					return false;
				}
				$tmp = fopen( 'php://temp/maxmemory:' . ( self::CHUNK + self::MEMORY_SLACK ), 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
				$len = (int) stream_copy_to_stream( $fh, $tmp, self::CHUNK, $state['offset'] );
				rewind( $tmp );
				try {
					$curl->upload( $remote, $tmp, $len, $state['offset'] > 0 );
				} catch ( \RuntimeException $e ) {
					$state['offset'] = 0; // The remote file is in an unknown state; start over.
					throw new \RuntimeException( 'FTP upload failed: ' . $e->getMessage() );
				} finally {
					fclose( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				}
				$state['offset'] += $len;
				$remote_size      = $curl->size( $remote );
				if ( $remote_size >= 0 && $remote_size !== $state['offset'] ) {
					$message         = sprintf( 'FTP upload size mismatch (%d bytes on server, %d expected).', $remote_size, $state['offset'] );
					$state['offset'] = 0;
					throw new \RuntimeException( $message );
				}
			} while ( $state['offset'] < $size && $len > 0 );
		} finally {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string   $local    Local.
	 * @param string   $name     Name.
	 * @param array    $state    State.
	 * @param Deadline $deadline Deadline.
	 * @throws \RuntimeException On FTP errors.
	 */
	public function upload( $local, $name, array &$state, Deadline $deadline ) {
		$state += array( 'offset' => 0 );
		$curl   = $this->curl();
		if ( null !== $curl ) {
			return $this->upload_curl( $curl, $local, $this->remote( $name ), $state, $deadline );
		}
		$conn   = $this->connect();
		$size   = (int) filesize( $local );
		$remote = $this->remote( $name );

		$fh = fopen( $local, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		try {
			$moved = 0; // At least one unit of progress per call, however short the budget.
			do {
				if ( $moved++ > 0 && $deadline->passed() ) {
					return false;
				}
				// Copy the next slice into a memory stream natively (no intermediate string).
				$tmp = fopen( 'php://temp/maxmemory:' . ( self::CHUNK + self::MEMORY_SLACK ), 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
				$len = (int) stream_copy_to_stream( $fh, $tmp, self::CHUNK, $state['offset'] );
				rewind( $tmp );
				$rest = false;
				if ( 0 === $state['offset'] ) {
					$ok = @ftp_fput( $conn, $remote, $tmp, FTP_BINARY ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				} else {
					$rest = empty( $state['appe'] );
					$ok   = $rest && @ftp_fput( $conn, $remote, $tmp, FTP_BINARY, $state['offset'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- REST + STOR.
					if ( ! $ok ) {
						// Server without REST for uploads: append instead.
						$state['appe'] = true;
						rewind( $tmp );
						$ok = $this->append( $conn, $remote, $tmp );
					}
				}
				fclose( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				if ( ! $ok ) {
					$state['offset'] = 0; // The remote file is in an unknown state; start over.
					throw new \RuntimeException( 'FTP upload failed: ' . $this->last_error() );
				}
				$state['offset'] += $len;
				$remote_size      = @ftp_size( $conn, $remote ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				if ( $remote_size >= 0 && $remote_size !== $state['offset'] ) {
					$message         = sprintf( 'FTP upload size mismatch (%d bytes on server, %d expected).', $remote_size, $state['offset'] );
					$state['offset'] = 0;
					if ( $rest ) {
						$state['appe'] = true; // The server ignored REST; use APPE from now on.
					}
					throw new \RuntimeException( $message );
				}
			} while ( $state['offset'] < $size && $len > 0 );
		} finally {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		return true;
	}

	/**
	 * Append a stream to a remote file (APPE).
	 *
	 * @param resource|\FTP\Connection $conn   Connection.
	 * @param string                   $remote Remote path.
	 * @param resource                 $stream Stream.
	 * @return bool
	 */
	private function append( $conn, $remote, $stream ) {
		// ftp_append() only takes a local file name, so spool the chunk to a temp file.
		$file = wp_tempnam( 'bguru-ftp' );
		$out  = fopen( $file, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		stream_copy_to_stream( $stream, $out );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$ok = @ftp_append( $conn, $remote, $file, FTP_BINARY ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		return $ok;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string   $name     Name.
	 * @param string   $local    Local.
	 * @param array    $state    State.
	 * @param Deadline $deadline Deadline.
	 * @throws \RuntimeException On FTP errors.
	 */
	public function download( $name, $local, array &$state, Deadline $deadline ) {
		$remote = $this->remote( $name );
		$state += array( 'offset' => 0 );
		$curl   = $this->curl();
		if ( null !== $curl ) {
			if ( ! isset( $state['size'] ) ) {
				$state['size'] = $curl->size( $remote );
				if ( $state['size'] < 0 ) {
					unset( $state['size'] );
					throw new \RuntimeException( sprintf( '%s was not found on the FTP server.', $name ) );
				}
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
					try {
						$curl->download( $remote, $fh, $state['offset'], min( $state['size'], $state['offset'] + self::CHUNK ) - 1 );
					} catch ( \RuntimeException $e ) {
						throw new \RuntimeException( 'FTP download failed: ' . $e->getMessage() );
					}
					fflush( $fh );
					$pos = (int) ftell( $fh );
					if ( $pos <= $state['offset'] ) {
						throw new \RuntimeException( 'FTP download made no progress.' );
					}
					$state['offset'] = $pos;
				}
			} finally {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
			return true;
		}
		$conn = $this->connect();

		$fh = fopen( $local, 'c+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		ftruncate( $fh, $state['offset'] );
		fseek( $fh, $state['offset'] );
		$start = $state['offset'];
		$ret   = ftp_nb_fget( $conn, $fh, $remote, FTP_BINARY, $state['offset'] );
		while ( FTP_MOREDATA === $ret ) {
			if ( $deadline->passed() && (int) ftell( $fh ) - $start >= self::CHUNK ) { // At least one chunk per call.
				fflush( $fh );
				$state['offset'] = (int) ftell( $fh );
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				$this->close(); // Abort the transfer; resume next request with REST.
				return false;
			}
			$ret = ftp_nb_continue( $conn );
		}
		$state['offset'] = (int) ftell( $fh );
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( FTP_FINISHED !== $ret ) {
			throw new \RuntimeException( 'FTP download failed: ' . $this->last_error() );
		}
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function list_files() {
		if ( null !== $this->curl() ) {
			return $this->curl()->list_files( $this->dir() );
		}
		$conn = $this->connect();
		$dir  = $this->dir();
		$out  = array();
		if ( function_exists( 'ftp_mlsd' ) ) {
			$items = @ftp_mlsd( $conn, $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( is_array( $items ) ) {
				foreach ( $items as $item ) {
					if ( isset( $item['type'] ) && 'file' === $item['type'] ) {
						$out[] = array(
							'name' => $item['name'],
							'size' => isset( $item['size'] ) ? (int) $item['size'] : 0,
							'time' => isset( $item['modify'] ) ? (int) strtotime( $item['modify'] . ' UTC' ) : 0,
						);
					}
				}
				return $out;
			}
		}
		$names = @ftp_nlist( $conn, $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		foreach ( (array) $names as $path ) {
			$name = basename( $path );
			$size = @ftp_size( $conn, $dir . '/' . $name ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( $size < 0 ) {
				continue; // Directory or unknown.
			}
			$out[] = array(
				'name' => $name,
				'size' => (int) $size,
				'time' => (int) @ftp_mdtm( $conn, $dir . '/' . $name ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			);
		}
		return $out;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $name Name.
	 */
	public function get_contents( $name ) {
		if ( null !== $this->curl() ) {
			return $this->curl()->get( $this->remote( $name ) );
		}
		$conn = $this->connect();
		$tmp  = fopen( 'php://temp', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$ok   = @ftp_fget( $conn, $tmp, $this->remote( $name ), FTP_BINARY ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		rewind( $tmp );
		$data = stream_get_contents( $tmp );
		fclose( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $ok ? $data : null;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $name Name.
	 * @param string $data Data.
	 * @throws \RuntimeException On FTP errors.
	 */
	public function put_contents( $name, $data ) {
		if ( null !== $this->curl() ) {
			try {
				$this->curl()->put( $this->remote( $name ), $data );
			} catch ( \RuntimeException $e ) {
				throw new \RuntimeException( 'FTP write failed: ' . $e->getMessage() );
			}
			return;
		}
		$conn = $this->connect();
		$tmp  = fopen( 'php://temp', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $tmp, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		rewind( $tmp );
		$ok = @ftp_fput( $conn, $this->remote( $name ), $tmp, FTP_BINARY ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		fclose( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( ! $ok ) {
			throw new \RuntimeException( 'FTP write failed: ' . $this->last_error() );
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $name Name.
	 */
	public function delete( $name ) {
		if ( null !== $this->curl() ) {
			$this->curl()->delete( $this->remote( $name ) );
			return;
		}
		@ftp_delete( $this->connect(), $this->remote( $name ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * Remote directory.
	 *
	 * @return string
	 */
	private function dir() {
		$path = '/' . trim( (string) $this->config['path'], '/' );
		return '/' === $path ? '' : $path;
	}

	/**
	 * Remote path for a file.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	private function remote( $name ) {
		return $this->dir() . '/' . $name;
	}

	/**
	 * Connect, log in and make sure the directory exists.
	 *
	 * @return resource|\FTP\Connection
	 * @throws \RuntimeException On failure.
	 */
	private function connect() {
		if ( null !== $this->conn ) {
			return $this->conn;
		}
		if ( ! function_exists( 'ftp_connect' ) ) {
			throw new \RuntimeException( 'The PHP ftp extension is not installed on this server.' );
		}
		$port = (int) $this->config['port'] ? (int) $this->config['port'] : self::DEFAULT_PORT;
		if ( ! empty( $this->config['ssl'] ) ) {
			if ( ! function_exists( 'ftp_ssl_connect' ) ) {
				throw new \RuntimeException( 'FTPS needs PHP compiled with OpenSSL support.' );
			}
			$conn = @ftp_ssl_connect( $this->config['host'], $port, self::CONNECT_TIMEOUT ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		} else {
			$conn = @ftp_connect( $this->config['host'], $port, self::CONNECT_TIMEOUT ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		if ( ! $conn ) {
			throw new \RuntimeException( sprintf( 'Could not connect to FTP server %s:%d.', $this->config['host'], $port ) );
		}
		if ( ! @ftp_login( $conn, $this->config['username'], $this->config['password'] ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			ftp_close( $conn );
			throw new \RuntimeException( 'FTP login failed. Check the username and password' . ( empty( $this->config['ssl'] ) ? '' : ', and whether the server supports explicit FTPS' ) . '.' );
		}
		if ( defined( 'FTP_USEPASVADDRESS' ) ) {
			ftp_set_option( $conn, FTP_USEPASVADDRESS, false ); // Use the control connection address (NAT-friendly).
		}
		ftp_pasv( $conn, ! empty( $this->config['passive'] ) );
		ftp_set_option( $conn, FTP_TIMEOUT_SEC, self::IO_TIMEOUT );

		$this->conn = $conn;
		$path       = '';
		foreach ( array_filter( explode( '/', $this->dir() ) ) as $segment ) {
			$path .= '/' . $segment;
			if ( ! @ftp_chdir( $conn, $path ) && ! @ftp_mkdir( $conn, $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				throw new \RuntimeException( sprintf( 'Could not create FTP directory %s.', $path ) );
			}
		}
		return $conn;
	}

	/**
	 * Close the connection.
	 */
	private function close() {
		if ( null !== $this->conn ) {
			@ftp_close( $this->conn ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$this->conn = null;
		}
	}

	/**
	 * Last PHP warning text (ftp_* report errors as warnings).
	 *
	 * @return string
	 */
	private function last_error() {
		$e = error_get_last();
		return $e ? preg_replace( '/^ftp_\w+\(\): /', '', $e['message'] ) : 'unknown error';
	}
}
