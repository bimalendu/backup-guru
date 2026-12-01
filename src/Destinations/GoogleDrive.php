<?php
/**
 * Google Drive storage.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Destinations;

use BackupGuru\Crypto;
use BackupGuru\Job\Deadline;
use BackupGuru\Settings;
use BackupGuru\Util\Size;

/**
 * Uses the Drive v3 REST API with OAuth 2.0. The site owner creates their own
 * OAuth client in Google Cloud (bring your own client), so no third-party relay
 * server is involved. Scope drive.file: the plugin can only see files it created.
 */
class GoogleDrive implements Destination {

	const AUTH_URL   = 'https://accounts.google.com/o/oauth2/v2/auth';
	const TOKEN_URL  = 'https://oauth2.googleapis.com/token';
	const API        = 'https://www.googleapis.com/drive/v3';
	const UPLOAD_API = 'https://www.googleapis.com/upload/drive/v3';
	const SCOPE      = 'https://www.googleapis.com/auth/drive.file';
	const CHUNK      = 8 * Size::MB; // Must be a multiple of 256 KiB.
	const TOKEN_KEY  = 'bguru_gdrive_token';
	const PAGE_SIZE  = 1000;         // Files per list request (the API maximum).

	const TOKEN_LIFETIME = 3600; // Seconds, when the token response has no expires_in.
	const TOKEN_MARGIN   = 120;  // Refresh this many seconds before the token expires.
	const TOKEN_MIN_TTL  = 60;

	/**
	 * Config.
	 *
	 * @var array
	 */
	private $config;

	/**
	 * Constructor.
	 *
	 * @param array|null $config Config.
	 */
	public function __construct( $config = null ) {
		$this->config = null !== $config ? $config : Settings::destination( 'gdrive' );
	}

	/**
	 * OAuth redirect URI to register in Google Cloud.
	 *
	 * @return string
	 */
	public static function redirect_uri() {
		return admin_url( 'admin-post.php?action=bguru_gdrive_oauth' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function id() {
		return 'gdrive';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return __( 'Google Drive', 'backup-guru' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_configured() {
		return '' !== $this->config['client_id'] && '' !== $this->config['client_secret'] && '' !== $this->config['refresh_token'];
	}

	/**
	 * Authorization URL to start the OAuth flow.
	 *
	 * @param string $state Anti-CSRF state.
	 * @return string
	 */
	public function auth_url( $state ) {
		return self::AUTH_URL . '?' . http_build_query(
			array(
				'client_id'     => $this->config['client_id'],
				'redirect_uri'  => self::redirect_uri(),
				'response_type' => 'code',
				'scope'         => self::SCOPE,
				'access_type'   => 'offline',
				'prompt'        => 'consent',
				'state'         => $state,
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
	}

	/**
	 * Exchange an authorization code for a refresh token and save it.
	 *
	 * @param string $code Code.
	 * @throws \RuntimeException On failure.
	 */
	public function exchange_code( $code ) {
		$data = $this->token_request(
			array(
				'code'          => $code,
				'client_id'     => $this->config['client_id'],
				'client_secret' => $this->config['client_secret'],
				'redirect_uri'  => self::redirect_uri(),
				'grant_type'    => 'authorization_code',
			)
		);
		if ( empty( $data['refresh_token'] ) ) {
			throw new \RuntimeException( 'Google did not return a refresh token. Remove the app from your Google account permissions and connect again.' );
		}
		Settings::update_destination(
			'gdrive',
			array(
				'refresh_token' => $data['refresh_token'],
				'folder_id'     => '',
			)
		);
		$this->config['refresh_token'] = $data['refresh_token'];
		$this->config['folder_id']     = '';
		$this->cache_token( $data );
	}

	/**
	 * Forget the connection.
	 */
	public static function disconnect() {
		Settings::update_destination(
			'gdrive',
			array(
				'refresh_token' => '',
				'folder_id'     => '',
			)
		);
		delete_transient( self::TOKEN_KEY );
	}

	/**
	 * {@inheritDoc}
	 */
	public function test() {
		$this->folder_id();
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
	 * @throws \RuntimeException On API errors.
	 */
	public function upload( $local, $name, array &$state, Deadline $deadline ) {
		$size = (int) filesize( $local );
		if ( empty( $state['session'] ) ) {
			$this->delete( $name ); // Replace a partial file left by an earlier failed upload.
			list( $code, $headers, $body ) = $this->api(
				'POST',
				self::UPLOAD_API . '/files?uploadType=resumable&supportsAllDrives=true',
				wp_json_encode(
					array(
						'name'    => $name,
						'parents' => array( $this->folder_id() ),
					)
				),
				array(
					'Content-Type'            => 'application/json; charset=UTF-8',
					'X-Upload-Content-Type'   => 'application/octet-stream',
					'X-Upload-Content-Length' => (string) $size,
				)
			);
			if ( 200 !== $code || empty( $headers['location'] ) ) {
				throw new \RuntimeException( 'Google Drive refused to start the upload: ' . $this->error_message( $body ) );
			}
			$state = array(
				'session' => $headers['location'],
				'offset'  => 0,
			);
		}

		$fh = fopen( $local, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		try {
			$moved = 0; // At least one unit of progress per call, however short the budget.
			while ( true ) {
				if ( $moved++ > 0 && $deadline->passed() ) {
					return false;
				}
				fseek( $fh, $state['offset'] );
				$chunk = $size > 0 ? fread( $fh, self::CHUNK ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				$len   = strlen( $chunk );
				$range = $len > 0 ? 'bytes ' . $state['offset'] . '-' . ( $state['offset'] + $len - 1 ) . '/' . $size : 'bytes */' . $size;

				list( $code, $headers, $body ) = Http::request(
					'PUT',
					$state['session'],
					array(
						'Content-Range'  => $range,
						'Content-Length' => (string) $len,
					),
					$chunk
				);
				if ( 200 === $code || 201 === $code ) {
					return true;
				}
				if ( 308 === $code ) {
					$state['offset'] = ( isset( $headers['range'] ) && preg_match( '/bytes=0-(\d+)/', $headers['range'], $m ) ) ? (int) $m[1] + 1 : 0;
					continue;
				}
				if ( 404 === $code || 410 === $code ) {
					$state = array(); // Session expired; start over.
					throw new \RuntimeException( 'The Google Drive upload session expired; it will be restarted.' );
				}
				throw new \RuntimeException( sprintf( 'Google Drive upload failed (HTTP %d): %s', $code, $this->error_message( $body ) ) );
			}
		} finally {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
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
		if ( empty( $state['id'] ) ) {
			$file = $this->find( $name );
			if ( ! $file ) {
				throw new \RuntimeException( sprintf( '%s was not found in Google Drive.', $name ) );
			}
			$state = array(
				'id'     => $file['id'],
				'size'   => (int) $file['size'],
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
				$end                   = min( $state['size'], $state['offset'] + Http::DOWNLOAD_RANGE ) - 1;
				list( $code, , $body ) = $this->api( 'GET', self::API . '/files/' . rawurlencode( $state['id'] ) . '?alt=media&supportsAllDrives=true', '', array( 'Range' => 'bytes=' . $state['offset'] . '-' . $end ) );
				if ( ( 200 !== $code && 206 !== $code ) || '' === $body ) {
					throw new \RuntimeException( sprintf( 'Google Drive download failed (HTTP %d).', $code ) );
				}
				fwrite( $fh, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				$state['offset'] += strlen( $body );
			}
		} finally {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @throws \RuntimeException On API errors.
	 */
	public function list_files() {
		$out   = array();
		$token = '';
		$query = "'" . $this->folder_id() . "' in parents and trashed = false";
		do {
			$url                   = self::API . '/files?' . http_build_query(
				array(
					'q'                         => $query,
					'fields'                    => 'nextPageToken,files(id,name,size,modifiedTime)',
					'pageSize'                  => self::PAGE_SIZE,
					'pageToken'                 => $token,
					'supportsAllDrives'         => 'true',
					'includeItemsFromAllDrives' => 'true',
				)
			);
			list( $code, , $body ) = $this->api( 'GET', $url );
			$data                  = json_decode( $body, true );
			if ( 200 !== $code || ! is_array( $data ) ) {
				throw new \RuntimeException( 'Could not list Google Drive files: ' . $this->error_message( $body ) );
			}
			foreach ( $data['files'] as $f ) {
				$out[] = array(
					'name' => $f['name'],
					'size' => isset( $f['size'] ) ? (int) $f['size'] : 0,
					'time' => (int) strtotime( $f['modifiedTime'] ),
					'id'   => $f['id'],
				);
			}
			$token = isset( $data['nextPageToken'] ) ? $data['nextPageToken'] : '';
		} while ( '' !== $token );
		return $out;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $name Name.
	 */
	public function get_contents( $name ) {
		$file = $this->find( $name );
		if ( ! $file ) {
			return null;
		}
		list( $code, , $body ) = $this->api( 'GET', self::API . '/files/' . rawurlencode( $file['id'] ) . '?alt=media&supportsAllDrives=true' );
		return 200 === $code ? $body : null;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $name Name.
	 * @param string $data Data.
	 * @throws \RuntimeException On API errors.
	 */
	public function put_contents( $name, $data ) {
		$this->delete( $name );
		$boundary              = 'bguru' . wp_generate_password( 16, false, false );
		$body                  = "--{$boundary}\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n" .
			wp_json_encode(
				array(
					'name'    => $name,
					'parents' => array( $this->folder_id() ),
				)
			) .
			"\r\n--{$boundary}\r\nContent-Type: application/octet-stream\r\n\r\n" . $data . "\r\n--{$boundary}--";
		list( $code, , $resp ) = $this->api( 'POST', self::UPLOAD_API . '/files?uploadType=multipart&supportsAllDrives=true', $body, array( 'Content-Type' => 'multipart/related; boundary=' . $boundary ) );
		if ( 200 !== $code ) {
			throw new \RuntimeException( 'Google Drive upload failed: ' . $this->error_message( $resp ) );
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $name Name.
	 * @throws \RuntimeException On API errors.
	 */
	public function delete( $name ) {
		$file = $this->find( $name );
		if ( $file ) {
			list( $code, , $body ) = $this->api( 'DELETE', self::API . '/files/' . rawurlencode( $file['id'] ) . '?supportsAllDrives=true' );
			if ( 204 !== $code && 200 !== $code && 404 !== $code ) {
				throw new \RuntimeException( 'Could not delete from Google Drive: ' . $this->error_message( $body ) );
			}
		}
	}

	/**
	 * Find a file in the backup folder by name.
	 *
	 * @param string $name Name.
	 * @return array|null
	 * @throws \RuntimeException On API errors.
	 */
	private function find( $name ) {
		$query                 = "name = '" . str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $name ) . "' and '" . $this->folder_id() . "' in parents and trashed = false";
		list( $code, , $body ) = $this->api( 'GET', self::API . '/files?' . http_build_query( array( 'q' => $query, 'fields' => 'files(id,name,size)', 'supportsAllDrives' => 'true', 'includeItemsFromAllDrives' => 'true' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$data                  = json_decode( $body, true );
		if ( 200 !== $code || ! is_array( $data ) ) {
			throw new \RuntimeException( 'Google Drive query failed: ' . $this->error_message( $body ) );
		}
		return empty( $data['files'] ) ? null : $data['files'][0];
	}

	/**
	 * Id of the backup folder, created on first use.
	 *
	 * @return string
	 * @throws \RuntimeException On API errors.
	 */
	private function folder_id() {
		if ( '' !== (string) $this->config['folder_id'] ) {
			return $this->config['folder_id'];
		}
		$name                  = '' !== $this->config['folder_name'] ? $this->config['folder_name'] : 'Backup Guru';
		$query                 = "mimeType = 'application/vnd.google-apps.folder' and name = '" . str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $name ) . "' and trashed = false";
		list( $code, , $body ) = $this->api( 'GET', self::API . '/files?' . http_build_query( array( 'q' => $query, 'fields' => 'files(id)' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$data                  = json_decode( $body, true );
		if ( 200 !== $code || ! is_array( $data ) ) {
			throw new \RuntimeException( 'Google Drive is not reachable: ' . $this->error_message( $body ) );
		}
		if ( ! empty( $data['files'] ) ) {
			$id = $data['files'][0]['id'];
		} else {
			list( $code, , $body ) = $this->api(
				'POST',
				self::API . '/files',
				wp_json_encode(
					array(
						'name'     => $name,
						'mimeType' => 'application/vnd.google-apps.folder',
					)
				),
				array( 'Content-Type' => 'application/json; charset=UTF-8' )
			);
			$data                  = json_decode( $body, true );
			if ( 200 !== $code || empty( $data['id'] ) ) {
				throw new \RuntimeException( 'Could not create the Google Drive folder: ' . $this->error_message( $body ) );
			}
			$id = $data['id'];
		}
		Settings::update_destination( 'gdrive', array( 'folder_id' => $id ) );
		$this->config['folder_id'] = $id;
		return $id;
	}

	/**
	 * Authorized API request (refreshes the access token once on 401).
	 *
	 * @param string $method  Method.
	 * @param string $url     URL.
	 * @param string $body    Body.
	 * @param array  $headers Headers.
	 * @return array{0:int,1:array,2:string}
	 */
	private function api( $method, $url, $body = '', array $headers = array() ) {
		$headers['Authorization'] = 'Bearer ' . $this->access_token();
		$result                   = Http::request( $method, $url, $headers, $body );
		if ( 401 === $result[0] ) {
			delete_transient( self::TOKEN_KEY );
			$headers['Authorization'] = 'Bearer ' . $this->access_token();
			$result                   = Http::request( $method, $url, $headers, $body );
		}
		return $result;
	}

	/**
	 * Current access token, refreshed as needed.
	 *
	 * @return string
	 * @throws \RuntimeException When not connected.
	 */
	private function access_token() {
		$cached = get_transient( self::TOKEN_KEY );
		if ( is_string( $cached ) && '' !== $cached ) {
			$token = Crypto::instance()->decrypt( $cached );
			if ( '' !== $token ) {
				return $token;
			}
		}
		if ( '' === $this->config['refresh_token'] ) {
			throw new \RuntimeException( 'Google Drive is not connected. Open Backup Guru > Destinations and click "Connect Google Drive".' );
		}
		$data = $this->token_request(
			array(
				'refresh_token' => $this->config['refresh_token'],
				'client_id'     => $this->config['client_id'],
				'client_secret' => $this->config['client_secret'],
				'grant_type'    => 'refresh_token',
			)
		);
		return $this->cache_token( $data );
	}

	/**
	 * Cache an access token response.
	 *
	 * @param array $data Token response.
	 * @return string Access token.
	 */
	private function cache_token( array $data ) {
		$lifetime = isset( $data['expires_in'] ) ? (int) $data['expires_in'] : self::TOKEN_LIFETIME;
		$ttl      = max( self::TOKEN_MIN_TTL, $lifetime - self::TOKEN_MARGIN );
		set_transient( self::TOKEN_KEY, Crypto::instance()->encrypt( $data['access_token'] ), $ttl );
		return $data['access_token'];
	}

	/**
	 * POST to the token endpoint.
	 *
	 * @param array $params Form params.
	 * @return array
	 * @throws \RuntimeException On failure.
	 */
	private function token_request( array $params ) {
		list( $code, , $body ) = Http::request( 'POST', self::TOKEN_URL, array( 'Content-Type' => 'application/x-www-form-urlencoded' ), http_build_query( $params ) );
		$data                  = json_decode( $body, true );
		if ( 200 !== $code || empty( $data['access_token'] ) ) {
			$reason = is_array( $data ) && isset( $data['error_description'] ) ? $data['error_description'] : ( is_array( $data ) && isset( $data['error'] ) ? $data['error'] : 'HTTP ' . $code );
			throw new \RuntimeException( 'Google authorization failed: ' . $reason );
		}
		return $data;
	}

	/**
	 * Error message from an API error body.
	 *
	 * @param string $body Body.
	 * @return string
	 */
	private function error_message( $body ) {
		$data = json_decode( $body, true );
		if ( isset( $data['error']['message'] ) ) {
			return $data['error']['message'];
		}
		return Http::error_excerpt( $body );
	}
}
