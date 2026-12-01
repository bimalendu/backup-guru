<?php
/**
 * Tests for the FTPS (curl) MLSD parser.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Tests;

use BackupGuru\Destinations\FtpsCurl;

class FtpsCurlTest extends TestCase {

	public function test_parse_mlsd() {
		$body = "type=file;size=13;modify=20261130064807;UNIX.mode=0644; x.txt\r\n"
			. "type=pdir;sizd=4096;modify=20261130064807; ..\r\n"
			. "type=cdir;sizd=4096;modify=20261130064807; .\r\n"
			. "Type=File;Size=5;Modify=20261130064807.123; name with spaces.zip\r\n"
			. "type=dir;modify=20261130064807; subdir\r\n"
			. "\r\n";
		$this->assertSame(
			array(
				array(
					'name' => 'x.txt',
					'size' => 13,
					'time' => gmmktime( 6, 48, 7, 11, 30, 2026 ),
				),
				array(
					'name' => 'name with spaces.zip',
					'size' => 5,
					'time' => gmmktime( 6, 48, 7, 11, 30, 2026 ),
				),
			),
			FtpsCurl::parse_mlsd( $body )
		);
	}
}
