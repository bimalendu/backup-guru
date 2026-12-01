<?php
/**
 * Append-only file handle that can resume after an interrupted request.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Util;

/**
 * Every resumable writer persists "bytes committed so far". On resume the file is
 * truncated back to that length, discarding anything written by a request that
 * died before it could save its state. This keeps every output file consistent
 * with the job cursor.
 *
 * Small writes (headers, descriptors, short files) are coalesced in a 1 MB
 * buffer, so a ZIP of many small files costs a few large write() syscalls
 * instead of several per entry. The committed length returned by close()
 * always includes the flushed buffer.
 */
class ResumableFile {

	const BUFFER = Size::MB; // Bytes collected before each fwrite().

	/**
	 * Bytes not yet written to the handle.
	 *
	 * @var string
	 */
	private $buffer = '';

	/**
	 * Handle.
	 *
	 * @var resource
	 */
	private $fh;

	/**
	 * Current length in bytes.
	 *
	 * @var int
	 */
	private $length;

	/**
	 * Open (creating if needed) and truncate to the committed length.
	 *
	 * @param string $path      File path.
	 * @param int    $committed Committed length (0 for a fresh file).
	 * @throws \RuntimeException On I/O failure.
	 */
	public function __construct( $path, $committed = 0 ) {
		$fh = fopen( $path, 'c+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $fh ) {
			throw new \RuntimeException( sprintf( 'Cannot open %s for writing.', $path ) );
		}
		if ( ! ftruncate( $fh, (int) $committed ) || 0 !== fseek( $fh, 0, SEEK_END ) ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			throw new \RuntimeException( sprintf( 'Cannot truncate %s.', $path ) );
		}
		$this->fh     = $fh;
		$this->length = (int) $committed;
	}

	/**
	 * Append bytes.
	 *
	 * @param string $data Data.
	 * @throws \RuntimeException On short write (e.g. disk full).
	 */
	public function write( $data ) {
		$len = strlen( $data );
		if ( 0 === $len ) {
			return;
		}
		$this->length += $len;
		if ( $len >= self::BUFFER && '' === $this->buffer ) {
			$this->put( $data ); // Large chunk: write straight through, no copy.
			return;
		}
		$this->buffer .= $data;
		if ( strlen( $this->buffer ) >= self::BUFFER ) {
			$this->flush_buffer();
		}
	}

	/**
	 * Write the buffer to the handle.
	 */
	private function flush_buffer() {
		if ( '' !== $this->buffer ) {
			$this->put( $this->buffer );
			$this->buffer = '';
		}
	}

	/**
	 * Write bytes to the handle.
	 *
	 * @param string $data Data.
	 * @throws \RuntimeException On short write (e.g. disk full).
	 */
	private function put( $data ) {
		$written = fwrite( $this->fh, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		if ( strlen( $data ) !== $written ) {
			throw new \RuntimeException( 'Write failed. The disk may be full.' );
		}
	}

	/**
	 * Append the first $length bytes of another file (kernel-side copy).
	 *
	 * @param string $path   Source file.
	 * @param int    $length Bytes to copy.
	 * @throws \RuntimeException On short copy.
	 */
	public function append_from( $path, $length ) {
		$length = (int) $length;
		if ( $length <= 0 ) {
			return;
		}
		$this->flush_buffer();
		$in = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $in ) {
			throw new \RuntimeException( sprintf( 'Cannot read %s.', $path ) );
		}
		$copied = stream_copy_to_stream( $in, $this->fh, $length );
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( $copied !== $length ) {
			throw new \RuntimeException( 'Write failed. The disk may be full.' );
		}
		$this->length += $length;
	}

	/**
	 * Current length.
	 *
	 * @return int
	 */
	public function length() {
		return $this->length;
	}

	/**
	 * Flush and close; returns the committed length.
	 *
	 * @return int
	 */
	public function close() {
		if ( is_resource( $this->fh ) ) {
			$this->flush_buffer();
			fflush( $this->fh );
			fclose( $this->fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		return $this->length;
	}
}
