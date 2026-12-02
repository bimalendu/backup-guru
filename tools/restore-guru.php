<?php
/**
 * Restore Guru: install WordPress on an empty server and restore a Backup Guru backup.
 *
 * Put this file, the Backup Guru plugin zip (backup-guru-x.y.z.zip), the
 * License Guru plugin zip (license-guru-x.y.z.zip) and the backup archive in
 * the empty web root, then open restore-guru.php in a browser.
 * The form asks for the site URL and the database. The work runs in a
 * background PHP CLI process using WP-CLI, and the page shows its progress:
 *
 *   1. get WP-CLI (from PATH, or download wp-cli.phar)
 *   2. download WordPress
 *   3. create wp-config.php
 *   4. install WordPress (temporary admin; the backup brings its own users)
 *   5. install and activate License Guru, then Backup Guru, from their zips
 *      (Backup Guru only runs while License Guru is active)
 *   6. move the archive into Backup Guru's backups folder
 *   7. wp backup-guru restore
 *   8. write .htaccess on Apache, then delete this script and its files
 *
 * The database password is never written to disk or put on a command line: the
 * worker gets it in its environment and passes it to WP-CLI on stdin.
 *
 * Standalone (no WordPress needed), PHP 7.4+. Not part of the plugin zip.
 *
 * @package BackupGuru
 */

const RGURU_ROOT          = __DIR__;
const RGURU_WORK          = __DIR__ . '/.restore-guru';
const RGURU_WPCLI_URL     = 'https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar';
const RGURU_HTTP_TIMEOUT  = 300;     // Seconds allowed for downloading wp-cli.phar.
const RGURU_POLL_MS       = 3000;    // Progress page refresh interval.
const RGURU_LOG_TAIL      = 20000;   // Bytes of the log shown on the progress page.
const RGURU_STALL_SECONDS = 900;     // A running job with no log output for this long can be started over.
const RGURU_CLEANUP_DELAY = 10;      // Seconds the finished worker waits so the page can show the result before the script deletes itself.
const RGURU_RANDOM_BYTES  = 12;      // Entropy of the temporary admin name and password.
const RGURU_MAX_DB_NAME   = 64;      // MySQL identifier limit.
const RGURU_ARCHIVE_RE    = '/\.(zip|tar\.gz|tar\.bz2)(\.bguru)?$/i';
const RGURU_PLUGIN_RE     = '/^backup-guru(-\d[\w.-]*)?\.zip$/i';
const RGURU_LICENSE_RE    = '/^license-guru(-\d[\w.-]*)?\.zip$/i';
const RGURU_STEPS         = array(
	'wpcli'    => 'Getting WP-CLI',
	'core'     => 'Downloading WordPress',
	'config'   => 'Creating wp-config.php',
	'install'  => 'Installing WordPress',
	'plugin'   => 'Installing License Guru and Backup Guru',
	'archive'  => 'Moving the backup into place',
	'restore'  => 'Restoring the backup',
	'finish'   => 'Finishing',
);

if ( 'cli' === PHP_SAPI ) {
	if ( isset( $argv[1] ) && 'run' === $argv[1] ) {
		rguru_worker();
	} else {
		fwrite( STDERR, "Open restore-guru.php in a browser to use it.\n" );
	}
	exit;
}
rguru_web();

/*
 * ---------------------------------------------------------------------------
 * Shared helpers
 * ---------------------------------------------------------------------------
 */

/**
 * Escape for HTML.
 *
 * @param string $text Text.
 * @return string
 */
function rguru_h( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

/**
 * Path of a file in the working folder.
 *
 * @param string $name File name.
 * @return string
 */
function rguru_file( $name ) {
	return RGURU_WORK . '/' . $name;
}

/**
 * Create the working folder, closed to web visitors.
 */
function rguru_make_work_dir() {
	if ( ! is_dir( RGURU_WORK ) ) {
		mkdir( RGURU_WORK, 0700 );
	}
	file_put_contents( rguru_file( '.htaccess' ), "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
	file_put_contents( rguru_file( 'index.html' ), '' );
}

/**
 * Read a JSON file from the working folder.
 *
 * @param string $name File name.
 * @return array
 */
function rguru_read( $name ) {
	$path = rguru_file( $name );
	$data = is_file( $path ) ? json_decode( (string) file_get_contents( $path ), true ) : null;
	return is_array( $data ) ? $data : array();
}

/**
 * Write a JSON file to the working folder atomically.
 *
 * @param string $name File name.
 * @param array  $data Data.
 */
function rguru_write( $name, array $data ) {
	$path = rguru_file( $name );
	file_put_contents( $path . '.tmp', json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	rename( $path . '.tmp', $path );
}

/**
 * Backup archives next to this script.
 *
 * @return string[] File names.
 */
function rguru_archives() {
	$out = array();
	foreach ( (array) scandir( RGURU_ROOT ) as $name ) {
		if ( is_file( RGURU_ROOT . '/' . $name ) && preg_match( RGURU_ARCHIVE_RE, $name ) && ! preg_match( RGURU_PLUGIN_RE, $name ) && ! preg_match( RGURU_LICENSE_RE, $name ) ) {
			$out[] = $name;
		}
	}
	return $out;
}

/**
 * Plugin zips next to this script.
 *
 * @param string $re File name pattern (RGURU_PLUGIN_RE or RGURU_LICENSE_RE).
 * @return string[] File names.
 */
function rguru_plugin_zips( $re = RGURU_PLUGIN_RE ) {
	$out = array();
	foreach ( (array) scandir( RGURU_ROOT ) as $name ) {
		if ( is_file( RGURU_ROOT . '/' . $name ) && preg_match( $re, $name ) ) {
			$out[] = $name;
		}
	}
	return $out;
}

/**
 * Run a command without a shell.
 *
 * @param string[]    $argv    Program and arguments.
 * @param string|null $stdin   Text for standard input.
 * @param bool        $capture Return standard output instead of writing it to $sink.
 * @param string      $sink    File that receives standard error (and output when not captured).
 * @return array [exit code, captured output].
 */
function rguru_proc( array $argv, $stdin = null, $capture = false, $sink = '/dev/null' ) {
	$spec = array(
		0 => null === $stdin ? array( 'file', '/dev/null', 'r' ) : array( 'pipe', 'r' ),
		1 => $capture ? array( 'pipe', 'w' ) : array( 'file', $sink, 'a' ),
		2 => array( 'file', $sink, 'a' ),
	);
	$proc = @proc_open( $argv, $spec, $pipes, RGURU_ROOT ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	if ( ! is_resource( $proc ) ) {
		return array( -1, '' );
	}
	if ( null !== $stdin ) {
		fwrite( $pipes[0], $stdin );
		fclose( $pipes[0] );
	}
	$out = $capture ? (string) stream_get_contents( $pipes[1] ) : '';
	if ( $capture ) {
		fclose( $pipes[1] );
	}
	return array( proc_close( $proc ), $out );
}

/**
 * Version of a PHP binary, if it is the command line PHP.
 *
 * @param string $php Path.
 * @return string|null
 */
function rguru_php_version( $php ) {
	if ( '' === $php || ! is_file( $php ) || ! is_executable( $php ) ) {
		return null;
	}
	list( $code, $out ) = rguru_proc( array( $php, '-r', 'echo PHP_SAPI, " ", PHP_VERSION;' ), null, true );
	return ( 0 === $code && preg_match( '/^cli (\S+)$/', trim( $out ), $m ) ) ? $m[1] : null;
}

/**
 * Find the command line PHP, preferring the web server's PHP version.
 *
 * @return string Path, or '' if none was found.
 */
function rguru_find_php() {
	$ver        = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
	$candidates = array();
	if ( ! preg_match( '/fpm|cgi|httpd|apache|litespeed|lsphp/i', basename( PHP_BINARY ) ) ) {
		$candidates[] = PHP_BINARY;
	}
	$candidates[] = dirname( PHP_BINARY, 2 ) . '/bin/php'; // php-fpm lives in sbin/, php in bin/.
	foreach ( array( PHP_BINDIR, '/usr/local/bin', '/usr/bin', '/opt/homebrew/bin', '/opt/cpanel/ea-php' . str_replace( '.', '', $ver ) . '/root/usr/bin' ) as $dir ) {
		$candidates[] = $dir . '/php' . $ver;
		$candidates[] = $dir . '/php';
	}
	foreach ( array_unique( $candidates ) as $php ) {
		if ( null !== rguru_php_version( $php ) ) {
			return $php;
		}
	}
	return '';
}

/**
 * Delete a folder and its contents.
 *
 * @param string $dir Folder.
 */
function rguru_rrmdir( $dir ) {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	foreach ( (array) scandir( $dir ) as $name ) {
		if ( '.' === $name || '..' === $name ) {
			continue;
		}
		$path = $dir . '/' . $name;
		is_dir( $path ) && ! is_link( $path ) ? rguru_rrmdir( $path ) : unlink( $path );
	}
	rmdir( $dir );
}

/*
 * ---------------------------------------------------------------------------
 * Worker (php restore-guru.php run)
 * ---------------------------------------------------------------------------
 */

/**
 * Append a line to the log.
 *
 * @param string $line Text.
 */
function rguru_log( $line ) {
	file_put_contents( rguru_file( 'log.txt' ), '[' . gmdate( 'H:i:s' ) . '] ' . $line . "\n", FILE_APPEND );
}

/**
 * Update status.json.
 *
 * @param array $changes Keys to set.
 */
function rguru_status( array $changes ) {
	rguru_write( 'status.json', array_merge( rguru_read( 'status.json' ), $changes, array( 'updated' => time() ) ) );
}

/**
 * Full WP-CLI command line for this folder.
 *
 * @param array    $ctx  Worker context.
 * @param string[] $args WP-CLI arguments.
 * @return string[]
 */
function rguru_wp_argv( array $ctx, array $args ) {
	$argv = array_merge( $ctx['wp'], $args, array( '--path=' . RGURU_ROOT ) );
	if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
		$argv[] = '--allow-root';
	}
	return $argv;
}

/**
 * Run WP-CLI on this folder.
 *
 * @param array       $ctx     Worker context.
 * @param string[]    $args    WP-CLI arguments (never secrets: they are logged).
 * @param string|null $stdin   Standard input (for --prompt values).
 * @param bool        $capture Return standard output.
 * @return string Captured output.
 * @throws RuntimeException When the command fails.
 */
function rguru_wp( array $ctx, array $args, $stdin = null, $capture = false ) {
	rguru_log( '$ wp ' . implode( ' ', $args ) );
	list( $code, $out ) = rguru_proc( rguru_wp_argv( $ctx, $args ), $stdin, $capture, rguru_file( 'log.txt' ) );
	if ( 0 !== $code ) {
		throw new RuntimeException( sprintf( '"wp %s" failed (exit code %d). See the log for details.', implode( ' ', array_slice( $args, 0, 2 ) ), $code ) );
	}
	return $out;
}

/**
 * Run every step, recording progress in status.json.
 */
function rguru_worker() {
	set_time_limit( 0 );
	$settings = rguru_read( 'settings.json' );
	if ( empty( $settings ) ) {
		fwrite( STDERR, "No settings: start from the form.\n" );
		return;
	}
	$ctx = array_merge(
		$settings,
		array(
			'db_pass' => (string) getenv( 'RGURU_DBPASS' ),
			'wp'      => array(),
		)
	);
	putenv( 'RGURU_DBPASS' ); // Not needed by the commands below.

	foreach ( RGURU_STEPS as $step => $label ) {
		rguru_status(
			array(
				'state' => 'running',
				'step'  => $step,
			)
		);
		rguru_log( '== ' . $label );
		try {
			call_user_func_array( 'rguru_step_' . $step, array( &$ctx ) );
		} catch ( Throwable $e ) {
			rguru_log( 'ERROR: ' . $e->getMessage() );
			rguru_put_archive_back( $ctx );
			rguru_status(
				array(
					'state'   => 'failed',
					'message' => $e->getMessage(),
				)
			);
			return;
		}
	}
	rguru_log( 'Done.' );
	rguru_status(
		array(
			'state'   => 'completed',
			'message' => 'The site is restored.',
		)
	);
	sleep( RGURU_CLEANUP_DELAY );
	rguru_cleanup( $ctx );
}

/**
 * Step: use WP-CLI from PATH, or download wp-cli.phar.
 *
 * @param array $ctx Worker context.
 * @throws RuntimeException When WP-CLI is not available.
 */
function rguru_step_wpcli( array &$ctx ) {
	list( $code, $out ) = rguru_proc( array( 'wp', '--version' ), null, true );
	if ( 0 === $code && false !== strpos( $out, 'WP-CLI' ) ) {
		$ctx['wp'] = array( 'wp' );
		rguru_log( 'Using ' . trim( $out ) . ' from PATH.' );
		return;
	}
	$phar = rguru_file( 'wp-cli.phar' );
	if ( ! is_file( $phar ) ) {
		rguru_log( 'Downloading ' . RGURU_WPCLI_URL );
		rguru_download( RGURU_WPCLI_URL, $phar );
	}
	$ctx['wp']          = array( $ctx['php'], $phar );
	list( $code, $out ) = rguru_proc( array( $ctx['php'], $phar, '--version' ), null, true, rguru_file( 'log.txt' ) );
	if ( 0 !== $code || false === strpos( $out, 'WP-CLI' ) ) {
		unlink( $phar );
		throw new RuntimeException( 'The downloaded wp-cli.phar does not run.' );
	}
	rguru_log( 'Using ' . trim( $out ) . '.' );
}

/**
 * Download a URL to a file.
 *
 * @param string $url  URL.
 * @param string $dest File.
 * @throws RuntimeException On failure.
 */
function rguru_download( $url, $dest ) {
	$ok = false;
	if ( function_exists( 'curl_init' ) ) {
		$fh = fopen( $dest . '.part', 'wb' );
		$ch = curl_init( $url );
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_FILE           => $fh,
				CURLOPT_FOLLOWLOCATION => true,
				CURLOPT_FAILONERROR    => true,
				CURLOPT_TIMEOUT        => RGURU_HTTP_TIMEOUT,
			)
		);
		$ok    = curl_exec( $ch );
		$error = curl_error( $ch );
		curl_close( $ch );
		fclose( $fh );
	} else {
		$context = stream_context_create( array( 'http' => array( 'timeout' => RGURU_HTTP_TIMEOUT ) ) );
		$ok      = @copy( $url, $dest . '.part', $context ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$error   = $ok ? '' : 'allow_url_fopen is off or the server is unreachable';
	}
	if ( ! $ok ) {
		@unlink( $dest . '.part' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		throw new RuntimeException( sprintf( 'Could not download %s: %s. Install WP-CLI on the server (as "wp" on PATH) and start over.', $url, $error ) );
	}
	rename( $dest . '.part', $dest );
}

/**
 * Step: download WordPress (skipped when it is already there).
 *
 * @param array $ctx Worker context.
 */
function rguru_step_core( array &$ctx ) {
	if ( is_file( RGURU_ROOT . '/wp-includes/version.php' ) ) {
		rguru_log( 'WordPress files are already here.' );
		return;
	}
	rguru_wp( $ctx, array( 'core', 'download' ) );
}

/**
 * Step: create wp-config.php (the password goes to WP-CLI on stdin).
 *
 * @param array $ctx Worker context.
 */
function rguru_step_config( array &$ctx ) {
	if ( is_file( RGURU_ROOT . '/wp-config.php' ) && is_file( rguru_file( 'config-created' ) ) ) {
		rguru_log( 'wp-config.php was created by an earlier attempt.' );
		return;
	}
	$args = array( 'config', 'create', '--dbname=' . $ctx['db_name'], '--dbuser=' . $ctx['db_user'], '--dbhost=' . $ctx['db_host'], '--dbprefix=' . $ctx['db_prefix'], '--skip-check', '--force' );
	if ( '' === $ctx['db_pass'] ) {
		rguru_wp( $ctx, array_merge( $args, array( '--dbpass=' ) ) );
	} else {
		rguru_wp( $ctx, array_merge( $args, array( '--prompt=dbpass' ) ), $ctx['db_pass'] . "\n" );
	}
	touch( rguru_file( 'config-created' ) );
}

/**
 * Step: install WordPress with a temporary admin. A restored database replaces
 * every user, so its password is never shown or logged.
 *
 * @param array $ctx Worker context.
 */
function rguru_step_install( array &$ctx ) {
	list( $code ) = rguru_proc( rguru_wp_argv( $ctx, array( 'core', 'is-installed' ) ) );
	if ( 0 === $code ) {
		rguru_log( 'WordPress is already installed.' );
		return;
	}
	$user = 'restore_' . bin2hex( random_bytes( RGURU_RANDOM_BYTES / 2 ) );
	rguru_wp(
		$ctx,
		array( 'core', 'install', '--url=' . $ctx['url'], '--title=Restoring', '--admin_user=' . $user, '--admin_email=restore@example.com', '--skip-email', '--prompt=admin_password' ),
		bin2hex( random_bytes( RGURU_RANDOM_BYTES ) ) . "\n"
	);
}

/**
 * Step: install and activate License Guru, then Backup Guru (which requires it).
 *
 * @param array $ctx Worker context.
 */
function rguru_step_plugin( array &$ctx ) {
	rguru_wp( $ctx, array( 'plugin', 'install', $ctx['license'], '--activate', '--force' ) );
	rguru_wp( $ctx, array( 'plugin', 'install', $ctx['plugin'], '--activate', '--force' ) );
}

/**
 * Step: move the archive into Backup Guru's backups folder.
 *
 * @param array $ctx Worker context.
 * @throws RuntimeException When the archive cannot be moved.
 */
function rguru_step_archive( array &$ctx ) {
	$out = rguru_wp( $ctx, array( 'eval', 'echo "RGURU:", BackupGuru\Storage\BackupDir::backups(), "\n";' ), null, true );
	if ( ! preg_match( '/^RGURU:(.+)$/m', $out, $m ) || ! is_dir( trim( $m[1] ) ) ) {
		throw new RuntimeException( 'Could not find Backup Guru\'s backups folder.' );
	}
	$name = preg_replace( '/\.bguru$/i', '', $ctx['archive'] ); // Safari downloads end in .bguru.
	$from = RGURU_ROOT . '/' . $ctx['archive'];
	$to   = trim( $m[1] ) . '/' . $name;
	if ( ! @rename( $from, $to ) && ! ( @copy( $from, $to ) && @unlink( $from ) ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		throw new RuntimeException( sprintf( 'Could not move %s into %s.', $ctx['archive'], dirname( $to ) ) );
	}
	$ctx['archive_name'] = $name;
	$ctx['moved']        = array( $to, $from );
	rguru_log( sprintf( 'Moved %s to %s.', $ctx['archive'], $to ) );
}

/**
 * After a failure, move the archive back next to this script so the form can use it again.
 *
 * @param array $ctx Worker context.
 */
function rguru_put_archive_back( array $ctx ) {
	if ( ! empty( $ctx['moved'] ) && is_file( $ctx['moved'][0] ) && ! is_file( $ctx['moved'][1] ) ) {
		rename( $ctx['moved'][0], $ctx['moved'][1] );
		rguru_log( 'Moved the archive back to ' . $ctx['moved'][1] . '.' );
	}
}

/**
 * Step: restore the backup.
 *
 * @param array $ctx Worker context.
 */
function rguru_step_restore( array &$ctx ) {
	rguru_wp( $ctx, array( 'backup-guru', 'restore', $ctx['archive_name'], '--yes' ) );
}

/**
 * Step: on Apache, add WordPress's rewrite rules (the backup has no root
 * files, and pretty permalinks need them).
 *
 * @param array $ctx Worker context.
 */
function rguru_step_finish( array &$ctx ) {
	$htaccess = RGURU_ROOT . '/.htaccess';
	if ( ! preg_match( '/apache|litespeed/i', $ctx['server'] ) || is_file( $htaccess ) ) {
		return;
	}
	$base = rtrim( (string) parse_url( $ctx['url'], PHP_URL_PATH ), '/' ) . '/';
	file_put_contents(
		$htaccess,
		"# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\nRewriteBase {$base}\nRewriteRule ^index\\.php$ - [L]\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteCond %{REQUEST_FILENAME} !-d\nRewriteRule . {$base}index.php [L]\n</IfModule>\n# END WordPress\n"
	);
	rguru_log( 'Wrote .htaccess for pretty permalinks.' );
}

/**
 * Delete this script, its working folder and the plugin zips.
 *
 * @param array $ctx Worker context.
 */
function rguru_cleanup( array $ctx ) {
	foreach ( array( 'plugin', 'license' ) as $key ) {
		if ( ! empty( $ctx[ $key ] ) && 0 === strpos( $ctx[ $key ], RGURU_ROOT . '/' ) && is_file( $ctx[ $key ] ) ) {
			unlink( $ctx[ $key ] );
		}
	}
	rguru_rrmdir( RGURU_WORK );
	unlink( __FILE__ );
}

/*
 * ---------------------------------------------------------------------------
 * Web interface
 * ---------------------------------------------------------------------------
 */

/**
 * Route the web request.
 */
function rguru_web() {
	header( 'Cache-Control: no-store' );
	header( 'X-Robots-Tag: noindex' );
	$status = rguru_read( 'status.json' );

	if ( isset( $_GET['status'] ) ) {
		rguru_status_json( $status );
		return;
	}
	$action = isset( $_POST['action'] ) ? (string) $_POST['action'] : '';
	if ( 'reset' === $action && rguru_can_start_over( $status ) ) {
		foreach ( array( 'status.json', 'settings.json', 'log.txt', 'lock' ) as $name ) {
			@unlink( rguru_file( $name ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		rguru_redirect();
		return;
	}
	if ( ! empty( $status ) ) {
		rguru_page( 'Restoring', rguru_progress_html() );
		return;
	}
	$errors = array();
	$values = rguru_form_defaults();
	if ( 'start' === $action ) {
		$values = array_merge( $values, rguru_posted() );
		$errors = rguru_start( $values );
		if ( empty( $errors ) ) {
			rguru_redirect();
			return;
		}
	}
	rguru_page( 'Restore a Backup Guru backup', rguru_form_html( $values, $errors ) );
}

/**
 * Redirect to this script (GET).
 */
function rguru_redirect() {
	header( 'Location: ' . basename( __FILE__ ), true, 303 );
}

/**
 * Whether the current run may be discarded: it failed, or it stopped writing to its log.
 *
 * @param array $status Status.
 * @return bool
 */
function rguru_can_start_over( array $status ) {
	if ( empty( $status ) ) {
		return false;
	}
	if ( 'failed' === $status['state'] ) {
		return true;
	}
	$log = rguru_file( 'log.txt' );
	return 'running' === $status['state'] && time() - ( is_file( $log ) ? filemtime( $log ) : 0 ) > RGURU_STALL_SECONDS;
}

/**
 * Send the progress as JSON.
 *
 * @param array $status Status.
 */
function rguru_status_json( array $status ) {
	$log  = rguru_file( 'log.txt' );
	$tail = '';
	if ( is_file( $log ) ) {
		$size = filesize( $log );
		$tail = (string) file_get_contents( $log, false, null, max( 0, $size - RGURU_LOG_TAIL ) );
	}
	header( 'Content-Type: application/json' );
	echo json_encode(
		array(
			'state'     => isset( $status['state'] ) ? $status['state'] : 'none',
			'step'      => isset( $status['step'] ) ? $status['step'] : '',
			'message'   => isset( $status['message'] ) ? $status['message'] : '',
			'startOver' => rguru_can_start_over( $status ),
			'log'       => $tail,
		)
	);
}

/**
 * Default form values.
 *
 * @return array
 */
function rguru_form_defaults() {
	$https = ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== $_SERVER['HTTPS'] ) || ( isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && 'https' === $_SERVER['HTTP_X_FORWARDED_PROTO'] );
	$host  = isset( $_SERVER['HTTP_HOST'] ) ? (string) $_SERVER['HTTP_HOST'] : 'localhost';
	$path  = rtrim( str_replace( '\\', '/', dirname( isset( $_SERVER['SCRIPT_NAME'] ) ? (string) $_SERVER['SCRIPT_NAME'] : '/' ) ), '/' );
	$zips  = rguru_plugin_zips();
	$lics  = rguru_plugin_zips( RGURU_LICENSE_RE );
	return array(
		'url'       => ( $https ? 'https' : 'http' ) . '://' . $host . $path,
		'db_host'   => 'localhost',
		'db_name'   => '',
		'db_user'   => '',
		'db_pass'   => '',
		'db_prefix' => 'wp_',
		'archive'   => '',
		'plugin'    => $zips ? end( $zips ) : '',
		'license'   => $lics ? end( $lics ) : '',
		'php'       => rguru_find_php(),
	);
}

/**
 * Submitted form values.
 *
 * @return array
 */
function rguru_posted() {
	$out = array();
	foreach ( array( 'url', 'db_host', 'db_name', 'db_user', 'db_pass', 'db_prefix', 'archive', 'plugin', 'license', 'php' ) as $key ) {
		$value       = isset( $_POST[ $key ] ) ? (string) $_POST[ $key ] : '';
		$out[ $key ] = 'db_pass' === $key ? $value : trim( $value );
	}
	return $out;
}

/**
 * Problems that prevent any run on this server.
 *
 * @return string[]
 */
function rguru_preflight() {
	$problems = array();
	$disabled = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
	if ( ! function_exists( 'proc_open' ) || in_array( 'proc_open', $disabled, true ) ) {
		$problems[] = 'PHP\'s proc_open() is disabled on this server, so WP-CLI cannot be run.';
	}
	if ( ! extension_loaded( 'mysqli' ) ) {
		$problems[] = 'The PHP mysqli extension is missing.';
	}
	if ( ! is_writable( RGURU_ROOT ) ) {
		$problems[] = 'This folder is not writable by PHP.';
	}
	if ( is_file( RGURU_ROOT . '/wp-config.php' ) && ! is_file( rguru_file( 'config-created' ) ) ) {
		$problems[] = 'WordPress is already installed in this folder. restore-guru.php only installs into an empty folder.';
	}
	if ( ! rguru_archives() ) {
		$problems[] = 'No backup archive found. Upload the backup (.zip, .tar.gz or .tar.bz2) into this folder with FTP or SSH, then reload this page.';
	}
	return $problems;
}

/**
 * Validate the form, prepare the database and start the worker.
 *
 * @param array $v Form values.
 * @return string[] Errors (empty when the worker started).
 */
function rguru_start( array $v ) {
	$errors = rguru_preflight();
	$url    = rtrim( $v['url'], '/' );
	if ( ! filter_var( $url, FILTER_VALIDATE_URL ) || ! preg_match( '#^https?://#i', $url ) ) {
		$errors[] = 'Enter the site URL, starting with http:// or https://.';
	}
	if ( '' === $v['db_host'] || '' === $v['db_user'] ) {
		$errors[] = 'Enter the database host and user.';
	}
	if ( ! preg_match( '/^[A-Za-z0-9_-]{1,' . RGURU_MAX_DB_NAME . '}$/', $v['db_name'] ) ) {
		$errors[] = 'Enter a database name using letters, digits, "_" or "-".';
	}
	if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $v['db_prefix'] ) ) {
		$errors[] = 'The table prefix may only contain letters, digits and "_".';
	}
	if ( ! in_array( $v['archive'], rguru_archives(), true ) ) {
		$errors[] = 'Choose the backup archive.';
	}
	$plugin  = rguru_plugin_path( $v['plugin'], 'plugin_upload', RGURU_PLUGIN_RE, 'backup-guru.zip', 'Upload the Backup Guru plugin zip (backup-guru-x.y.z.zip) into this folder, or choose it in the upload field.', $errors );
	$license = rguru_plugin_path( $v['license'], 'license_upload', RGURU_LICENSE_RE, 'license-guru.zip', 'Upload the License Guru plugin zip (license-guru-x.y.z.zip) into this folder, or choose it in the upload field. Backup Guru needs it.', $errors );
	if ( null === rguru_php_version( $v['php'] ) ) {
		$errors[] = 'Enter the path of the command line PHP binary (for example /usr/bin/php).';
	}
	if ( $errors ) {
		return $errors;
	}
	$db_error = rguru_prepare_database( $v );
	if ( '' !== $db_error ) {
		return array( $db_error );
	}

	rguru_make_work_dir();
	$lock = @fopen( rguru_file( 'lock' ), 'x' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	if ( false === $lock ) {
		return array( 'A restore has already been started.' );
	}
	fclose( $lock );
	rguru_write(
		'settings.json',
		array(
			'url'       => $url,
			'db_host'   => $v['db_host'],
			'db_name'   => $v['db_name'],
			'db_user'   => $v['db_user'],
			'db_prefix' => $v['db_prefix'],
			'archive'   => $v['archive'],
			'plugin'    => $plugin,
			'license'   => $license,
			'php'       => $v['php'],
			'server'    => isset( $_SERVER['SERVER_SOFTWARE'] ) ? (string) $_SERVER['SERVER_SOFTWARE'] : '',
		)
	);
	rguru_write(
		'status.json',
		array(
			'state'   => 'running',
			'step'    => 'wpcli',
			'updated' => time(),
		)
	);
	file_put_contents( rguru_file( 'log.txt' ), '[' . gmdate( 'H:i:s' ) . "] Starting the restore.\n" );
	if ( ! rguru_spawn( $v['php'], $v['db_pass'] ) ) {
		rguru_status(
			array(
				'state'   => 'failed',
				'message' => 'Could not start the background PHP process.',
			)
		);
	}
	return array();
}

/**
 * Resolve a plugin zip: one next to this script, or an uploaded one.
 *
 * @param string   $choice  Selected file name.
 * @param string   $field   Upload field name.
 * @param string   $re      File name pattern of the zips next to this script.
 * @param string   $dest    File name for an uploaded zip in the working folder.
 * @param string   $missing Error shown when no zip was chosen.
 * @param string[] $errors  Errors (appended to).
 * @return string Absolute path.
 */
function rguru_plugin_path( $choice, $field, $re, $dest, $missing, array &$errors ) {
	if ( isset( $_FILES[ $field ] ) && UPLOAD_ERR_OK === $_FILES[ $field ]['error'] ) {
		if ( ! preg_match( '/\.zip$/i', (string) $_FILES[ $field ]['name'] ) ) {
			$errors[] = 'The uploaded plugin must be a .zip file.';
			return '';
		}
		rguru_make_work_dir();
		$path = rguru_file( $dest );
		move_uploaded_file( $_FILES[ $field ]['tmp_name'], $path );
		return $path;
	}
	if ( ! in_array( $choice, rguru_plugin_zips( $re ), true ) ) {
		$errors[] = $missing;
		return '';
	}
	return RGURU_ROOT . '/' . $choice;
}

/**
 * Connect to MySQL and create the database if needed. Refuses a database that
 * already has WordPress tables with this prefix (unless an earlier attempt of
 * this script created them).
 *
 * @param array $v Form values.
 * @return string Error, or ''.
 */
function rguru_prepare_database( array $v ) {
	mysqli_report( MYSQLI_REPORT_OFF );
	$host   = $v['db_host'];
	$port   = null;
	$socket = null;
	if ( preg_match( '/^(.*?):(\d+)$/', $host, $m ) ) {
		list( , $host, $port ) = $m;
		$port                  = (int) $port;
	} elseif ( preg_match( '/^(.*?):(\/.+)$/', $host, $m ) ) {
		list( , $host, $socket ) = $m;
	}
	$db = @new mysqli( $host, $v['db_user'], $v['db_pass'], '', (int) $port, $socket ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	if ( $db->connect_error ) {
		return 'Could not connect to the database server: ' . $db->connect_error;
	}
	if ( ! $db->select_db( $v['db_name'] ) ) {
		if ( ! $db->query( 'CREATE DATABASE `' . $v['db_name'] . '` CHARACTER SET utf8mb4' ) || ! $db->select_db( $v['db_name'] ) ) {
			return sprintf( 'The database %s does not exist and could not be created: %s', $v['db_name'], $db->error );
		}
	}
	$like   = $db->real_escape_string( str_replace( '_', '\\_', $v['db_prefix'] ) ) . 'options';
	$result = $db->query( "SHOW TABLES LIKE '{$like}'" );
	$taken  = $result && $result->num_rows > 0;
	$db->close();
	if ( $taken && ! is_file( rguru_file( 'config-created' ) ) ) {
		return sprintf( 'The database %s already has a WordPress site with the prefix %s. Choose an empty database or another prefix.', $v['db_name'], $v['db_prefix'] );
	}
	return '';
}

/**
 * Start the worker in the background. The DB password travels in its
 * environment, never on a command line.
 *
 * @param string $php     Command line PHP.
 * @param string $db_pass Database password.
 * @return bool
 */
function rguru_spawn( $php, $db_pass ) {
	$cmd  = escapeshellarg( $php ) . ' ' . escapeshellarg( __FILE__ ) . ' run >> ' . escapeshellarg( rguru_file( 'log.txt' ) ) . ' 2>&1 &';
	$env  = array(
		'PATH'              => getenv( 'PATH' ) ? getenv( 'PATH' ) . ':/usr/local/bin:/usr/bin:/bin' : '/usr/local/bin:/usr/bin:/bin',
		'HOME'              => getenv( 'HOME' ) ? getenv( 'HOME' ) : RGURU_WORK,
		'WP_CLI_CACHE_DIR'  => rguru_file( 'cache' ),
		'RGURU_DBPASS'      => $db_pass,
	);
	$null = array( 'file', '/dev/null', 'r' );
	$proc = proc_open( $cmd, array( $null, array( 'file', '/dev/null', 'w' ), array( 'file', '/dev/null', 'w' ) ), $pipes, RGURU_ROOT, $env );
	return is_resource( $proc ) && 0 === proc_close( $proc );
}

/**
 * The settings form.
 *
 * @param array    $v      Values.
 * @param string[] $errors Errors.
 * @return string HTML.
 */
function rguru_form_html( array $v, array $errors ) {
	$problems = rguru_preflight();
	$html     = '';
	foreach ( array_unique( array_merge( $problems, $errors ) ) as $error ) {
		$html .= '<p class="error">' . rguru_h( $error ) . '</p>';
	}
	if ( $problems ) {
		return $html; // Nothing to fill in until these are fixed.
	}
	$archives = '';
	foreach ( rguru_archives() as $name ) {
		$archives .= '<option' . ( $name === $v['archive'] ? ' selected' : '' ) . '>' . rguru_h( $name ) . '</option>';
	}
	$plugins = '';
	foreach ( rguru_plugin_zips() as $name ) {
		$plugins .= '<option' . ( $name === $v['plugin'] ? ' selected' : '' ) . '>' . rguru_h( $name ) . '</option>';
	}
	$licenses = '';
	foreach ( rguru_plugin_zips( RGURU_LICENSE_RE ) as $name ) {
		$licenses .= '<option' . ( $name === $v['license'] ? ' selected' : '' ) . '>' . rguru_h( $name ) . '</option>';
	}
	$field = static function ( $name, $label, $type = 'text', $hint = '' ) use ( $v ) {
		return '<label>' . rguru_h( $label ) . '<input type="' . $type . '" name="' . $name . '" value="' . ( 'password' === $type ? '' : rguru_h( $v[ $name ] ) ) . '"' . ( 'password' === $type ? ' autocomplete="new-password"' : '' ) . '>' . ( $hint ? '<small>' . rguru_h( $hint ) . '</small>' : '' ) . '</label>';
	};
	return $html . '<form method="post" enctype="multipart/form-data">
<input type="hidden" name="action" value="start">
<fieldset><legend>Site</legend>' . $field( 'url', 'Site URL', 'url', 'URLs from the backup are changed to this one.' ) . '</fieldset>
<fieldset><legend>Database</legend>'
		. $field( 'db_host', 'Host', 'text', 'For example localhost, localhost:3306 or localhost:/path/to/mysql.sock.' )
		. $field( 'db_name', 'Database name', 'text', 'Created if it does not exist and the user is allowed to.' )
		. $field( 'db_user', 'User' )
		. $field( 'db_pass', 'Password', 'password' )
		. $field( 'db_prefix', 'Table prefix' ) . '</fieldset>
<fieldset><legend>Backup</legend>
<label>Backup archive<select name="archive">' . $archives . '</select><small>Files in this folder. Upload large backups with FTP or SSH.</small></label>
<label>Backup Guru plugin<select name="plugin"><option value="">—</option>' . $plugins . '</select></label>
<label>…or upload the plugin zip<input type="file" name="plugin_upload" accept=".zip"></label>
<label>License Guru plugin<select name="license"><option value="">—</option>' . $licenses . '</select><small>Backup Guru only runs while License Guru is active.</small></label>
<label>…or upload the License Guru zip<input type="file" name="license_upload" accept=".zip"></label>
</fieldset>
<fieldset><legend>Server</legend>' . $field( 'php', 'Command line PHP', 'text', 'Runs WP-CLI in the background. Detected automatically when possible.' ) . '</fieldset>
<p><button type="submit">Install WordPress and restore</button></p>
<p class="note">This script installs WordPress into ' . rguru_h( RGURU_ROOT ) . ' and deletes itself when the restore is finished. If you do not finish, delete restore-guru.php yourself: anyone who can open it can use it.</p>
</form>';
}

/**
 * The progress page (filled in by polling ?status=1).
 *
 * @return string HTML.
 */
function rguru_progress_html() {
	$settings = rguru_read( 'settings.json' );
	$steps    = '';
	foreach ( RGURU_STEPS as $id => $label ) {
		$steps .= '<li data-step="' . rguru_h( $id ) . '">' . rguru_h( $label ) . '</li>';
	}
	$admin = rtrim( isset( $settings['url'] ) ? $settings['url'] : '', '/' ) . '/wp-admin/';
	return '<ol id="steps">' . $steps . '</ol>
<p id="message">Working…</p>
<div id="done" hidden><p class="ok">The site is restored. restore-guru.php has deleted itself.</p>
<p><a href="' . rguru_h( $admin ) . '">Log in</a> with a user name and password from the <strong>original</strong> site: the restored database brought its users.</p></div>
<form method="post" id="again" hidden><input type="hidden" name="action" value="reset"><button type="submit">Start over</button></form>
<details open><summary>Log</summary><pre id="log"></pre></details>
<script>
(function () {
	var steps = ' . json_encode( array_keys( RGURU_STEPS ) ) . ', seen = false;
	function show(s) {
		var at = steps.indexOf(s.step);
		document.querySelectorAll("#steps li").forEach(function (li, i) {
			li.className = s.state === "completed" || i < at ? "done" : (i === at ? s.state : "");
		});
		document.getElementById("message").textContent = s.state === "failed" ? "Failed: " + s.message : (s.state === "completed" ? "" : "Working…");
		document.getElementById("log").textContent = s.log;
		document.getElementById("again").hidden = !s.startOver;
	}
	function finished() {
		document.querySelectorAll("#steps li").forEach(function (li) { li.className = "done"; });
		document.getElementById("message").textContent = "";
		document.getElementById("done").hidden = false;
	}
	function poll() {
		fetch("?status=1", { cache: "no-store" }).then(function (r) {
			if (r.status === 404 && seen) { finished(); return null; } // The script has deleted itself.
			return r.json();
		}).then(function (s) {
			if (!s) { return; }
			seen = true;
			show(s);
			if (s.state === "completed") { finished(); } else if (s.state === "running") { setTimeout(poll, ' . RGURU_POLL_MS . '); }
		}).catch(function () { setTimeout(poll, ' . RGURU_POLL_MS . '); });
	}
	poll();
})();
</script>';
}

/**
 * Print a page.
 *
 * @param string $title Title.
 * @param string $body  HTML body.
 */
function rguru_page( $title, $body ) {
	echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title>' . rguru_h( $title ) . ' – Restore Guru</title>
<style>
body{font:15px/1.5 system-ui,sans-serif;max-width:640px;margin:2em auto;padding:0 1em;color:#1d2327;background:#f6f7f7}
h1{font-size:1.5em}fieldset{border:1px solid #c3c4c7;border-radius:4px;margin:0 0 1em;padding:.5em 1em;background:#fff}
label{display:block;margin:.6em 0}input,select{display:block;width:100%;box-sizing:border-box;padding:.4em;margin-top:.2em;font:inherit}
small{color:#646970}button{font:inherit;padding:.5em 1.2em;background:#2271b1;color:#fff;border:0;border-radius:3px;cursor:pointer}
.error{background:#fcf0f1;border-left:4px solid #d63638;padding:.5em 1em}.ok{background:#edfaef;border-left:4px solid #00a32a;padding:.5em 1em}
.note{color:#646970;font-size:.9em}#steps li.done{color:#00a32a}#steps li.running{font-weight:600}#steps li.failed{color:#d63638;font-weight:600}
pre{background:#fff;border:1px solid #c3c4c7;padding:.5em;max-height:24em;overflow:auto;white-space:pre-wrap;font-size:12px}
</style></head><body><h1>' . rguru_h( $title ) . '</h1>' . $body . '</body></html>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
}
