<?php
/**
 * Uninstall: remove settings and scheduled events. Backup files are kept unless
 * "Delete backups when uninstalling" is enabled.
 *
 * @package BackupGuru
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$bguru_settings = get_option( 'bguru_settings', array() );
$bguru_dir      = get_option( 'bguru_dir_name' );

if ( ! empty( $bguru_settings['delete_on_uninstall'] ) && is_string( $bguru_dir ) && preg_match( '/^backup-guru-[a-z0-9]{8,32}$/', $bguru_dir ) ) {
	$bguru_path = WP_CONTENT_DIR . '/' . $bguru_dir;
	if ( is_dir( $bguru_path ) ) {
		$bguru_it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $bguru_path, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $bguru_it as $bguru_file ) {
			if ( $bguru_file->isDir() && ! $bguru_file->isLink() ) {
				rmdir( $bguru_file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			} else {
				unlink( $bguru_file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		rmdir( $bguru_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
	delete_option( 'bguru_dir_name' );
}

foreach ( array( 'bguru_settings', 'bguru_destinations', 'bguru_schedule' ) as $bguru_option ) {
	delete_option( $bguru_option );
}
delete_transient( 'bguru_gdrive_token' );
wp_clear_scheduled_hook( 'bguru_scheduled_backup' );
wp_clear_scheduled_hook( 'bguru_watchdog' );
