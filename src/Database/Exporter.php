<?php
/**
 * Resumable SQL dump.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Database;

use BackupGuru\Job\Deadline;
use BackupGuru\Util\Size;
use BackupGuru\Util\ResumableFile;

/**
 * Dumps tables in batches using $wpdb. Output format (one statement per line,
 * which the Importer relies on):
 *
 *   DROP TABLE IF EXISTS `t`;
 *   CREATE TABLE `t` (...);                  newlines from SHOW CREATE collapsed
 *   INSERT INTO `t` (`a`,`b`) VALUES (...),(...);   about 1 MB per statement
 *   / *bguru:view* / CREATE OR REPLACE VIEW ...;     (written without spaces) deferred by the importer
 *
 * Rows are paged by primary key (keyset pagination) when the table has a
 * single-column primary key, otherwise by LIMIT/OFFSET. Binary columns are
 * written as hex literals. Generated columns are skipped.
 *
 * Rows are fetched with mysqli_fetch_all() and escaped with
 * mysqli_real_escape_string() (see Db), in batches sized from the table's
 * average row length.
 */
class Exporter {

	const VIEW_MARKER     = '/*bguru:view*/';
	const STATEMENT_BYTES = Size::MB;     // Longest INSERT statement written (stays under max_allowed_packet).
	const SELECT_BYTES    = 4 * Size::MB; // Target size of one SELECT batch.

	const MIN_BATCH         = 50;    // Rows per SELECT, lower bound.
	const MAX_BATCH         = 10000; // Rows per SELECT, upper bound (and the default setting).
	const UNKNOWN_ROW_BATCH = 1000;  // Rows per SELECT when the average row size is unknown.

	/**
	 * List tables (and views) to back up.
	 *
	 * @param bool $all_tables Include tables without the WordPress prefix.
	 * @return array[] List of ['name' => string, 'type' => 'table'|'view', 'rows' => int, 'avg' => int (average row bytes)].
	 */
	public static function tables( $all_tables ) {
		global $wpdb;
		$rows   = $wpdb->get_results( 'SHOW FULL TABLES', ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$counts = array();
		$avg    = array();
		foreach ( (array) $wpdb->get_results( 'SELECT TABLE_NAME, TABLE_ROWS, AVG_ROW_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()', ARRAY_N ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$counts[ $r[0] ] = (int) $r[1];
			$avg[ $r[0] ]    = (int) $r[2];
		}
		$out = array();
		foreach ( (array) $rows as $r ) {
			$name = $r[0];
			if ( ! $all_tables && 0 !== strpos( $name, $wpdb->base_prefix ) ) {
				continue;
			}
			if ( preg_match( '/^bg[to]_/', $name ) ) {
				continue; // Our own restore temp tables.
			}
			$out[] = array(
				'name' => $name,
				'type' => 'VIEW' === strtoupper( $r[1] ) ? 'view' : 'table',
				'rows' => isset( $counts[ $name ] ) ? $counts[ $name ] : 0,
				'avg'  => isset( $avg[ $name ] ) ? $avg[ $name ] : 0,
			);
		}
		// Views last, so that the tables they reference exist when they are created.
		usort(
			$out,
			static function ( $a, $b ) {
				$by_type = strcmp( $a['type'], $b['type'] );
				return 0 !== $by_type ? $by_type : strcmp( $a['name'], $b['name'] );
			}
		);
		return $out;
	}

	/**
	 * Quote an identifier.
	 *
	 * @param string $name Identifier.
	 * @return string
	 */
	public static function quote_id( $name ) {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	/**
	 * Rows per SELECT: about SELECT_BYTES of data, at most $max rows.
	 *
	 * @param array $table Entry from tables().
	 * @param int   $max   Row limit (the "rows per query" setting).
	 * @return int
	 */
	public static function batch_rows( array $table, $max ) {
		$max = max( self::MIN_BATCH, (int) $max );
		if ( empty( $table['avg'] ) ) {
			return min( $max, self::UNKNOWN_ROW_BATCH ); // Stay conservative.
		}
		return max( self::MIN_BATCH, min( $max, intdiv( self::SELECT_BYTES, max( 1, (int) $table['avg'] ) ) ) );
	}

	/**
	 * Escape a string literal body (for a session without NO_BACKSLASH_ESCAPES).
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function escape( $value ) {
		return strtr(
			$value,
			array(
				'\\'   => '\\\\',
				"\0"   => '\\0',
				"\n"   => '\\n',
				"\r"   => '\\r',
				"'"    => "\\'",
				'"'    => '\\"',
				"\x1a" => '\\Z',
			)
		);
	}

	/**
	 * Dump until done or out of time.
	 *
	 * @param string   $file     Output file.
	 * @param array    $tables   From tables().
	 * @param array    $cursor   Resume cursor (modified).
	 * @param Deadline $deadline Deadline.
	 * @param int      $batch    Rows per SELECT.
	 * @return bool True when complete.
	 * @throws \RuntimeException On database errors.
	 */
	public static function run( $file, array $tables, array &$cursor, Deadline $deadline, $batch = self::UNKNOWN_ROW_BATCH ) {
		global $wpdb;
		$cursor += array(
			'committed' => 0,
			'table'     => 0,
			'phase'     => 'header',
			'last'      => null,
			'offset'    => 0,
			'rows_done' => 0,
		);
		$out     = new ResumableFile( $file, $cursor['committed'] );

		try {
			if ( 'header' === $cursor['phase'] ) {
				$out->write(
					"-- Backup Guru SQL dump\n-- Server: " . str_replace( "\n", ' ', (string) $wpdb->db_server_info() ) . "\n-- Created: " . gmdate( 'c' ) . "\n" .
					'SET NAMES ' . $wpdb->charset . ";\nSET foreign_key_checks = 0;\nSET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\n"
				);
				$cursor['phase'] = 'create';
			}

			$table_count = count( $tables );
			$moved       = 0; // Batches written in this call: at least one, however short the budget.
			while ( $cursor['table'] < $table_count ) {
				if ( $moved > 0 && $deadline->passed() ) {
					return false;
				}
				$table = $tables[ $cursor['table'] ];

				if ( 'create' === $cursor['phase'] ) {
					if ( 'view' === $table['type'] ) {
						$out->write( self::create_view_sql( $table['name'] ) );
						self::next_table( $cursor );
						continue;
					}
					$out->write( self::create_table_sql( $table['name'] ) );
					$cursor['phase']  = 'rows';
					$cursor['last']   = null;
					$cursor['offset'] = 0;
				}

				if ( ! self::write_rows( $out, $table, $cursor, $deadline, $batch, $moved ) ) {
					return false;
				}
				self::next_table( $cursor );
				$cursor['committed'] = $out->length();
			}
			$out->write( "\nSET foreign_key_checks = 1;\n-- End of dump\n" );
			return true;
		} finally {
			$cursor['committed'] = $out->close();
		}
	}

	/**
	 * CREATE statement of a view, marked for the importer (views are created
	 * after the table swap) and without its DEFINER.
	 *
	 * @param string $name View.
	 * @return string
	 * @throws \RuntimeException On database errors.
	 */
	private static function create_view_sql( $name ) {
		global $wpdb;
		$row = $wpdb->get_row( 'SHOW CREATE VIEW ' . self::quote_id( $name ), ARRAY_N ); // phpcs:ignore WordPress.DB
		self::check_error( $name );
		$sql = preg_replace( '/\sDEFINER=`[^`]*`@`[^`]*`/', '', (string) $row[1] );
		$sql = preg_replace( '/^CREATE\s+(ALGORITHM=\w+\s+)?(SQL SECURITY \w+\s+)?VIEW/i', 'CREATE OR REPLACE $1$2VIEW', $sql );
		return self::VIEW_MARKER . ' ' . str_replace( array( "\r", "\n" ), ' ', $sql ) . ";\n";
	}

	/**
	 * DROP and CREATE statements of a table, one line each.
	 *
	 * @param string $name Table.
	 * @return string
	 * @throws \RuntimeException On database errors.
	 */
	private static function create_table_sql( $name ) {
		global $wpdb;
		$q   = self::quote_id( $name );
		$row = $wpdb->get_row( "SHOW CREATE TABLE {$q}", ARRAY_N ); // phpcs:ignore WordPress.DB
		self::check_error( $name );
		return "\nDROP TABLE IF EXISTS {$q};\n" . str_replace( array( "\r\n", "\n", "\r" ), ' ', (string) $row[1] ) . ";\n";
	}

	/**
	 * Write the rows of one table as INSERT statements, batch by batch, until
	 * the table is done or the deadline passes.
	 *
	 * @param ResumableFile $out      Output.
	 * @param array         $table    Entry from tables().
	 * @param array         $cursor   Cursor (modified).
	 * @param Deadline      $deadline Deadline.
	 * @param int           $batch    Rows per SELECT (upper bound).
	 * @param int           $moved    Batches written in this call (modified).
	 * @return bool True when the table is done.
	 * @throws \RuntimeException On database errors.
	 */
	private static function write_rows( ResumableFile $out, array $table, array &$cursor, Deadline $deadline, $batch, &$moved ) {
		$name                      = $table['name'];
		$q                         = self::quote_id( $name );
		list( $cols, $hex, $ints ) = self::columns( $name );

		$pk       = self::primary_key( $name );
		$pk_index = null === $pk ? null : array_search( $pk, $cols, true );
		$limit    = self::batch_rows( $table, $batch );
		$col_sql  = implode( ',', array_map( array( __CLASS__, 'quote_id' ), $cols ) );
		$prefix   = "INSERT INTO {$q} ({$col_sql}) VALUES ";

		while ( true ) {
			if ( $moved > 0 && $deadline->passed() ) {
				return false;
			}
			if ( null !== $pk ) {
				// Keyset pagination: stable and fast on large tables.
				$where = '';
				if ( null !== $cursor['last'] ) {
					$last  = (string) $cursor['last'];
					$value = ( $ints[ $pk ] && preg_match( '/^-?\d+$/', $last ) ) ? $last : "'" . self::escape( $last ) . "'";
					$where = ' WHERE ' . self::quote_id( $pk ) . ' > ' . $value;
				}
				$sql = "SELECT {$col_sql} FROM {$q}{$where} ORDER BY " . self::quote_id( $pk ) . ' LIMIT ' . $limit;
			} else {
				$sql = "SELECT {$col_sql} FROM {$q} LIMIT " . $limit . ' OFFSET ' . (int) $cursor['offset'];
			}
			try {
				$rows = Db::rows( $sql );
			} catch ( \RuntimeException $e ) {
				throw new \RuntimeException( sprintf( 'Database error while exporting %s: %s', $name, $e->getMessage() ) );
			}
			if ( empty( $rows ) ) {
				return true;
			}

			self::write_inserts( $out, $prefix, $rows, $hex );

			$count                = count( $rows );
			$cursor['rows_done'] += $count;
			if ( null !== $pk ) {
				$cursor['last'] = $rows[ $count - 1 ][ $pk_index ];
			} else {
				$cursor['offset'] += $count;
			}
			unset( $rows );
			++$moved;
			$cursor['committed'] = $out->length();
			if ( $count < $limit ) {
				return true;
			}
		}
	}

	/**
	 * Exported columns of a table (generated columns are skipped).
	 *
	 * @param string $name Table.
	 * @return array{0:string[],1:bool[],2:array} Column names; by position, whether
	 *               to write the value as a hex literal; by name, whether it is an integer.
	 * @throws \RuntimeException On database errors.
	 */
	private static function columns( $name ) {
		global $wpdb;
		$columns = $wpdb->get_results( 'SHOW FULL COLUMNS FROM ' . self::quote_id( $name ), ARRAY_A ); // phpcs:ignore WordPress.DB
		self::check_error( $name );
		$cols = array();
		$hex  = array();
		$ints = array();
		foreach ( $columns as $c ) {
			if ( false !== stripos( $c['Extra'], 'GENERATED' ) ) {
				continue;
			}
			$cols[]              = $c['Field'];
			$hex[]               = (bool) preg_match( '/blob|binary|^bit|geometry|point|linestring|polygon/i', $c['Type'] );
			$ints[ $c['Field'] ] = (bool) preg_match( '/int/i', $c['Type'] );
		}
		return array( $cols, $hex, $ints );
	}

	/**
	 * Write rows as multi-row INSERT statements of at most STATEMENT_BYTES.
	 *
	 * @param ResumableFile $out    Output.
	 * @param string        $prefix "INSERT INTO ... VALUES ".
	 * @param array[]       $rows   Rows (numeric arrays).
	 * @param bool[]        $hex    By position: write as a hex literal.
	 */
	private static function write_inserts( ResumableFile $out, $prefix, array $rows, array $hex ) {
		$dbh  = Db::mysqli();
		$stmt = '';
		foreach ( $rows as $r ) {
			foreach ( $r as $i => $v ) {
				if ( null === $v ) {
					$r[ $i ] = 'NULL';
				} elseif ( $hex[ $i ] ) {
					$r[ $i ] = '' === $v ? "''" : '0x' . bin2hex( $v );
				} elseif ( null !== $dbh ) {
					$r[ $i ] = "'" . mysqli_real_escape_string( $dbh, $v ) . "'"; // phpcs:ignore WordPress.DB.RestrictedFunctions
				} else {
					$r[ $i ] = "'" . self::escape( $v ) . "'";
				}
			}
			$tuple = '(' . implode( ',', $r ) . ')';
			if ( '' !== $stmt && strlen( $stmt ) + strlen( $tuple ) > self::STATEMENT_BYTES ) {
				$out->write( $stmt . ";\n" );
				$stmt = '';
			}
			$stmt .= ( '' === $stmt ? $prefix : ',' ) . $tuple;
		}
		if ( '' !== $stmt ) {
			$out->write( $stmt . ";\n" );
		}
	}

	/**
	 * Advance the cursor to the next table.
	 *
	 * @param array $cursor Cursor.
	 */
	private static function next_table( array &$cursor ) {
		++$cursor['table'];
		$cursor['phase']  = 'create';
		$cursor['last']   = null;
		$cursor['offset'] = 0;
	}

	/**
	 * Single-column primary key name, or null.
	 *
	 * @param string $table Table.
	 * @return string|null
	 */
	private static function primary_key( $table ) {
		global $wpdb;
		$keys = $wpdb->get_results( 'SHOW KEYS FROM ' . self::quote_id( $table ) . " WHERE Key_name = 'PRIMARY'", ARRAY_A ); // phpcs:ignore WordPress.DB
		return ( is_array( $keys ) && 1 === count( $keys ) ) ? $keys[0]['Column_name'] : null;
	}

	/**
	 * Throw if the last query failed.
	 *
	 * @param string $table Table being processed.
	 * @throws \RuntimeException On error.
	 */
	private static function check_error( $table ) {
		global $wpdb;
		if ( '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( sprintf( 'Database error while exporting %s: %s', $table, $wpdb->last_error ) );
		}
	}
}
