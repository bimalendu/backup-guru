<?php
/**
 * Archive writer contract.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Archive;

/**
 * A resumable, append-only archive writer.
 *
 * Usage per request: construct with the state returned by the previous request's
 * suspend() (or array() for a new archive), add entries, then call suspend() to
 * flush and persist, or finalize() once everything is written. An entry may span
 * several requests: call begin_entry() once, write() any number of times across
 * requests, then end_entry().
 */
interface ArchiveWriter {

	/**
	 * Start a file entry.
	 *
	 * @param string $name  Archive path (forward slashes, no leading slash).
	 * @param int    $size  Final size in bytes (tar headers need it up front).
	 * @param int    $mtime Modification time.
	 */
	public function begin_entry( $name, $size, $mtime );

	/**
	 * Append data to the current entry.
	 *
	 * @param string $data Data.
	 */
	public function write( $data );

	/**
	 * Finish the current entry.
	 */
	public function end_entry();

	/**
	 * Whether an entry is open (possibly carried over from a previous request).
	 *
	 * @return bool
	 */
	public function in_entry();

	/**
	 * Bytes written to the open entry so far (0 when no entry is open).
	 *
	 * @return int
	 */
	public function entry_written();

	/**
	 * Flush everything to disk and return the state needed to resume.
	 *
	 * @return array
	 */
	public function suspend();

	/**
	 * Write trailing structures and close. Returns the final archive size.
	 *
	 * @return int
	 */
	public function finalize();
}
