<?php
/**
 * Tests for the resumable directory scan.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Tests;

use BackupGuru\Files\FileScanner;
use BackupGuru\Job\Deadline;
use BackupGuru\Util\PathMatcher;

class FileScannerTest extends TestCase {

	private function tree() {
		$root  = $this->tmp . '/site';
		$files = array(
			'uploads/a.txt'           => 'a',
			'uploads/2026/01/b.jpg'   => 'bb',
			'uploads/2026/02/c.jpg'   => 'ccc',
			'uploads/cache/skip.txt'  => 'x',
			'uploads/debug.log'       => 'log',
			'uploads/z/deep/d/e.txt'  => 'eeee',
			'uploads/ünï.txt'         => 'raw name',
			'plugins/p/p.php'         => '<?php',
		);
		foreach ( $files as $rel => $content ) {
			if ( ! is_dir( dirname( "{$root}/{$rel}" ) ) ) {
				mkdir( dirname( "{$root}/{$rel}" ), 0777, true );
			}
			file_put_contents( "{$root}/{$rel}", $content );
		}
		symlink( $root . '/plugins', $root . '/uploads/link-to-plugins' );
		symlink( $root . '/uploads/a.txt', $root . '/uploads/link.txt' );
		return $root;
	}

	private function scan( $root, $budget, &$ticks ) {
		$list   = $this->tmp . '/files.ndjson';
		$cursor = array();
		$ticks  = 0;
		do {
			++$ticks;
			$cursor = json_decode( json_encode( $cursor ), true );
			$done   = FileScanner::run(
				$list,
				array(
					'uploads' => $root . '/uploads',
					'plugins' => $root . '/plugins',
				),
				new PathMatcher( array( '*/cache', '*.log' ) ),
				array(),
				0,
				$cursor,
				new Deadline( $budget )
			);
		} while ( ! $done && $ticks < 10000 );
		$rows = array();
		foreach ( file( $list ) as $line ) {
			$row    = json_decode( $line, true );
			$rows[] = array( FileScanner::decode( $row[0] ), $row[2] );
		}
		return array( $rows, $cursor );
	}

	public function test_depth_first_order_symlinks_and_exclusions() {
		$root = $this->tree();
		list( $rows, $cursor ) = $this->scan( $root, 60, $ticks );
		$names = array_column( $rows, 0 );
		$this->assertSame(
			array(
				'uploads/a.txt',
				'uploads/ünï.txt',
				'uploads/2026/01/b.jpg',
				'uploads/2026/02/c.jpg',
				'uploads/z/deep/d/e.txt',
				'plugins/p/p.php',
			),
			$names
		);
		$this->assertSame( 2, $cursor['skipped'], 'both symlinks are skipped' );
		$this->assertSame( 6, $cursor['files'] );
		$this->assertSame( 1 + 8 + 2 + 3 + 4 + 5, $cursor['bytes'] );
	}

	public function test_resume_gives_same_list() {
		$root = $this->tree();
		list( $all ) = $this->scan( $root, 60, $ticks );
		// A zero budget stops before every directory.
		list( $resumed ) = $this->scan( $root, 0, $ticks );
		$this->assertSame( $all, $resumed );
		$this->assertGreaterThan( 5, $ticks );
	}

	public function test_legacy_queue_cursor_is_converted() {
		$root   = $this->tree();
		$list   = $this->tmp . '/legacy.ndjson';
		$cursor = array(
			'queue'     => array( array( 'uploads', $root . '/uploads' ), array( 'plugins', $root . '/plugins' ) ),
			'committed' => 0,
			'files'     => 0,
			'bytes'     => 0,
			'skipped'   => 0,
			'dirs_done' => 0,
		);
		FileScanner::run( $list, array(), new PathMatcher( array() ), array(), 0, $cursor, new Deadline( 60 ) );
		$first = json_decode( strtok( file_get_contents( $list ), "\n" ), true );
		$this->assertSame( 'uploads/a.txt', $first[0], 'old front-first queues keep their order' );
	}
}
