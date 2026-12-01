<?php
/**
 * Restore step: extract the archive to a staging directory.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Job\Steps;

use BackupGuru\Archive\Archive;
use BackupGuru\Archive\Manifest;
use BackupGuru\Job\Deadline;
use BackupGuru\Job\Job;
use BackupGuru\Job\Step;
use BackupGuru\Util\Size;

/**
 * Extracts only the entries of the selected parts into {work}/staging. Writes
 * are resumable: the open file is truncated back to the reader's offset.
 */
class Extract implements Step {

	/**
	 * {@inheritDoc}
	 *
	 * @param Job      $job      Job.
	 * @param Deadline $deadline Deadline.
	 * @throws \RuntimeException On I/O errors.
	 */
	public function run( Job $job, Deadline $deadline ) {
		$staging = $job->work_dir() . '/staging';
		wp_mkdir_p( $staging );
		$c      = $job->cursor + array(
			'reader'  => array(),
			'bytes'   => 0,
			'skipped' => 0,
		);
		$reader = Archive::reader( $job->data['format'], $job->data['archive_path'], $c['reader'] );
		$wanted = $this->wanted_prefixes( $job->data['parts'] );
		$total  = max( 1, (int) $job->data['manifest']['file_bytes'] + (int) $job->data['manifest']['db_size'] );

		$out      = null;
		$out_name = null;
		try {
			$moved = 0; // At least one read per call, however short the budget.
			while ( 0 === $moved++ || ! $deadline->passed() ) {
				$entry = $reader->current();
				if ( null !== $entry && $entry['offset'] < $entry['size'] && $this->should_extract( $entry, $wanted ) ) {
					if ( null === $out || $out_name !== $entry['name'] ) {
						if ( null !== $out ) {
							fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						}
						$out      = $this->open( $staging . '/' . $entry['name'], $entry['offset'] );
						$out_name = $entry['name'];
					}
					$data = $reader->read( Size::IO_CHUNK );
					if ( fwrite( $out, $data ) !== strlen( $data ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
						throw new \RuntimeException( 'Write failed while extracting. The disk may be full.' );
					}
					$c['bytes'] += strlen( $data );
					continue;
				}

				// Current entry is finished or not wanted: move on (skipping its data).
				if ( null !== $out ) {
					fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					$out = null;
				}
				$entry = $reader->next_entry();
				if ( null === $entry ) {
					$c['reader'] = $reader->state();
					$job->cursor = $c;
					$job->log( sprintf( 'Extracted %s.', size_format( $c['bytes'] ) ) );
					if ( $c['skipped'] > 0 ) {
						$job->log( sprintf( 'Skipped %d entries with unsafe paths.', $c['skipped'] ), 'warning' );
					}
					return true;
				}
				if ( 'file' === $entry['type'] && $this->is_wanted( $entry['name'], $wanted ) && ! Archive::is_safe_path( $entry['name'] ) ) {
					++$c['skipped'];
				} elseif ( 0 === $entry['size'] && $this->should_extract( $entry, $wanted ) ) {
					fclose( $this->open( $staging . '/' . $entry['name'], 0 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				}
			}
		} finally {
			if ( null !== $out ) {
				fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
		}
		$c['reader']        = $reader->state();
		$job->cursor        = $c;
		$job->step_progress = min( Job::MAX_PARTIAL, $c['bytes'] / $total );
		$job->message       = sprintf( '%s of %s', size_format( $c['bytes'] ), size_format( $total ) );
		return false;
	}

	/**
	 * Open an output file truncated to $offset.
	 *
	 * @param string $path   Path.
	 * @param int    $offset Bytes already written.
	 * @return resource
	 * @throws \RuntimeException On failure.
	 */
	private function open( $path, $offset ) {
		$dir = dirname( $path );
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			throw new \RuntimeException( sprintf( 'Cannot create directory %s.', $dir ) );
		}
		$fh = fopen( $path, 'c+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $fh ) {
			throw new \RuntimeException( sprintf( 'Cannot write %s.', $path ) );
		}
		ftruncate( $fh, $offset );
		fseek( $fh, $offset );
		return $fh;
	}

	/**
	 * Whether an entry should be written to staging.
	 *
	 * @param array    $entry  Entry.
	 * @param string[] $wanted Prefixes.
	 * @return bool
	 */
	private function should_extract( array $entry, array $wanted ) {
		return 'file' === $entry['type'] && $this->is_wanted( $entry['name'], $wanted ) && Archive::is_safe_path( $entry['name'] );
	}

	/**
	 * Archive prefixes for the selected parts.
	 *
	 * @param string[] $parts Parts.
	 * @return string[]
	 */
	private function wanted_prefixes( array $parts ) {
		$out = array();
		if ( in_array( 'db', $parts, true ) ) {
			$out[] = Manifest::DB_ENTRY;
		}
		foreach ( Manifest::FILE_PARTS as $part => $folder ) {
			if ( in_array( $part, $parts, true ) ) {
				$out[] = Manifest::FILES_PREFIX . $folder . '/';
			}
		}
		return $out;
	}

	/**
	 * Whether an entry belongs to a selected part.
	 *
	 * @param string   $name     Entry name.
	 * @param string[] $prefixes Prefixes.
	 * @return bool
	 */
	private function is_wanted( $name, array $prefixes ) {
		foreach ( $prefixes as $prefix ) {
			if ( $name === $prefix || 0 === strpos( $name, $prefix ) ) {
				return true;
			}
		}
		return false;
	}
}
