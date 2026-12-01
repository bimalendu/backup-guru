<?php
/**
 * Base test case with temp-dir helpers.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Tests;

use BackupGuru\Storage\BackupDir;

abstract class TestCase extends \PHPUnit\Framework\TestCase {

	/**
	 * Temp dir for this test.
	 *
	 * @var string
	 */
	protected $tmp;

	protected function setUp(): void {
		parent::setUp();
		$this->tmp = sys_get_temp_dir() . '/bguru-test-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->tmp, 0777, true );
	}

	protected function tearDown(): void {
		$this->rrmdir( $this->tmp );
		parent::tearDown();
	}

	protected function rrmdir( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$it = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $it as $file ) {
			$file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
		}
		rmdir( $dir );
	}

	/**
	 * Whether a shell command exists.
	 */
	protected function has_command( $cmd ) {
		return '' !== trim( (string) shell_exec( 'command -v ' . escapeshellarg( $cmd ) . ' 2>/dev/null' ) );
	}
}
