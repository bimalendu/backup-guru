<?php
/**
 * Backup step: write the archive.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Job\Steps;

use BackupGuru\Archive\Archive;
use BackupGuru\Archive\ArchiveWriter;
use BackupGuru\Archive\Manifest;
use BackupGuru\BackupRepository;
use BackupGuru\Files\FileScanner;
use BackupGuru\Job\Deadline;
use BackupGuru\Job\Job;
use BackupGuru\Job\Step;
use BackupGuru\Util\Size;

/**
 * Adds the manifest, database.sql and every listed file to the archive. Small
 * files are read with a single file_get_contents(); larger ones READ_CHUNK
 * bytes at a time. Large files span requests: the writer and the file's read
 * offset are both saved in the cursor.
 *
 * The file being added is kept in the cursor as [name in archive, absolute
 * path, size, mtime, read offset].
 */
class CreateArchive implements Step {

	const READ_CHUNK  = 4 * Size::MB;
	const FILE_OFFSET = 4; // Index of the read offset in the cursor's file tuple.

	/**
	 * {@inheritDoc}
	 *
	 * @param Job      $job      Job.
	 * @param Deadline $deadline Deadline.
	 * @throws \RuntimeException On I/O errors.
	 * @throws \Throwable Re-thrown after suspending the writer.
	 */
	public function run( Job $job, Deadline $deadline ) {
		$c = $job->cursor + array(
			'phase'       => 'manifest',
			'writer'      => array(),
			'list_offset' => 0,
			'file'        => null,
			'bytes_done'  => 0,
			'files_done'  => 0,
			'missing'     => 0,
		);

		$writer = Archive::writer( $job->data['format'], $job->data['archive_path'], $c['writer'] );
		$total  = max( 1, (int) ( isset( $job->data['db_size'] ) ? $job->data['db_size'] : 0 ) + (int) $job->data['file_bytes'] );

		try {
			if ( 'manifest' === $c['phase'] ) {
				$this->add_manifest( $job, $writer, $c );
			}

			$list = fopen( $job->work_dir() . '/files.ndjson', 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( false === $list ) {
				throw new \RuntimeException( 'The file list is missing.' );
			}
			fseek( $list, $c['list_offset'] );

			$moved    = 0; // At least one file (or chunk) per call, however short the budget.
			$list_eof = false;
			while ( 0 === $moved++ || ! $deadline->passed() ) {
				if ( null === $c['file'] ) {
					$c['phase'] = 'files'; // database.sql (if any) is done.
					$c['file']  = $this->next_listed_file( $list, $c );
					if ( null === $c['file'] ) {
						$list_eof = true;
						break;
					}
				}
				list( , , $size, , $offset ) = $c['file'];
				if ( 0 === $offset && $size <= self::READ_CHUNK && ! $writer->in_entry() ) {
					$this->add_whole_file( $writer, $c );
				} elseif ( ! $this->add_file_chunks( $writer, $c, $deadline ) ) {
					break; // Out of time inside a large file.
				}
			}
			fclose( $list ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

			if ( ! $list_eof || null !== $c['file'] ) {
				$c['writer']        = $writer->suspend();
				$job->cursor        = $c;
				$job->step_progress = min( Job::MAX_PARTIAL, $c['bytes_done'] / $total );
				$job->message       = sprintf( '%s of %s files, %s', number_format_i18n( $c['files_done'] ), number_format_i18n( (int) $job->data['file_count'] ), size_format( $c['bytes_done'] ) );
				return false;
			}
		} catch ( \Throwable $e ) {
			$writer->suspend();
			throw $e;
		}

		$this->finish_archive( $job, $writer, $c['missing'] );
		return true;
	}

	/**
	 * Write the manifest entry and queue database.sql when the backup has one.
	 *
	 * @param Job           $job    Job.
	 * @param ArchiveWriter $writer Writer.
	 * @param array         $c      Cursor (modified).
	 */
	private function add_manifest( Job $job, ArchiveWriter $writer, array &$c ) {
		$manifest = wp_json_encode( $this->manifest( $job ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		$writer->begin_entry( Manifest::ENTRY, strlen( $manifest ), time() );
		$writer->write( $manifest );
		$writer->end_entry();
		$c['phase'] = in_array( 'db', $job->data['parts'], true ) ? 'db' : 'files';
		if ( 'db' === $c['phase'] ) {
			$sql       = $job->work_dir() . '/database.sql';
			$c['file'] = array( Manifest::DB_ENTRY, $sql, (int) filesize( $sql ), time(), 0 );
		}
	}

	/**
	 * Read the next entry of the file list.
	 *
	 * @param resource $list_fh File list handle.
	 * @param array    $c       Cursor (list_offset is advanced).
	 * @return array|null File tuple, or null at the end of the list.
	 */
	private function next_listed_file( $list_fh, array &$c ) {
		while ( false !== ( $line = fgets( $list_fh ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition, Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$c['list_offset'] = ftell( $list_fh );
			$row              = json_decode( $line, true );
			if ( is_array( $row ) ) {
				list( $rel, $abs, $size, $mtime ) = $row;
				return array( Manifest::FILES_PREFIX . FileScanner::decode( $rel ), FileScanner::decode( $abs ), (int) $size, (int) $mtime, 0 );
			}
		}
		return null;
	}

	/**
	 * Add a small file with one read (which doubles as the readability check).
	 * An unreadable file is counted as missing and skipped.
	 *
	 * @param ArchiveWriter $writer Writer.
	 * @param array         $c      Cursor (modified).
	 */
	private function add_whole_file( ArchiveWriter $writer, array &$c ) {
		list( $name, $abs, $size, $mtime ) = $c['file'];
		$c['file']                         = null;

		$data = @file_get_contents( $abs, false, null, 0, $size ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $data ) {
			++$c['missing'];
			return;
		}
		$writer->begin_entry( $name, $size, $mtime );
		$writer->write( $data ); // Reads at most $size bytes; a file that shrank is padded by the TAR writer.
		$writer->end_entry();
		$c['bytes_done'] += strlen( $data );
		++$c['files_done'];
	}

	/**
	 * Add a large file (or continue one) READ_CHUNK bytes at a time.
	 *
	 * @param ArchiveWriter $writer   Writer.
	 * @param array         $c        Cursor (modified).
	 * @param Deadline      $deadline Deadline.
	 * @return bool False when out of time before the end of the file.
	 */
	private function add_file_chunks( ArchiveWriter $writer, array &$c, Deadline $deadline ) {
		list( $name, $abs, $size, $mtime, $offset ) = $c['file'];

		$fh = @fopen( $abs, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $fh && ! $writer->in_entry() ) {
			++$c['missing'];
			$c['file'] = null;
			return true;
		}
		if ( ! $writer->in_entry() ) {
			$writer->begin_entry( $name, $size, $mtime );
		}
		if ( false !== $fh ) {
			fseek( $fh, $offset );
			$chunks = 0;
			while ( $offset < $size && ( 0 === $chunks++ || ! $deadline->passed() ) ) {
				$chunk = fread( $fh, (int) min( self::READ_CHUNK, $size - $offset ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				if ( false === $chunk || '' === $chunk ) {
					break; // File shrank; the writer pads.
				}
				$writer->write( $chunk );
				$offset          += strlen( $chunk );
				$c['bytes_done'] += strlen( $chunk );
			}
			$eof = $offset >= $size || feof( $fh );
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		} else {
			$eof = true; // Became unreadable mid-file; the writer pads.
			++$c['missing'];
		}
		if ( ! $eof ) {
			$c['file'][ self::FILE_OFFSET ] = $offset;
			return false;
		}
		$writer->end_entry();
		$c['file'] = null;
		++$c['files_done'];
		return true;
	}

	/**
	 * Close the archive, give it its final name and record it.
	 *
	 * @param Job           $job     Job.
	 * @param ArchiveWriter $writer  Writer.
	 * @param int           $missing Files skipped because they disappeared.
	 * @throws \RuntimeException When the archive cannot be renamed.
	 */
	private function finish_archive( Job $job, ArchiveWriter $writer, $missing ) {
		$size  = $writer->finalize();
		$final = substr( $job->data['archive_path'], 0, -strlen( '.part' ) );
		if ( ! rename( $job->data['archive_path'], $final ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			throw new \RuntimeException( 'Could not finalize the archive file.' );
		}
		$job->data['archive_path'] = $final;
		$job->data['archive_size'] = $size;
		if ( $missing > 0 ) {
			$job->log( sprintf( '%d files disappeared or became unreadable during the backup and were skipped.', $missing ), 'warning' );
		}
		$job->log( sprintf( 'Archive created: %s (%s).', basename( $final ), size_format( $size ) ) );

		BackupRepository::save(
			array_merge(
				$this->manifest( $job ),
				array(
					'archive'      => basename( $final ),
					'size'         => $size,
					'local'        => true,
					'destinations' => array(),
					'trigger'      => isset( $job->data['trigger'] ) ? $job->data['trigger'] : 'manual',
				)
			)
		);
	}

	/**
	 * Manifest data.
	 *
	 * @param Job $job Job.
	 * @return array
	 */
	private function manifest( Job $job ) {
		global $wpdb, $wp_version;
		return array(
			'plugin'         => 'backup-guru',
			'format_version' => Manifest::FORMAT_VERSION,
			'plugin_version' => BGURU_VERSION,
			'id'             => $job->data['backup_id'],
			'created'        => $job->created,
			'format'         => $job->data['format'],
			'parts'          => $job->data['parts'],
			'site_url'       => site_url(),
			'home_url'       => home_url(),
			'wp_version'     => $wp_version,
			'php_version'    => PHP_VERSION,
			'db_prefix'      => $wpdb->base_prefix,
			'db_charset'     => $wpdb->charset,
			'multisite'      => is_multisite(),
			'tables'         => isset( $job->data['tables'] ) ? array_map(
				static function ( $t ) {
					return array(
						'name' => $t['name'],
						'type' => $t['type'],
					);
				},
				$job->data['tables']
			) : array(),
			'file_count'     => (int) $job->data['file_count'],
			'file_bytes'     => (int) $job->data['file_bytes'],
			'db_size'        => isset( $job->data['db_size'] ) ? (int) $job->data['db_size'] : 0,
		);
	}
}
