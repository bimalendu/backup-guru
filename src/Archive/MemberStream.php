<?php
/**
 * Sequential decompressor for multi-member gzip / bzip2 files.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Archive;

use BackupGuru\Util\Size;

/**
 * Reads the decompressed byte stream of a file written by TarWriter, one member
 * at a time. A position is (compressed offset of the current member, bytes
 * consumed inside it), so reading can resume in a later request by decompressing
 * just one member (at most about 8 MB) instead of the whole archive.
 *
 * Gzip members are decoded incrementally with inflate_add(), which stops at the
 * member's end; inflate_get_read_len() then gives the exact compressed length,
 * so the next member's offset is known without scanning.
 *
 * ext/bz2 has no incremental API, so bzip2 member boundaries are found by
 * scanning for the block magic with strpos(). A false match inside compressed
 * data only makes decoding fail, and then the slice is extended to the next
 * match and decoding is retried.
 */
class MemberStream {

	const SCAN_CHUNK = Size::MB;     // Bytes per scan step for member boundaries.
	const READ_CHUNK = 8 * Size::MB; // Bytes per fread() when loading a member.

	// bzip2 stream layout.
	const BZ2_HEADER      = 'BZh';    // Followed by the block size digit (1-9).
	const BZ2_HEADER_LEN  = 4;        // 'BZh' and the digit.
	const BZ2_BLOCK_MAGIC = '1AY&SY'; // 0x314159265359, starts the first block.
	const BZ2_EOS_MARKER  = '000101110111001001000101001110000101000010010000'; // 0x177245385090 in bits.
	const BZ2_EOS_BITS    = 80;       // End-of-stream marker (48 bits) and stream CRC (32 bits).
	const BZ2_MAX_PAD     = 7;        // Padding bits up to the byte boundary.
	const BZ2_TAIL_BYTES  = 11;       // ceil( ( BZ2_EOS_BITS + BZ2_MAX_PAD ) / 8 ).

	/**
	 * File handle.
	 *
	 * @var resource
	 */
	private $fh;

	/**
	 * 'gz' or 'bz2'.
	 *
	 * @var string
	 */
	private $codec;

	/**
	 * Compressed size of the file.
	 *
	 * @var int
	 */
	private $file_size;

	/**
	 * Compressed offset of the current member.
	 *
	 * @var int
	 */
	private $member_offset;

	/**
	 * Compressed offset of the next member (after decoding the current one).
	 *
	 * @var int
	 */
	private $next_offset = -1;

	/**
	 * Decompressed bytes of the current member.
	 *
	 * @var string|null
	 */
	private $raw = null;

	/**
	 * Read position within $raw.
	 *
	 * @var int
	 */
	private $pos;

	/**
	 * Constructor.
	 *
	 * @param string $path          File path.
	 * @param string $codec         'gz' or 'bz2'.
	 * @param int    $member_offset Member to start at.
	 * @param int    $raw_skip      Bytes already consumed in that member.
	 * @throws \RuntimeException When the file cannot be opened.
	 */
	public function __construct( $path, $codec, $member_offset = 0, $raw_skip = 0 ) {
		$fh = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $fh ) {
			throw new \RuntimeException( sprintf( 'Cannot open %s.', $path ) );
		}
		$this->fh            = $fh;
		$this->codec         = 'bz2' === $codec ? 'bz2' : 'gz';
		$this->file_size     = (int) filesize( $path );
		$this->member_offset = (int) $member_offset;
		$this->pos           = (int) $raw_skip;
	}

	/**
	 * Close the file.
	 */
	public function __destruct() {
		if ( is_resource( $this->fh ) ) {
			fclose( $this->fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
	}

	/**
	 * Read up to $n decompressed bytes; '' at end of file.
	 *
	 * @param int $n Bytes.
	 * @return string
	 */
	public function read( $n ) {
		$out  = '';
		$have = 0;
		while ( $have < $n ) {
			if ( null === $this->raw ) {
				if ( $this->member_offset >= $this->file_size ) {
					break;
				}
				$this->load_member();
			}
			$avail = strlen( $this->raw ) - $this->pos;
			if ( $avail <= 0 ) {
				$this->advance();
				continue;
			}
			$take       = min( $avail, $n - $have );
			$out       .= substr( $this->raw, $this->pos, $take );
			$have      += $take;
			$this->pos += $take;
		}
		return $out;
	}

	/**
	 * Resume position: compressed member offset and bytes consumed within it.
	 *
	 * @return int[]
	 */
	public function position() {
		if ( null !== $this->raw && $this->pos >= strlen( $this->raw ) ) {
			$this->advance();
		}
		return array( $this->member_offset, $this->pos );
	}

	/**
	 * Move to the next member.
	 */
	private function advance() {
		if ( null === $this->raw ) {
			return;
		}
		$this->member_offset = $this->next_offset;
		$this->raw           = null;
		$this->pos           = 0;
	}

	/**
	 * Decode the member at $member_offset.
	 *
	 * @throws \RuntimeException When the data is corrupt.
	 */
	private function load_member() {
		$raw = 'bz2' === $this->codec ? $this->bz2_member( $this->member_offset ) : $this->gz_member( $this->member_offset );
		if ( $this->pos > strlen( $raw ) ) {
			throw new \RuntimeException( 'Resume position is beyond the end of the compressed member.' );
		}
		$this->raw = $raw;
	}

	/**
	 * Inflate one gzip member starting at $start and set next_offset.
	 *
	 * @param int $start Compressed offset.
	 * @return string
	 * @throws \RuntimeException When the data is corrupt or truncated.
	 */
	private function gz_member( $start ) {
		$ctx = inflate_init( ZLIB_ENCODING_GZIP );
		$raw = '';
		fseek( $this->fh, $start );
		while ( ! feof( $this->fh ) ) {
			$chunk = fread( $this->fh, self::SCAN_CHUNK ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			$out = @inflate_add( $ctx, $chunk, ZLIB_SYNC_FLUSH ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $out ) {
				break;
			}
			$raw .= $out;
			if ( ZLIB_STREAM_END === inflate_get_status( $ctx ) ) {
				$this->next_offset = $start + inflate_get_read_len( $ctx );
				return $raw;
			}
		}
		throw new \RuntimeException( sprintf( 'The archive is corrupt or truncated (bad compressed data at byte %d).', $start ) );
	}

	/**
	 * Decode one bzip2 member starting at $start and set next_offset.
	 *
	 * @param int $start Compressed offset.
	 * @return string
	 * @throws \RuntimeException When the data is corrupt or truncated.
	 */
	private function bz2_member( $start ) {
		$from = $start + 1;
		while ( true ) {
			$end   = $this->find_bz2_magic( $from );
			$slice = $this->read_range( $start, $end - $start );
			$raw   = self::bz2_complete( $slice ) ? bzdecompress( $slice ) : false;
			if ( is_string( $raw ) ) {
				$this->next_offset = $end;
				return $raw;
			}
			if ( $end >= $this->file_size ) {
				throw new \RuntimeException( sprintf( 'The archive is corrupt or truncated (bad compressed data at byte %d).', $start ) );
			}
			$from = $end + 1; // False boundary; extend to the next match.
		}
	}

	/**
	 * Whether a bzip2 slice ends with the end-of-stream marker (48-bit 0x177245385090,
	 * then the 32-bit stream CRC, then under 8 padding bits). bzdecompress() returns
	 * partial data instead of an error for truncated input, so this guards both
	 * truncated archives and slices cut at a false boundary.
	 *
	 * @param string $slice Compressed bytes.
	 * @return bool
	 */
	private static function bz2_complete( $slice ) {
		$bits = '';
		foreach ( str_split( substr( $slice, -self::BZ2_TAIL_BYTES ) ) as $c ) {
			$bits .= str_pad( decbin( ord( $c ) ), 8, '0', STR_PAD_LEFT );
		}
		$p = strrpos( $bits, self::BZ2_EOS_MARKER );
		if ( false === $p ) {
			return false;
		}
		$pad = strlen( $bits ) - ( $p + self::BZ2_EOS_BITS );
		return $pad >= 0 && $pad <= self::BZ2_MAX_PAD;
	}

	/**
	 * Offset of the next bzip2 stream header ("BZh" + level + block magic) at or
	 * after $from, or the file size.
	 *
	 * @param int $from Offset.
	 * @return int
	 */
	private function find_bz2_magic( $from ) {
		$overlap = self::BZ2_HEADER_LEN + strlen( self::BZ2_BLOCK_MAGIC ) - 1; // Finds a header split across two reads.
		$offset  = $from;
		while ( $offset < $this->file_size ) {
			$chunk = $this->read_range( $offset, self::SCAN_CHUNK + $overlap );
			if ( '' === $chunk ) {
				break;
			}
			$p = strpos( $chunk, self::BZ2_BLOCK_MAGIC );
			while ( false !== $p ) {
				$header = $p - self::BZ2_HEADER_LEN;
				if ( $header >= 0 && 0 === substr_compare( $chunk, self::BZ2_HEADER, $header, strlen( self::BZ2_HEADER ) ) && $chunk[ $p - 1 ] >= '1' && $chunk[ $p - 1 ] <= '9' ) {
					return $offset + $header;
				}
				$p = strpos( $chunk, self::BZ2_BLOCK_MAGIC, $p + 1 );
			}
			$offset += self::SCAN_CHUNK;
		}
		return $this->file_size;
	}

	/**
	 * Read a byte range.
	 *
	 * @param int $offset Offset.
	 * @param int $length Length.
	 * @return string
	 */
	private function read_range( $offset, $length ) {
		if ( $length <= 0 ) {
			return '';
		}
		fseek( $this->fh, $offset );
		$data = '';
		$have = 0;
		while ( $have < $length && ! feof( $this->fh ) ) {
			$chunk = fread( $this->fh, min( self::READ_CHUNK, $length - $have ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			$data .= $chunk;
			$have += strlen( $chunk );
		}
		return $data;
	}
}
