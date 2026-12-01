<?php
/**
 * Archive format registry.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Archive;

use BackupGuru\Util\Size;

/**
 * Format names, file extensions, capability checks and reader/writer factories.
 */
class Archive {

	const MAX_MANIFEST = 16 * Size::MB; // Larger manifest entries are rejected as damaged.

	const DEFAULT_LEVEL = 6; // gzip/deflate level: zlib's default speed/size trade-off.
	const MIN_LEVEL     = 1;
	const MAX_LEVEL     = 9;

	/**
	 * Appended to the download name for Safari, which would otherwise unpack the
	 * archive ("Open 'safe' files after downloading"). Uploads strip it again.
	 */
	const DOWNLOAD_SUFFIX = '.bguru';

	/**
	 * Clamp a gzip/deflate compression level to the valid range.
	 *
	 * @param int $level Level.
	 * @return int
	 */
	public static function clamp_level( $level ) {
		return max( self::MIN_LEVEL, min( self::MAX_LEVEL, (int) $level ) );
	}

	/**
	 * Supported formats => labels.
	 *
	 * @return array
	 */
	public static function formats() {
		return array(
			'zip'     => 'ZIP (deflate)',
			'tar.gz'  => 'TAR.GZ (gzip)',
			'tar.bz2' => 'TAR.BZ2 (bzip2)',
		);
	}

	/**
	 * File extension for a format.
	 *
	 * @param string $format Format.
	 * @return string
	 */
	public static function extension( $format ) {
		return in_array( $format, array( 'zip', 'tar.gz', 'tar.bz2' ), true ) ? $format : 'zip';
	}

	/**
	 * Remove the download suffix (see DOWNLOAD_SUFFIX) from a file name, once.
	 *
	 * @param string $name File name.
	 * @return string
	 */
	public static function strip_download_suffix( $name ) {
		$len = strlen( self::DOWNLOAD_SUFFIX );
		if ( strlen( $name ) > $len && 0 === strcasecmp( substr( $name, -$len ), self::DOWNLOAD_SUFFIX ) ) {
			return substr( $name, 0, -$len );
		}
		return $name;
	}

	/**
	 * Detect a format from a file name.
	 *
	 * @param string $file File name.
	 * @return string|null
	 */
	public static function format_from_name( $file ) {
		$file = strtolower( $file );
		foreach ( array( 'tar.gz', 'tar.bz2', 'zip' ) as $format ) {
			if ( substr( $file, -strlen( $format ) - 1 ) === '.' . $format ) {
				return $format;
			}
		}
		return null;
	}

	/**
	 * Whether this server can create the format.
	 *
	 * @param string $format Format.
	 * @return bool
	 */
	public static function can_write( $format ) {
		switch ( $format ) {
			case 'zip':
				return function_exists( 'deflate_init' );
			case 'tar.gz':
				return function_exists( 'gzencode' );
			case 'tar.bz2':
				return function_exists( 'bzcompress' );
		}
		return false;
	}

	/**
	 * Whether this server can extract the format.
	 *
	 * @param string $format Format.
	 * @return bool
	 */
	public static function can_read( $format ) {
		switch ( $format ) {
			case 'zip':
				return class_exists( 'ZipArchive' );
			case 'tar.gz':
				return function_exists( 'gzdecode' );
			case 'tar.bz2':
				return function_exists( 'bzdecompress' );
		}
		return false;
	}

	/**
	 * Why a format is unavailable ('' if it is available).
	 *
	 * @param string $format Format.
	 * @return string
	 */
	public static function missing_extension( $format ) {
		if ( self::can_write( $format ) && self::can_read( $format ) ) {
			return '';
		}
		$map = array(
			'zip'     => 'zlib + zip',
			'tar.gz'  => 'zlib',
			'tar.bz2' => 'bz2',
		);
		return isset( $map[ $format ] ) ? $map[ $format ] : '';
	}

	/**
	 * Create a writer.
	 *
	 * @param string $format Format.
	 * @param string $path   Archive path.
	 * @param array  $state  Resume state.
	 * @return ArchiveWriter
	 */
	public static function writer( $format, $path, array $state = array() ) {
		if ( 'zip' === $format ) {
			return new ZipWriter( $path, $state );
		}
		return new TarWriter( $path, 'tar.bz2' === $format ? 'bz2' : 'gz', $state );
	}

	/**
	 * Create a reader.
	 *
	 * @param string $format Format.
	 * @param string $path   Archive path.
	 * @param array  $state  Resume state.
	 * @return ArchiveReader
	 */
	public static function reader( $format, $path, array $state = array() ) {
		if ( 'zip' === $format ) {
			return new ZipReader( $path, $state );
		}
		return new TarReader( $path, 'tar.bz2' === $format ? 'bz2' : 'gz', $state );
	}

	/**
	 * Read the backup manifest (always the first entry) from an archive.
	 *
	 * @param string $format Format.
	 * @param string $path   Archive path.
	 * @return array|null
	 */
	public static function read_manifest( $format, $path ) {
		try {
			$reader = self::reader( $format, $path );
			$entry  = $reader->next_entry();
			if ( null === $entry || Manifest::ENTRY !== $entry['name'] || $entry['size'] > self::MAX_MANIFEST ) {
				return null;
			}
			$json = '';
			do {
				$chunk = $reader->read( Size::IO_CHUNK );
				$json .= $chunk;
			} while ( '' !== $chunk );
			$data = json_decode( $json, true );
			return is_array( $data ) && isset( $data['plugin'] ) && 'backup-guru' === $data['plugin'] ? $data : null;
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/**
	 * Whether an archive path is safe to extract (no traversal, not absolute).
	 *
	 * @param string $name Entry name.
	 * @return bool
	 */
	public static function is_safe_path( $name ) {
		$name = str_replace( '\\', '/', $name );
		if ( '' === $name || '/' === $name[0] || preg_match( '#^[a-zA-Z]:#', $name ) || false !== strpos( $name, "\0" ) ) {
			return false;
		}
		foreach ( explode( '/', $name ) as $segment ) {
			if ( '..' === $segment ) {
				return false;
			}
		}
		return true;
	}
}
