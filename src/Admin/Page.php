<?php
/**
 * Admin screen.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Admin;

use BackupGuru\Archive\Archive;
use BackupGuru\BackupRepository;
use BackupGuru\Destinations\GoogleDrive;
use BackupGuru\Plugin;
use BackupGuru\Scheduler;
use BackupGuru\Settings;
use BackupGuru\Storage\BackupDir;
use BackupGuru\Util\Browser;
use BackupGuru\Util\Size;

/**
 * Menu, tabs, form handlers and downloads.
 */
class Page {

	const SLUG = 'backup-guru';

	const MENU_POSITION   = 80; // Below Settings.
	const NOTICE_TTL      = 5 * MINUTE_IN_SECONDS;
	const OAUTH_STATE_LEN = 32;
	const OAUTH_STATE_TTL = 15 * MINUTE_IN_SECONDS;

	/**
	 * Hook suffix of the page.
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Register hooks.
	 */
	public static function register() {
		add_action( is_multisite() ? 'network_admin_menu' : 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_bguru_save_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_bguru_save_destination', array( __CLASS__, 'save_destination' ) );
		add_action( 'admin_post_bguru_save_schedule', array( __CLASS__, 'save_schedule' ) );
		add_action( 'admin_post_bguru_download', array( __CLASS__, 'download' ) );
		add_action( 'admin_post_bguru_gdrive_connect', array( __CLASS__, 'gdrive_connect' ) );
		add_action( 'admin_post_bguru_gdrive_oauth', array( __CLASS__, 'gdrive_callback' ) );
		add_action( 'admin_post_bguru_gdrive_disconnect', array( __CLASS__, 'gdrive_disconnect' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( BGURU_FILE ), array( __CLASS__, 'action_links' ) );
		add_filter( 'network_admin_plugin_action_links_' . plugin_basename( BGURU_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Add the menu page.
	 */
	public static function menu() {
		self::$hook = add_menu_page(
			__( 'Backup Guru', 'backup-guru' ),
			__( 'Backup Guru', 'backup-guru' ),
			Plugin::capability(),
			self::SLUG,
			array( __CLASS__, 'render' ),
			'dashicons-backup',
			self::MENU_POSITION
		);
	}

	/**
	 * "Backups" link on the plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( Plugin::admin_url() ) . '">' . esc_html__( 'Backups', 'backup-guru' ) . '</a>' );
		return $links;
	}

	/**
	 * Enqueue scripts on our page.
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function assets( $hook ) {
		if ( $hook !== self::$hook ) {
			return;
		}
		wp_enqueue_style( 'backup-guru-admin', plugins_url( 'assets/admin.css', BGURU_FILE ), array(), BGURU_VERSION );
		wp_enqueue_script( 'backup-guru-admin', plugins_url( 'assets/admin.js', BGURU_FILE ), array( 'wp-api-fetch', 'wp-i18n' ), BGURU_VERSION, true );
		wp_set_script_translations( 'backup-guru-admin', 'backup-guru' );
		wp_add_inline_script( 'backup-guru-admin', 'window.bguruData = ' . wp_json_encode( Plugin::client_state() ) . ';', 'before' );
	}

	/**
	 * Current tab.
	 *
	 * @return string
	 */
	private static function tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'backups';
		return in_array( $tab, array( 'backups', 'schedule', 'destinations', 'settings' ), true ) ? $tab : 'backups';
	}

	/**
	 * Render the page.
	 */
	public static function render() {
		if ( ! current_user_can( Plugin::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'backup-guru' ) );
		}
		$tab  = self::tab();
		$tabs = array(
			'backups'      => __( 'Backups', 'backup-guru' ),
			'schedule'     => __( 'Schedule', 'backup-guru' ),
			'destinations' => __( 'Destinations', 'backup-guru' ),
			'settings'     => __( 'Settings', 'backup-guru' ),
		);
		echo '<div class="wrap bguru">';
		echo '<h1>' . esc_html__( 'Backup Guru', 'backup-guru' ) . '</h1>';
		self::notice();
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $id => $label ) {
			printf(
				'<a href="%s" class="nav-tab%s">%s</a>',
				esc_url( Plugin::admin_url( $id ) ),
				$tab === $id ? ' nav-tab-active' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
		include __DIR__ . '/views/' . $tab . '.php';
		echo '</div>';
	}

	/**
	 * One-time notice after a form submission.
	 */
	private static function notice() {
		$key    = 'bguru_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( is_array( $notice ) ) {
			delete_transient( $key );
			printf(
				'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
				'error' === $notice['type'] ? 'error' : 'success',
				esc_html( $notice['message'] )
			);
		}
	}

	/**
	 * Queue a notice and redirect back to a tab.
	 *
	 * @param string $tab     Tab.
	 * @param string $message Message.
	 * @param string $type    success|error.
	 */
	private static function back( $tab, $message, $type = 'success' ) {
		set_transient(
			'bguru_notice_' . get_current_user_id(),
			array(
				'message' => $message,
				'type'    => $type,
			),
			self::NOTICE_TTL
		);
		wp_safe_redirect( Plugin::admin_url( $tab ) );
		exit;
	}

	/**
	 * Capability + nonce check for form handlers.
	 *
	 * @param string $action Nonce action.
	 */
	private static function guard( $action ) {
		if ( ! current_user_can( Plugin::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'backup-guru' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * Save general settings.
	 */
	public static function save_settings() {
		self::guard( 'bguru_save_settings' );
		Settings::save_settings( isset( $_POST['bguru'] ) ? (array) wp_unslash( $_POST['bguru'] ) : array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- Nonce checked in guard(); sanitized field by field in Settings.
		self::back( 'settings', __( 'Settings saved.', 'backup-guru' ) );
	}

	/**
	 * Save one destination.
	 */
	public static function save_destination() {
		self::guard( 'bguru_save_destination' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce checked in guard().
		$type = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '';
		// Secret fields are unslashed inside save_destination; other fields are sanitized there.
		$input = isset( $_POST['bguru'][ $type ] ) ? (array) $_POST['bguru'][ $type ] : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		// phpcs:enable
		Settings::save_destination( $type, $input );
		self::back( 'destinations', __( 'Destination saved.', 'backup-guru' ) );
	}

	/**
	 * Save the schedule.
	 */
	public static function save_schedule() {
		self::guard( 'bguru_save_schedule' );
		Settings::save_schedule( isset( $_POST['bguru'] ) ? (array) wp_unslash( $_POST['bguru'] ) : array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- Nonce checked in guard(); sanitized field by field in Settings.
		Scheduler::reschedule();
		$next = wp_next_scheduled( Scheduler::HOOK );
		self::back(
			'schedule',
			$next
				/* translators: %s: date and time */
				? sprintf( __( 'Schedule saved. Next backup: %s.', 'backup-guru' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next ) )
				: __( 'Schedule saved. Scheduled backups are off.', 'backup-guru' )
		);
	}

	/**
	 * Stream a local backup archive.
	 */
	public static function download() {
		$id = isset( $_GET['id'] ) ? sanitize_text_field( wp_unslash( $_GET['id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked below.
		self::guard( 'bguru_download_' . $id );
		$item = BackupRepository::get( $id );
		if ( ! $item || ! $item['local'] ) {
			wp_die( esc_html__( 'Backup not found on this server.', 'backup-guru' ), 404 );
		}
		$file = BackupDir::backups() . '/' . basename( $item['archive'] );
		$name = basename( $file );
		if ( Browser::unpacks_downloads( self::user_agent() ) ) {
			$name .= Archive::DOWNLOAD_SUFFIX;
		}
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		// Keep octet-stream: a zip type would let Safari put ".zip" back on the name.
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'Content-Length: ' . filesize( $file ) );
		header( 'X-Content-Type-Options: nosniff' );
		$fh = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		while ( ! feof( $fh ) ) {
			echo fread( $fh, Size::IO_CHUNK ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.AlternativeFunctions.file_system_operations_fread
			flush();
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * The request's User-Agent header.
	 *
	 * @return string
	 */
	public static function user_agent() {
		return isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
	}

	/**
	 * Start the Google OAuth flow.
	 */
	public static function gdrive_connect() {
		self::guard( 'bguru_gdrive_connect' );
		$config = Settings::destination( 'gdrive' );
		if ( '' === $config['client_id'] || '' === $config['client_secret'] ) {
			self::back( 'destinations', __( 'Enter and save the Google client ID and secret first.', 'backup-guru' ), 'error' );
		}
		$state = wp_generate_password( self::OAUTH_STATE_LEN, false, false );
		set_transient( 'bguru_oauth_' . get_current_user_id(), $state, self::OAUTH_STATE_TTL );
		wp_redirect( ( new GoogleDrive( $config ) )->auth_url( $state ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- External OAuth provider.
		exit;
	}

	/**
	 * OAuth redirect target.
	 */
	public static function gdrive_callback() {
		if ( ! current_user_can( Plugin::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'backup-guru' ), 403 );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Protected by the OAuth state value.
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$error = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
		// phpcs:enable
		$expected = get_transient( 'bguru_oauth_' . get_current_user_id() );
		delete_transient( 'bguru_oauth_' . get_current_user_id() );
		if ( ! is_string( $expected ) || '' === $state || ! hash_equals( $expected, $state ) ) {
			self::back( 'destinations', __( 'The Google authorization expired or was not started here. Try again.', 'backup-guru' ), 'error' );
		}
		if ( '' !== $error || '' === $code ) {
			/* translators: %s: error code from Google */
			self::back( 'destinations', sprintf( __( 'Google authorization was not completed (%s).', 'backup-guru' ), $error ? $error : 'no code' ), 'error' );
		}
		try {
			$drive = new GoogleDrive();
			$drive->exchange_code( $code );
			$drive->test();
		} catch ( \Exception $e ) {
			self::back( 'destinations', $e->getMessage(), 'error' );
		}
		Settings::update_destination( 'gdrive', array( 'enabled' => true ) );
		self::back( 'destinations', __( 'Google Drive connected.', 'backup-guru' ) );
	}

	/**
	 * Disconnect Google Drive.
	 */
	public static function gdrive_disconnect() {
		self::guard( 'bguru_gdrive_disconnect' );
		GoogleDrive::disconnect();
		self::back( 'destinations', __( 'Google Drive disconnected.', 'backup-guru' ) );
	}

	/**
	 * Render a checkbox list of parts.
	 *
	 * @param string   $name     Input name.
	 * @param string[] $selected Selected parts.
	 */
	public static function parts_checkboxes( $name, array $selected ) {
		$labels = Plugin::part_labels();
		foreach ( $labels as $id => $label ) {
			printf(
				'<label class="bguru-check"><input type="checkbox" name="%s[]" value="%s"%s> %s</label>',
				esc_attr( $name ),
				esc_attr( $id ),
				checked( in_array( $id, $selected, true ), true, false ),
				esc_html( $label )
			);
		}
	}
}
