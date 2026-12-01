<?php
/**
 * Tests for the multi-member gzip/bzip2 reader.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Tests;

use BackupGuru\Archive\MemberStream;

class MemberStreamTest extends TestCase {

	public function codecs() {
		return array(
			'gz'  => array( 'gz' ),
			'bz2' => array( 'bz2' ),
		);
	}

	/**
	 * Members whose payloads contain the other format's and their own magic
	 * bytes, plus incompressible data.
	 */
	private function members() {
		mt_srand( 3 );
		$out = array();
		for ( $i = 0; $i < 6; $i++ ) {
			$random = '';
			for ( $j = 0; $j < 50000 + $i * 7919; $j += 4 ) {
				$random .= pack( 'N', mt_rand() );
			}
			$out[] = str_repeat( "\x1f\x8b\x08\x00\x00\x00\x00\x00BZh91AY&SY", 500 + $i ) . $random . "member {$i}";
		}
		return $out;
	}

	private function write( $codec, array $members ) {
		$path = $this->tmp . '/stream.' . $codec;
		$data = '';
		foreach ( $members as $m ) {
			$data .= 'bz2' === $codec ? bzcompress( $m, 9 ) : gzencode( $m, 6 );
		}
		file_put_contents( $path, $data );
		return $path;
	}

	/**
	 * @dataProvider codecs
	 */
	public function test_reads_all_members_with_resume( $codec ) {
		$members = $this->members();
		$path    = $this->write( $codec, $members );
		$expect  = implode( '', $members );

		// Resume after every read, with read sizes that straddle member boundaries.
		$pos    = array( 0, 0 );
		$out    = '';
		$sizes  = array( 1, 511, 65536, 100003, 7 );
		$i      = 0;
		do {
			$stream = new MemberStream( $path, $codec, $pos[0], $pos[1] );
			$chunk  = $stream->read( $sizes[ $i++ % count( $sizes ) ] );
			$out   .= $chunk;
			$pos    = $stream->position();
			unset( $stream );
		} while ( '' !== $chunk );
		$this->assertSame( md5( $expect ), md5( $out ) );
		$this->assertSame( strlen( $expect ), strlen( $out ) );
	}

	/**
	 * @dataProvider codecs
	 */
	public function test_position_points_at_each_member( $codec ) {
		$members = $this->members();
		$path    = $this->write( $codec, $members );
		$stream  = new MemberStream( $path, $codec );
		$offsets = array();
		foreach ( $members as $m ) {
			$this->assertSame( $m, $stream->read( strlen( $m ) ) );
			$offsets[] = $stream->position();
		}
		// Every boundary is (next member offset, 0), and the last is EOF.
		$compressed = 0;
		foreach ( $members as $k => $m ) {
			$compressed += strlen( 'bz2' === $codec ? bzcompress( $m, 9 ) : gzencode( $m, 6 ) );
			$this->assertSame( array( $compressed, 0 ), $offsets[ $k ] );
		}
		$this->assertSame( '', $stream->read( 10 ) );
	}

	/**
	 * @dataProvider codecs
	 */
	public function test_truncated_input_throws( $codec ) {
		$path = $this->write( $codec, $this->members() );
		$size = filesize( $path );
		$fh   = fopen( $path, 'r+b' );
		ftruncate( $fh, $size - 1000 );
		fclose( $fh );
		$this->expectException( \RuntimeException::class );
		$stream = new MemberStream( $path, $codec );
		while ( '' !== $stream->read( 1048576 ) ) {
			// Read to the end.
		}
	}
}
