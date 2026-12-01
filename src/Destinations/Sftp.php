<?php
/**
 * SFTP storage.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Destinations;

use BackupGuru\Job\Deadline;
use BackupGuru\Settings;
use BackupGuru\Util\Size;
use BackupGuru\Vendor\phpseclib3\Crypt\PublicKeyLoader;
use BackupGuru\Vendor\phpseclib3\Net\SFTP as SftpClient;

/**
 * SFTP through a bundled copy of phpseclib 3 (namespace-prefixed). Supports
 * password or private-key login. The server host key is pinned on first
 * successful connection (trust on first use) and checked on every later one.
 */
class Sftp implements Destination {

	const CHUNK           = 8 * Size::MB; // Bytes fed to phpseclib per callback before checking the deadline.
	const DEFAULT_PORT    = 22;
	const CONNECT_TIMEOUT = 30;           // Seconds.

	/**
	 * Config.
	 *
	 * @var array
	 */
	private $config;

	/**
	 * Client.
	 *
	 * @var SftpClient|null
	 */
	private $client = null;

	/**
	 * Constructor.
	 *
	 * @param array|null $config Config.
	 */
	public function __construct( $config = null ) {
		$this->config = null !== $config ? $config : Settings::destination( 'sftp' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function id() {
		return 'sftp';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return __( 'SFTP', 'backup-guru' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_configured() {
		return class_exists( SftpClient::class ) && '' !== $this->config['host'] && '' !== $this->config['username'];
	}

	/**
	 * {@inheritDoc}
	 */
	public function test() {
		$this->connect();
		$this->put_contents( '.backup-guru-test', 'ok' );
		$this->delete( '.backup-guru-test' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string   $local    Local.
	 * @param string   $name     Name.
	 * @param array    $state    State.
	 * @param Deadline $deadline Deadline.
	 * @throws \RuntimeException On SFTP errors.
	 */
	public function upload( $local, $name, array &$state, Deadline $deadline ) {
		$sftp   = $this->connect();
		$remote = $this->remote( $name );
		$size   = (int) filesize( $local );
		$state += array( 'offset' => 0 );

		$fh = fopen( $local, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		try {
			fseek( $fh, $state['offset'] );
			$start = (int) $state['offset'];
			$read  = 0;
			// One put() per request, fed packet by packet straight from the file
			// handle until the deadline (no per-chunk remote open/close, no 8 MB strings).
			$feed = static function ( $n ) use ( $fh, $deadline, $size, $start, &$read ) {
				// At least one chunk per call, however short the budget (connecting alone can use it up).
				if ( $start + $read >= $size || ( $read >= self::CHUNK && $deadline->passed() ) ) {
					return null;
				}
				$chunk = fread( $fh, (int) min( $n, $size - $start - $read ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				if ( false === $chunk || '' === $chunk ) {
					return null;
				}
				$read += strlen( $chunk );
				return $chunk;
			};
			// Start -1 truncates (fresh upload); otherwise write from the resume offset.
			$ok = $sftp->put( $remote, $feed, SftpClient::SOURCE_CALLBACK, 0 === $start ? -1 : $start );
			if ( ! $ok ) {
				throw new \RuntimeException( 'SFTP upload failed: ' . $this->error( $sftp ) );
			}
			$state['offset'] = $start + $read;
		} finally {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		if ( $state['offset'] < $size ) {
			return false;
		}
		$remote_size = $sftp->filesize( $remote );
		if ( false !== $remote_size && (int) $remote_size !== $size ) {
			$state['offset'] = 0;
			throw new \RuntimeException( sprintf( 'SFTP upload size mismatch (%d bytes on server, %d expected).', $remote_size, $size ) );
		}
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string   $name     Name.
	 * @param string   $local    Local.
	 * @param array    $state    State.
	 * @param Deadline $deadline Deadline.
	 * @throws \RuntimeException On SFTP errors.
	 */
	public function download( $name, $local, array &$state, Deadline $deadline ) {
		$sftp   = $this->connect();
		$remote = $this->remote( $name );
		if ( ! isset( $state['size'] ) ) {
			$size = $sftp->filesize( $remote );
			if ( false === $size ) {
				throw new \RuntimeException( sprintf( '%s was not found on the SFTP server.', $name ) );
			}
			$state = array(
				'size'   => (int) $size,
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
				// get() writes straight into the local handle.
				$ok  = $sftp->get( $remote, $fh, $state['offset'], (int) min( self::CHUNK, $state['size'] - $state['offset'] ) );
				$pos = (int) ftell( $fh );
				if ( false === $ok || $pos <= $state['offset'] ) {
					throw new \RuntimeException( 'SFTP download failed: ' . $this->error( $sftp ) );
				}
				$state['offset'] = $pos;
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
		$sftp  = $this->connect();
		$items = $sftp->rawlist( $this->dir() );
		$out   = array();
		foreach ( (array) $items as $name => $attrs ) {
			if ( '.' === $name || '..' === $name || ! isset( $attrs['type'] ) || 1 !== (int) $attrs['type'] ) {
				continue; // 1 = NET_SFTP_TYPE_REGULAR.
			}
			$out[] = array(
				'name' => (string) $name,
				'size' => isset( $attrs['size'] ) ? (int) $attrs['size'] : 0,
				'time' => isset( $attrs['mtime'] ) ? (int) $attrs['mtime'] : 0,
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
		$data = $this->connect()->get( $this->remote( $name ) );
		return false === $data ? null : $data;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $name Name.
	 * @param string $data Data.
	 * @throws \RuntimeException On SFTP errors.
	 */
	public function put_contents( $name, $data ) {
		$sftp = $this->connect();
		if ( ! $sftp->put( $this->remote( $name ), $data ) ) {
			throw new \RuntimeException( 'SFTP write failed: ' . $this->error( $sftp ) );
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $name Name.
	 */
	public function delete( $name ) {
		$this->connect()->delete( $this->remote( $name ) );
	}

	/**
	 * Remote directory ('' or '.' means the login directory).
	 *
	 * @return string
	 */
	private function dir() {
		$path = rtrim( (string) $this->config['path'], '/' );
		return '' === $path ? '.' : $path;
	}

	/**
	 * Remote path.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	private function remote( $name ) {
		return $this->dir() . '/' . $name;
	}

	/**
	 * Connect and authenticate.
	 *
	 * @return SftpClient
	 * @throws \RuntimeException On failure.
	 */
	private function connect() {
		if ( null !== $this->client ) {
			return $this->client;
		}
		if ( ! class_exists( SftpClient::class ) ) {
			throw new \RuntimeException( 'The bundled SFTP library is missing. Reinstall the plugin.' );
		}
		$port = (int) $this->config['port'] ? (int) $this->config['port'] : self::DEFAULT_PORT;
		$sftp = new SftpClient( $this->config['host'], $port, self::CONNECT_TIMEOUT );

		try {
			$host_key = $sftp->getServerPublicHostKey();
		} catch ( \Exception $e ) {
			$host_key = false;
		}
		if ( false === $host_key ) {
			throw new \RuntimeException( sprintf( 'Could not connect to SFTP server %s:%d.', $this->config['host'], $port ) );
		}
		$fingerprint = 'SHA256:' . rtrim( base64_encode( hash( 'sha256', $this->key_blob( $host_key ), true ) ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$pinned      = isset( $this->config['host_key'] ) ? (string) $this->config['host_key'] : '';
		$pin_id      = $this->config['host'] . ':' . $port;
		if ( '' !== $pinned && 0 === strpos( $pinned, $pin_id . ' ' ) && substr( $pinned, strlen( $pin_id ) + 1 ) !== $fingerprint ) {
			throw new \RuntimeException( sprintf( 'The SFTP server host key changed (now %s). If this is expected, re-save the SFTP settings to trust the new key.', $fingerprint ) );
		}

		if ( '' !== (string) $this->config['private_key'] ) {
			try {
				$key = PublicKeyLoader::load( $this->config['private_key'], '' !== (string) $this->config['key_passphrase'] ? $this->config['key_passphrase'] : false );
			} catch ( \Exception $e ) {
				throw new \RuntimeException( 'The SFTP private key could not be read: ' . $e->getMessage() );
			}
			$ok = $sftp->login( $this->config['username'], $key );
		} else {
			$ok = $sftp->login( $this->config['username'], $this->config['password'] );
		}
		if ( ! $ok ) {
			throw new \RuntimeException( 'SFTP login failed. Check the username and password or key.' );
		}

		if ( '' === $pinned || 0 !== strpos( $pinned, $pin_id . ' ' ) ) {
			Settings::update_destination( 'sftp', array( 'host_key' => $pin_id . ' ' . $fingerprint ) );
		}

		$dir = $this->dir();
		if ( '.' !== $dir && ! $sftp->is_dir( $dir ) && ! $sftp->mkdir( $dir, -1, true ) ) {
			throw new \RuntimeException( sprintf( 'Could not create SFTP directory %s.', $dir ) );
		}
		$this->client = $sftp;
		return $sftp;
	}

	/**
	 * Raw key blob from an OpenSSH-format public key line.
	 *
	 * @param string $key "type base64 [comment]".
	 * @return string
	 */
	private function key_blob( $key ) {
		$parts = explode( ' ', trim( (string) $key ) );
		$blob  = isset( $parts[1] ) ? base64_decode( $parts[1] ) : ''; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		return false === $blob || '' === $blob ? (string) $key : $blob;
	}

	/**
	 * Last SFTP error.
	 *
	 * @param SftpClient $sftp Client.
	 * @return string
	 */
	private function error( $sftp ) {
		$err = $sftp->getLastSFTPError();
		return '' !== (string) $err ? $err : 'unknown error';
	}
}
