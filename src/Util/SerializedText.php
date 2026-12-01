<?php
/**
 * Edit the strings inside PHP serialized data without unserializing it.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Util;

/**
 * Walks the serialize() format token by token and rewrites each string's
 * "s:<length>:" to match its new content. Objects are never instantiated, so
 * restored data cannot trigger PHP object injection.
 */
class SerializedText {

	const MAX_DEPTH = 512; // Deeper nesting is treated as invalid rather than risking the stack.

	/**
	 * Pattern for the body of each scalar token type ("i:<body>;").
	 */
	const SCALAR = array(
		'b' => '/^[01]$/',
		'i' => '/^-?\d+$/',
		'd' => '/^(-?INF|NAN|-?\d+(\.\d+)?([eE][+-]?\d+)?)$/',
		'r' => '/^\d+$/',
		'R' => '/^\d+$/',
	);

	/**
	 * Apply $callback to every string value (not to array keys or property names).
	 *
	 * @param string   $value Serialized data.
	 * @param callable $callback    string => string.
	 * @return string|null The re-serialized data, or null if $value is not valid serialized data.
	 */
	public static function map( $value, callable $callback ) {
		$value = (string) $value;
		$pos   = 0;
		$out   = '';
		if ( ! self::value( $value, $pos, $callback, $out, 0 ) || strlen( $value ) !== $pos ) {
			return null;
		}
		return $out;
	}

	/**
	 * Parse one value at $pos and append its (rewritten) form to $out.
	 *
	 * @param string        $s     Serialized data.
	 * @param int           $pos   Position (advanced past the value).
	 * @param callable|null $callback    Applied to string values; null copies them.
	 * @param string        $out   Output (appended to).
	 * @param int           $depth Nesting depth.
	 * @return bool False if the data is invalid.
	 */
	private static function value( $s, &$pos, $callback, &$out, $depth ) {
		if ( $depth > self::MAX_DEPTH || ! isset( $s[ $pos + 1 ] ) ) {
			return false;
		}
		$type = $s[ $pos ];
		if ( 'N' === $type ) {
			if ( ';' !== $s[ $pos + 1 ] ) {
				return false;
			}
			$out .= 'N;';
			$pos += 2;
			return true;
		}
		if ( ':' !== $s[ $pos + 1 ] ) {
			return false;
		}
		switch ( $type ) {
			case 'b':
			case 'i':
			case 'd':
			case 'r':
			case 'R':
				return self::scalar( $s, $pos, $out );
			case 's':
			case 'E':
				$pos += 2;
				$str  = self::quoted( $s, $pos, ';' );
				if ( null === $str ) {
					return false;
				}
				if ( 's' === $type && null !== $callback ) {
					$str = (string) $callback( $str );
				}
				$out .= $type . ':' . strlen( $str ) . ':"' . $str . '";';
				return true;
			case 'a':
				$pos += 2;
				$out .= 'a:';
				return self::members( $s, $pos, $callback, $out, $depth );
			case 'O':
				$pos  += 2;
				$class = self::quoted( $s, $pos, ':' );
				if ( null === $class ) {
					return false;
				}
				$out .= 'O:' . strlen( $class ) . ':"' . $class . '":';
				return self::members( $s, $pos, $callback, $out, $depth );
			case 'C':
				return self::custom( $s, $pos, $out );
		}
		return false;
	}

	/**
	 * Copy a scalar token ("i:5;", "d:0.5;", "b:1;", "r:2;").
	 *
	 * @param string $s   Serialized data.
	 * @param int    $pos Position of the type letter (advanced).
	 * @param string $out Output (appended to).
	 * @return bool
	 */
	private static function scalar( $s, &$pos, &$out ) {
		$end = strpos( $s, ';', $pos );
		if ( false === $end || ! preg_match( self::SCALAR[ $s[ $pos ] ], substr( $s, $pos + 2, $end - $pos - 2 ) ) ) {
			return false;
		}
		$out .= substr( $s, $pos, $end - $pos + 1 );
		$pos  = $end + 1;
		return true;
	}

	/**
	 * Read `<length>:"<bytes>"` followed by $after.
	 *
	 * @param string $s     Serialized data.
	 * @param int    $pos   Position of the length (advanced past $after).
	 * @param string $after Character expected after the closing quote.
	 * @return string|null The bytes, or null if invalid.
	 */
	private static function quoted( $s, &$pos, $after ) {
		$len = self::number( $s, $pos );
		if ( null === $len || ! isset( $s[ $pos + $len + 2 ] ) || '"' !== $s[ $pos ] || '"' !== $s[ $pos + $len + 1 ] || $after !== $s[ $pos + $len + 2 ] ) {
			return null;
		}
		$str  = substr( $s, $pos + 1, $len );
		$pos += $len + 3;
		return $str;
	}

	/**
	 * Read `<count>:{ key value ... }` of an array or object.
	 *
	 * @param string        $s     Serialized data.
	 * @param int           $pos   Position of the count (advanced past "}").
	 * @param callable|null $callback    Applied to string values.
	 * @param string        $out   Output (appended to).
	 * @param int           $depth Nesting depth.
	 * @return bool
	 */
	private static function members( $s, &$pos, $callback, &$out, $depth ) {
		$count = self::number( $s, $pos );
		if ( null === $count || ! isset( $s[ $pos ] ) || '{' !== $s[ $pos ] ) {
			return false;
		}
		++$pos;
		$out .= $count . ':{';
		for ( $i = 0; $i < $count; $i++ ) {
			// Keys are copied as they are: rewriting them could merge two entries.
			if ( ! self::value( $s, $pos, null, $out, $depth + 1 ) || ! self::value( $s, $pos, $callback, $out, $depth + 1 ) ) {
				return false;
			}
		}
		if ( ! isset( $s[ $pos ] ) || '}' !== $s[ $pos ] ) {
			return false;
		}
		++$pos;
		$out .= '}';
		return true;
	}

	/**
	 * Copy a Serializable object (`C:<len>:"<class>":<len>:{<payload>}`). Its
	 * payload has a class-specific format, so it is left unchanged.
	 *
	 * @param string $s   Serialized data.
	 * @param int    $pos Position of "C" (advanced).
	 * @param string $out Output (appended to).
	 * @return bool
	 */
	private static function custom( $s, &$pos, &$out ) {
		$start = $pos;
		$pos  += 2;
		if ( null === self::quoted( $s, $pos, ':' ) ) {
			return false;
		}
		$len = self::number( $s, $pos );
		if ( null === $len || ! isset( $s[ $pos + $len + 1 ] ) || '{' !== $s[ $pos ] || '}' !== $s[ $pos + $len + 1 ] ) {
			return false;
		}
		$pos += $len + 2;
		$out .= substr( $s, $start, $pos - $start );
		return true;
	}

	/**
	 * Read a non-negative integer terminated by ":".
	 *
	 * @param string $s   Serialized data.
	 * @param int    $pos Position (advanced past ":").
	 * @return int|null
	 */
	private static function number( $s, &$pos ) {
		$end = strpos( $s, ':', $pos );
		if ( false === $end || $end === $pos ) {
			return null;
		}
		$digits = substr( $s, $pos, $end - $pos );
		if ( ! ctype_digit( $digits ) ) {
			return null;
		}
		$pos = $end + 1;
		return (int) $digits;
	}
}
