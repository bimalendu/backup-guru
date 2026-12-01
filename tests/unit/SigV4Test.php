<?php
/**
 * SigV4 against the example request in the AWS S3 documentation
 * ("Example: GET Object" in "Signature Calculations for the Authorization Header").
 *
 * @package BackupGuru
 */

namespace BackupGuru\Tests;

use BackupGuru\Destinations\S3\SigV4;

class SigV4Test extends TestCase {

	public function test_aws_documentation_get_object_example() {
		$headers = SigV4::sign(
			'GET',
			'/test.txt',
			array(),
			array(
				'host'  => 'examplebucket.s3.amazonaws.com',
				'range' => 'bytes=0-9',
			),
			SigV4::EMPTY_HASH,
			'AKIAIOSFODNN7EXAMPLE',
			'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
			'us-east-1',
			gmmktime( 0, 0, 0, 5, 24, 2013 )
		);
		$this->assertSame(
			'AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request, SignedHeaders=host;range;x-amz-content-sha256;x-amz-date, Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41',
			$headers['authorization']
		);
	}

	public function test_canonical_query_and_path() {
		$this->assertSame( 'list-type=2&prefix=a%2Fb%20c&uploads=', SigV4::canonical_query( array( 'uploads' => '', 'prefix' => 'a/b c', 'list-type' => 2 ) ) );
		$this->assertSame( '/bucket/my%20file%2B1.zip', SigV4::encode_path( '/bucket/my file+1.zip' ) );
	}
}
