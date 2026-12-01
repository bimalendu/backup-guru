<?php
/**
 * Storage destination contract.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Destinations;

use BackupGuru\Job\Deadline;

/**
 * Remote storage. upload() and download() are resumable: they keep their position in
 * $state, return false when the deadline passes and true when finished.
 * Failures throw exceptions.
 */
interface Destination {

	/**
	 * Destination id (local, s3, gdrive, ftp, sftp).
	 *
	 * @return string
	 */
	public function id();

	/**
	 * Human-readable name.
	 *
	 * @return string
	 */
	public function label();

	/**
	 * Whether required settings are filled in.
	 *
	 * @return bool
	 */
	public function is_configured();

	/**
	 * Verify credentials and write access. Throws on failure.
	 */
	public function test();

	/**
	 * Upload (resumable).
	 *
	 * @param string   $local    Local file.
	 * @param string   $name     Remote file name.
	 * @param array    $state    Resume state (modified).
	 * @param Deadline $deadline Deadline.
	 * @return bool True when complete.
	 */
	public function upload( $local, $name, array &$state, Deadline $deadline );

	/**
	 * Download (resumable).
	 *
	 * @param string   $name     Remote file name.
	 * @param string   $local    Local file.
	 * @param array    $state    Resume state (modified).
	 * @param Deadline $deadline Deadline.
	 * @return bool True when complete.
	 */
	public function download( $name, $local, array &$state, Deadline $deadline );

	/**
	 * Files in the destination folder.
	 *
	 * @return array[] Each: name, size, time.
	 */
	public function list_files();

	/**
	 * Read a small file.
	 *
	 * @param string $name File name.
	 * @return string|null Null when missing.
	 */
	public function get_contents( $name );

	/**
	 * Write a small file.
	 *
	 * @param string $name File name.
	 * @param string $data Contents.
	 */
	public function put_contents( $name, $data );

	/**
	 * Delete a file (missing files are not an error).
	 *
	 * @param string $name File name.
	 */
	public function delete( $name );
}
