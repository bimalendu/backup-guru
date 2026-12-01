<?php
/**
 * Thin wrapper around the WordPress HTTP API.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Destinations;

use BackupGuru\Util\Size;

/**
 * Turns WP_Error into exceptions and returns [status, headers, body].
 */
class Http {

	const DEFAULT_TIMEOUT = 120; // Seconds per request.
	const CONNECT_TIMEOUT = 30;

	/**
	 * Bytes fetched per ranged GET when downloading a backup.
	 */
	const DOWNLOAD_RANGE = 16 * Size::MB;

	/**
	 * Longest excerpt of an error response body used in messages.
	 */
	const ERROR_EXCERPT = 200;

	/**
	 * Perform a request.
	 *
	 * @param string $method  Method.
	 * @param string $url     URL.
	 * @param array  $headers Headers.
	 * @param string $body    Body.
	 * @param array  $args    Extra wp_remote_request args.
	 * @return array{0:int,1:array,2:string}
	 * @throws \RuntimeException On transport errors.
	 */
	public static function request( $method, $url, array $headers = array(), $body = '', array $args = array() ) {
		$args     = array_merge(
			array(
				'method'      => $method,
				'headers'     => $headers,
				'body'        => '' === $body ? null : $body,
				'timeout'     => self::DEFAULT_TIMEOUT,
				'redirection' => 0,
				'user-agent'  => self::user_agent(),
			),
			$args
		);
		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			throw new \RuntimeException( sprintf( 'HTTP request to %s failed: %s', wp_parse_url( $url, PHP_URL_HOST ), $response->get_error_message() ) );
		}
		$headers_out = array();
		foreach ( wp_remote_retrieve_headers( $response ) as $key => $value ) {
			$headers_out[ strtolower( $key ) ] = is_array( $value ) ? end( $value ) : $value;
		}
		return array( (int) wp_remote_retrieve_response_code( $response ), $headers_out, (string) wp_remote_retrieve_body( $response ) );
	}

	/**
	 * Perform several requests concurrently (curl_multi through the Requests
	 * library bundled with WordPress). Falls back to one at a time when the
	 * library is unavailable or only one request is given.
	 *
	 * @param array $requests Key => ['method', 'url', 'headers', 'body'].
	 * @param array $args     Options: timeout (seconds).
	 * @return array Key => [status, headers, body] or \Exception (transport error).
	 */
	public static function request_multiple( array $requests, array $args = array() ) {
		$timeout = isset( $args['timeout'] ) ? (int) $args['timeout'] : self::DEFAULT_TIMEOUT;
		$out     = array();
		if ( count( $requests ) < 2 || ! class_exists( '\WpOrg\Requests\Requests' ) ) {
			foreach ( $requests as $key => $r ) {
				try {
					$out[ $key ] = self::request( $r['method'], $r['url'], $r['headers'], $r['body'], array( 'timeout' => $timeout ) );
				} catch ( \Exception $e ) {
					$out[ $key ] = $e;
				}
			}
			return $out;
		}

		$batch = array();
		foreach ( $requests as $key => $r ) {
			$verify = apply_filters( 'https_ssl_verify', true, $r['url'] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter, as in WP_Http.
			if ( self::is_local( $r['url'] ) ) {
				$verify = apply_filters( 'https_local_ssl_verify', $verify, $r['url'] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter, as in WP_Http.
			}
			$options = array(
				'timeout'          => $timeout,
				'connect_timeout'  => min( self::CONNECT_TIMEOUT, $timeout ),
				'follow_redirects' => false,
				'useragent'        => self::user_agent(),
				'verify'           => $verify ? ABSPATH . WPINC . '/certificates/ca-bundle.crt' : false,
				'verifyname'       => (bool) $verify,
			);
			$proxy   = new \WP_HTTP_Proxy();
			if ( $proxy->is_enabled() && $proxy->send_through_proxy( $r['url'] ) ) {
				$options['proxy'] = new \WpOrg\Requests\Proxy\Http(
					$proxy->use_authentication()
						? array( $proxy->host() . ':' . $proxy->port(), $proxy->username(), $proxy->password() )
						: $proxy->host() . ':' . $proxy->port()
				);
			}
			$batch[ $key ] = array(
				'url'     => $r['url'],
				'type'    => $r['method'],
				'headers' => $r['headers'],
				'data'    => '' === $r['body'] ? null : $r['body'],
				'options' => $options,
			);
		}

		foreach ( \WpOrg\Requests\Requests::request_multiple( $batch ) as $key => $response ) {
			if ( $response instanceof \WpOrg\Requests\Response ) {
				$headers = array();
				foreach ( $response->headers->getAll() as $name => $values ) {
					$headers[ strtolower( $name ) ] = is_array( $values ) ? end( $values ) : $values;
				}
				$out[ $key ] = array( (int) $response->status_code, $headers, (string) $response->body );
			} else {
				$message     = $response instanceof \Exception ? $response->getMessage() : 'unknown error';
				$out[ $key ] = new \RuntimeException( sprintf( 'HTTP request to %s failed: %s', wp_parse_url( $batch[ $key ]['url'], PHP_URL_HOST ), $message ) );
			}
		}
		return $out;
	}

	/**
	 * Readable excerpt of an error response body, for exception messages.
	 *
	 * @param string $body Response body.
	 * @return string
	 */
	public static function error_excerpt( $body ) {
		return '' === $body ? 'no details' : substr( wp_strip_all_tags( $body ), 0, self::ERROR_EXCERPT );
	}

	/**
	 * User-Agent header value.
	 *
	 * @return string
	 */
	private static function user_agent() {
		return 'BackupGuru/' . ( defined( 'BGURU_VERSION' ) ? BGURU_VERSION : '1' ) . '; WordPress';
	}

	/**
	 * Whether a URL points at this machine (for https_local_ssl_verify).
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private static function is_local( $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		return in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) || wp_parse_url( home_url(), PHP_URL_HOST ) === $host;
	}
}
