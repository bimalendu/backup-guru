<?php
/**
 * The protected working/storage directory.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Storage;

/**
 * Layout:
 *   wp-content/backup-guru-{random}/
 *     backups/   archives + {id}.json sidecar manifests
 *     jobs/      {jobid}.json state, {jobid}/ work directories, active, tick.lock
 *     incoming/  chunked uploads in progress
 */
class BackupDir {

	const OPTION = 'bguru_dir_name';

	const RANDOM_LEN = 16; // Random suffix of the folder name (it is not guessable).

	/**
	 * Base directory, created and protected on first use.
	 *
	 * @return string
	 */
	public static function base() {
		if ( defined( 'BGURU_BACKUP_DIR' ) ) {
			$dir = rtrim( BGURU_BACKUP_DIR, '/\\' );
		} else {
			$name = get_option( self::OPTION );
			if ( ! is_string( $name ) || ! preg_match( '/^backup-guru-[a-z0-9]{8,32}$/', $name ) ) {
				$name = 'backup-guru-' . strtolower( wp_generate_password( self::RANDOM_LEN, false, false ) );
				update_option( self::OPTION, $name, false );
			}
			$dir = WP_CONTENT_DIR . '/' . $name;
		}
		self::ensure( $dir );
		return $dir;
	}

	/**
	 * Archive storage directory.
	 *
	 * @return string
	 */
	public static function backups() {
		$dir = self::base() . '/backups';
		self::ensure( $dir );
		return $dir;
	}

	/**
	 * Job state directory.
	 *
	 * @return string
	 */
	public static function jobs() {
		$dir = self::base() . '/jobs';
		self::ensure( $dir );
		return $dir;
	}

	/**
	 * Chunked upload directory.
	 *
	 * @return string
	 */
	public static function incoming() {
		$dir = self::base() . '/incoming';
		self::ensure( $dir );
		return $dir;
	}

	/**
	 * Create a directory and drop web-server deny files into it.
	 *
	 * @param string $dir Directory.
	 * @throws \RuntimeException When the directory cannot be created.
	 */
	public static function ensure( $dir ) {
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			throw new \RuntimeException( sprintf( 'Cannot create directory %s. Check file permissions.', $dir ) );
		}
		$files = array(
			'.htaccess'  => "# Backup Guru: deny all web access.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
			'index.html' => '',
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
		);
		foreach ( $files as $name => $content ) {
			if ( ! file_exists( $dir . '/' . $name ) ) {
				file_put_contents( $dir . '/' . $name, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
	}

	/**
	 * Recursively delete a directory.
	 *
	 * @param string $dir Directory.
	 */
	public static function rrmdir( $dir ) {
		if ( ! is_dir( $dir ) || is_link( $dir ) ) {
			if ( is_link( $dir ) || is_file( $dir ) ) {
				@unlink( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			}
			return;
		}
		$it = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $it as $file ) {
			if ( $file->isDir() && ! $file->isLink() ) {
				@rmdir( $file->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			} else {
				@unlink( $file->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}
