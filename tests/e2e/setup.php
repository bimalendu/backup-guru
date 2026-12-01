<?php
/**
 * E2E site setup, run with: wp eval-file setup.php <site> <sftp-path>
 *
 * Creates sample content and configures every destination against the
 * containers defined in docker-compose.yml.
 *
 * @package BackupGuru
 */

use BackupGuru\Destinations\Http;
use BackupGuru\Destinations\S3\SigV4;
use BackupGuru\Settings;

$site      = $args[0];
$sftp_path = isset( $args[1] ) ? $args[1] : $site;

// Destinations.
Settings::save_destination(
	's3',
	array(
		'enabled'       => 1,
		'access_key'    => 'test',
		'secret_key'    => 'test',
		'region'        => 'us-east-1',
		'bucket'        => 'bguru-e2e',
		'endpoint'      => 'http://s3:4566',
		'path_style'    => 1,
		'prefix'        => $site,
		'storage_class' => 'STANDARD',
	)
);
Settings::save_destination(
	'ftp',
	array(
		'enabled'  => 1,
		'host'     => 'ftp',
		'port'     => 21,
		'username' => 'bguru',
		'password' => 'secret',
		'path'     => '/' . $site,
		'ssl'      => 1,
		'passive'  => 1,
	)
);
Settings::save_destination(
	'sftp',
	array(
		'enabled'  => 1,
		'host'     => 'sftp',
		'port'     => 22,
		'username' => 'bguru',
		'password' => 'secret',
		'path'     => 'backups/' . $sftp_path,
	)
);

// Create the bucket (ignore "already exists").
$host    = 's3:4566';
$headers = SigV4::sign( 'PUT', '/bguru-e2e', array(), array( 'host' => $host ), SigV4::EMPTY_HASH, 'test', 'test', 'us-east-1', time() );
unset( $headers['host'] );
list( $code ) = Http::request( 'PUT', 'http://' . $host . '/bguru-e2e', $headers );
WP_CLI::log( "Create bucket: HTTP {$code}" );

// Sample content.
$uploads = wp_upload_dir( null, false )['basedir'] . '/2026/11';
wp_mkdir_p( $uploads );
$random = '';
mt_srand( crc32( $site ) );
for ( $i = 0; $i < 40 * 1048576; $i += 4 ) { // 40 MB: 8 multipart parts at 5 MiB.
	$random .= pack( 'N', mt_rand() );
}
file_put_contents( $uploads . '/big.bin', $random );
file_put_contents( $uploads . '/note ünïcødé.txt', "hello from {$site}\n" );
file_put_contents( wp_upload_dir( null, false )['basedir'] . '/' . str_repeat( 'long-directory-name-', 6 ) . 'file.txt', 'long path' );

$plugin_dir = WP_PLUGIN_DIR . '/e2e-sample';
wp_mkdir_p( $plugin_dir . '/inc' );
file_put_contents( $plugin_dir . '/e2e-sample.php', "<?php\n/**\n * Plugin Name: E2E Sample\n */\n" );
file_put_contents( $plugin_dir . '/inc/data.json', wp_json_encode( array( 'site' => $site ) ) );

// wp_insert_post() expects slashed input (it runs stripslashes()), so slash the
// content to store the backslashes literally.
$post_id = wp_insert_post(
	wp_slash(
		array(
			'post_title'   => 'Original post',
			'post_content' => "Quotes ' \" backslash \\ newline\n emoji 🎉 null-ish \\0 percent 50%",
			'post_status'  => 'publish',
		)
	)
);
update_post_meta( $post_id, 'serialized', array( 'a' => 1, 'b' => array( 'x', 'y' ) ) );

// 50,000 extra postmeta rows, so database export/import timings mean something.
global $wpdb;
for ( $batch = 0; $batch < 50; $batch++ ) {
	$values = array();
	for ( $i = 0; $i < 1000; $i++ ) {
		$n        = $batch * 1000 + $i;
		$values[] = $wpdb->prepare( '(%d, %s, %s)', $post_id, 'bulk_' . $n, str_repeat( md5( (string) $n ), 4 ) );
	}
	$wpdb->query( "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB
}
update_option( 'bguru_e2e_post', $post_id );
WP_CLI::success( "Set up {$site}: post {$post_id}" );
