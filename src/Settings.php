<?php
/**
 * Plugin options: schema, defaults and sanitization.
 *
 * @package BackupGuru
 */

namespace BackupGuru;

use BackupGuru\Database\Exporter;
use BackupGuru\Destinations\Ftp;
use BackupGuru\Destinations\Sftp;

defined( 'ABSPATH' ) || exit;

/**
 * Typed access to the plugin's three option rows:
 *  - bguru_settings      general settings
 *  - bguru_destinations  destination credentials (secrets encrypted)
 *  - bguru_schedule      scheduled backup configuration
 */
class Settings {

	const OPT_SETTINGS     = 'bguru_settings';
	const OPT_DESTINATIONS = 'bguru_destinations';
	const OPT_SCHEDULE     = 'bguru_schedule';

	const PARTS   = array( 'db', 'media', 'plugins', 'themes' );
	const FORMATS = array( 'zip', 'tar.gz', 'tar.bz2' );

	const DEFAULT_RETAIN = 5; // Backups kept per destination.

	/**
	 * Fields of each destination that hold secrets (stored encrypted, never echoed back).
	 */
	const SECRET_FIELDS = array(
		's3'     => array( 'secret_key' ),
		'gdrive' => array( 'client_secret', 'refresh_token' ),
		'ftp'    => array( 'password' ),
		'sftp'   => array( 'password', 'private_key', 'key_passphrase' ),
	);

	/**
	 * Default general settings.
	 *
	 * @return array
	 */
	public static function settings_defaults() {
		return array(
			'default_parts'       => self::PARTS,
			'default_format'      => 'zip',
			'exclusions'          => implode(
				"\n",
				array(
					'*/cache/*',
					'*/node_modules/*',
					'*/.git/*',
					'*.log',
					'uploads/backwpup-*',
					'uploads/updraft/*',
					'uploads/ai1wm-backups/*',
					'uploads/backup-guru-*',
				)
			),
			'max_file_size_mb'    => 0,
			'all_tables'          => false,
			'db_batch_rows'       => Exporter::MAX_BATCH,
			'keep_local'          => true,
			'retain'              => self::DEFAULT_RETAIN,
			'notify_on'           => 'failure',
			'notify_emails'       => get_option( 'admin_email' ),
			'delete_on_uninstall' => false,
		);
	}

	/**
	 * Default destination configuration.
	 *
	 * @return array
	 */
	public static function destinations_defaults() {
		return array(
			's3'     => array(
				'enabled'       => false,
				'access_key'    => '',
				'secret_key'    => '',
				'region'        => 'us-east-1',
				'bucket'        => '',
				'endpoint'      => '',
				'path_style'    => false,
				'prefix'        => 'backup-guru',
				'storage_class' => 'STANDARD',
			),
			'gdrive' => array(
				'enabled'       => false,
				'client_id'     => '',
				'client_secret' => '',
				'refresh_token' => '',
				'folder_name'   => 'Backup Guru',
				'folder_id'     => '',
			),
			'ftp'    => array(
				'enabled'  => false,
				'host'     => '',
				'port'     => Ftp::DEFAULT_PORT,
				'username' => '',
				'password' => '',
				'path'     => '/backup-guru',
				'ssl'      => true,
				'passive'  => true,
			),
			'sftp'   => array(
				'enabled'        => false,
				'host'           => '',
				'port'           => Sftp::DEFAULT_PORT,
				'username'       => '',
				'password'       => '',
				'private_key'    => '',
				'key_passphrase' => '',
				'path'           => 'backup-guru',
				'host_key'       => '',
			),
		);
	}

	/**
	 * Default schedule.
	 *
	 * @return array
	 */
	public static function schedule_defaults() {
		return array(
			'enabled'      => false,
			'frequency'    => 'daily',
			'time'         => '03:00',
			'parts'        => self::PARTS,
			'format'       => 'zip',
			'destinations' => array( 'local' ),
		);
	}

	/**
	 * General settings merged over defaults.
	 *
	 * @return array
	 */
	public static function get() {
		$saved = get_option( self::OPT_SETTINGS, array() );
		return array_merge( self::settings_defaults(), is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Single general setting.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public static function value( $key ) {
		$all = self::get();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Destination configs merged over defaults, secrets still encrypted.
	 *
	 * @return array
	 */
	public static function destinations_raw() {
		$saved    = get_option( self::OPT_DESTINATIONS, array() );
		$saved    = is_array( $saved ) ? $saved : array();
		$defaults = self::destinations_defaults();
		$out      = array();
		foreach ( $defaults as $type => $fields ) {
			$out[ $type ] = array_merge( $fields, isset( $saved[ $type ] ) && is_array( $saved[ $type ] ) ? $saved[ $type ] : array() );
		}
		return $out;
	}

	/**
	 * One destination config with secrets decrypted, for use by destination classes.
	 *
	 * @param string $type Destination type.
	 * @return array
	 */
	public static function destination( $type ) {
		$all = self::destinations_raw();
		if ( ! isset( $all[ $type ] ) ) {
			return array();
		}
		$config = $all[ $type ];
		foreach ( isset( self::SECRET_FIELDS[ $type ] ) ? self::SECRET_FIELDS[ $type ] : array() as $field ) {
			$config[ $field ] = Crypto::instance()->decrypt( (string) $config[ $field ] );
		}
		return $config;
	}

	/**
	 * Update a single destination field set (values are plain; secrets get encrypted).
	 *
	 * @param string $type   Destination type.
	 * @param array  $values Field values to merge in.
	 */
	public static function update_destination( $type, array $values ) {
		$all = self::destinations_raw();
		foreach ( $values as $key => $value ) {
			if ( in_array( $key, isset( self::SECRET_FIELDS[ $type ] ) ? self::SECRET_FIELDS[ $type ] : array(), true ) ) {
				$value = '' === $value ? '' : Crypto::instance()->encrypt( (string) $value );
			}
			$all[ $type ][ $key ] = $value;
		}
		update_option( self::OPT_DESTINATIONS, $all, false );
	}

	/**
	 * Schedule merged over defaults.
	 *
	 * @return array
	 */
	public static function schedule() {
		$saved = get_option( self::OPT_SCHEDULE, array() );
		return array_merge( self::schedule_defaults(), is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Sanitize and save general settings from a request array.
	 *
	 * @param array $input Raw input.
	 */
	public static function save_settings( array $input ) {
		$current = self::get();
		$emails  = array_filter( array_map( 'sanitize_email', preg_split( '/[\s,]+/', (string) ( isset( $input['notify_emails'] ) ? $input['notify_emails'] : '' ) ) ) );

		$new = array(
			'default_parts'       => self::sanitize_parts( isset( $input['default_parts'] ) ? (array) $input['default_parts'] : array() ),
			'default_format'      => self::sanitize_format( isset( $input['default_format'] ) ? $input['default_format'] : $current['default_format'] ),
			'exclusions'          => self::sanitize_exclusions( isset( $input['exclusions'] ) ? (string) $input['exclusions'] : '' ),
			'max_file_size_mb'    => max( 0, (int) ( isset( $input['max_file_size_mb'] ) ? $input['max_file_size_mb'] : 0 ) ),
			'all_tables'          => ! empty( $input['all_tables'] ),
			'db_batch_rows'       => min( Exporter::MAX_BATCH, max( Exporter::MIN_BATCH, (int) ( isset( $input['db_batch_rows'] ) ? $input['db_batch_rows'] : Exporter::MAX_BATCH ) ) ),
			'keep_local'          => ! empty( $input['keep_local'] ),
			'retain'              => max( 0, (int) ( isset( $input['retain'] ) ? $input['retain'] : self::DEFAULT_RETAIN ) ),
			'notify_on'           => in_array( isset( $input['notify_on'] ) ? $input['notify_on'] : '', array( 'always', 'failure', 'never' ), true ) ? $input['notify_on'] : 'failure',
			'notify_emails'       => implode( ', ', $emails ),
			'delete_on_uninstall' => ! empty( $input['delete_on_uninstall'] ),
		);
		update_option( self::OPT_SETTINGS, $new, false );
	}

	/**
	 * Sanitize and save destination settings. Blank secret fields keep their stored value.
	 *
	 * @param string $type  Destination type.
	 * @param array  $input Raw input for that destination.
	 */
	public static function save_destination( $type, array $input ) {
		$defaults = self::destinations_defaults();
		if ( ! isset( $defaults[ $type ] ) ) {
			return;
		}
		$secrets = isset( self::SECRET_FIELDS[ $type ] ) ? self::SECRET_FIELDS[ $type ] : array();
		$values  = array();
		foreach ( $defaults[ $type ] as $key => $default ) {
			if ( in_array( $key, array( 'refresh_token', 'folder_id', 'host_key' ), true ) ) {
				continue; // Managed by the plugin (OAuth flow, host key pinning), never posted.
			}
			if ( in_array( $key, $secrets, true ) ) {
				$raw = isset( $input[ $key ] ) ? (string) wp_unslash( $input[ $key ] ) : '';
				if ( ! empty( $input[ $key . '_clear' ] ) ) {
					$values[ $key ] = '';
				} elseif ( '' !== $raw ) {
					$values[ $key ] = 'private_key' === $key ? trim( $raw ) : $raw;
				}
				continue;
			}
			if ( is_bool( $default ) ) {
				$values[ $key ] = ! empty( $input[ $key ] );
			} elseif ( is_int( $default ) ) {
				$values[ $key ] = isset( $input[ $key ] ) ? max( 0, (int) $input[ $key ] ) : $default;
			} else {
				$value = isset( $input[ $key ] ) ? sanitize_text_field( wp_unslash( $input[ $key ] ) ) : '';
				if ( 'endpoint' === $key && '' !== $value ) {
					$value = esc_url_raw( untrailingslashit( $value ), array( 'https', 'http' ) );
				}
				if ( in_array( $key, array( 'prefix', 'path' ), true ) ) {
					$value = trim( preg_replace( '#/+#', '/', str_replace( '\\', '/', $value ) ) );
					$value = 'ftp' === $type ? $value : trim( $value, '/' );
				}
				$values[ $key ] = $value;
			}
		}
		if ( 'sftp' === $type ) {
			$values['host_key'] = ''; // Saving the settings re-trusts the server's current host key.
		}
		if ( 'gdrive' === $type ) {
			// Changing the client invalidates the existing connection.
			$old = self::destination( 'gdrive' );
			if ( $old['client_id'] !== $values['client_id'] ) {
				$values['refresh_token'] = '';
				$values['folder_id']     = '';
			}
			if ( $old['folder_name'] !== $values['folder_name'] ) {
				$values['folder_id'] = '';
			}
		}
		self::update_destination( $type, $values );
	}

	/**
	 * Sanitize and save the schedule.
	 *
	 * @param array $input Raw input.
	 */
	public static function save_schedule( array $input ) {
		$time = isset( $input['time'] ) && preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $input['time'] ) ? $input['time'] : '03:00';
		$new  = array(
			'enabled'      => ! empty( $input['enabled'] ),
			'frequency'    => in_array( isset( $input['frequency'] ) ? $input['frequency'] : '', array( 'daily', 'weekly', 'monthly' ), true ) ? $input['frequency'] : 'daily',
			'time'         => $time,
			'parts'        => self::sanitize_parts( isset( $input['parts'] ) ? (array) $input['parts'] : array() ),
			'format'       => self::sanitize_format( isset( $input['format'] ) ? $input['format'] : 'zip' ),
			'destinations' => self::sanitize_destinations( isset( $input['destinations'] ) ? (array) $input['destinations'] : array() ),
		);
		update_option( self::OPT_SCHEDULE, $new, false );
	}

	/**
	 * Keep only known parts.
	 *
	 * @param array $parts Parts.
	 * @return array
	 */
	public static function sanitize_parts( array $parts ) {
		return array_values( array_intersect( self::PARTS, array_map( 'strval', $parts ) ) );
	}

	/**
	 * Keep a known, available format.
	 *
	 * @param string $format Format.
	 * @return string
	 */
	public static function sanitize_format( $format ) {
		$format = (string) $format;
		return in_array( $format, self::FORMATS, true ) ? $format : 'zip';
	}

	/**
	 * Keep known destination ids; local is always included.
	 *
	 * @param array $destinations Destination ids.
	 * @return array
	 */
	public static function sanitize_destinations( array $destinations ) {
		$known = array_merge( array( 'local' ), array_keys( self::destinations_defaults() ) );
		$list  = array_values( array_intersect( $known, array_map( 'strval', $destinations ) ) );
		if ( ! in_array( 'local', $list, true ) ) {
			array_unshift( $list, 'local' );
		}
		return $list;
	}

	/**
	 * Normalize exclusion glob list (one per line).
	 *
	 * @param string $raw Raw textarea input.
	 * @return string
	 */
	public static function sanitize_exclusions( $raw ) {
		$lines = preg_split( '/\r\n|\r|\n/', (string) $raw );
		$out   = array();
		foreach ( $lines as $line ) {
			$line = trim( sanitize_text_field( $line ) );
			if ( '' !== $line ) {
				$out[] = ltrim( str_replace( '\\', '/', $line ), '/' );
			}
		}
		return implode( "\n", array_unique( $out ) );
	}

	/**
	 * Exclusion patterns as an array.
	 *
	 * @return string[]
	 */
	public static function exclusion_patterns() {
		return array_values( array_filter( array_map( 'trim', explode( "\n", (string) self::value( 'exclusions' ) ) ) ) );
	}
}
