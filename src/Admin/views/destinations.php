<?php
/**
 * Destinations tab.
 *
 * @package BackupGuru
 */

defined( 'ABSPATH' ) || exit;

$bguru_dest = \BackupGuru\Settings::destinations_raw();

/**
 * Print a form row.
 *
 * @param string $type  Destination.
 * @param string $key   Field.
 * @param string $label Label.
 * @param string $kind  text|password|number|checkbox|textarea|select.
 * @param string $help  Help text.
 * @param array  $options Select options.
 */
$bguru_row = static function ( $type, $key, $label, $kind = 'text', $help = '', array $options = array() ) use ( $bguru_dest ) {
	$value  = $bguru_dest[ $type ][ $key ];
	$name   = 'bguru[' . $type . '][' . $key . ']';
	$id     = 'bguru-' . $type . '-' . $key;
	$secret = in_array( $key, isset( \BackupGuru\Settings::SECRET_FIELDS[ $type ] ) ? \BackupGuru\Settings::SECRET_FIELDS[ $type ] : array(), true );
	echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
	if ( 'checkbox' === $kind ) {
		echo '<input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1" ' . checked( (bool) $value, true, false ) . '>';
	} elseif ( 'select' === $kind ) {
		echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';
		foreach ( $options as $opt_value => $opt_label ) {
			echo '<option value="' . esc_attr( $opt_value ) . '" ' . selected( (string) $value, (string) $opt_value, false ) . '>' . esc_html( $opt_label ) . '</option>';
		}
		echo '</select>';
	} elseif ( $secret ) {
		$saved       = '' !== (string) $value;
		$placeholder = $saved ? __( 'Saved — leave blank to keep', 'backup-guru' ) : '';
		if ( 'textarea' === $kind ) {
			echo '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" rows="5" class="large-text code" placeholder="' . esc_attr( $placeholder ) . '" autocomplete="off"></textarea>';
		} else {
			echo '<input type="password" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" class="regular-text" placeholder="' . esc_attr( $placeholder ) . '" autocomplete="new-password">';
		}
		if ( $saved ) {
			echo ' <label><input type="checkbox" name="' . esc_attr( 'bguru[' . $type . '][' . $key . '_clear]' ) . '" value="1"> ' . esc_html__( 'Clear', 'backup-guru' ) . '</label>';
		}
	} else {
		echo '<input type="' . esc_attr( 'number' === $kind ? 'number' : 'text' ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" class="' . ( 'number' === $kind ? 'small-text' : 'regular-text' ) . '">';
	}
	if ( '' !== $help ) {
		echo '<p class="description">' . wp_kses( $help, array( 'code' => array(), 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) ) ) . '</p>'; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}
	echo '</td></tr>';
};

/**
 * Open a destination form.
 *
 * @param string $type  Destination.
 * @param string $title Title.
 */
$bguru_open = static function ( $type, $title ) {
	$missing = \BackupGuru\Destinations\Destinations::missing_requirement( $type );
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="bguru-card bguru-dest" id="bguru-dest-' . esc_attr( $type ) . '">';
	echo '<input type="hidden" name="action" value="bguru_save_destination"><input type="hidden" name="type" value="' . esc_attr( $type ) . '">';
	wp_nonce_field( 'bguru_save_destination' );
	echo '<h2>' . esc_html( $title ) . '</h2>';
	if ( '' !== $missing ) {
		echo '<div class="notice notice-warning inline"><p>' . esc_html( $missing ) . '</p></div>';
	}
	echo '<table class="form-table" role="presentation">';
};

/**
 * Close a destination form.
 *
 * @param string $type Destination.
 */
$bguru_close = static function ( $type ) {
	echo '</table><p class="submit">';
	submit_button( __( 'Save', 'backup-guru' ), 'primary', 'submit', false );
	echo ' <button type="button" class="button bguru-test" data-type="' . esc_attr( $type ) . '">' . esc_html__( 'Test connection', 'backup-guru' ) . '</button>';
	echo ' <span class="bguru-test-result" aria-live="polite"></span></p></form>';
};
?>
<p><?php esc_html_e( 'Backups are always stored on this server first. Enable any number of remote destinations below and choose them when backing up or in the schedule.', 'backup-guru' ); ?></p>

<?php
$bguru_open( 's3', __( 'Amazon S3 / S3-compatible', 'backup-guru' ) );
$bguru_row( 's3', 'enabled', __( 'Enabled', 'backup-guru' ), 'checkbox' );
$bguru_row( 's3', 'access_key', __( 'Access key ID', 'backup-guru' ) );
$bguru_row( 's3', 'secret_key', __( 'Secret access key', 'backup-guru' ), 'password' );
$bguru_row( 's3', 'bucket', __( 'Bucket', 'backup-guru' ) );
$bguru_row( 's3', 'region', __( 'Region', 'backup-guru' ), 'text', __( 'For example <code>us-east-1</code>, <code>eu-central-1</code>. Use <code>auto</code> for Cloudflare R2.', 'backup-guru' ) );
$bguru_row( 's3', 'endpoint', __( 'Custom endpoint', 'backup-guru' ), 'text', __( 'Leave empty for Amazon S3. Examples: <code>https://s3.wasabisys.com</code>, <code>https://s3.us-west-004.backblazeb2.com</code>, <code>https://nyc3.digitaloceanspaces.com</code>, <code>https://ACCOUNT.r2.cloudflarestorage.com</code>, <code>http://minio:9000</code>.', 'backup-guru' ) );
$bguru_row( 's3', 'path_style', __( 'Path-style URLs', 'backup-guru' ), 'checkbox', __( 'Needed by MinIO and some other S3-compatible services.', 'backup-guru' ) );
$bguru_row( 's3', 'prefix', __( 'Folder (key prefix)', 'backup-guru' ) );
$bguru_row(
	's3',
	'storage_class',
	__( 'Storage class', 'backup-guru' ),
	'select',
	__( 'Amazon S3 only. Glacier classes cannot be restored from directly.', 'backup-guru' ),
	array(
		'STANDARD'            => 'Standard',
		'STANDARD_IA'         => 'Standard-IA',
		'ONEZONE_IA'          => 'One Zone-IA',
		'INTELLIGENT_TIERING' => 'Intelligent-Tiering',
		'GLACIER_IR'          => 'Glacier Instant Retrieval',
	)
);
$bguru_close( 's3' );

$bguru_gdrive = \BackupGuru\Settings::destination( 'gdrive' );
$bguru_open( 'gdrive', __( 'Google Drive', 'backup-guru' ) );
$bguru_row( 'gdrive', 'enabled', __( 'Enabled', 'backup-guru' ), 'checkbox' );
$bguru_row(
	'gdrive',
	'client_id',
	__( 'OAuth client ID', 'backup-guru' ),
	'text',
	sprintf(
		/* translators: 1: Google Cloud console URL, 2: redirect URI */
		__( 'In the <a href="%1$s" target="_blank" rel="noopener">Google Cloud console</a>, enable the Google Drive API and create an OAuth client of type "Web application". Add this authorized redirect URI: <code>%2$s</code>', 'backup-guru' ),
		'https://console.cloud.google.com/apis/credentials',
		esc_html( \BackupGuru\Destinations\GoogleDrive::redirect_uri() )
	)
);
$bguru_row( 'gdrive', 'client_secret', __( 'OAuth client secret', 'backup-guru' ), 'password' );
$bguru_row( 'gdrive', 'folder_name', __( 'Folder name', 'backup-guru' ) );
echo '<tr><th scope="row">' . esc_html__( 'Connection', 'backup-guru' ) . '</th><td>';
if ( '' !== $bguru_gdrive['refresh_token'] ) {
	echo '<span class="bguru-ok">' . esc_html__( 'Connected', 'backup-guru' ) . '</span> ';
	echo '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=bguru_gdrive_disconnect' ), 'bguru_gdrive_disconnect' ) ) . '">' . esc_html__( 'Disconnect', 'backup-guru' ) . '</a>';
} elseif ( '' !== $bguru_gdrive['client_id'] && '' !== $bguru_gdrive['client_secret'] ) {
	echo '<a class="button button-secondary" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=bguru_gdrive_connect' ), 'bguru_gdrive_connect' ) ) . '">' . esc_html__( 'Connect Google Drive', 'backup-guru' ) . '</a>';
} else {
	esc_html_e( 'Save the client ID and secret, then connect.', 'backup-guru' );
}
echo '</td></tr>';
$bguru_close( 'gdrive' );

$bguru_open( 'ftp', __( 'FTP / FTPS', 'backup-guru' ) );
$bguru_row( 'ftp', 'enabled', __( 'Enabled', 'backup-guru' ), 'checkbox' );
$bguru_row( 'ftp', 'host', __( 'Host', 'backup-guru' ) );
$bguru_row( 'ftp', 'port', __( 'Port', 'backup-guru' ), 'number' );
$bguru_row( 'ftp', 'username', __( 'Username', 'backup-guru' ) );
$bguru_row( 'ftp', 'password', __( 'Password', 'backup-guru' ), 'password' );
$bguru_row( 'ftp', 'path', __( 'Remote folder', 'backup-guru' ) );
$bguru_row( 'ftp', 'ssl', __( 'Use FTPS (explicit TLS)', 'backup-guru' ), 'checkbox', __( 'Strongly recommended: plain FTP sends the password unencrypted.', 'backup-guru' ) );
$bguru_row( 'ftp', 'passive', __( 'Passive mode', 'backup-guru' ), 'checkbox' );
$bguru_close( 'ftp' );

$bguru_open( 'sftp', __( 'SFTP', 'backup-guru' ) );
$bguru_row( 'sftp', 'enabled', __( 'Enabled', 'backup-guru' ), 'checkbox' );
$bguru_row( 'sftp', 'host', __( 'Host', 'backup-guru' ) );
$bguru_row( 'sftp', 'port', __( 'Port', 'backup-guru' ), 'number' );
$bguru_row( 'sftp', 'username', __( 'Username', 'backup-guru' ) );
$bguru_row( 'sftp', 'password', __( 'Password', 'backup-guru' ), 'password', __( 'Leave empty when using a private key.', 'backup-guru' ) );
$bguru_row( 'sftp', 'private_key', __( 'Private key', 'backup-guru' ), 'textarea', __( 'OpenSSH or PEM format.', 'backup-guru' ) );
$bguru_row( 'sftp', 'key_passphrase', __( 'Key passphrase', 'backup-guru' ), 'password' );
$bguru_row( 'sftp', 'path', __( 'Remote folder', 'backup-guru' ), 'text', __( 'Relative to the login directory unless it starts with /.', 'backup-guru' ) );
if ( '' !== (string) $bguru_dest['sftp']['host_key'] ) {
	echo '<tr><th scope="row">' . esc_html__( 'Trusted host key', 'backup-guru' ) . '</th><td><code>' . esc_html( $bguru_dest['sftp']['host_key'] ) . '</code><p class="description">' . esc_html__( 'Pinned on first connection. Saving this form trusts the server\'s current key again.', 'backup-guru' ) . '</p></td></tr>';
}
$bguru_close( 'sftp' );
