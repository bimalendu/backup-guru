<?php
/**
 * Tests for URL rewriting on restore to another site, and serialized-data editing.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Tests;

use BackupGuru\Database\Exporter;
use BackupGuru\Database\UrlRewriter;
use BackupGuru\Util\SerializedText;

class UrlRewriterTest extends TestCase {

	private function rewriter() {
		return new UrlRewriter( array( 'http://old.test' => 'https://new.example' ) );
	}

	public function test_plain_text_variants() {
		$r = $this->rewriter();
		$this->assertSame( 'see https://new.example/a and https://new.example/b', $r->replace( 'see http://old.test/a and https://old.test/b' ) );
		$this->assertSame( '<img src="//new.example/x.jpg">', $r->replace( '<img src="//old.test/x.jpg">' ) );
		$this->assertSame( '{"url":"https:\/\/new.example\/p"}', $r->replace( '{"url":"http:\/\/old.test\/p"}' ) );
		$this->assertSame( 'u=https%3A%2F%2Fnew.example%2Fp', $r->replace( 'u=http%3A%2F%2Fold.test%2Fp' ) );
		$this->assertSame( 'old.test alone', $r->replace( 'old.test alone' ) );
		$this->assertSame( 'nothing here', $r->replace( 'nothing here' ) );
	}

	public function test_no_double_replacement_when_new_contains_old() {
		$r = new UrlRewriter( array( 'http://a.test' => 'http://a.test/sub' ) );
		$this->assertSame( 'http://a.test/sub/p', $r->replace( 'http://a.test/p' ) );
		$this->assertTrue( ( new UrlRewriter( array( 'http://a.test/' => 'http://a.test' ) ) )->is_active() === false );
	}

	public function test_site_url_with_subpath() {
		$r = new UrlRewriter(
			array(
				'http://old.test/wp' => 'http://new.test/core',
				'http://old.test'    => 'http://new.test',
			)
		);
		$this->assertSame( 'http://new.test/core/wp-admin http://new.test/page', $r->replace( 'http://old.test/wp/wp-admin http://old.test/page' ) );
	}

	public function test_serialized_values_keep_valid_lengths() {
		$r    = $this->rewriter();
		$obj  = new \stdClass();
		$obj->link = 'http://old.test/o';
		$data = array(
			'http://old.test/key' => 'http://old.test/v',
			'n'                   => 5,
			'f'                   => 1.5,
			'b'                   => true,
			'null'                => null,
			'nested'              => serialize( array( 'http://old.test/deep' ) ),
			'obj'                 => $obj,
		);
		$out = $r->replace( serialize( $data ) );
		$back = unserialize( $out, array( 'allowed_classes' => array( 'stdClass' ) ) );
		$this->assertIsArray( $back );
		$this->assertSame( 'https://new.example/v', $back['http://old.test/key'], 'keys are not rewritten' );
		$this->assertSame( array( 'https://new.example/deep' ), unserialize( $back['nested'] ) );
		$this->assertSame( 'https://new.example/o', $back['obj']->link );
		$this->assertSame( 5, $back['n'] );
		$this->assertSame( 1.5, $back['f'] );
		$this->assertTrue( $back['b'] );
		$this->assertNull( $back['null'] );
	}

	public function test_serialized_text_edge_cases() {
		$upper = static function ( $s ) {
			return strtoupper( $s );
		};
		$this->assertSame( 's:3:"ABC";', SerializedText::map( 's:3:"abc";', $upper ) );
		$this->assertSame( 'a:1:{i:0;s:4:""Q";";}', SerializedText::map( 'a:1:{i:0;s:4:""q";";}', $upper ), 'quotes and ";" inside strings' );
		$custom = 'C:11:"ArrayObject":21:{x:i:0;a:0:{};m:a:0:{}}';
		$this->assertSame( $custom, SerializedText::map( $custom, $upper ), 'Serializable payloads are left as they are' );
		$this->assertSame( 'a:2:{i:0;O:8:"stdClass":0:{}i:1;r:2;}', SerializedText::map( 'a:2:{i:0;O:8:"stdClass":0:{}i:1;r:2;}', $upper ) );
		$this->assertSame( 'd:-INF;', SerializedText::map( 'd:-INF;', $upper ) );
		foreach ( array( '', 's:9:"abc";', 'a:1:{i:0;}', 's:3:"abc"', 'i:1;x', 'hello', 'b:2;' ) as $bad ) {
			$this->assertNull( SerializedText::map( $bad, $upper ), $bad );
		}
		// Invalid serialized data falls back to a plain replacement.
		$this->assertSame( 's:99:"https://new.example";', $this->rewriter()->replace( 's:99:"http://old.test";' ) );
	}

	public function test_rewrite_insert() {
		$r   = $this->rewriter();
		$ser = serialize( array( 'http://old.test/s' ) );
		$sql = "INSERT INTO `wp_posts` (`ID`,`post_content`,`guid`,`meta`,`bin`) VALUES "
			. "(1,'it\\'s <a href=\\\"http://old.test/p\\\">x</a>\\nline\\\\two','http://old.test/?p=1','" . Exporter::escape( $ser ) . "',0x0a),"
			. "(2,NULL,'http://old.test/?p=2','',0x6f6c642e74657374),"
			. "(3,'no url, (really)','x','y',NULL);";
		$out = $r->rewrite_insert( $sql );
		$this->assertStringContainsString( "'it\\'s <a href=\\\"https://new.example/p\\\">x</a>\\nline\\\\two'", $out );
		$this->assertStringContainsString( "'http://old.test/?p=1'", $out, 'guid is left alone' );
		$this->assertStringContainsString( "'http://old.test/?p=2'", $out );
		$this->assertStringContainsString( "'" . Exporter::escape( serialize( array( 'https://new.example/s' ) ) ) . "'", $out );
		$this->assertStringContainsString( ",0x0a),(2,NULL,", $out );
		$this->assertStringEndsWith( "(3,'no url, (really)','x','y',NULL);", $out );

		$same = "INSERT INTO `t` (`a`) VALUES ('http://elsewhere.test');";
		$this->assertSame( $same, $r->rewrite_insert( $same ) );
		$broken = "INSERT INTO `t` (`a`) VALUES ('http://old.test";
		$this->assertSame( $broken, $r->rewrite_insert( $broken ), 'unparsable statements are left alone' );
		$odd = "INSERT INTO `t``q` (`a``b`,`c`) VALUES ('http://old.test',''),('','http://old.test');";
		$this->assertSame( "INSERT INTO `t``q` (`a``b`,`c`) VALUES ('https://new.example',''),('','https://new.example');", $r->rewrite_insert( $odd ) );
	}
}
