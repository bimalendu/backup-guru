<?php
/**
 * Backup manifest constants.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Archive;

/**
 * Archive layout:
 *   backup-guru-manifest.json  (always first; JSON with site, versions, parts, tables)
 *   database.sql               (when the database part is included)
 *   files/uploads/...          (media)
 *   files/plugins/...
 *   files/themes/...
 */
class Manifest {

	const ENTRY          = 'backup-guru-manifest.json';
	const DB_ENTRY       = 'database.sql';
	const FILES_PREFIX   = 'files/';
	const FORMAT_VERSION = 1;

	/**
	 * Part id => archive folder under files/.
	 */
	const FILE_PARTS = array(
		'media'   => 'uploads',
		'plugins' => 'plugins',
		'themes'  => 'themes',
	);
}
