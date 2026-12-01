<?php
/**
 * Streaming, resumable ZIP writer with ZIP64 support.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Archive;

use BackupGuru\Util\Crc32;
use BackupGuru\Util\ResumableFile;

/**
 * Writes a standard ZIP without ZipArchive. ZipArchive rewrites the whole archive
 * on every close(), which is O(n²) for big multi-request backups. This writer only
 * appends:
 *  - every entry uses a data descriptor (bit 3), so sizes and CRC are not needed up front;
 *  - deflate output is FULL_FLUSHed at the end of each request, and a fresh raw
 *    deflate context continues in the next request. Concatenated full-flushed
 *    block sequences ending with a final block form a valid deflate stream;
 *  - CRC-32 is computed per chunk with zlib (Crc32::of) and chained with
 *    crc32_combine, so it carries across requests without a hash context;
 *  - central directory records go to a side file (archive.cd), which is appended
 *    on finalize together with ZIP64 end records when needed.
 */
class ZipWriter implements ArchiveWriter {

	// Compression methods.
	const STORE   = 0;
	const DEFLATE = 8;

	// Record signatures.
	const SIG_LOCAL         = 0x04034b50;
	const SIG_DESCRIPTOR    = 0x08074b50;
	const SIG_CENTRAL       = 0x02014b50;
	const SIG_ZIP64_END     = 0x06064b50;
	const SIG_ZIP64_LOCATOR = 0x07064b50;
	const SIG_END           = 0x06054b50;

	// Version needed to extract (spec version x 10), and "made by" (high byte: host OS).
	const VERSION_DEFAULT = 20;
	const VERSION_ZIP64   = 45;
	const MADE_BY         = ( 3 << 8 ) | self::VERSION_ZIP64; // Unix, spec 4.5.

	// General purpose flags.
	const FLAG_DESCRIPTOR = 0x0008; // Sizes and CRC follow the data.
	const FLAG_UTF8       = 0x0800; // Name is UTF-8.

	const ZIP64_EXTRA_ID = 0x0001;
	const ZIP64_END_SIZE = 44;         // ZIP64 end record size, excluding the signature and this field.
	const MAX_32         = 0xFFFFFFFF; // Sizes and offsets at or above this need ZIP64.
	const MAX_16         = 0xFFFF;     // Entry counts at or above this need ZIP64.
	const UNIX_FILE_MODE = 0100644;    // Regular file, rw-r--r-- (high word of the external attributes).
	const DOS_EPOCH      = 315532800;  // 1980-01-01: earliest MS-DOS date.
	const DOS_EPOCH_YEAR = 1980;

	/**
	 * Extensions that are already compressed and are stored as-is.
	 */
	const STORED_EXTENSIONS = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'mp4', 'm4v', 'mov', 'webm', 'mkv', 'avi', 'mp3', 'm4a', 'ogg', 'oga', 'ogv', 'flac', 'aac', 'opus', 'zip', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar', 'zst', 'woff', 'woff2', 'jar' );

	/**
	 * Archive path.
	 *
	 * @var string
	 */
	private $path;

	/**
	 * Archive file.
	 *
	 * @var ResumableFile
	 */
	private $out;

	/**
	 * Central directory side file.
	 *
	 * @var ResumableFile
	 */
	private $cd;

	/**
	 * Number of finished entries.
	 *
	 * @var int
	 */
	private $count;

	/**
	 * Open entry state, or null.
	 *
	 * @var array|null
	 */
	private $entry;

	/**
	 * Deflate context for the current request.
	 *
	 * @var resource|\DeflateContext|null
	 */
	private $deflate = null;

	/**
	 * Last chunk not yet handed to deflate. deflate_add() ignores flush modes
	 * when given empty input, so the final chunk of a request is held back and
	 * passed together with ZLIB_FULL_FLUSH / ZLIB_FINISH.
	 *
	 * @var string|null
	 */
	private $pending = null;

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
	 * @param array  $state State from suspend(), or array() for a new archive.
	 * @param int    $level Deflate level (1-9).
	 */
	public function __construct( $path, array $state = array(), $level = Archive::DEFAULT_LEVEL ) {
		$this->path  = $path;
		$this->level = Archive::clamp_level( $level );
		$this->out   = new ResumableFile( $path, isset( $state['committed'] ) ? $state['committed'] : 0 );
		$this->cd    = new ResumableFile( $path . '.cd', isset( $state['cd_committed'] ) ? $state['cd_committed'] : 0 );
		$this->count = isset( $state['count'] ) ? (int) $state['count'] : 0;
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
		$ext    = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		$method = ( 0 === (int) $size || in_array( $ext, self::STORED_EXTENSIONS, true ) ) ? self::STORE : self::DEFLATE;
		$flags  = self::FLAG_DESCRIPTOR;
		if ( preg_match( '//u', $name ) && preg_match( '/[^\x20-\x7e]/', $name ) ) {
			$flags |= self::FLAG_UTF8;
		}
		list( $time, $date ) = self::dos_time( $mtime );

		$this->entry = array(
			'name'   => $name,
			'offset' => $this->out->length(),
			'method' => $method,
			'flags'  => $flags,
			'time'   => $time,
			'date'   => $date,
			'crc'    => 0,
			'crc_n'  => 0, // Bytes already folded into crc.
			'usize'  => 0,
			'csize'  => 0,
		);

		$this->out->write(
			// CRC and sizes are 0 here: they follow in the data descriptor.
			pack( 'VvvvvvVVVvv', self::SIG_LOCAL, self::VERSION_DEFAULT, $flags, $method, $time, $date, 0, 0, 0, strlen( $name ), 0 ) . $name
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $data Data.
	 */
	public function write( $data ) {
		$len = strlen( $data );
		if ( 0 === $len ) {
			return;
		}
		// Running CRC: the first chunk's CRC is used as-is; later chunks (large files,
		// or entries continued from an earlier request) are combined in.
		$part                  = Crc32::of( $data );
		$first                 = isset( $this->entry['crc_n'] ) && 0 === (int) $this->entry['crc_n'];
		$this->entry['crc']    = $first ? $part : Crc32::combine( (int) $this->entry['crc'], $part, $len );
		$this->entry['crc_n']  = ( isset( $this->entry['crc_n'] ) ? (int) $this->entry['crc_n'] : 0 ) + $len;
		$this->entry['usize'] += $len;

		if ( self::DEFLATE === $this->entry['method'] ) {
			if ( null !== $this->pending ) {
				$this->emit( deflate_add( $this->deflate_context(), $this->pending, ZLIB_NO_FLUSH ) );
			}
			$this->pending = $data;
		} else {
			$this->emit( $data );
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function end_entry() {
		if ( self::DEFLATE === $this->entry['method'] ) {
			$this->emit( deflate_add( $this->deflate_context(), (string) $this->pending, ZLIB_FINISH ) );
			$this->pending = null;
			$this->deflate = null;
		}
		$e     = $this->entry;
		$zip64 = $e['usize'] >= self::MAX_32 || $e['csize'] >= self::MAX_32;
		if ( $zip64 ) {
			$this->out->write( pack( 'VVPP', self::SIG_DESCRIPTOR, $e['crc'], $e['csize'], $e['usize'] ) );
		} else {
			$this->out->write( pack( 'VVVV', self::SIG_DESCRIPTOR, $e['crc'], $e['csize'], $e['usize'] ) );
		}

		$extra = '';
		$usize = $e['usize'];
		$csize = $e['csize'];
		$off   = $e['offset'];
		if ( $usize >= self::MAX_32 ) {
			$extra .= pack( 'P', $usize );
			$usize  = self::MAX_32;
		}
		if ( $csize >= self::MAX_32 ) {
			$extra .= pack( 'P', $csize );
			$csize  = self::MAX_32;
		}
		if ( $off >= self::MAX_32 ) {
			$extra .= pack( 'P', $off );
			$off    = self::MAX_32;
		}
		$needed = self::VERSION_DEFAULT;
		if ( '' !== $extra ) {
			$extra  = pack( 'vv', self::ZIP64_EXTRA_ID, strlen( $extra ) ) . $extra;
			$needed = self::VERSION_ZIP64;
		}
		$this->cd->write(
			pack(
				'VvvvvvvVVVvvvvvVV',
				self::SIG_CENTRAL,
				self::MADE_BY,
				$needed,
				$e['flags'],
				$e['method'],
				$e['time'],
				$e['date'],
				$e['crc'],
				$csize,
				$usize,
				strlen( $e['name'] ),
				strlen( $extra ),
				0, // Comment length.
				0, // Disk number.
				0, // Internal attributes.
				self::UNIX_FILE_MODE << 16,
				$off
			) . $e['name'] . $extra
		);
		++$this->count;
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
		return null === $this->entry ? 0 : (int) $this->entry['usize'];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array
	 */
	public function suspend() {
		if ( null !== $this->entry && null !== $this->pending ) {
			$this->emit( deflate_add( $this->deflate_context(), $this->pending, ZLIB_FULL_FLUSH ) );
			$this->pending = null;
			$this->deflate = null;
		}
		return array(
			'committed'    => $this->out->close(),
			'cd_committed' => $this->cd->close(),
			'count'        => $this->count,
			'entry'        => $this->entry,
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
		$cd_size = $this->cd->close();
		$cd_off  = $this->out->length();

		// Append the central directory.
		$this->out->append_from( $this->path . '.cd', $cd_size );
		unlink( $this->path . '.cd' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink

		$zip64 = $this->count >= self::MAX_16 || $cd_size >= self::MAX_32 || $cd_off >= self::MAX_32;
		if ( $zip64 ) {
			$eocd64_off = $this->out->length();
			// Single disk: disk numbers 0, total disks 1.
			$this->out->write( pack( 'VPvvVVPPPP', self::SIG_ZIP64_END, self::ZIP64_END_SIZE, self::MADE_BY, self::VERSION_ZIP64, 0, 0, $this->count, $this->count, $cd_size, $cd_off ) );
			$this->out->write( pack( 'VVPV', self::SIG_ZIP64_LOCATOR, 0, $eocd64_off, 1 ) );
		}
		$this->out->write(
			pack(
				'VvvvvVVv',
				self::SIG_END,
				0, // Disk number.
				0, // Disk with the central directory.
				min( $this->count, self::MAX_16 ),
				min( $this->count, self::MAX_16 ),
				min( $cd_size, self::MAX_32 ),
				min( $cd_off, self::MAX_32 ),
				0 // Comment length.
			)
		);
		return $this->out->close();
	}

	/**
	 * Write compressed bytes for the current entry.
	 *
	 * @param string $bytes Bytes.
	 */
	private function emit( $bytes ) {
		if ( '' !== $bytes && false !== $bytes ) {
			$this->entry['csize'] += strlen( $bytes );
			$this->out->write( $bytes );
		}
	}

	/**
	 * Lazily create this request's raw deflate context.
	 *
	 * @return resource|\DeflateContext
	 */
	private function deflate_context() {
		if ( null === $this->deflate ) {
			$this->deflate = deflate_init( ZLIB_ENCODING_RAW, array( 'level' => $this->level ) );
		}
		return $this->deflate;
	}

	/**
	 * Unix timestamp to MS-DOS time/date words.
	 *
	 * @param int $mtime Timestamp.
	 * @return int[]
	 */
	private static function dos_time( $mtime ) {
		$d = getdate( max( self::DOS_EPOCH, (int) $mtime ) );
		// Bit fields: time = hhhhhmmmmmmsssss (2-second units), date = yyyyyyymmmmddddd.
		return array(
			( $d['hours'] << 11 ) | ( $d['minutes'] << 5 ) | ( $d['seconds'] >> 1 ),
			( ( $d['year'] - self::DOS_EPOCH_YEAR ) << 9 ) | ( $d['mon'] << 5 ) | $d['mday'],
		);
	}
}
