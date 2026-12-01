<?php
/**
 * Resumable directory scan.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Files;

use BackupGuru\Job\Deadline;
use BackupGuru\Util\PathMatcher;
use BackupGuru\Util\ResumableFile;

/**
 * Walks the selected roots depth-first and writes one JSON line per file:
 * [archive path, absolute path, size, mtime]. The queue of directories still to
 * visit is kept in the cursor as a stack, so the scan can stop and resume between
 * directories. Symlinks are skipped (they could loop or point outside the site).
 * Unreadable files are listed; CreateArchive counts them as missing.
 */
class FileScanner {

	const S_IFMT  = 0170000;
	const S_IFDIR = 0040000;
	const S_IFREG = 0100000;
	const S_IFLNK = 0120000;

	const BINARY_PREFIX = 'b64:'; // Marks a non-UTF-8 path stored base64-encoded.

	/**
	 * Make a path JSON-safe. File names are bytes, not necessarily UTF-8.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function encode( $path ) {
		return preg_match( '//u', $path ) && 0 !== strpos( $path, self::BINARY_PREFIX ) ? $path : self::BINARY_PREFIX . base64_encode( $path ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Reverse encode().
	 *
	 * @param string $path Encoded path.
	 * @return string
	 */
	public static function decode( $path ) {
		return 0 === strpos( $path, self::BINARY_PREFIX ) ? (string) base64_decode( substr( $path, strlen( self::BINARY_PREFIX ) ) ) : $path; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	}

	/**
	 * Scan.
	 *
	 * @param string      $list_file Output NDJSON file.
	 * @param array       $roots     Archive prefix => absolute directory.
	 * @param PathMatcher $matcher   Exclusions (matched against paths relative to files/).
	 * @param array       $skip_dirs Absolute directories to always skip.
	 * @param int         $max_size  Max file size in bytes (0 = unlimited).
	 * @param array       $cursor    Cursor (modified).
	 * @param Deadline    $deadline  Deadline.
	 * @return bool True when complete.
	 */
	public static function run( $list_file, array $roots, PathMatcher $matcher, array $skip_dirs, $max_size, array &$cursor, Deadline $deadline ) {
		self::init_cursor( $roots, $cursor );
		$skip = array();
		foreach ( $skip_dirs as $dir ) {
			$real = realpath( $dir );
			if ( $real ) {
				$skip[ $real ] = true;
			}
		}

		$out = new ResumableFile( $list_file, $cursor['committed'] );
		try {
			$visited = 0;
			while ( ! empty( $cursor['queue'] ) ) {
				if ( $visited++ > 0 && $deadline->passed() ) {
					return false; // At least one directory per call, so a scan always progresses.
				}
				list( $rel, $abs ) = array_pop( $cursor['queue'] );
				$rel               = self::decode( $rel );
				$abs               = self::decode( $abs );
				$real              = realpath( $abs );
				if ( false === $real || isset( $skip[ $real ] ) ) {
					continue;
				}
				$listed = self::scan_dir( $rel, $abs, $matcher, $max_size, $cursor );
				if ( null === $listed ) {
					continue;
				}
				list( $lines, $dirs ) = $listed;
				// Depth-first: children go on top of the stack, first child last so it pops first.
				for ( $i = count( $dirs ) - 1; $i >= 0; $i-- ) {
					$cursor['queue'][] = $dirs[ $i ];
				}
				$out->write( $lines );
				$cursor['committed'] = $out->length();
				++$cursor['dirs_done'];
			}
			return true;
		} finally {
			$cursor['committed'] = $out->close();
		}
	}

	/**
	 * Set up a new cursor (roots on the stack), or upgrade an old one.
	 *
	 * @param array $roots  Archive prefix => absolute directory.
	 * @param array $cursor Cursor (modified).
	 */
	private static function init_cursor( array $roots, array &$cursor ) {
		if ( ! isset( $cursor['queue'] ) ) {
			$cursor['queue'] = array();
			foreach ( array_reverse( $roots, true ) as $prefix => $dir ) {
				if ( is_dir( $dir ) ) {
					$cursor['queue'][] = array( $prefix, rtrim( $dir, '/\\' ) );
				}
			}
			$cursor         += array(
				'committed' => 0,
				'files'     => 0,
				'bytes'     => 0,
				'skipped'   => 0,
				'dirs_done' => 0,
			);
			$cursor['stack'] = true;
		} elseif ( empty( $cursor['stack'] ) ) {
			// Cursor from a version that used a front-popped queue.
			$cursor['queue'] = array_reverse( $cursor['queue'] );
			$cursor['stack'] = true;
		}
	}

	/**
	 * List one directory.
	 *
	 * @param string      $rel      Path relative to the archive root.
	 * @param string      $abs      Absolute path.
	 * @param PathMatcher $matcher  Exclusions.
	 * @param int         $max_size Max file size in bytes (0 = unlimited).
	 * @param array       $cursor   Cursor (counters are updated).
	 * @return array|null [NDJSON lines of its files, its subdirectories as
	 *                    encoded [rel, abs] pairs], or null when unreadable.
	 */
	private static function scan_dir( $rel, $abs, PathMatcher $matcher, $max_size, array &$cursor ) {
		$entries = @scandir( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $entries ) {
			++$cursor['skipped'];
			return null;
		}
		$lines = '';
		$dirs  = array();
		foreach ( $entries as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$path     = $abs . '/' . $name;
			$rel_path = $rel . '/' . $name;
			// One lstat() gives type, size and mtime (instead of is_link, is_dir,
			// is_file, filesize, filemtime and is_readable: up to six calls).
			$st = @lstat( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $st ) {
				++$cursor['skipped'];
				continue;
			}
			$type = $st['mode'] & self::S_IFMT;
			if ( self::S_IFDIR === $type ) {
				if ( ! $matcher->excludes_dir( $rel_path ) ) {
					$dirs[] = array( self::encode( $rel_path ), self::encode( $path ) );
				}
				continue;
			}
			if ( self::S_IFREG !== $type ) {
				if ( self::S_IFLNK === $type ) {
					++$cursor['skipped']; // Symlinks could loop or point outside the site.
				}
				continue;
			}
			if ( $matcher->excludes_file( $rel_path ) ) {
				continue;
			}
			$size = (int) $st['size'];
			if ( $max_size > 0 && $size > $max_size ) {
				++$cursor['skipped'];
				continue;
			}
			$lines .= json_encode( array( self::encode( $rel_path ), self::encode( $path ), $size, (int) $st['mtime'] ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n"; // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Values are pre-encoded as valid UTF-8.
			++$cursor['files'];
			$cursor['bytes'] += $size;
		}
		return array( $lines, $dirs );
	}
}
