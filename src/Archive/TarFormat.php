<?php
/**
 * Tar (ustar) format constants.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Archive;

/**
 * Layout of a 512-byte ustar header block, shared by TarWriter and TarReader.
 * Offsets and lengths are in bytes.
 */
class TarFormat {

	const BLOCK = 512;

	const NAME_LEN        = 100;
	const SIZE_OFFSET     = 124;
	const SIZE_LEN        = 12;
	const CHECKSUM_OFFSET = 148;
	const CHECKSUM_LEN    = 8;
	const TYPE_OFFSET     = 156;
	const MAGIC_OFFSET    = 257;
	const PREFIX_OFFSET   = 345;
	const PREFIX_LEN      = 155;

	const USTAR_MAGIC = "ustar\0";   // POSIX; the version "00" follows.
	const GNU_MAGIC   = "ustar  \0"; // GNU magic and version.

	const MAX_OCTAL_SIZE = 077777777777; // Largest size that fits in 11 octal digits (8 GiB - 1).
	const BASE256_FLAG   = 0x80;         // High bit of the first size byte: GNU base-256 size follows.
	const BASE256_SKIP   = 4;            // Flag byte and padding before the 64-bit big-endian size.

	// Type flags.
	const TYPE_FILE         = '0';
	const TYPE_FILE_OLD     = "\0"; // Pre-POSIX regular file.
	const TYPE_CONTIGUOUS   = '7'; // Treated as a regular file.
	const TYPE_DIR          = '5';
	const TYPE_GNU_LONGNAME = 'L'; // Data is the next entry's full name.
	const TYPE_GNU_LONGLINK = 'K'; // Long link target (ignored).
	const TYPE_PAX          = 'x'; // Pax extended header for the next entry.
	const TYPE_PAX_GLOBAL   = 'g'; // Pax global header (ignored).

	/**
	 * Zero bytes needed after $size bytes of data to reach a block boundary.
	 *
	 * @param int $size Data size.
	 * @return int
	 */
	public static function pad_length( $size ) {
		$rem = $size % self::BLOCK;
		return 0 === $rem ? 0 : self::BLOCK - $rem;
	}
}
