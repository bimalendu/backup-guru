<?php
/**
 * Change a backup's site URLs to this site's while its dump is imported.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Database;

use BackupGuru\Util\SerializedText;

/**
 * Rewrites the string values of one INSERT statement from the dump at a time.
 *
 * Rewriting the dump line rather than the imported tables makes this replay
 * safe: the Importer commits each tick together with its position in the dump,
 * so a resumed tick rewrites the original line again and no value is ever
 * rewritten twice (which matters when the new URL contains the old one).
 *
 * Serialized PHP values are edited with SerializedText so that their string
 * lengths stay valid. Columns named "guid" are left alone: WordPress uses them
 * as permanent identifiers (feed readers rely on them), not as links.
 */
class UrlRewriter {

	const SKIP_COLUMNS = array( 'guid' );

	/**
	 * Dump charsets in which a quote or backslash byte is never part of a
	 * multibyte character, so literals can be scanned byte by byte.
	 */
	const CHARSETS = array( 'utf8mb4', 'utf8mb3', 'utf8', 'latin1', 'ascii' );

	/**
	 * Old text => new text, for strtr() (longest match first, no rescanning).
	 *
	 * @var array
	 */
	private $map = array();

	/**
	 * Lowercase hosts of the old URLs: a value without one of them is left alone.
	 *
	 * @var string[]
	 */
	private $hosts = array();

	/**
	 * Constructor.
	 *
	 * @param array $pairs Old URL => new URL (scheme and host, optionally a path).
	 */
	public function __construct( array $pairs ) {
		foreach ( $pairs as $old => $new ) {
			$old = rtrim( (string) $old, '/' );
			$new = rtrim( (string) $new, '/' );
			if ( $old === $new || ! preg_match( '#^(?:https?:)?//([^/:?\#]+)(.*)$#i', $old, $o ) || ! preg_match( '#^(?:https?:)?//(.+)$#i', $new, $n ) ) {
				continue;
			}
			$old_rest = $o[1] . $o[2];
			$this->add( 'http://' . $old_rest, $new );
			$this->add( 'https://' . $old_rest, $new );
			$this->add( '//' . $old_rest, '//' . $n[1] );
			$this->hosts[] = strtolower( $o[1] );
		}
		$this->hosts = array_values( array_unique( $this->hosts ) );
	}

	/**
	 * Add a replacement in its plain, JSON-escaped and URL-encoded spellings.
	 *
	 * @param string $from Old text.
	 * @param string $to   New text.
	 */
	private function add( $from, $to ) {
		if ( $from === $to ) {
			return;
		}
		$this->map[ $from ]                            = $to;
		$this->map[ str_replace( '/', '\\/', $from ) ] = str_replace( '/', '\\/', $to );
		$this->map[ rawurlencode( $from ) ]            = rawurlencode( $to );
	}

	/**
	 * Whether there is anything to rewrite.
	 *
	 * @return bool
	 */
	public function is_active() {
		return ! empty( $this->map );
	}

	/**
	 * Whether a text contains one of the old hosts.
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	private function mentions_host( $text ) {
		foreach ( $this->hosts as $host ) {
			if ( false !== stripos( $text, $host ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Rewrite one value: serialized data string by string (recursively, so
	 * serialized data inside a serialized string is handled too), anything
	 * else as plain text.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public function replace( $value ) {
		$value = (string) $value;
		if ( ! $this->mentions_host( $value ) ) {
			return $value;
		}
		$serialized = SerializedText::map( $value, array( $this, 'replace' ) );
		return null !== $serialized ? $serialized : strtr( $value, $this->map );
	}

	/**
	 * Rewrite the string values of an INSERT statement written by Exporter:
	 * INSERT INTO `t` (`a`,`b`) VALUES ('x',NULL,0x0a,5),(...);
	 * A statement that does not parse is returned unchanged.
	 *
	 * @param string $sql Statement.
	 * @return string
	 */
	public function rewrite_insert( $sql ) {
		if ( ! $this->is_active() || ! $this->mentions_host( $sql ) ) {
			return $sql;
		}
		$pos  = 0;
		$skip = $this->skipped_columns( $sql, $pos );
		if ( null === $skip ) {
			return $sql;
		}
		$len    = strlen( $sql );
		$out    = '';
		$copied = 0; // $sql up to here is already in $out.
		while ( true ) {
			if ( $pos >= $len || '(' !== $sql[ $pos ] ) {
				return $sql;
			}
			++$pos;
			for ( $col = 0; ; $col++ ) {
				if ( $pos >= $len ) {
					return $sql;
				}
				if ( "'" === $sql[ $pos ] ) {
					$end = self::literal_end( $sql, $pos + 1 );
					if ( null === $end ) {
						return $sql;
					}
					$raw = substr( $sql, $pos + 1, $end - $pos - 1 );
					if ( ! isset( $skip[ $col ] ) && $this->mentions_host( $raw ) ) {
						$value = self::unescape( $raw );
						$new   = $this->replace( $value );
						if ( $new !== $value ) {
							$out   .= substr( $sql, $copied, $pos - $copied ) . "'" . Exporter::escape( $new ) . "'";
							$copied = $end + 1;
						}
					}
					$pos = $end + 1;
				} else {
					$pos += strcspn( $sql, ',)', $pos ); // NULL, a number or a 0x hex literal.
				}
				if ( $pos >= $len ) {
					return $sql;
				}
				if ( ')' === $sql[ $pos ] ) {
					break;
				}
				if ( ',' !== $sql[ $pos ] ) {
					return $sql;
				}
				++$pos;
			}
			++$pos; // ")".
			if ( $pos < $len && ',' === $sql[ $pos ] ) {
				++$pos;
				continue;
			}
			if ( $pos === $len - 1 && ';' === $sql[ $pos ] ) {
				break;
			}
			return $sql;
		}
		return 0 === $copied ? $sql : $out . substr( $sql, $copied );
	}

	/**
	 * Parse `INSERT INTO `t` (`a`,`b`) VALUES ` and find the skipped columns.
	 *
	 * @param string $sql Statement.
	 * @param int    $pos Set to the position after the header.
	 * @return array|null Column position => true for skipped columns, or null if the header does not parse.
	 */
	private function skipped_columns( $sql, &$pos ) {
		$head = 'INSERT INTO ';
		if ( 0 !== strpos( $sql, $head ) ) {
			return null;
		}
		$pos   = strlen( $head );
		$table = self::identifier( $sql, $pos );
		if ( null === $table || ' (' !== substr( $sql, $pos, 2 ) ) {
			return null;
		}
		$pos += 2;
		$skip = array();
		for ( $col = 0; ; $col++ ) {
			$name = self::identifier( $sql, $pos );
			if ( null === $name ) {
				return null;
			}
			if ( in_array( strtolower( $name ), self::SKIP_COLUMNS, true ) ) {
				$skip[ $col ] = true;
			}
			if ( ',' !== substr( $sql, $pos, 1 ) ) {
				break;
			}
			++$pos;
		}
		$tail = ') VALUES ';
		if ( substr( $sql, $pos, strlen( $tail ) ) !== $tail ) {
			return null;
		}
		$pos += strlen( $tail );
		return $skip;
	}

	/**
	 * Read a backtick-quoted identifier ("``" inside it is one backtick).
	 *
	 * @param string $sql SQL.
	 * @param int    $pos Position of the opening backtick (advanced past the closing one).
	 * @return string|null
	 */
	private static function identifier( $sql, &$pos ) {
		if ( '`' !== substr( $sql, $pos, 1 ) ) {
			return null;
		}
		$i = $pos + 1;
		while ( true ) {
			$end = strpos( $sql, '`', $i );
			if ( false === $end ) {
				return null;
			}
			if ( '`' !== substr( $sql, $end + 1, 1 ) ) {
				break;
			}
			$i = $end + 2;
		}
		$name = str_replace( '``', '`', substr( $sql, $pos + 1, $end - $pos - 1 ) );
		$pos  = $end + 1;
		return $name;
	}

	/**
	 * Position of the quote that closes a string literal.
	 *
	 * @param string $sql   SQL.
	 * @param int    $start Position after the opening quote.
	 * @return int|null
	 */
	private static function literal_end( $sql, $start ) {
		$len = strlen( $sql );
		$i   = $start;
		while ( true ) {
			$i += strcspn( $sql, "\\'", $i );
			if ( $i >= $len ) {
				return null;
			}
			if ( '\\' === $sql[ $i ] ) {
				$i += 2;
				continue;
			}
			if ( $i + 1 < $len && "'" === $sql[ $i + 1 ] ) {
				$i += 2; // '' is an escaped quote.
				continue;
			}
			return $i;
		}
	}

	/**
	 * Decode the body of a MySQL string literal.
	 *
	 * @param string $raw Literal body.
	 * @return string
	 */
	private static function unescape( $raw ) {
		if ( false === strpos( $raw, '\\' ) && false === strpos( $raw, "''" ) ) {
			return $raw;
		}
		return preg_replace_callback(
			"/\\\\(.)|''/s",
			static function ( $m ) {
				if ( "''" === $m[0] ) {
					return "'";
				}
				$map = array(
					'0' => "\0",
					'b' => "\x08",
					'n' => "\n",
					'r' => "\r",
					't' => "\t",
					'Z' => "\x1a",
					'%' => '\\%', // MySQL keeps the backslash before % and _.
					'_' => '\\_',
				);
				return isset( $map[ $m[1] ] ) ? $map[ $m[1] ] : $m[1];
			},
			$raw
		);
	}
}
