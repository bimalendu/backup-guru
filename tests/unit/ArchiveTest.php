<?php
/**
 * Round-trip tests for the archive writers and readers.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Tests;

use BackupGuru\Archive\Archive;
use BackupGuru\Archive\ArchiveWriter;

class ArchiveTest extends TestCase {

	public function formats() {
		return array(
			'zip'     => array( 'zip' ),
			'tar.gz'  => array( 'tar.gz' ),
			'tar.bz2' => array( 'tar.bz2' ),
		);
	}

	/**
	 * Fixture entries: name => content.
	 */
	private function fixtures() {
		mt_srand( 42 );
		$random = '';
		for ( $i = 0; $i < 3 * 1048576; $i += 4 ) {
			$random .= pack( 'N', mt_rand() );
		}
		return array(
			'backup-guru-manifest.json'                                 => '{"plugin":"backup-guru","format_version":1}',
			'database.sql'                                              => str_repeat( "INSERT INTO `wp_posts` VALUES (1,'hello');\n", 50000 ),
			'files/uploads/2026/11/photo.jpg'                           => $random,
			'files/uploads/empty.txt'                                   => '',
			'files/plugins/hello/hello.php'                             => "<?php\n// Hello\n",
			'files/themes/twenty/' . str_repeat( 'deep/', 30 ) . 'x.css' => 'body{}',
			'files/uploads/ünïcødé ✓.txt'                               => 'utf8 name',
			'files/uploads/big.bin'                                     => str_repeat( substr( $random, 0, 1000003 ), 11 ),
		);
	}

	/**
	 * Write fixtures in small chunks, suspending and re-creating the writer
	 * (with a JSON round trip of the state) every few chunks, as separate
	 * requests would.
	 */
	private function write_archive( $format, $path, array $files, $simulate_crash = false ) {
		$state  = array();
		$writer = Archive::writer( $format, $path, $state );
		$calls  = 0;
		foreach ( $files as $name => $content ) {
			$writer->begin_entry( $name, strlen( $content ), 1764460800 );
			foreach ( str_split( $content, 65536 ) ?: array( '' ) as $chunk ) {
				$writer->write( $chunk );
				if ( 0 === ++$calls % 7 ) {
					$state = json_decode( wp_json( $writer->suspend() ), true );
					if ( $simulate_crash ) {
						// A request that writes more and dies before saving its state.
						$lost = Archive::writer( $format, $path, $state );
						$lost->write( 'GARBAGE-THAT-MUST-BE-DISCARDED' );
						$lost->suspend();
					}
					$writer = Archive::writer( $format, $path, $state );
					$this->assertTrue( $writer->in_entry() );
				}
			}
			$writer->end_entry();
		}
		return $writer->finalize();
	}

	private function read_all( $format, $path, $resume_every = 0 ) {
		$out    = array();
		$state  = array();
		$reader = Archive::reader( $format, $path, $state );
		$reads  = 0;
		while ( true ) {
			$entry = $reader->current();
			if ( null === $entry || $entry['offset'] >= $entry['size'] ) {
				$entry = $reader->next_entry();
				if ( null === $entry ) {
					break;
				}
				$out[ $entry['name'] ] = '';
			}
			$chunk = $reader->read( 100000 );
			$out[ $entry['name'] ] .= $chunk;
			if ( $resume_every && 0 === ++$reads % $resume_every ) {
				$state  = json_decode( wp_json( $reader->state() ), true );
				$reader = Archive::reader( $format, $path, $state );
			}
		}
		return $out;
	}

	/**
	 * @dataProvider formats
	 */
	public function test_round_trip_with_resume( $format ) {
		$files = $this->fixtures();
		$path  = $this->tmp . '/a.' . $format;
		$size  = $this->write_archive( $format, $path, $files, true );
		$this->assertSame( filesize( $path ), $size );

		$this->assertSame( $files, $this->read_all( $format, $path ) );
		$this->assertSame( $files, $this->read_all( $format, $path, 3 ) );
		$this->assertSame( array( 'plugin' => 'backup-guru', 'format_version' => 1 ), Archive::read_manifest( $format, $path ) );
	}

	/**
	 * @dataProvider formats
	 */
	public function test_readable_by_system_tools( $format ) {
		$files = $this->fixtures();
		$path  = $this->tmp . '/a.' . $format;
		$this->write_archive( $format, $path, $files );
		$dest = $this->tmp . '/x';
		mkdir( $dest );

		if ( 'zip' === $format ) {
			if ( ! $this->has_command( 'unzip' ) ) {
				$this->markTestSkipped( 'unzip not installed' );
			}
			exec( 'unzip -t ' . escapeshellarg( $path ) . ' 2>&1', $lines, $code );
			$this->assertSame( 0, $code, implode( "\n", $lines ) );
			exec( 'cd ' . escapeshellarg( $dest ) . ' && unzip -q ' . escapeshellarg( $path ) . ' 2>&1', $lines, $code );
		} else {
			$flag = 'tar.gz' === $format ? 'z' : 'j';
			exec( 'tar -x' . $flag . 'f ' . escapeshellarg( $path ) . ' -C ' . escapeshellarg( $dest ) . ' 2>&1', $lines, $code );
		}
		$this->assertSame( 0, $code, implode( "\n", $lines ) );
		foreach ( $files as $name => $content ) {
			$this->assertFileExists( $dest . '/' . $name );
			$this->assertSame( md5( $content ), md5_file( $dest . '/' . $name ), $name );
		}
	}

	public function test_zip_matches_ziparchive_crc() {
		$files = $this->fixtures();
		$path  = $this->tmp . '/a.zip';
		$this->write_archive( 'zip', $path, $files );
		$zip = new \ZipArchive();
		$this->assertTrue( $zip->open( $path, \ZipArchive::CHECKCONS ) );
		$this->assertSame( count( $files ), $zip->numFiles );
		foreach ( $files as $name => $content ) {
			$stat = $zip->statName( $name );
			$this->assertSame( crc32( $content ), $stat['crc'], $name );
			$this->assertSame( $content, $zip->getFromName( $name ) );
		}
		$this->assertSame( 0, $zip->statName( 'files/uploads/2026/11/photo.jpg' )['comp_method'], 'jpg should be stored' );
	}

	public function test_zip64_many_entries() {
		$path   = $this->tmp . '/many.zip';
		$writer = Archive::writer( 'zip', $path );
		$n      = 70000;
		for ( $i = 0; $i < $n; $i++ ) {
			$writer->begin_entry( "f/{$i}.txt", 1, 0 );
			$writer->write( 'x' );
			$writer->end_entry();
		}
		$writer->finalize();
		$zip = new \ZipArchive();
		$this->assertTrue( $zip->open( $path ) );
		$this->assertSame( $n, $zip->numFiles );
		$this->assertSame( 'x', $zip->getFromName( 'f/69999.txt' ) );
		if ( $this->has_command( 'unzip' ) ) {
			exec( 'unzip -tq ' . escapeshellarg( $path ) . ' 2>&1', $lines, $code );
			$this->assertSame( 0, $code, implode( "\n", $lines ) );
		}
	}

	public function test_tar_handles_size_changes() {
		$path   = $this->tmp . '/a.tar.gz';
		$writer = Archive::writer( 'tar.gz', $path );
		$writer->begin_entry( 'grew.txt', 3, 0 );
		$writer->write( 'abcdef' );
		$writer->end_entry();
		$writer->begin_entry( 'shrank.txt', 5, 0 );
		$writer->write( 'ab' );
		$writer->end_entry();
		$writer->finalize();
		$this->assertSame( array( 'grew.txt' => 'abc', 'shrank.txt' => "ab\0\0\0" ), $this->read_all( 'tar.gz', $path ) );
	}

	public function test_safe_paths() {
		$this->assertTrue( Archive::is_safe_path( 'files/uploads/a.jpg' ) );
		$this->assertFalse( Archive::is_safe_path( '../wp-config.php' ) );
		$this->assertFalse( Archive::is_safe_path( 'files/../../x' ) );
		$this->assertFalse( Archive::is_safe_path( '/etc/passwd' ) );
		$this->assertFalse( Archive::is_safe_path( 'C:/x' ) );
		$this->assertFalse( Archive::is_safe_path( "a\0b" ) );
	}

	/**
	 * The pack()-based header must be byte-identical to the original
	 * field-by-field implementation (kept here as the reference).
	 */
	public function test_tar_header_matches_reference() {
		$cases = array(
			array( 'files/uploads/a.jpg', 12345, 1764460800, '0', false ),
			array( '././@LongLink', 151, 0, 'L', true ),
			array( str_repeat( 'x', 100 ), 0, 0, '0', false ),
			array( 'big.bin', 10 * 1024 * 1024 * 1024, 1764460800, '0', false ), // Base-256 size.
			array( 'ünï.txt', 7, -5, '0', false ),
		);
		foreach ( $cases as $c ) {
			$this->assertSame( bin2hex( self::reference_header( ...$c ) ), bin2hex( \BackupGuru\Archive\TarWriter::header( ...$c ) ), $c[0] );
		}
	}

	private static function reference_header( $name, $size, $mtime, $type, $gnu ) {
		$size_field = $size < 077777777777 ? sprintf( '%011o', $size ) . "\0" : "\x80\0\0\0" . pack( 'J', $size );
		$h          = str_pad( $name, 100, "\0" );
		$h         .= sprintf( '%07o', 0644 ) . "\0" . sprintf( '%07o', 0 ) . "\0" . sprintf( '%07o', 0 ) . "\0";
		$h         .= $size_field . sprintf( '%011o', max( 0, $mtime ) ) . "\0" . '        ' . $type . str_repeat( "\0", 100 );
		$h         .= $gnu ? "ustar  \0" : "ustar\0" . '00';
		$h         .= str_repeat( "\0", 64 ) . sprintf( '%07o', 0 ) . "\0" . sprintf( '%07o', 0 ) . "\0" . str_repeat( "\0", 167 );
		$sum        = 0;
		for ( $i = 0; $i < 512; $i++ ) {
			$sum += ord( $h[ $i ] );
		}
		return substr_replace( $h, sprintf( '%06o', $sum ) . "\0 ", 148, 8 );
	}

	public function test_format_from_name() {
		$this->assertSame( 'tar.gz', Archive::format_from_name( 'x-20261130.tar.gz' ) );
		$this->assertSame( 'tar.bz2', Archive::format_from_name( 'x.TAR.BZ2' ) );
		$this->assertSame( 'zip', Archive::format_from_name( 'x.zip' ) );
		$this->assertNull( Archive::format_from_name( 'x.rar' ) );
	}
}

/**
 * JSON encode for state round trips (WordPress-free).
 */
function wp_json( $data ) {
	return json_encode( $data );
}
