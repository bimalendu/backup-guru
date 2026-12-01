<?php
/**
 * Tests for the S3 multipart layout helpers.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Tests;

use BackupGuru\Destinations\S3;

class S3MultipartTest extends TestCase {

	const MIB = 1048576;

	public function test_part_size_limits() {
		// Preferred size is clamped to [5 MiB, 5 GiB].
		$this->assertSame( 5 * self::MIB, S3::part_size( 100 * self::MIB, 1 ) );
		$this->assertSame( 8 * self::MIB, S3::part_size( 100 * self::MIB, 8 * self::MIB ) );
		$this->assertSame( 5368709120, S3::part_size( 100 * self::MIB, PHP_INT_MAX ) );

		// Grows in whole MiB so the file fits in 10,000 parts.
		$size = 100 * 1024 * self::MIB; // 100 GiB.
		$part = S3::part_size( $size, 8 * self::MIB );
		$this->assertSame( 11 * self::MIB, $part );
		$this->assertLessThanOrEqual( 10000, S3::part_count( $size, $part ) );

		// Exactly at the limit.
		$this->assertSame( 10000, S3::part_count( 10000 * 8 * self::MIB, S3::part_size( 10000 * 8 * self::MIB, 8 * self::MIB ) ) );
		$this->assertSame( 9 * self::MIB, S3::part_size( 10000 * 8 * self::MIB + 1, 8 * self::MIB ) );

		// Largest allowed object.
		$this->assertLessThanOrEqual( 10000, S3::part_count( 5497558138880, S3::part_size( 5497558138880, 8 * self::MIB ) ) );
	}

	public function test_object_over_5_tib_is_rejected() {
		$this->expectException( \RuntimeException::class );
		S3::part_size( 5497558138880 + 1, 8 * self::MIB );
	}

	public function test_part_ranges_cover_the_file() {
		foreach ( array( 1, 5 * self::MIB, 5 * self::MIB + 1, 40 * self::MIB + 12345 ) as $size ) {
			$part  = 5 * self::MIB;
			$total = S3::part_count( $size, $part );
			$next  = 0;
			for ( $n = 1; $n <= $total; $n++ ) {
				list( $offset, $length ) = S3::part_range( $n, $size, $part );
				$this->assertSame( $next, $offset );
				$this->assertGreaterThan( 0, $length );
				if ( $n < $total ) {
					$this->assertSame( $part, $length, 'only the last part may be short' );
				}
				$next += $length;
			}
			$this->assertSame( $size, $next );
		}
	}

	public function test_complete_xml_is_sorted_and_escaped() {
		$xml = S3::complete_xml(
			array(
				3 => '"c"',
				1 => '"a&b"',
				2 => '"b"',
			)
		);
		$this->assertSame(
			'<CompleteMultipartUpload><Part><PartNumber>1</PartNumber><ETag>&quot;a&amp;b&quot;</ETag></Part><Part><PartNumber>2</PartNumber><ETag>&quot;b&quot;</ETag></Part><Part><PartNumber>3</PartNumber><ETag>&quot;c&quot;</ETag></Part></CompleteMultipartUpload>',
			$xml
		);
		$this->assertNotFalse( simplexml_load_string( $xml ) );
	}

	public function test_normalize_state_converts_legacy_list_and_survives_json() {
		$size   = 20 * self::MIB;
		$legacy = array(
			'upload_id' => 'u',
			'part_size' => 8 * self::MIB,
			'offset'    => 16 * self::MIB,
			'etags'     => array( '"1"', '"2"' ),
		);
		$state  = S3::normalize_state( $legacy, $size );
		$this->assertSame( array( 1 => '"1"', 2 => '"2"' ), $state['etags'] );
		$this->assertSame( 16 * self::MIB, $state['offset'] );

		// Part-number maps keep their keys through the job's JSON persistence.
		$state['etags'][3] = '"3"';
		unset( $state['etags'][1] );
		$round = S3::normalize_state( json_decode( json_encode( $state ), true ), $size );
		$this->assertSame( array( 2 => '"2"', 3 => '"3"' ), $round['etags'] );
		$this->assertSame( 8 * self::MIB + 4 * self::MIB, $round['offset'], 'offset counts acknowledged bytes' );
	}
}
