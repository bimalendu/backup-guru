<?php
/**
 * Archive pipeline benchmark: file scan, archive write and archive read for
 * every format, on a fixture of many small files plus one large file.
 *
 * Usage: php tests/bench/archive.php [small_files=20000] [big_mb=200]
 *
 * Each phase runs the real resumable code paths with a tick budget, suspending
 * and resuming the writer/reader between ticks as separate requests would.
 *
 * @package BackupGuru
 */

// phpcs:ignoreFile -- Developer tool, not shipped.

require dirname( __DIR__, 2 ) . '/vendor/autoload.php';

use BackupGuru\Archive\Archive;
use BackupGuru\Files\FileScanner;
use BackupGuru\Job\Deadline;
use BackupGuru\Util\PathMatcher;

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data, $flags = 0 ) {
		return json_encode( $data, $flags );
	}
}

$small  = isset( $argv[1] ) ? (int) $argv[1] : 20000;
$big_mb = isset( $argv[2] ) ? (int) $argv[2] : 200;
$tick   = 2.0; // Seconds per simulated request.
$base   = sys_get_temp_dir() . '/bguru-bench';
$root   = $base . '/fixture';
$work   = $base . '/work';

/**
 * Time a callable.
 */
function bench( $label, callable $fn ) {
	$t   = microtime( true );
	$res = $fn();
	printf( "  %-28s %8.2f s%s\n", $label, microtime( true ) - $t, null === $res ? '' : '  ' . $res );
}

// Fixture (cached between runs: same arguments, same files).
$marker = $root . "/.fixture-{$small}-{$big_mb}";
if ( ! file_exists( $marker ) ) {
	echo "Building fixture ({$small} small files, {$big_mb} MB file)...\n";
	exec( 'rm -rf ' . escapeshellarg( $root ) );
	mt_srand( 7 );
	for ( $i = 0; $i < $small; $i++ ) {
		$dir = sprintf( '%s/uploads/%04d/%02d', $root, 2000 + ( $i % 20 ), intdiv( $i, 20 ) % 12 + 1 );
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0777, true );
		}
		// Mix of text-like (compressible) and random (incompressible) content, 1-16 KB.
		$len = 1024 + mt_rand( 0, 15 * 1024 );
		if ( $i % 3 ) {
			$data = substr( str_repeat( "<?php // line {$i} of a typical plugin file\n", 1 + (int) ( $len / 40 ) ), 0, $len );
			$name = "file-{$i}.php";
		} else {
			$data = random_bytes( $len );
			$name = "img-{$i}.jpg";
		}
		file_put_contents( "{$dir}/{$name}", $data );
	}
	mkdir( $root . '/plugins/big', 0777, true );
	$fh   = fopen( $root . '/plugins/big/big.bin', 'wb' );
	$text = str_repeat( 'Compressible text block. ', 2000 );
	for ( $mb = 0; $mb < $big_mb; $mb++ ) {
		// Half random, half text: realistic compression work.
		fwrite( $fh, random_bytes( 524288 ) . substr( str_repeat( $text, 11 ), 0, 524288 ) );
	}
	fclose( $fh );
	touch( $marker );
}

exec( 'rm -rf ' . escapeshellarg( $work ) );
mkdir( $work, 0777, true );
$list = $work . '/files.ndjson';
printf( "PHP %s, %d small files + %d MB, %.1f s ticks\n", PHP_VERSION, $small, $big_mb, $tick );

bench(
	'scan',
	function () use ( $list, $root, $tick ) {
		$cursor = array();
		$ticks  = 0;
		do {
			++$ticks;
			$cursor = json_decode( json_encode( $cursor ), true );
			$done   = FileScanner::run( $list, array( 'files' => $root ), new PathMatcher( array() ), array(), 0, $cursor, new Deadline( $tick ) );
		} while ( ! $done );
		return sprintf( '%d files, %d ticks', $cursor['files'], $ticks );
	}
);

foreach ( array( 'zip', 'tar.gz', 'tar.bz2' ) as $format ) {
	if ( ! Archive::can_write( $format ) ) {
		continue;
	}
	$path = $work . '/bench.' . Archive::extension( $format );
	echo "{$format}\n";
	bench(
		'write',
		function () use ( $format, $path, $list, $tick ) {
			$state = array();
			$file  = null;
			$fh    = fopen( $list, 'rb' );
			$ticks = 0;
			while ( true ) {
				++$ticks;
				$writer   = Archive::writer( $format, $path, json_decode( json_encode( $state ), true ) );
				$deadline = new Deadline( $tick );
				$finished = false;
				while ( ! $deadline->passed() ) {
					if ( null === $file ) {
						$line = fgets( $fh );
						if ( false === $line ) {
							$finished = true;
							break;
						}
						list( $rel, $abs, $size, $mtime ) = json_decode( $line, true );
						$file = array( FileScanner::decode( $rel ), FileScanner::decode( $abs ), $size, $mtime, 0 );
						if ( $size <= 4194304 ) { // Mirrors CreateArchive's small-file path.
							$writer->begin_entry( $file[0], $file[2], $file[3] );
							$writer->write( (string) file_get_contents( $file[1], false, null, 0, $size ) );
							$writer->end_entry();
							$file = null;
							continue;
						}
						$writer->begin_entry( $file[0], $file[2], $file[3] );
					}
					$in = fopen( $file[1], 'rb' );
					fseek( $in, $file[4] );
					while ( $file[4] < $file[2] && ! $deadline->passed() ) {
						$chunk = fread( $in, (int) min( 4194304, $file[2] - $file[4] ) );
						$writer->write( $chunk );
						$file[4] += strlen( $chunk );
					}
					fclose( $in );
					if ( $file[4] < $file[2] ) {
						break;
					}
					$writer->end_entry();
					$file = null;
				}
				if ( $finished ) {
					$size = $writer->finalize();
					break;
				}
				$state = $writer->suspend();
			}
			fclose( $fh );
			return sprintf( '%.1f MB, %d ticks', $size / 1048576, $ticks );
		}
	);
	bench(
		'read',
		function () use ( $format, $path, $tick ) {
			$state = array();
			$bytes = 0;
			$n     = 0;
			$ticks = 0;
			while ( true ) {
				++$ticks;
				$reader   = Archive::reader( $format, $path, json_decode( json_encode( $state ), true ) );
				$deadline = new Deadline( $tick );
				$eof      = false;
				while ( ! $deadline->passed() ) {
					$entry = $reader->current();
					if ( null === $entry || $entry['offset'] >= $entry['size'] ) {
						if ( null === $reader->next_entry() ) {
							$eof = true;
							break;
						}
						++$n;
						continue;
					}
					$bytes += strlen( $reader->read( 1048576 ) );
				}
				if ( $eof ) {
					break;
				}
				$state = $reader->state();
			}
			return sprintf( '%d entries, %.1f MB, %d ticks', $n, $bytes / 1048576, $ticks );
		}
	);
}
exec( 'rm -rf ' . escapeshellarg( $work ) );
