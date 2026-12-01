<?php
/**
 * Plugin bootstrap.
 *
 * @package BackupGuru
 */

namespace BackupGuru;

use BackupGuru\Archive\Archive;
use BackupGuru\Destinations\Destinations;
use BackupGuru\Job\Job;
use BackupGuru\Job\JobRunner;
use BackupGuru\Rest\Controller;
use BackupGuru\Storage\BackupDir;

/**
 * Wires up hooks.
 */
class Plugin {

	// Browser upload chunk: 90% of the server's upload limit, within these bounds.
	const UPLOAD_CHUNK_MIN   = 512 * KB_IN_BYTES;
	const UPLOAD_CHUNK_MAX   = 8 * MB_IN_BYTES;
	const UPLOAD_CHUNK_SHARE = 0.9;

	/**
	 * Instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Singleton.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register hooks.
	 */
	public function boot() {
		JobRunner::register();
		Scheduler::register();
		add_action( 'init', array( Maintenance::class, 'maybe_block' ), 0 );
		add_action( 'rest_api_init', array( Controller::class, 'register' ) );
		if ( is_admin() ) {
			Admin\Page::register();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'backup-guru', Cli\Command::class );
		}
	}

	/**
	 * Capability required to use the plugin.
	 *
	 * @return string
	 */
	public static function capability() {
		return is_multisite() ? 'manage_network_options' : 'manage_options';
	}

	/**
	 * URL of the plugin's admin page.
	 *
	 * @param string $tab  Tab.
	 * @param array  $args Extra query args.
	 * @return string
	 */
	public static function admin_url( $tab = 'backups', array $args = array() ) {
		$base = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
		return add_query_arg( array_merge( array( 'page' => 'backup-guru', 'tab' => $tab ), $args ), $base ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	/**
	 * Labels of the backup parts.
	 *
	 * @return array
	 */
	public static function part_labels() {
		return array(
			'db'      => __( 'Database', 'backup-guru' ),
			'media'   => __( 'Media (uploads)', 'backup-guru' ),
			'plugins' => __( 'Plugins', 'backup-guru' ),
			'themes'  => __( 'Themes', 'backup-guru' ),
		);
	}

	/**
	 * State passed to the admin JavaScript.
	 *
	 * @return array
	 */
	public static function client_state() {
		$formats = array();
		foreach ( Archive::formats() as $id => $label ) {
			$formats[ $id ] = array(
				'label'     => $label,
				'available' => Archive::can_write( $id ) && Archive::can_read( $id ),
				'missing'   => Archive::missing_extension( $id ),
			);
		}
		$available    = Destinations::available();
		$destinations = array();
		foreach ( Destinations::labels() as $id => $label ) {
			$destinations[ $id ] = array(
				'label'     => $label,
				'available' => in_array( $id, $available, true ),
			);
		}
		$active = Job::active();
		return array(
			'active'       => $active ? Controller::job_payload( $active ) : null,
			'formats'      => $formats,
			'destinations' => $destinations,
			'parts'        => self::part_labels(),
			'defaults'     => array(
				'parts'  => Settings::value( 'default_parts' ),
				'format' => Settings::value( 'default_format' ),
			),
			'siteHost'     => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
			'maxChunk'     => min( self::UPLOAD_CHUNK_MAX, max( self::UPLOAD_CHUNK_MIN, (int) ( wp_max_upload_size() * self::UPLOAD_CHUNK_SHARE ) ) ),
		);
	}

	/**
	 * Activation: create the protected directory.
	 */
	public static function activate() {
		BackupDir::backups();
		BackupDir::jobs();
		Scheduler::reschedule();
	}

	/**
	 * Deactivation: remove cron events (settings and backups are kept).
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( Scheduler::HOOK );
		wp_clear_scheduled_hook( JobRunner::CRON_HOOK );
		Maintenance::disable();
	}
}
