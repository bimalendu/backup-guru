<?php
/**
 * Byte size units.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Util;

/**
 * Byte units for size constants. Plugin-owned (not KB_IN_BYTES etc.) so that
 * the WordPress-free classes and their unit tests can use them.
 */
class Size {

	const KB = 1024;
	const MB = 1048576;
	const GB = 1073741824;
	const TB = 1099511627776;

	/**
	 * Default chunk for streaming reads, copies and skips.
	 */
	const IO_CHUNK = self::MB;
}
