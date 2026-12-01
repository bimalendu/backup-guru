<?php
/**
 * Tests for CRC combine, path matching, resumable files and crypto.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Tests;

use BackupGuru\Archive\Archive;
use BackupGuru\Archive\TarFormat;
use BackupGuru\Crypto;
use BackupGuru\Util\Browser;
use BackupGuru\Util\Crc32;
use BackupGuru\Util\PathMatcher;
use BackupGuru\Util\ResumableFile;
use BackupGuru\Util\Size;

class UtilTest extends TestCase {

	public function test_crc32_combine() {
		$a = random_bytes( 12345 );
		$b = random_bytes( 999 );
		$this->assertSame( crc32( $a . $b ), Crc32::combine( crc32( $a ), crc32( $b ), strlen( $b ) ) );
		$this->assertSame( crc32( $b ), Crc32::combine( 0, crc32( $b ), strlen( $b ) ) );
		$this->assertSame( crc32( $a ), Crc32::combine( crc32( $a ), 0, 0 ) );

		$parts = str_split( random_bytes( 100000 ), 7777 );
		$crc   = 0;
		foreach ( $parts as $p ) {
			$crc = Crc32::combine( $crc, crc32( $p ), strlen( $p ) );
		}
		$this->assertSame( crc32( implode( '', $parts ) ), $crc );
	}

	public function test_browser_unpacks_downloads_only_in_safari() {
		$safari_mac = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.1 Safari/605.1.15';
		$safari_ios = 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.1 Mobile/15E148 Safari/604.1';
		$chrome     = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36';
		$edge       = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36 Edg/142.0.0.0';
		$firefox    = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:145.0) Gecko/20100101 Firefox/145.0';
		$crios      = 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/142.0.0.0 Mobile/15E148 Safari/604.1';
		$android    = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/142.0.0.0 Mobile Safari/537.36';

		$this->assertTrue( Browser::unpacks_downloads( $safari_mac ) );
		$this->assertTrue( Browser::unpacks_downloads( $safari_ios ) );
		foreach ( array( $chrome, $edge, $firefox, $crios, $android, '' ) as $ua ) {
			$this->assertFalse( Browser::unpacks_downloads( $ua ), $ua );
		}
	}

	public function test_strip_download_suffix() {
		$this->assertSame( 'a.zip', Archive::strip_download_suffix( 'a.zip.bguru' ) );
		$this->assertSame( 'a.tar.gz', Archive::strip_download_suffix( 'a.tar.gz.BGURU' ) );
		$this->assertSame( 'a.zip', Archive::strip_download_suffix( 'a.zip' ) );
		$this->assertSame( 'a.bguru', Archive::strip_download_suffix( 'a.bguru.bguru' ) );
		$this->assertSame( '.bguru', Archive::strip_download_suffix( '.bguru' ) );
		$this->assertSame( 'tar.bz2', Archive::format_from_name( Archive::strip_download_suffix( 'x.tar.bz2.bguru' ) ) );
	}

	public function test_size_units() {
		$this->assertSame( 1024, Size::KB );
		$this->assertSame( 1024 * Size::KB, Size::MB );
		$this->assertSame( 1024 * Size::MB, Size::GB );
		$this->assertSame( 1024 * Size::GB, Size::TB );
	}

	public function test_tar_pad_length() {
		$this->assertSame( 0, TarFormat::pad_length( 0 ) );
		$this->assertSame( 511, TarFormat::pad_length( 1 ) );
		$this->assertSame( 0, TarFormat::pad_length( TarFormat::BLOCK ) );
		$this->assertSame( 412, TarFormat::pad_length( 100 + TarFormat::BLOCK ) );
	}

	public function test_clamp_level() {
		$this->assertSame( Archive::MIN_LEVEL, Archive::clamp_level( 0 ) );
		$this->assertSame( 6, Archive::clamp_level( '6' ) );
		$this->assertSame( Archive::MAX_LEVEL, Archive::clamp_level( 42 ) );
	}

	public function test_crc32_of_matches_crc32() {
		foreach ( array( '', 'a', random_bytes( 1 ), random_bytes( 65535 ), random_bytes( 65536 * 3 + 17 ), str_repeat( "\0", 100000 ) ) as $data ) {
			$this->assertSame( crc32( $data ), Crc32::of( $data ), 'length ' . strlen( $data ) );
		}
	}

	public function test_path_matcher() {
		$m = new PathMatcher( array( '*/cache/*', '*.log', 'uploads/backup-guru-*', '*/node_modules/*' ) );
		$this->assertTrue( $m->excludes_dir( 'plugins/foo/cache' ) );
		$this->assertTrue( $m->excludes_dir( 'uploads/cache' ) );
		$this->assertTrue( $m->excludes_file( 'uploads/debug.log' ) );
		$this->assertTrue( $m->excludes_dir( 'uploads/backup-guru-abc' ) );
		$this->assertTrue( $m->excludes_dir( 'themes/x/node_modules' ) );
		$this->assertFalse( $m->excludes_dir( 'plugins/cachet' ) );
		$this->assertFalse( $m->excludes_file( 'uploads/2026/a.jpg' ) );
		$this->assertFalse( ( new PathMatcher( array() ) )->excludes_file( 'a' ) );
	}

	public function test_resumable_file_truncates_uncommitted_bytes() {
		$path = $this->tmp . '/f';
		$f    = new ResumableFile( $path );
		$f->write( 'hello' );
		$committed = $f->close();
		$f         = new ResumableFile( $path, $committed );
		$f->write( ' lost' );
		$f->close();
		$f = new ResumableFile( $path, $committed );
		$f->write( ' world' );
		$f->close();
		$this->assertSame( 'hello world', file_get_contents( $path ) );
	}

	public function test_crypto_round_trip() {
		$c      = new Crypto( 'salt-one' );
		$cipher = $c->encrypt( 'secret-value' );
		$this->assertStringStartsWith( Crypto::PREFIX, $cipher );
		$this->assertStringNotContainsString( 'secret-value', $cipher );
		$this->assertSame( 'secret-value', $c->decrypt( $cipher ) );
		$this->assertSame( '', ( new Crypto( 'salt-two' ) )->decrypt( $cipher ), 'wrong key must not decrypt' );
		$this->assertSame( '', $c->encrypt( '' ) );
		$this->assertSame( '', $c->decrypt( 'garbage' ) );
		$this->assertNotSame( $cipher, $c->encrypt( 'secret-value' ), 'nonce must be random' );
	}
}
