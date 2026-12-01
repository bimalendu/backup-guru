<?php
/**
 * Symmetric encryption for stored credentials.
 *
 * @package BackupGuru
 */

namespace BackupGuru;

/**
 * Encrypts secrets with libsodium secretbox (XSalsa20-Poly1305). WordPress core
 * ships sodium_compat, so this works even without ext-sodium.
 *
 * The key is derived from the site's secret salts, so the database alone is not
 * enough to recover credentials. If the salts change, stored secrets can no
 * longer be decrypted and must be re-entered.
 */
class Crypto {

	const PREFIX = 'bgenc1:';

	/**
	 * Shared instance.
	 *
	 * @var Crypto|null
	 */
	private static $instance = null;

	/**
	 * Derived 32-byte key.
	 *
	 * @var string
	 */
	private $key;

	/**
	 * Constructor.
	 *
	 * @param string $secret Secret key material (any length).
	 */
	public function __construct( $secret ) {
		$this->key = sodium_crypto_generichash( 'backup-guru|' . $secret, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	/**
	 * Instance keyed by the site's salts.
	 *
	 * @return Crypto
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			$secret         = defined( 'BGURU_ENCRYPTION_KEY' ) ? BGURU_ENCRYPTION_KEY : wp_salt( 'secure_auth' ) . wp_salt( 'logged_in' );
			self::$instance = new self( $secret );
		}
		return self::$instance;
	}

	/**
	 * Encrypt a string.
	 *
	 * @param string $plain Plain text.
	 * @return string Prefixed base64 cipher text ('' stays '').
	 */
	public function encrypt( $plain ) {
		$plain = (string) $plain;
		if ( '' === $plain ) {
			return '';
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return self::PREFIX . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, $this->key ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decrypt a string produced by encrypt().
	 *
	 * @param string $cipher Cipher text.
	 * @return string Plain text, or '' if it cannot be decrypted.
	 */
	public function decrypt( $cipher ) {
		$cipher = (string) $cipher;
		if ( '' === $cipher || 0 !== strpos( $cipher, self::PREFIX ) ) {
			return '';
		}
		$raw = base64_decode( substr( $cipher, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$nonce = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		try {
			$plain = sodium_crypto_secretbox_open( $box, $nonce, $this->key );
		} catch ( \Exception $e ) {
			return '';
		}
		return false === $plain ? '' : $plain;
	}
}
