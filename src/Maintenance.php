<?php
/**
 * Maintenance mode during restores.
 *
 * @package BackupGuru
 */

namespace BackupGuru;

use BackupGuru\Storage\BackupDir;

/**
 * WordPress core's .maintenance file blocks every request, including the
 * loopback requests that drive the restore, and plugins cannot opt out of it.
 * So the plugin uses its own flag file: visitors get a 503 page, while
 * administrators, the restore's own ajax ticks, WP-CLI and cron keep working.
 * The flag expires after two hours, so the site can never stay stuck in maintenance.
 */
class Maintenance {

	const MAX_AGE = 2 * HOUR_IN_SECONDS; // A flag left by a crashed restore stops blocking the site after this.

	/**
	 * Flag file.
	 *
	 * @return string
	 */
	private static function flag() {
		return BackupDir::base() . '/maintenance';
	}

	/**
	 * Turn maintenance mode on.
	 */
	public static function enable() {
		file_put_contents( self::flag(), (string) time() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Turn maintenance mode off.
	 */
	public static function disable() {
		if ( is_file( self::flag() ) ) {
			unlink( self::flag() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
	}

	/**
	 * Whether maintenance mode is on.
	 *
	 * @return bool
	 */
	public static function is_on() {
		$file = self::flag();
		if ( ! is_file( $file ) ) {
			return false;
		}
		return time() - (int) file_get_contents( $file ) < self::MAX_AGE; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/**
	 * Block front-end requests while a restore runs (hooked on init).
	 */
	public static function maybe_block() {
		if ( ! self::is_on() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing -- Only routing, the handlers authenticate.
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		if ( wp_doing_ajax() && 0 === strpos( $action, 'bguru_' ) ) {
			return;
		}
		if ( current_user_can( Plugin::capability() ) ) {
			return;
		}
		if ( ( isset( $GLOBALS['pagenow'] ) && 'wp-login.php' === $GLOBALS['pagenow'] ) || ( is_admin() && ! wp_doing_ajax() && ! is_user_logged_in() ) ) {
			return; // Let administrators reach the login screen.
		}
		wp_die(
			esc_html__( 'This site is being restored from a backup and will be back in a few minutes.', 'backup-guru' ),
			esc_html__( 'Maintenance', 'backup-guru' ),
			array(
				'response' => 503,
				'exit'     => true,
			)
		);
	}
}
