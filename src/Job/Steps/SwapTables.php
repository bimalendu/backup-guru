<?php
/**
 * Restore step: make the imported tables live.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Job\Steps;

use BackupGuru\Database\Db;
use BackupGuru\Database\Exporter;
use BackupGuru\Database\Importer;
use BackupGuru\Job\Deadline;
use BackupGuru\Job\Job;
use BackupGuru\Job\Step;

/**
 * Before the swap it patches the temporary tables:
 *  - copies this plugin's settings, so destinations and schedule survive the restore;
 *  - after a restore from another site, keeps this site's siteurl and home;
 *  - keeps the plugin and License Guru active, with License Guru's settings;
 *  - fixes prefix-dependent option and usermeta keys when the table prefix changed;
 *  - carries over the restoring admin's session tokens.
 * It then swaps every table with one atomic RENAME TABLE, drops the old tables,
 * recreates views, and ends the request so later steps start with fresh caches.
 */
class SwapTables implements Step {

	// LIKE pattern (escaped `_`) of the live License Guru options kept across a restore.
	const LICENSE_OPTION_PATTERN = 'license\\_guru\\_%';

	// LIKE patterns of every live option kept across a restore.
	const KEPT_OPTION_PATTERNS = array( 'bguru\\_%', self::LICENSE_OPTION_PATTERN );

	/**
	 * {@inheritDoc}
	 *
	 * @param Job      $job      Job.
	 * @param Deadline $deadline Deadline.
	 * @throws \RuntimeException On SQL errors before the swap.
	 */
	public function run( Job $job, Deadline $deadline ) {
		global $wpdb;
		if ( ! in_array( 'db', $job->data['parts'], true ) || ! empty( $job->data['swapped'] ) ) {
			return true;
		}
		$new_prefix = $wpdb->base_prefix;
		$old_prefix = (string) $job->data['old_prefix'];
		$existing   = array_flip( (array) $wpdb->get_col( 'SHOW TABLES' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$temp_of    = $this->imported_tables( $job, $existing );

		// Quoted temporary tables of the core tables touched below (null when not restored).
		$t = array();
		foreach ( array( 'options', 'usermeta', 'users', 'sitemeta' ) as $base ) {
			$t[ $base ] = isset( $temp_of[ $new_prefix . $base ] ) ? Exporter::quote_id( $temp_of[ $new_prefix . $base ]['temp'] ) : null;
		}

		if ( $t['options'] ) {
			$this->keep_plugin_settings( $t['options'], isset( $existing[ $new_prefix . 'options' ] ), $new_prefix );
			if ( ! empty( $job->data['url_map'] ) && isset( $existing[ $new_prefix . 'options' ] ) ) {
				$this->keep_site_urls( $t['options'], $new_prefix );
			}
			if ( '' !== $old_prefix && $old_prefix !== $new_prefix ) {
				$this->rename_prefixed_keys( $t['options'], $t['usermeta'], $old_prefix, $new_prefix );
			}
			// Backup Guru only boots while License Guru is active, so keep both active.
			$this->keep_plugin_active( plugin_basename( BGURU_FILE ), $t['options'], $t['sitemeta'] );
			if ( defined( 'LICENSE_GURU_FILE' ) ) {
				$this->keep_plugin_active( plugin_basename( LICENSE_GURU_FILE ), $t['options'], $t['sitemeta'] );
			}
		}
		if ( $t['sitemeta'] ) {
			$this->keep_license_network_settings( $t['sitemeta'], isset( $existing[ $new_prefix . 'sitemeta' ] ), $new_prefix );
		}
		if ( $t['users'] && $t['usermeta'] ) {
			$this->keep_admin_session( $job, $t['users'], $t['usermeta'] );
		}

		$old = $this->swap( $job, $temp_of, $existing );
		$this->drop_old_tables( $job, $old );
		$this->recreate_views( $job, $old_prefix, $new_prefix );

		wp_cache_flush();
		$job->data['_yield'] = true;
		return true;
	}

	/**
	 * Restored tables that were imported, keyed by final name.
	 *
	 * @param Job   $job      Job.
	 * @param array $existing Tables in the database (name => index).
	 * @return array Final name => table_map entry.
	 * @throws \RuntimeException When no table was imported.
	 */
	private function imported_tables( Job $job, array $existing ) {
		$temp_of = array();
		foreach ( $job->data['table_map'] as $t ) {
			if ( 'table' !== $t['type'] ) {
				continue;
			}
			if ( ! isset( $existing[ $t['temp'] ] ) ) {
				$job->log( sprintf( 'Table %s was not in the dump and is left unchanged.', $t['final'] ), 'warning' );
				continue;
			}
			$temp_of[ $t['final'] ] = $t;
		}
		if ( empty( $temp_of ) ) {
			throw new \RuntimeException( 'No tables were imported.' );
		}
		return $temp_of;
	}

	/**
	 * Replace the restored Backup Guru and License Guru options with the live ones.
	 *
	 * @param string $t_opts     Quoted temp options table.
	 * @param bool   $live_exists Whether the live options table exists.
	 * @param string $new_prefix Live table prefix.
	 */
	private function keep_plugin_settings( $t_opts, $live_exists, $new_prefix ) {
		foreach ( self::KEPT_OPTION_PATTERNS as $like ) {
			$this->exec( "DELETE FROM {$t_opts} WHERE option_name LIKE '{$like}'" );
			if ( $live_exists ) {
				$live_opt = Exporter::quote_id( $new_prefix . 'options' );
				$this->exec( "INSERT INTO {$t_opts} (option_name, option_value, autoload) SELECT option_name, option_value, autoload FROM {$live_opt} WHERE option_name LIKE '{$like}'" );
			}
		}
	}

	/**
	 * Multisite: replace the restored License Guru network options with the live ones.
	 *
	 * @param string $t_smeta     Quoted temp sitemeta table.
	 * @param bool   $live_exists Whether the live sitemeta table exists.
	 * @param string $new_prefix  Live table prefix.
	 */
	private function keep_license_network_settings( $t_smeta, $live_exists, $new_prefix ) {
		$like = self::LICENSE_OPTION_PATTERN;
		$this->exec( "DELETE FROM {$t_smeta} WHERE meta_key LIKE '{$like}'" );
		if ( $live_exists ) {
			$live_meta = Exporter::quote_id( $new_prefix . 'sitemeta' );
			$this->exec( "INSERT INTO {$t_smeta} (site_id, meta_key, meta_value) SELECT site_id, meta_key, meta_value FROM {$live_meta} WHERE meta_key LIKE '{$like}'" );
		}
	}

	/**
	 * After a restore from another site, take siteurl and home from the live
	 * options exactly. The URL rewrite already changed them, but it cannot when
	 * the backup's two URLs were the same and this site's differ.
	 *
	 * @param string $t_opts     Quoted temp options table.
	 * @param string $new_prefix Live table prefix.
	 */
	private function keep_site_urls( $t_opts, $new_prefix ) {
		$live_opt = Exporter::quote_id( $new_prefix . 'options' );
		$this->exec( "DELETE FROM {$t_opts} WHERE option_name IN ('siteurl', 'home')" );
		$this->exec( "INSERT INTO {$t_opts} (option_name, option_value, autoload) SELECT option_name, option_value, autoload FROM {$live_opt} WHERE option_name IN ('siteurl', 'home')" );
	}

	/**
	 * Rename option and user meta keys that embed the table prefix.
	 *
	 * @param string      $t_opts     Quoted temp options table.
	 * @param string|null $t_umeta    Quoted temp usermeta table.
	 * @param string      $old_prefix Prefix in the backup.
	 * @param string      $new_prefix Live prefix.
	 */
	private function rename_prefixed_keys( $t_opts, $t_umeta, $old_prefix, $new_prefix ) {
		global $wpdb;
		$this->exec( $wpdb->prepare( "UPDATE {$t_opts} SET option_name = %s WHERE option_name = %s", $new_prefix . 'user_roles', $old_prefix . 'user_roles' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $t_umeta ) {
			$this->exec( $wpdb->prepare( "UPDATE {$t_umeta} SET meta_key = CONCAT(%s, SUBSTRING(meta_key, %d)) WHERE meta_key LIKE %s", $new_prefix, strlen( $old_prefix ) + 1, $wpdb->esc_like( $old_prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/**
	 * Keep the restoring administrator logged in: copy their live sessions
	 * into the restored user meta when the same user exists there.
	 *
	 * @param Job    $job     Job.
	 * @param string $t_users Quoted temp users table.
	 * @param string $t_umeta Quoted temp usermeta table.
	 */
	private function keep_admin_session( Job $job, $t_users, $t_umeta ) {
		global $wpdb;
		$user = $job->data['user'];
		if ( empty( $user['id'] ) || null === $user['sessions'] ) {
			return;
		}
		$login = $wpdb->get_var( $wpdb->prepare( "SELECT user_login FROM {$t_users} WHERE ID = %d", $user['id'] ) ); // phpcs:ignore WordPress.DB
		if ( $login === $user['login'] ) {
			$this->exec( $wpdb->prepare( "DELETE FROM {$t_umeta} WHERE user_id = %d AND meta_key = 'session_tokens'", $user['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$this->exec( $wpdb->prepare( "INSERT INTO {$t_umeta} (user_id, meta_key, meta_value) VALUES (%d, 'session_tokens', %s)", $user['id'], $user['sessions'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/**
	 * Swap the temporary tables in with one atomic RENAME TABLE (live tables
	 * move aside to their bgo_ names).
	 *
	 * @param Job   $job      Job.
	 * @param array $temp_of  From imported_tables().
	 * @param array $existing Tables in the database.
	 * @return string[] Quoted names of the previous tables.
	 */
	private function swap( Job $job, array $temp_of, array $existing ) {
		$renames = array();
		$old     = array();
		foreach ( $temp_of as $final => $t ) {
			if ( isset( $existing[ $final ] ) ) {
				$renames[] = Exporter::quote_id( $final ) . ' TO ' . Exporter::quote_id( $t['old'] );
				$old[]     = Exporter::quote_id( $t['old'] );
			}
			$renames[] = Exporter::quote_id( $t['temp'] ) . ' TO ' . Exporter::quote_id( $final );
		}
		// Leftovers from an interrupted earlier swap would make the RENAME fail; `bgo_none` keeps the list non-empty.
		Importer::exec_raw( 'DROP TABLE IF EXISTS ' . implode( ', ', array_merge( $old, array( '`bgo_none`' ) ) ) );
		$this->exec( 'RENAME TABLE ' . implode( ', ', $renames ) );
		$job->data['swapped'] = true;
		$job->save();
		$job->log( sprintf( 'Restored database is live (%d tables).', count( $temp_of ) ) );
		return $old;
	}

	/**
	 * Drop the previous tables and the import position table. Failures are
	 * only logged: the restored database is already live.
	 *
	 * @param Job      $job Job.
	 * @param string[] $old Quoted previous tables.
	 */
	private function drop_old_tables( Job $job, array $old ) {
		Importer::exec_raw( 'SET foreign_key_checks = 0' );
		Importer::exec_raw( 'DROP TABLE IF EXISTS `' . Importer::state_table() . '`' );
		foreach ( array_chunk( $old, Db::DROP_BATCH ) as $chunk ) {
			$error = Importer::exec_raw( 'DROP TABLE IF EXISTS ' . implode( ', ', $chunk ) );
			if ( null !== $error ) {
				$job->log( 'Could not drop old tables: ' . $error, 'warning' );
			}
		}
	}

	/**
	 * Recreate the backed-up views (after the swap, so they reference the live tables).
	 *
	 * @param Job    $job        Job.
	 * @param string $old_prefix Prefix in the backup.
	 * @param string $new_prefix Live prefix.
	 */
	private function recreate_views( Job $job, $old_prefix, $new_prefix ) {
		foreach ( isset( $job->data['views'] ) ? $job->data['views'] : array() as $sql ) {
			if ( '' !== $old_prefix && $old_prefix !== $new_prefix ) {
				$sql = str_replace( '`' . $old_prefix, '`' . $new_prefix, $sql );
			}
			$error = Importer::exec_raw( rtrim( $sql, ';' ) );
			if ( null !== $error ) {
				$job->log( 'Could not recreate a view: ' . $error, 'warning' );
			}
		}
	}

	/**
	 * Add a live plugin to the restored active plugin lists.
	 *
	 * @param string      $basename Plugin basename.
	 * @param string      $t_opts   Quoted temp options table.
	 * @param string|null $t_smeta  Quoted temp sitemeta table.
	 */
	private function keep_plugin_active( $basename, $t_opts, $t_smeta ) {
		global $wpdb;
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		if ( is_multisite() && $t_smeta && is_plugin_active_for_network( $basename ) ) {
			$rows = $wpdb->get_results( "SELECT meta_id, meta_value FROM {$t_smeta} WHERE meta_key = 'active_sitewide_plugins'", ARRAY_A ); // phpcs:ignore WordPress.DB
			foreach ( (array) $rows as $row ) {
				$list = self::unserialize( $row['meta_value'] );
				if ( ! isset( $list[ $basename ] ) ) {
					$list[ $basename ] = time();
					$this->exec( $wpdb->prepare( "UPDATE {$t_smeta} SET meta_value = %s WHERE meta_id = %d", serialize( $list ), $row['meta_id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
				}
			}
			return;
		}

		$value = $wpdb->get_var( "SELECT option_value FROM {$t_opts} WHERE option_name = 'active_plugins'" ); // phpcs:ignore WordPress.DB
		$list  = null === $value ? array() : array_values( self::unserialize( $value ) );
		if ( ! in_array( $basename, $list, true ) ) {
			$list[] = $basename;
			sort( $list );
			if ( null === $value ) {
				$this->exec( $wpdb->prepare( "INSERT INTO {$t_opts} (option_name, option_value, autoload) VALUES ('active_plugins', %s, 'yes')", serialize( $list ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
			} else {
				$this->exec( $wpdb->prepare( "UPDATE {$t_opts} SET option_value = %s WHERE option_name = 'active_plugins'", serialize( $list ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
			}
		}
	}

	/**
	 * Safely unserialize an array (no objects).
	 *
	 * @param string $value Serialized value.
	 * @return array
	 */
	private static function unserialize( $value ) {
		$data = @unserialize( (string) $value, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Execute or throw.
	 *
	 * @param string $sql SQL.
	 * @throws \RuntimeException On error.
	 */
	private function exec( $sql ) {
		$error = Importer::exec_raw( $sql );
		if ( null !== $error ) {
			throw new \RuntimeException( 'Database error while activating the restored tables: ' . $error );
		}
	}
}
