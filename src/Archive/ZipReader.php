<?php
/**
 * Resumable ZIP reader backed by ZipArchive.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Archive;

use BackupGuru\Util\Size;

/**
 * Walks entries by index. Resuming mid-entry re-opens the entry stream and
 * discards the bytes already extracted.
 */
class ZipReader implements ArchiveReader {

	/**
	 * Archive.
	 *
	 * @var \ZipArchive
	 */
	private $zip;

	/**
	 * Index of the current entry (-1 before the first).
	 *
	 * @var int
	 */
	private $index;

	/**
	 * Current entry.
	 *
	 * @var array|null
	 */
	private $entry;

	/**
	 * Open entry stream.
	 *
	 * @var resource|null
	 */
	private $stream = null;

	/**
	 * Constructor.
	 *
	 * @param string $path  Archive path.
	 * @param array  $state State from state().
	 * @throws \RuntimeException When the archive cannot be opened.
	 */
	public function __construct( $path, array $state = array() ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			throw new \RuntimeException( 'Reading ZIP archives needs the PHP zip extension.' );
		}
		$this->zip = new \ZipArchive();
		$result    = $this->zip->open( $path, \ZipArchive::RDONLY );
		if ( true !== $result ) {
			throw new \RuntimeException( sprintf( 'Cannot open ZIP archive (error %d).', (int) $result ) );
		}
		$this->index = isset( $state['index'] ) ? (int) $state['index'] : -1;
		$this->entry = isset( $state['entry'] ) ? $state['entry'] : null;
	}

	/**
	 * Close the archive.
	 */
	public function __destruct() {
		if ( is_resource( $this->stream ) ) {
			fclose( $this->stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		$this->zip->close();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array|null
	 */
	public function next_entry() {
		$this->close_stream();
		++$this->index;
		if ( $this->index >= $this->zip->numFiles ) {
			$this->entry = null;
			return null;
		}
		$stat = $this->zip->statIndex( $this->index );
		$name = $stat['name'];
		$dir  = '/' === substr( $name, -1 );

		$this->entry = array(
			'name'   => $dir ? rtrim( $name, '/' ) : $name,
			'size'   => $dir ? 0 : (int) $stat['size'],
			'type'   => $dir ? 'dir' : 'file',
			'offset' => 0,
		);
		return $this->entry;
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
	 * @throws \RuntimeException When the entry cannot be read.
	 */
	public function read( $n ) {
		if ( null === $this->entry || $this->entry['offset'] >= $this->entry['size'] ) {
			return '';
		}
		if ( null === $this->stream ) {
			$stream = $this->zip->getStream( $this->zip->getNameIndex( $this->index ) );
			if ( false === $stream ) {
				throw new \RuntimeException( sprintf( 'Cannot read %s from the archive.', $this->entry['name'] ) );
			}
			$this->stream = $stream;
			$skip         = $this->entry['offset'];
			while ( $skip > 0 ) {
				$chunk = fread( $this->stream, min( $skip, Size::IO_CHUNK ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				if ( false === $chunk || '' === $chunk ) {
					throw new \RuntimeException( 'Unexpected end of ZIP entry.' );
				}
				$skip -= strlen( $chunk );
			}
		}
		$want = (int) min( $n, $this->entry['size'] - $this->entry['offset'] );
		$data = '';
		$have = 0;
		while ( $have < $want ) {
			$chunk = fread( $this->stream, $want - $have ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			$data .= $chunk;
			$have += strlen( $chunk );
		}
		if ( '' === $data ) {
			throw new \RuntimeException( sprintf( 'Unexpected end of ZIP entry %s.', $this->entry['name'] ) );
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
		return array(
			'index' => $this->index,
			'entry' => $this->entry,
		);
	}

	/**
	 * Read a small entry by name (e.g. the manifest) without moving the cursor.
	 *
	 * @param string $name Entry name.
	 * @return string|null
	 */
	public function get_from_name( $name ) {
		$data = $this->zip->getFromName( $name );
		return false === $data ? null : $data;
	}

	/**
	 * Close the entry stream.
	 */
	private function close_stream() {
		if ( is_resource( $this->stream ) ) {
			fclose( $this->stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		$this->stream = null;
	}
}
