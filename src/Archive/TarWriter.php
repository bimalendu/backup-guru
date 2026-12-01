<?php
/**
 * Streaming, resumable TAR writer with gzip or bzip2 compression.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Archive;

use BackupGuru\Util\ResumableFile;
use BackupGuru\Util\Size;

/**
 * Produces ustar archives (GNU long-name and base-256 size extensions where
 * needed) and compresses them as a sequence of independent gzip/bzip2 members,
 * each covering about 8 MB of tar data.
 *
 * Concatenated members are valid gzip and bzip2 files, so `tar xzf` / `tar xjf`
 * read the result normally. Each request flushes its last partial member, which
 * means no compressor state has to survive between requests.
 */
class TarWriter implements ArchiveWriter {

	const MEMBER_SIZE = 8 * Size::MB; // Tar bytes per compressed member.
	const BZ2_LEVEL   = 9;            // bzip2 block size (x 100 KB); 9 is the bzip2 default.

	/**
	 * Output file.
	 *
	 * @var ResumableFile
	 */
	private $out;

	/**
	 * 'gz' or 'bz2'.
	 *
	 * @var string
	 */
	private $codec;

	/**
	 * Uncompressed bytes waiting to be compressed into a member.
	 *
	 * @var string
	 */
	private $buffer = '';

	/**
	 * Open entry: name, size, written.
	 *
	 * @var array|null
	 */
	private $entry;

	/**
	 * Compression level.
	 *
	 * @var int
	 */
	private $level;

	/**
	 * Constructor.
	 *
	 * @param string $path  Archive path.
	 * @param string $codec 'gz' or 'bz2'.
	 * @param array  $state State from suspend().
	 * @param int    $level Compression level.
	 */
	public function __construct( $path, $codec, array $state = array(), $level = Archive::DEFAULT_LEVEL ) {
		$this->codec = 'bz2' === $codec ? 'bz2' : 'gz';
		$this->level = Archive::clamp_level( $level );
		$this->out   = new ResumableFile( $path, isset( $state['committed'] ) ? $state['committed'] : 0 );
		$this->entry = isset( $state['entry'] ) ? $state['entry'] : null;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $name  Name.
	 * @param int    $size  Size.
	 * @param int    $mtime Mtime.
	 * @throws \LogicException When an entry is already open.
	 */
	public function begin_entry( $name, $size, $mtime ) {
		if ( null !== $this->entry ) {
			throw new \LogicException( 'An entry is already open.' );
		}
		$size = (int) $size;
		if ( strlen( $name ) > TarFormat::NAME_LEN ) {
			$long = $name . "\0";
			$this->push( self::header( '././@LongLink', strlen( $long ), 0, TarFormat::TYPE_GNU_LONGNAME, true ) );
			$this->push( $long . self::padding( strlen( $long ) ) );
			$short = substr( $name, 0, TarFormat::NAME_LEN );
		} else {
			$short = $name;
		}
		$this->push( self::header( $short, $size, (int) $mtime, TarFormat::TYPE_FILE, false ) );
		$this->entry = array(
			'size'    => $size,
			'written' => 0,
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * Data beyond the declared size is dropped (the file grew after it was scanned).
	 *
	 * @param string $data Data.
	 */
	public function write( $data ) {
		$room = $this->entry['size'] - $this->entry['written'];
		if ( strlen( $data ) > $room ) {
			$data = substr( $data, 0, $room );
		}
		if ( '' === $data ) {
			return;
		}
		$this->entry['written'] += strlen( $data );
		$this->push( $data );
	}

	/**
	 * {@inheritDoc}
	 *
	 * If the file shrank after it was scanned, it is zero-padded to its declared size.
	 */
	public function end_entry() {
		$missing = $this->entry['size'] - $this->entry['written'];
		while ( $missing > 0 ) {
			$n = min( $missing, Size::IO_CHUNK );
			$this->push( str_repeat( "\0", $n ) );
			$missing -= $n;
		}
		$this->push( self::padding( $this->entry['size'] ) );
		$this->entry = null;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return bool
	 */
	public function in_entry() {
		return null !== $this->entry;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return int
	 */
	public function entry_written() {
		return null === $this->entry ? 0 : (int) $this->entry['written'];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array
	 */
	public function suspend() {
		$this->flush_member();
		return array(
			'committed' => $this->out->close(),
			'entry'     => $this->entry,
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return int
	 * @throws \LogicException When an entry is still open.
	 */
	public function finalize() {
		if ( null !== $this->entry ) {
			throw new \LogicException( 'Cannot finalize with an open entry.' );
		}
		$this->push( str_repeat( "\0", TarFormat::BLOCK * 2 ) ); // End-of-archive marker: two zero blocks.
		$this->flush_member();
		return $this->out->close();
	}

	/**
	 * Queue raw tar bytes, compressing full members as they fill up.
	 *
	 * @param string $bytes Bytes.
	 */
	private function push( $bytes ) {
		$this->buffer .= $bytes;
		if ( strlen( $this->buffer ) >= self::MEMBER_SIZE ) {
			$this->flush_member();
		}
	}

	/**
	 * Compress the buffered bytes into one member and append it.
	 *
	 * @throws \RuntimeException When compression fails.
	 */
	private function flush_member() {
		if ( '' === $this->buffer ) {
			return;
		}
		if ( 'bz2' === $this->codec ) {
			$member = bzcompress( $this->buffer, self::BZ2_LEVEL );
		} else {
			$member = gzencode( $this->buffer, $this->level );
		}
		if ( ! is_string( $member ) ) {
			throw new \RuntimeException( 'Compression failed.' );
		}
		$this->out->write( $member );
		$this->buffer = '';
	}

	/**
	 * Zero padding to the next block boundary.
	 *
	 * @param int $size Size.
	 * @return string
	 */
	private static function padding( $size ) {
		return str_repeat( "\0", TarFormat::pad_length( $size ) );
	}

	/**
	 * Build a header block.
	 *
	 * @param string $name  Name (max 100 bytes).
	 * @param int    $size  Size.
	 * @param int    $mtime Mtime.
	 * @param string $type  Type flag.
	 * @param bool   $gnu   Use GNU magic (for LongLink headers).
	 * @return string
	 */
	public static function header( $name, $size, $mtime, $type, $gnu ) {
		if ( $size < TarFormat::MAX_OCTAL_SIZE ) {
			$size_field = sprintf( '%011o', $size ) . "\0";
		} else {
			// GNU base-256 encoding for files of 8 GiB or more.
			$size_field = chr( TarFormat::BASE256_FLAG ) . str_repeat( "\0", TarFormat::BASE256_SKIP - 1 ) . pack( 'J', $size );
		}
		// Fields: name, mode, uid, gid, size, mtime, checksum, type, link name,
		// magic+version, user name, group name, dev major, dev minor, prefix, padding.
		$h   = pack(
			'a100a8a8a8a12a12a8a1a100a8a32a32a8a8a155a12',
			$name,
			"0000644\0",
			"0000000\0",
			"0000000\0",
			$size_field,
			sprintf( '%011o', max( 0, $mtime ) ) . "\0",
			'        ', // Checksum placeholder.
			$type,
			'',
			$gnu ? TarFormat::GNU_MAGIC : TarFormat::USTAR_MAGIC . '00',
			'',
			'',
			"0000000\0",
			"0000000\0",
			'',
			''
		);
		$sum = array_sum( unpack( 'C*', $h ) );
		return substr_replace( $h, sprintf( '%06o', $sum ) . "\0 ", TarFormat::CHECKSUM_OFFSET, TarFormat::CHECKSUM_LEN );
	}
}
