<?php
/**
 * Exclusion glob matching.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Util;

/**
 * Matches archive-relative paths ("uploads/2024/01/a.jpg") against user globs.
 * "*" matches across "/", so "*\/cache/*" excludes every cache directory at any depth.
 * Directories are tested with a trailing slash so whole subtrees can be pruned early.
 */
class PathMatcher {

	/**
	 * Glob patterns.
	 *
	 * @var string[]
	 */
	private $patterns;

	/**
	 * Constructor.
	 *
	 * @param string[] $patterns Glob patterns.
	 */
	public function __construct( array $patterns ) {
		$this->patterns = array_values( array_filter( array_map( 'trim', $patterns ), 'strlen' ) );
	}

	/**
	 * Whether a file path is excluded.
	 *
	 * @param string $path Relative path.
	 * @return bool
	 */
	public function excludes_file( $path ) {
		foreach ( $this->patterns as $pattern ) {
			if ( self::match( $pattern, $path ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a directory (and everything under it) is excluded.
	 *
	 * @param string $path Relative directory path, without trailing slash.
	 * @return bool
	 */
	public function excludes_dir( $path ) {
		foreach ( $this->patterns as $pattern ) {
			if ( self::match( $pattern, $path ) || self::match( $pattern, $path . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Glob match (fnmatch with a regex fallback for platforms without it).
	 *
	 * @param string $pattern Pattern.
	 * @param string $path    Path.
	 * @return bool
	 */
	private static function match( $pattern, $path ) {
		if ( function_exists( 'fnmatch' ) ) {
			return fnmatch( $pattern, $path );
		}
		$regex = '#^' . strtr(
			preg_quote( $pattern, '#' ),
			array(
				'\*' => '.*',
				'\?' => '.',
			)
		) . '$#';
		return (bool) preg_match( $regex, $path );
	}
}
