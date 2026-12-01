<?php
/**
 * E2E helper: tiny tick budgets force every step to pause and resume many times.
 *
 * @package BackupGuru
 */

add_filter(
	'bguru_tick_budget',
	static function ( $budget ) {
		$forced = get_option( 'bguru_e2e_budget' );
		return $forced ? (float) $forced : $budget;
	}
);
add_filter(
	'bguru_cli_tick_budget',
	static function ( $budget ) {
		$forced = get_option( 'bguru_e2e_budget' );
		return $forced ? (float) $forced : $budget;
	}
);
// Loopback requests inside the Docker network use plain HTTP to the service name.
add_filter( 'https_local_ssl_verify', '__return_false' );
// Capture outgoing mail instead of sending it.
add_filter(
	'pre_wp_mail',
	static function ( $short_circuit, $atts ) {
		update_option( 'bguru_e2e_last_mail', $atts['subject'], false );
		return true;
	},
	10,
	2
);
// Small multipart parts so the e2e archives are uploaded in many parts.
add_filter(
	'bguru_s3_part_size',
	static function ( $size ) {
		$forced = (int) get_option( 'bguru_e2e_s3_part' );
		return $forced ? $forced : $size;
	}
);
add_filter(
	'bguru_s3_multipart_threshold',
	static function ( $size ) {
		$forced = (int) get_option( 'bguru_e2e_s3_part' );
		return $forced ? $forced : $size;
	}
);
// Deterministic driving from drive.php: no self-chaining loopback requests.
add_filter(
	'bguru_disable_loopback',
	static function ( $off ) {
		return get_option( 'bguru_e2e_no_loopback' ) ? true : $off;
	}
);
// Crash simulation: end the request abruptly, like a PHP time limit would.
add_action(
	'bguru_s3_parts_uploaded',
	static function ( $parts, $state ) {
		$after = (int) get_option( 'bguru_e2e_crash_after_part' );
		if ( $after && count( $state['etags'] ) >= $after ) {
			delete_option( 'bguru_e2e_crash_after_part' );
			exit( 0 );
		}
	},
	10,
	2
);
add_action(
	'bguru_import_progress',
	static function ( $cursor ) {
		$after = (int) get_option( 'bguru_e2e_crash_after_statements' );
		if ( $after && $cursor['statements'] >= $after ) {
			// Option writes go through wpdb on the import's connection, which is inside an
			// uncommitted transaction; use a flag file instead.
			$flag = WP_CONTENT_DIR . '/bguru-e2e-import-crashed';
			if ( ! file_exists( $flag ) ) {
				touch( $flag );
				exit( 0 );
			}
		}
	}
);

