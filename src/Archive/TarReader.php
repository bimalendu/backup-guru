<?php
/**
 * Resumable reader for compressed tar archives.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Archive;

use BackupGuru\Util\Size;

/**
 * Reads ustar/GNU tar data (including GNU long names, base-256 sizes and pax
 * path headers) from a MemberStream.
 */
class TarReader implements ArchiveReader {

	/**
	 * Decompressed stream.
	 *
	 * @var MemberStream
	 */
	private $stream;

	/**
	 * Current entry: name, size, type, offset (data consumed), pad.
	 *
	 * @var array|null
	 */
	private $entry;

	/**
	 * Whether the end-of-archive marker was reached.
	 *
	 * @var bool
	 */
	private $eof = false;

	/**
	 * Constructor.
	 *
	 * @param string $path  Archive path.
	 * @param string $codec 'gz' or 'bz2'.
	 * @param array  $state State from state().
	 */
	public function __construct( $path, $codec, array $state = array() ) {
		$this->stream = new MemberStream(
			$path,
			$codec,
			isset( $state['member'] ) ? $state['member'] : 0,
			isset( $state['skip'] ) ? $state['skip'] : 0
		);
		$this->entry  = isset( $state['entry'] ) ? $state['entry'] : null;
		$this->eof    = ! empty( $state['eof'] );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array|null
	 * @throws \RuntimeException On a corrupt header.
	 */
	public function next_entry() {
		if ( null !== $this->entry ) {
			$this->skip_rest();
		}
		$long_name = null;
		while ( ! $this->eof ) {
			$block = $this->stream->read( TarFormat::BLOCK );
			if ( strlen( $block ) < TarFormat::BLOCK || ( "\0" === $block[0] && '' === trim( $block, "\0" ) ) ) {
				$this->eof = true;
				return null;
			}
			$h = self::parse_header( $block );
			if ( TarFormat::TYPE_GNU_LONGNAME === $h['type'] || TarFormat::TYPE_PAX === $h['type'] ) {
				$data = $this->read_exact( $h['size'] );
				$this->read_exact( self::pad( $h['size'] ) );
				if ( TarFormat::TYPE_GNU_LONGNAME === $h['type'] ) {
					$long_name = rtrim( $data, "\0" );
				} elseif ( preg_match( '/(?:^|\n)\d+ path=([^\n]*)\n/', $data, $m ) ) {
					$long_name = $m[1];
				}
				continue;
			}
			if ( TarFormat::TYPE_PAX_GLOBAL === $h['type'] || TarFormat::TYPE_GNU_LONGLINK === $h['type'] ) {
				$this->read_exact( $h['size'] + self::pad( $h['size'] ) );
				continue;
			}
			$name = null !== $long_name ? $long_name : $h['name'];
			if ( TarFormat::TYPE_DIR === $h['type'] ) {
				$type = 'dir';
			} elseif ( in_array( $h['type'], array( TarFormat::TYPE_FILE, TarFormat::TYPE_FILE_OLD, TarFormat::TYPE_CONTIGUOUS ), true ) ) {
				$type = 'file';
			} else {
				$type = 'other';
			}
			$this->entry = array(
				'name'   => $name,
				'size'   => 'file' === $type ? $h['size'] : 0,
				'type'   => $type,
				'offset' => 0,
				'pad'    => self::pad( 'file' === $type ? $h['size'] : 0 ),
			);
			if ( 'file' !== $type && $h['size'] > 0 ) {
				$this->read_exact( $h['size'] + self::pad( $h['size'] ) );
			}
			return $this->entry;
		}
		return null;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array|null
	 */
	public function current() {
		return $this->entry;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $n Bytes.
	 * @return string
	 * @throws \RuntimeException When the archive is truncated.
	 */
	public function read( $n ) {
		if ( null === $this->entry ) {
			return '';
		}
		$left = $this->entry['size'] - $this->entry['offset'];
		if ( $left <= 0 ) {
			return '';
		}
		$data = $this->stream->read( min( $n, $left ) );
		if ( '' === $data ) {
			throw new \RuntimeException( 'Unexpected end of archive.' );
		}
		$this->entry['offset'] += strlen( $data );
		return $data;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array
	 */
	public function state() {
		list( $member, $skip ) = $this->stream->position();
		return array(
			'member' => $member,
			'skip'   => $skip,
			'entry'  => $this->entry,
			'eof'    => $this->eof,
		);
	}

	/**
	 * Skip the remaining data and padding of the current entry.
	 */
	private function skip_rest() {
		$left = $this->entry['size'] - $this->entry['offset'] + $this->entry['pad'];
		while ( $left > 0 ) {
			$chunk = $this->stream->read( min( $left, Size::IO_CHUNK ) );
			if ( '' === $chunk ) {
				break;
			}
			$left -= strlen( $chunk );
		}
		$this->entry = null;
	}

	/**
	 * Read exactly $n bytes.
	 *
	 * @param int $n Bytes.
	 * @return string
	 * @throws \RuntimeException When the archive is truncated.
	 */
	private function read_exact( $n ) {
		if ( $n <= 0 ) {
			return '';
		}
		$data = $this->stream->read( $n );
		if ( strlen( $data ) !== $n ) {
			throw new \RuntimeException( 'Unexpected end of archive.' );
		}
		return $data;
	}

	/**
	 * Padding after $size bytes of data.
	 *
	 * @param int $size Size.
	 * @return int
	 */
	private static function pad( $size ) {
		return TarFormat::pad_length( $size );
	}

	/**
	 * Parse a header block.
	 *
	 * @param string $block One header block.
	 * @return array
	 * @throws \RuntimeException On checksum mismatch.
	 */
	private static function parse_header( $block ) {
		$stored = octdec( trim( substr( $block, TarFormat::CHECKSUM_OFFSET, TarFormat::CHECKSUM_LEN ), " \0" ) );
		// The checksum is computed with its own field set to spaces.
		$blank = substr_replace( $block, str_repeat( ' ', TarFormat::CHECKSUM_LEN ), TarFormat::CHECKSUM_OFFSET, TarFormat::CHECKSUM_LEN );
		if ( array_sum( unpack( 'C*', $blank ) ) !== (int) $stored ) {
			throw new \RuntimeException( 'Corrupt tar header (checksum mismatch).' );
		}

		$size_field = substr( $block, TarFormat::SIZE_OFFSET, TarFormat::SIZE_LEN );
		if ( ord( $size_field[0] ) & TarFormat::BASE256_FLAG ) {
			$size = 0;
			for ( $i = TarFormat::BASE256_SKIP; $i < TarFormat::SIZE_LEN; $i++ ) {
				$size = ( $size << 8 ) | ord( $size_field[ $i ] );
			}
		} else {
			$size = (int) octdec( trim( $size_field, " \0" ) );
		}
		$name = rtrim( substr( $block, 0, TarFormat::NAME_LEN ), "\0" );
		// POSIX ustar stores long paths as prefix + name; GNU tar uses that area for other fields.
		if ( TarFormat::USTAR_MAGIC === substr( $block, TarFormat::MAGIC_OFFSET, strlen( TarFormat::USTAR_MAGIC ) ) ) {
			$prefix = rtrim( substr( $block, TarFormat::PREFIX_OFFSET, TarFormat::PREFIX_LEN ), "\0" );
			if ( '' !== $prefix ) {
				$name = $prefix . '/' . $name;
			}
		}
		return array(
			'name' => $name,
			'size' => $size,
			'type' => $block[ TarFormat::TYPE_OFFSET ],
		);
	}
}
