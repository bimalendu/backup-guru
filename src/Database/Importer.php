<?php
/**
 * Resumable SQL import into temporary tables.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Database;

use BackupGuru\Job\Deadline;

/**
 * Replays a dump written by Exporter, one line per statement, renaming every
 * table to its temporary name so that the live site is untouched until the swap.
 * Foreign key constraint names are renamed as well (they must be unique per
 * database) and REFERENCES clauses point to the temporary tables.
 */
class Importer {

	const STATE_HASH_LEN     = 8; // Hex digits of the prefix hash in state_table().
	const CONSTRAINT_RENAMES = 9; // bg1_ … bg9_ (one digit: see constraint_name()).
	const ERROR_SQL_EXCERPT  = 200;

	/**
	 * Original table name => temporary table name.
	 *
	 * @var array
	 */
	private $map;

	/**
	 * FK constraint names already present in the database.
	 *
	 * @var array
	 */
	private $taken_constraints;

	/**
	 * Rewrites the backup's site URLs in INSERTs (null: leave them).
	 *
	 * @var UrlRewriter|null
	 */
	private $urls;

	/**
	 * Constructor.
	 *
	 * @param array            $map  Original => temporary table names.
	 * @param UrlRewriter|null $urls Rewrites the backup's site URLs, when restoring to another site.
	 */
	public function __construct( array $map, ?UrlRewriter $urls = null ) {
		global $wpdb;
		$this->map               = $map;
		$this->urls              = $urls;
		$this->taken_constraints = array_flip(
			(array) $wpdb->get_col( "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_TYPE = 'FOREIGN KEY'" ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		);
	}

	/**
	 * Name of the one-row table that holds the import position. Its bgt_ prefix
	 * keeps it out of exports; the hash keeps sites sharing a database apart.
	 *
	 * @return string
	 */
	public static function state_table() {
		global $wpdb;
		return 'bgt_' . substr( md5( $wpdb->base_prefix ), 0, self::STATE_HASH_LEN ) . '_state';
	}

	/**
	 * Import until done or out of time.
	 *
	 * Each call runs as one transaction, and the position in the dump is
	 * written to state_table() inside that same transaction. If the request
	 * dies, the uncommitted rows roll back together with the position, so a
	 * resumed import never replays rows that are already in the tables. DDL
	 * commits implicitly; replaying it is harmless because the dump drops each
	 * table before creating it and CREATE TABLE is rewritten to IF NOT EXISTS.
	 * (Tables with a non-transactional engine such as MyISAM do not get this
	 * guarantee.) Batching a tick's INSERTs into one commit also avoids an
	 * InnoDB log flush per statement.
	 *
	 * @param string   $file     Dump file.
	 * @param array    $cursor   Cursor: offset, statements, views (modified).
	 * @param Deadline $deadline Deadline.
	 * @param string   $charset  Connection charset used for the dump.
	 * @return bool True when complete.
	 * @throws \RuntimeException On SQL errors.
	 * @throws \Throwable Re-thrown after rolling back.
	 */
	public function run( $file, array &$cursor, Deadline $deadline, $charset = 'utf8mb4' ) {
		$cursor += array(
			'offset'     => 0,
			'statements' => 0,
			'views'      => array(),
		);
		$fh      = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $fh ) {
			throw new \RuntimeException( 'Cannot open the database dump.' );
		}
		$this->session( $charset );
		$state = Exporter::quote_id( self::state_table() );
		$this->load_state( $state, $cursor );

		fseek( $fh, $cursor['offset'] );
		$this->exec( 'SET autocommit = 0' );
		$done = false;
		try {
			$moved = 0; // At least one statement per call, however short the budget.
			while ( 0 === $moved++ || ! $deadline->passed() ) {
				$statement = self::read_statement( $fh );
				if ( null === $statement ) {
					$done = true;
					break;
				}
				list( $sql, $next ) = $statement;
				$this->import_statement( $state, $sql, $next, $cursor );
			}
			$this->save_state( $state, $cursor );
			$this->exec( 'COMMIT' );
		} catch ( \Throwable $e ) {
			self::exec_raw( 'ROLLBACK' );
			throw $e;
		} finally {
			self::exec_raw( 'SET autocommit = 1' ); // wpdb shares this connection.
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		return $done;
	}

	/**
	 * Create the state table if needed and take the committed position from it.
	 * That position is authoritative: the job file may be older or newer.
	 *
	 * @param string $state  Quoted state table name.
	 * @param array  $cursor Cursor (modified).
	 * @throws \RuntimeException On SQL errors.
	 */
	private function load_state( $state, array &$cursor ) {
		$this->exec( "CREATE TABLE IF NOT EXISTS {$state} (id TINYINT UNSIGNED NOT NULL PRIMARY KEY, pos BIGINT UNSIGNED NOT NULL, statements BIGINT UNSIGNED NOT NULL, views LONGTEXT NOT NULL) ENGINE=InnoDB" );
		$saved = Db::rows( "SELECT pos, statements, views FROM {$state} WHERE id = 1" );
		if ( $saved ) {
			$cursor['offset']     = (int) $saved[0][0];
			$cursor['statements'] = (int) $saved[0][1];
			$views                = json_decode( (string) $saved[0][2], true );
			$cursor['views']      = is_array( $views ) ? $views : array();
		}
	}

	/**
	 * Read the next statement from the dump.
	 *
	 * @param resource $fh Dump handle.
	 * @return array|null [statement, offset after it], or null at the end of the dump.
	 */
	private static function read_statement( $fh ) {
		$line = fgets( $fh );
		if ( false === $line ) {
			return null;
		}
		$next = ftell( $fh );
		$sql  = rtrim( $line, "\r\n" );

		// Statements always end with ";" at end of line; continue reading if not (defensive).
		while ( '' !== $sql && ';' !== substr( $sql, -1 ) && 0 !== strpos( $sql, '--' ) ) {
			$more = fgets( $fh );
			if ( false === $more ) {
				break;
			}
			$sql .= "\n" . rtrim( $more, "\r\n" );
			$next = ftell( $fh );
		}
		return array( $sql, $next );
	}

	/**
	 * Run one dump statement (or skip it) and advance the cursor past it.
	 *
	 * @param string $state  Quoted state table name.
	 * @param string $sql    Statement.
	 * @param int    $next   Dump offset after the statement.
	 * @param array  $cursor Cursor (modified).
	 * @throws \RuntimeException On SQL errors.
	 */
	private function import_statement( $state, $sql, $next, array &$cursor ) {
		// Comments and session settings (the importer sets its own session).
		if ( '' === trim( $sql ) || 0 === strpos( $sql, '--' ) || preg_match( '/^SET (NAMES|foreign_key_checks|sql_mode)\b/i', $sql ) ) {
			$cursor['offset'] = $next;
			return;
		}
		// Views are created after the table swap.
		if ( 0 === strpos( $sql, Exporter::VIEW_MARKER ) ) {
			$cursor['views'][] = trim( substr( $sql, strlen( Exporter::VIEW_MARKER ) ) );
			$cursor['offset']  = $next;
			return;
		}

		$sql = $this->rewrite( $sql );
		if ( null === $sql ) {
			$cursor['offset'] = $next;
			return;
		}
		$ddl = 0 !== strpos( $sql, 'INSERT INTO' );
		if ( ! $ddl && null !== $this->urls ) {
			// Rewritten from the dump line on every attempt, so a replayed tick never rewrites twice.
			$sql = $this->urls->rewrite_insert( $sql );
		}
		if ( $ddl ) {
			// DDL commits implicitly: commit the position of the rows before it with them.
			$this->save_state( $state, $cursor );
		}
		$this->exec( $sql );
		++$cursor['statements'];
		$cursor['offset'] = $next;
		if ( $ddl ) {
			$this->save_state( $state, $cursor );
		}
		/**
		 * Fires after each imported statement (inside the tick's transaction).
		 *
		 * @param array $cursor Import cursor.
		 */
		do_action( 'bguru_import_progress', $cursor );
	}

	/**
	 * Write the import position (inside the current transaction).
	 *
	 * @param string $state  Quoted state table name.
	 * @param array  $cursor Cursor.
	 */
	private function save_state( $state, array $cursor ) {
		global $wpdb;
		$views = wp_json_encode( array_values( $cursor['views'] ) );
		$this->exec(
			"REPLACE INTO {$state} (id, pos, statements, views) VALUES (1, " . (int) $cursor['offset'] . ', ' . (int) $cursor['statements'] . ", '" . $wpdb->_real_escape( (string) $views ) . "')"
		);
	}

	/**
	 * Point a statement at the temporary table names, or null to skip it.
	 *
	 * @param string $sql Statement.
	 * @return string|null
	 */
	public function rewrite( $sql ) {
		if ( ! preg_match( '/^(DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO) `((?:[^`]|``)+)`/', $sql, $m ) ) {
			return $sql;
		}
		$name = str_replace( '``', '`', $m[2] );
		if ( ! isset( $this->map[ $name ] ) ) {
			return null; // Not selected for restore.
		}
		$verb = 'CREATE TABLE' === $m[1] ? 'CREATE TABLE IF NOT EXISTS' : $m[1]; // Replay-safe after a crash.
		$sql  = $verb . ' ' . Exporter::quote_id( $this->map[ $name ] ) . substr( $sql, strlen( $m[0] ) );

		if ( 'CREATE TABLE' === $m[1] ) {
			$map = $this->map;
			$sql = preg_replace_callback(
				'/REFERENCES `((?:[^`]|``)+)`/',
				static function ( $r ) use ( $map ) {
					$ref = str_replace( '``', '`', $r[1] );
					return 'REFERENCES ' . Exporter::quote_id( isset( $map[ $ref ] ) ? $map[ $ref ] : $ref );
				},
				$sql
			);
			$sql = preg_replace_callback(
				'/CONSTRAINT `((?:[^`]|``)+)`/',
				function ( $c ) {
					return 'CONSTRAINT ' . Exporter::quote_id( $this->constraint_name( str_replace( '``', '`', $c[1] ) ) );
				},
				$sql
			);
		}
		return $sql;
	}

	/**
	 * Pick a constraint name not already used in the database.
	 *
	 * @param string $name Original name.
	 * @return string
	 */
	private function constraint_name( $name ) {
		$base       = preg_replace( '/^bg\d_/', '', $name );
		$candidates = array( $base );
		for ( $i = 1; $i <= self::CONSTRAINT_RENAMES; $i++ ) {
			$candidates[] = 'bg' . $i . '_' . $base;
		}
		foreach ( $candidates as $candidate ) {
			$candidate = substr( $candidate, 0, Db::MAX_IDENTIFIER );
			if ( ! isset( $this->taken_constraints[ $candidate ] ) ) {
				$this->taken_constraints[ $candidate ] = true;
				return $candidate;
			}
		}
		return substr( 'bg_' . md5( $name . microtime() ), 0, Db::MAX_IDENTIFIER );
	}

	/**
	 * Set session options for the import.
	 *
	 * @param string $charset Charset.
	 */
	private function session( $charset ) {
		$charset = preg_replace( '/[^a-z0-9_]/i', '', (string) $charset );
		self::exec_raw( 'SET NAMES ' . ( $charset ? $charset : 'utf8mb4' ) );
		self::exec_raw( 'SET foreign_key_checks = 0' );
		self::exec_raw( "SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" );
		self::exec_raw( 'SET unique_checks = 0' );
	}

	/**
	 * Run a statement, retrying once with portable collations if the server lacks one.
	 *
	 * @param string $sql Statement.
	 * @throws \RuntimeException On error.
	 */
	private function exec( $sql ) {
		$error = self::exec_raw( $sql );
		if ( null !== $error && false !== stripos( $error, 'collation' ) ) {
			$portable = preg_replace( '/utf8mb4_(0900|uca1400)_\w+/', 'utf8mb4_unicode_520_ci', $sql );
			$portable = preg_replace( '/\butf8mb3\b/', 'utf8', $portable );
			$error    = self::exec_raw( $portable );
		}
		if ( null !== $error ) {
			throw new \RuntimeException( sprintf( 'Database import failed: %s. Statement: %s', $error, substr( $sql, 0, self::ERROR_SQL_EXCERPT ) ) );
		}
	}

	/**
	 * Execute SQL directly on the connection, bypassing wpdb's per-query charset
	 * checks (slow on multi-megabyte INSERTs). Returns an error message or null.
	 *
	 * @param string $sql Statement.
	 * @return string|null
	 */
	public static function exec_raw( $sql ) {
		global $wpdb;
		if ( $wpdb->dbh instanceof \mysqli ) {
			// $wpdb->prepare() masks literal "%" with a per-request placeholder that query() normally removes.
			$sql = $wpdb->remove_placeholder_escape( $sql );
			try {
				$ok = mysqli_query( $wpdb->dbh, $sql ); // phpcs:ignore WordPress.DB.RestrictedFunctions
			} catch ( \mysqli_sql_exception $e ) {
				return $e->getMessage();
			}
			if ( false === $ok ) {
				return mysqli_error( $wpdb->dbh ); // phpcs:ignore WordPress.DB.RestrictedFunctions
			}
			if ( $ok instanceof \mysqli_result ) {
				mysqli_free_result( $ok ); // phpcs:ignore WordPress.DB.RestrictedFunctions
			}
			return null;
		}
		$wpdb->query( $sql ); // phpcs:ignore WordPress.DB
		return '' !== (string) $wpdb->last_error ? $wpdb->last_error : null;
	}
}
