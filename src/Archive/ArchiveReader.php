<?php
/**
 * Archive reader contract.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Archive;

/**
 * Sequential, resumable archive reader.
 */
interface ArchiveReader {

	/**
	 * Advance to the next entry.
	 *
	 * @return array|null Array with 'name', 'size', 'type' ('file'|'dir'|'other') and 'offset'
	 *                    (data bytes already consumed, non-zero after resuming mid-entry);
	 *                    null when there are no more entries.
	 */
	public function next_entry();

	/**
	 * Current entry, if positioned inside one (after a resume, too).
	 *
	 * @return array|null
	 */
	public function current();

	/**
	 * Read up to $n bytes of the current entry's data; '' when it is exhausted.
	 *
	 * @param int $n Bytes.
	 * @return string
	 */
	public function read( $n );

	/**
	 * State needed to resume at the current position.
	 *
	 * @return array
	 */
	public function state();
}
