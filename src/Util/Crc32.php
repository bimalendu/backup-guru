<?php
/**
 * CRC-32 helpers.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Util;

/**
 * Port of zlib's crc32_combine() (the 1.2.12+ algorithm: multiplication modulo
 * the CRC polynomial with a table of x^(2^n), O(log n) instead of the older
 * GF(2) matrix squaring). It lets a ZIP entry's CRC be computed chunk by chunk
 * across separate HTTP requests: hash contexts cannot be persisted, but CRC
 * values can be combined. Requires 64-bit PHP integers.
 */
class Crc32 {

	const POLY = 0xedb88320; // CRC-32 polynomial, bit-reflected.
	const MASK = 0xFFFFFFFF;
	const X0   = 0x80000000; // x^0 (= 1) in reflected representation.
	const X1   = 0x40000000; // x^1.
	const BITS = 32;

	const BYTE_SHIFT       = 3; // log2(8): x2nmodp() counts bits, lengths are in bytes.
	const GZIP_TRAILER_LEN = 8; // CRC-32 then input size, both 32-bit little-endian.

	/**
	 * Table of x^(2^n) mod p(x), n = 0..31.
	 *
	 * @var int[]|null
	 */
	private static $x2n = null;

	/**
	 * CRC-32 of a string. zlib's crc32 (SIMD / hardware CRC where available) is
	 * reached through gzencode() at level 0 (stored blocks, so no compression
	 * work) and read from the gzip trailer. On builds where PHP's own crc32() is
	 * not accelerated this is many times faster; it is never meaningfully slower.
	 *
	 * @param string $data Data.
	 * @return int
	 */
	public static function of( $data ) {
		if ( '' === $data ) {
			return 0;
		}
		$gz = gzencode( $data, 0 );
		if ( is_string( $gz ) ) {
			return unpack( 'V', substr( $gz, -self::GZIP_TRAILER_LEN, 4 ) )[1];
		}
		return crc32( $data );
	}

	/**
	 * Combine crc1 (of A) and crc2 (of B, length len2) into the CRC of A.B.
	 *
	 * @param int $crc1 CRC of first block.
	 * @param int $crc2 CRC of second block.
	 * @param int $len2 Length of second block in bytes.
	 * @return int
	 */
	public static function combine( $crc1, $crc2, $len2 ) {
		if ( $len2 <= 0 ) {
			return $crc1 & self::MASK;
		}
		return ( self::multmodp( self::x2nmodp( (int) $len2, self::BYTE_SHIFT ), $crc1 & self::MASK ) ^ $crc2 ) & self::MASK;
	}

	/**
	 * Multiply a(x) by b(x) modulo p(x) (bit-reflected).
	 *
	 * @param int $a Polynomial.
	 * @param int $b Polynomial.
	 * @return int
	 */
	private static function multmodp( $a, $b ) {
		$m = self::X0;
		$p = 0;
		while ( true ) {
			if ( $a & $m ) {
				$p ^= $b;
				if ( 0 === ( $a & ( $m - 1 ) ) ) {
					break;
				}
			}
			$m >>= 1;
			$b   = ( $b & 1 ) ? ( ( $b >> 1 ) ^ self::POLY ) : ( $b >> 1 );
		}
		return $p;
	}

	/**
	 * Compute x^(n * 2^k) mod p(x).
	 *
	 * @param int $n Count.
	 * @param int $k Power-of-two shift (BYTE_SHIFT = bytes to bits).
	 * @return int
	 */
	private static function x2nmodp( $n, $k ) {
		if ( null === self::$x2n ) {
			$p         = self::X1;
			self::$x2n = array( $p );
			for ( $i = 1; $i < self::BITS; $i++ ) {
				$p           = self::multmodp( $p, $p );
				self::$x2n[] = $p;
			}
		}
		$p = self::X0;
		while ( $n ) {
			if ( $n & 1 ) {
				$p = self::multmodp( self::$x2n[ $k % self::BITS ], $p );
			}
			$n >>= 1;
			++$k;
		}
		return $p;
	}
}
