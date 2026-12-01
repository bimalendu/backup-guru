<?php
/**
 * Destination registry.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Destinations;

use BackupGuru\Settings;

/**
 * Creates destination instances and reports which ones are usable.
 */
class Destinations {

	/**
	 * All destination ids.
	 *
	 * @return string[]
	 */
	public static function ids() {
		return array( 'local', 's3', 'gdrive', 'ftp', 'sftp' );
	}

	/**
	 * Create a destination.
	 *
	 * @param string $id Destination id.
	 * @return Destination
	 * @throws \InvalidArgumentException For unknown ids.
	 */
	public static function get( $id ) {
		switch ( $id ) {
			case 'local':
				return new Local();
			case 's3':
				return new S3();
			case 'gdrive':
				return new GoogleDrive();
			case 'ftp':
				return new Ftp();
			case 'sftp':
				return new Sftp();
		}
		throw new \InvalidArgumentException( sprintf( 'Unknown destination %s.', $id ) );
	}

	/**
	 * Destinations that are enabled and configured (local is always available).
	 *
	 * @return string[]
	 */
	public static function available() {
		$out = array( 'local' );
		$all = Settings::destinations_raw();
		foreach ( array( 's3', 'gdrive', 'ftp', 'sftp' ) as $id ) {
			if ( ! empty( $all[ $id ]['enabled'] ) && self::get( $id )->is_configured() ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * Labels for all destinations.
	 *
	 * @return array
	 */
	public static function labels() {
		$out = array();
		foreach ( self::ids() as $id ) {
			$out[ $id ] = self::get( $id )->label();
		}
		return $out;
	}

	/**
	 * Which PHP requirement a destination is missing ('' when fine).
	 *
	 * @param string $id Destination id.
	 * @return string
	 */
	public static function missing_requirement( $id ) {
		if ( 'ftp' === $id && ! function_exists( 'ftp_connect' ) ) {
			return __( 'The PHP ftp extension is not installed.', 'backup-guru' );
		}
		if ( in_array( $id, array( 's3', 'gdrive' ), true ) && ! extension_loaded( 'openssl' ) ) {
			return __( 'The PHP openssl extension is required for HTTPS.', 'backup-guru' );
		}
		if ( 's3' === $id && ! function_exists( 'simplexml_load_string' ) ) {
			return __( 'The PHP SimpleXML extension is required.', 'backup-guru' );
		}
		return '';
	}
}
