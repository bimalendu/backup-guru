<?php
/**
 * File system helpers.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Files;

use BackupGuru\Storage\BackupDir;

/**
 * Fs.
 */
class Fs {

	/**
	 * Move a file or directory, falling back to copy + delete across file systems.
	 *
	 * @param string $from Source.
	 * @param string $to   Destination (must not exist).
	 * @throws \RuntimeException On failure.
	 */
	public static function move( $from, $to ) {
		$parent = dirname( $to );
		if ( ! is_dir( $parent ) && ! wp_mkdir_p( $parent ) ) {
			throw new \RuntimeException( sprintf( 'Cannot create %s.', $parent ) );
		}
		if ( @rename( $from, $to ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
			return;
		}
		self::copy( $from, $to );
		BackupDir::rrmdir( $from );
	}

	/**
	 * Recursive copy.
	 *
	 * @param string $from Source.
	 * @param string $to   Destination.
	 * @throws \RuntimeException On failure.
	 */
	private static function copy( $from, $to ) {
		if ( is_file( $from ) ) {
			if ( ! copy( $from, $to ) ) {
				throw new \RuntimeException( sprintf( 'Cannot copy %s to %s.', $from, $to ) );
			}
			return;
		}
		if ( ! is_dir( $to ) && ! wp_mkdir_p( $to ) ) {
			throw new \RuntimeException( sprintf( 'Cannot create %s.', $to ) );
		}
		foreach ( (array) scandir( $from ) as $name ) {
			if ( '.' !== $name && '..' !== $name ) {
				self::copy( $from . '/' . $name, $to . '/' . $name );
			}
		}
	}
}
