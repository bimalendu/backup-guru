<?php
/**
 * AWS Signature Version 4.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Destinations\S3;

/**
 * Signs requests with AWS Signature Version 4 (header-based). Used for S3 and
 * S3-compatible services.
 */
class SigV4 {

	const EMPTY_HASH = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

	/**
	 * Encode a URI path, keeping "/" (S3 does not double-encode).
	 *
	 * @param string $path Raw path starting with "/".
	 * @return string
	 */
	public static function encode_path( $path ) {
		return implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
	}

	/**
	 * Canonical query string.
	 *
	 * @param array $query Parameters.
	 * @return string
	 */
	public static function canonical_query( array $query ) {
		$pairs = array();
		foreach ( $query as $k => $v ) {
			$pairs[ rawurlencode( (string) $k ) ] = rawurlencode( (string) $v );
		}
		ksort( $pairs, SORT_STRING );
		$out = array();
		foreach ( $pairs as $k => $v ) {
			$out[] = $k . '=' . $v;
		}
		return implode( '&', $out );
	}

	/**
	 * Compute signed headers for a request.
	 *
	 * @param string $method       HTTP method.
	 * @param string $encoded_path Already-encoded path.
	 * @param array  $query        Query parameters.
	 * @param array  $headers      Headers to sign (must include host).
	 * @param string $payload_hash Hex SHA-256 of the body.
	 * @param string $access_key   Access key id.
	 * @param string $secret_key   Secret key.
	 * @param string $region       Region.
	 * @param int    $time         Unix time.
	 * @param string $service      Service name.
	 * @return array Headers to send (input headers + x-amz-date, x-amz-content-sha256, authorization).
	 */
	public static function sign( $method, $encoded_path, array $query, array $headers, $payload_hash, $access_key, $secret_key, $region, $time, $service = 's3' ) {
		$amz_date = gmdate( 'Ymd\THis\Z', $time );
		$date     = gmdate( 'Ymd', $time );

		$headers['x-amz-date']           = $amz_date;
		$headers['x-amz-content-sha256'] = $payload_hash;

		$canonical_headers = array();
		foreach ( $headers as $k => $v ) {
			$canonical_headers[ strtolower( $k ) ] = trim( preg_replace( '/\s+/', ' ', (string) $v ) );
		}
		ksort( $canonical_headers, SORT_STRING );
		$signed_headers = implode( ';', array_keys( $canonical_headers ) );
		$header_block   = '';
		foreach ( $canonical_headers as $k => $v ) {
			$header_block .= $k . ':' . $v . "\n";
		}

		$canonical_request = implode(
			"\n",
			array(
				strtoupper( $method ),
				'' === $encoded_path ? '/' : $encoded_path,
				self::canonical_query( $query ),
				$header_block,
				$signed_headers,
				$payload_hash,
			)
		);

		$scope          = $date . '/' . $region . '/' . $service . '/aws4_request';
		$string_to_sign = "AWS4-HMAC-SHA256\n" . $amz_date . "\n" . $scope . "\n" . hash( 'sha256', $canonical_request );

		$k_date    = hash_hmac( 'sha256', $date, 'AWS4' . $secret_key, true );
		$k_region  = hash_hmac( 'sha256', $region, $k_date, true );
		$k_service = hash_hmac( 'sha256', $service, $k_region, true );
		$k_signing = hash_hmac( 'sha256', 'aws4_request', $k_service, true );
		$signature = hash_hmac( 'sha256', $string_to_sign, $k_signing );

		$headers['authorization'] = 'AWS4-HMAC-SHA256 Credential=' . $access_key . '/' . $scope . ', SignedHeaders=' . $signed_headers . ', Signature=' . $signature;
		return $headers;
	}
}
