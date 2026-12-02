<?php
/**
 * Plugin Name:       Backup Guru
 * Plugin URI:        https://github.com/backup-guru/backup-guru
 * Description:       Back up and restore your whole WordPress site: choose the database, media, plugins and themes, a compression format (ZIP, TAR.GZ, TAR.BZ2) and where to store it (local, Amazon S3 / S3-compatible, Google Drive, FTP/FTPS, SFTP).
 * Version:           1.1.0
 * Requires at least: 7.0
 * Tested up to:      7.1
 * Requires PHP:      7.4
 * Author:            Bimalendu Behera
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       backup-guru
 * Domain Path:       /languages
 * Requires Plugins:  license-guru
 *
 * @package BackupGuru
 */

defined( 'ABSPATH' ) || exit;

define( 'BGURU_VERSION', '1.1.0' );
define( 'BGURU_FILE', __FILE__ );
define( 'BGURU_DIR', __DIR__ );
define( 'BGURU_MIN_WP', '7.0' );
define( 'BGURU_MIN_PHP', '7.4' );

if ( version_compare( PHP_VERSION, BGURU_MIN_PHP, '<' ) || version_compare( get_bloginfo( 'version' ), BGURU_MIN_WP, '<' ) ) {
	add_action(
		'admin_notices',
		static function () {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: minimum WordPress version, 2: minimum PHP version. */
						__( 'Backup Guru requires WordPress %1$s or newer and PHP %2$s or newer.', 'backup-guru' ),
						BGURU_MIN_WP,
						BGURU_MIN_PHP
					)
				)
			);
		}
	);
	return;
}

spl_autoload_register(
	static function ( $class_name ) {
		if ( 0 !== strpos( $class_name, 'BackupGuru\\' ) || 0 === strpos( $class_name, 'BackupGuru\\Vendor\\' ) ) {
			return;
		}
		$file = BGURU_DIR . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( 'BackupGuru\\' ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require $file;
		}
	}
);

if ( is_file( BGURU_DIR . '/vendor-prefixed/autoload.php' ) ) {
	require BGURU_DIR . '/vendor-prefixed/autoload.php';
}

register_activation_hook( __FILE__, array( 'BackupGuru\\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'BackupGuru\\Plugin', 'deactivate' ) );

/**
 * Whether License Guru unlocks Backup Guru.
 *
 * @return bool
 */
function bguru_is_unlocked() {
	return function_exists( 'license_guru_is_unlocked' ) && license_guru_is_unlocked( 'backup-guru' );
}

/**
 * Boot when unlocked; otherwise only show the locked notice.
 */
function bguru_maybe_boot() {
	if ( bguru_is_unlocked() ) {
		BackupGuru\Plugin::instance()->boot();
		return;
	}
	add_action( 'admin_notices', 'bguru_locked_notice' );
	add_action( 'network_admin_notices', 'bguru_locked_notice' );
}

/**
 * Admin notice shown while Backup Guru is locked.
 */
function bguru_locked_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	if ( function_exists( 'license_guru_settings_url' ) ) {
		$message = sprintf(
			/* translators: %s: URL of the License Guru settings page. */
			__( '<strong>Backup Guru is locked.</strong> Unlock it on the <a href="%s">License Guru</a> page.', 'backup-guru' ),
			esc_url( license_guru_settings_url() )
		);
	} else {
		$message = __( '<strong>Backup Guru is locked.</strong> Install and activate the License Guru plugin to unlock it.', 'backup-guru' );
	}
	printf( '<div class="notice notice-warning"><p>%s</p></div>', wp_kses( $message, array( 'strong' => array(), 'a' => array( 'href' => array() ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
}

// License Guru loads after this file (plugins load alphabetically), so wait for plugins_loaded.
// The activation sandbox includes this file after plugins_loaded has fired, so boot right away then.
if ( did_action( 'plugins_loaded' ) ) {
	bguru_maybe_boot();
} else {
	add_action( 'plugins_loaded', 'bguru_maybe_boot', 1 );
}
