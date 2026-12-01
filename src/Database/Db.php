<?php
/**
 * Direct mysqli access for bulk export.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Database;

/**
 * Bulk reads straight from wpdb's mysqli connection. $wpdb->get_results()
 * builds an object per row, copies the result into last_result and converts
 * it again for ARRAY_N; mysqli_fetch_all() returns the rows as arrays in one
 * native call. Falls back to wpdb when the connection is not mysqli.
 */
class Db {

	const MAX_IDENTIFIER = 64; // MySQL limit for table and constraint names.
	const DROP_BATCH     = 50; // Tables per DROP TABLE statement.

	/**
	 * The mysqli connection, or null.
	 *
	 * @return \mysqli|null
	 */
	public static function mysqli() {
		global $wpdb;
		return ( isset( $wpdb->dbh ) && $wpdb->dbh instanceof \mysqli ) ? $wpdb->dbh : null;
	}

	/**
	 * Run a SELECT and return all rows as numeric arrays (NULL stays null).
	 *
	 * @param string $sql SQL.
	 * @return array[]
	 * @throws \RuntimeException On database errors.
	 */
	public static function rows( $sql ) {
		global $wpdb;
		$dbh = self::mysqli();
		if ( null === $dbh ) {
			$rows = $wpdb->get_results( $sql, ARRAY_N ); // phpcs:ignore WordPress.DB
			if ( '' !== (string) $wpdb->last_error ) {
				throw new \RuntimeException( $wpdb->last_error );
			}
			return (array) $rows;
		}
		try {
			$res = mysqli_query( $dbh, $sql ); // phpcs:ignore WordPress.DB.RestrictedFunctions
		} catch ( \mysqli_sql_exception $e ) {
			throw new \RuntimeException( $e->getMessage() );
		}
		if ( false === $res ) {
			throw new \RuntimeException( mysqli_error( $dbh ) ); // phpcs:ignore WordPress.DB.RestrictedFunctions
		}
		if ( ! $res instanceof \mysqli_result ) {
			return array();
		}
		if ( function_exists( 'mysqli_fetch_all' ) ) { // mysqlnd.
			$rows = mysqli_fetch_all( $res, MYSQLI_NUM ); // phpcs:ignore WordPress.DB.RestrictedFunctions
		} else {
			$rows = array();
			while ( null !== ( $row = mysqli_fetch_row( $res ) ) && false !== $row ) { // phpcs:ignore WordPress.DB.RestrictedFunctions, WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition, Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
				$rows[] = $row;
			}
		}
		mysqli_free_result( $res ); // phpcs:ignore WordPress.DB.RestrictedFunctions
		return $rows;
	}
}
