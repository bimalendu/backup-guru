<?php
/**
 * Settings tab.
 *
 * @package BackupGuru
 */

defined( 'ABSPATH' ) || exit;

$bguru_s = \BackupGuru\Settings::get();
?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bguru-card">
	<input type="hidden" name="action" value="bguru_save_settings">
	<?php wp_nonce_field( 'bguru_save_settings' ); ?>
	<h2><?php esc_html_e( 'Defaults', 'backup-guru' ); ?></h2>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><?php esc_html_e( 'Default contents', 'backup-guru' ); ?></th>
			<td><?php \BackupGuru\Admin\Page::parts_checkboxes( 'bguru[default_parts]', (array) $bguru_s['default_parts'] ); ?></td>
		</tr>
		<tr>
			<th scope="row"><label for="bguru-dformat"><?php esc_html_e( 'Default compression', 'backup-guru' ); ?></label></th>
			<td>
				<select name="bguru[default_format]" id="bguru-dformat">
					<?php foreach ( \BackupGuru\Archive\Archive::formats() as $bguru_id => $bguru_label ) : ?>
						<option value="<?php echo esc_attr( $bguru_id ); ?>" <?php selected( $bguru_s['default_format'], $bguru_id ); ?> <?php disabled( '' !== \BackupGuru\Archive\Archive::missing_extension( $bguru_id ) ); ?>><?php echo esc_html( $bguru_label ); ?></option>
					<?php endforeach; ?>
				</select>
				<p class="description"><?php esc_html_e( 'ZIP opens anywhere. TAR.GZ is similar in size. TAR.BZ2 is smaller but slower to create.', 'backup-guru' ); ?></p>
			</td>
		</tr>
	</table>

	<h2><?php esc_html_e( 'Storage and retention', 'backup-guru' ); ?></h2>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><?php esc_html_e( 'Server copy', 'backup-guru' ); ?></th>
			<td><label><input type="checkbox" name="bguru[keep_local]" value="1" <?php checked( $bguru_s['keep_local'] ); ?>> <?php esc_html_e( 'Keep a copy on this server after uploading to a remote destination', 'backup-guru' ); ?></label></td>
		</tr>
		<tr>
			<th scope="row"><label for="bguru-retain"><?php esc_html_e( 'Backups to keep', 'backup-guru' ); ?></label></th>
			<td>
				<input type="number" min="0" id="bguru-retain" name="bguru[retain]" value="<?php echo esc_attr( (string) $bguru_s['retain'] ); ?>" class="small-text">
				<p class="description"><?php esc_html_e( 'After each backup, older backups of this site beyond this number are deleted from every destination the new backup went to. 0 keeps everything.', 'backup-guru' ); ?></p>
			</td>
		</tr>
	</table>

	<h2><?php esc_html_e( 'What to skip', 'backup-guru' ); ?></h2>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><label for="bguru-excl"><?php esc_html_e( 'Exclude paths', 'backup-guru' ); ?></label></th>
			<td>
				<textarea id="bguru-excl" name="bguru[exclusions]" rows="8" class="large-text code"><?php echo esc_textarea( $bguru_s['exclusions'] ); ?></textarea>
				<p class="description"><?php echo wp_kses( __( 'One pattern per line, relative to wp-content, e.g. <code>uploads/2019/*</code>, <code>plugins/big-plugin/*</code>, <code>*.log</code>. <code>*</code> matches any characters including <code>/</code>.', 'backup-guru' ), array( 'code' => array() ) ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="bguru-maxsize"><?php esc_html_e( 'Skip files larger than', 'backup-guru' ); ?></label></th>
			<td><input type="number" min="0" id="bguru-maxsize" name="bguru[max_file_size_mb]" value="<?php echo esc_attr( (string) $bguru_s['max_file_size_mb'] ); ?>" class="small-text"> MB <span class="description"><?php esc_html_e( '(0 = no limit)', 'backup-guru' ); ?></span></td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Database tables', 'backup-guru' ); ?></th>
			<td>
				<label><input type="checkbox" name="bguru[all_tables]" value="1" <?php checked( $bguru_s['all_tables'] ); ?>> <?php esc_html_e( 'Include tables without the WordPress table prefix', 'backup-guru' ); ?></label>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="bguru-batch"><?php esc_html_e( 'Rows per query', 'backup-guru' ); ?></label></th>
			<td><input type="number" min="<?php echo (int) \BackupGuru\Database\Exporter::MIN_BATCH; ?>" max="<?php echo (int) \BackupGuru\Database\Exporter::MAX_BATCH; ?>" id="bguru-batch" name="bguru[db_batch_rows]" value="<?php echo esc_attr( (string) $bguru_s['db_batch_rows'] ); ?>" class="small-text"> <span class="description"><?php esc_html_e( 'Maximum rows per query. Batches are also capped at about 4 MB of data. Lower this if the database export runs out of memory.', 'backup-guru' ); ?></span></td>
		</tr>
	</table>

	<h2><?php esc_html_e( 'Email notifications', 'backup-guru' ); ?></h2>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><label for="bguru-notify"><?php esc_html_e( 'Send an email', 'backup-guru' ); ?></label></th>
			<td>
				<select id="bguru-notify" name="bguru[notify_on]">
					<option value="failure" <?php selected( $bguru_s['notify_on'], 'failure' ); ?>><?php esc_html_e( 'Only when something goes wrong', 'backup-guru' ); ?></option>
					<option value="always" <?php selected( $bguru_s['notify_on'], 'always' ); ?>><?php esc_html_e( 'After every backup and restore', 'backup-guru' ); ?></option>
					<option value="never" <?php selected( $bguru_s['notify_on'], 'never' ); ?>><?php esc_html_e( 'Never', 'backup-guru' ); ?></option>
				</select>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="bguru-emails"><?php esc_html_e( 'Recipients', 'backup-guru' ); ?></label></th>
			<td><input type="text" id="bguru-emails" name="bguru[notify_emails]" value="<?php echo esc_attr( $bguru_s['notify_emails'] ); ?>" class="regular-text"> <span class="description"><?php esc_html_e( 'Comma-separated.', 'backup-guru' ); ?></span></td>
		</tr>
	</table>

	<h2><?php esc_html_e( 'Uninstall', 'backup-guru' ); ?></h2>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><?php esc_html_e( 'Backup files', 'backup-guru' ); ?></th>
			<td><label><input type="checkbox" name="bguru[delete_on_uninstall]" value="1" <?php checked( $bguru_s['delete_on_uninstall'] ); ?>> <?php esc_html_e( 'Delete backups stored on this server when the plugin is deleted', 'backup-guru' ); ?></label></td>
		</tr>
	</table>
	<?php submit_button(); ?>
</form>

<section class="bguru-card">
	<h2><?php esc_html_e( 'Server', 'backup-guru' ); ?></h2>
	<table class="widefat striped bguru-env">
		<tbody>
			<?php
			$bguru_env = array(
				__( 'Backup directory', 'backup-guru' ) => \BackupGuru\Storage\BackupDir::base(),
				__( 'PHP', 'backup-guru' )              => PHP_VERSION . ' (memory_limit ' . ini_get( 'memory_limit' ) . ', max_execution_time ' . ini_get( 'max_execution_time' ) . 's)',
				__( 'Extensions', 'backup-guru' )       => implode(
					', ',
					array_map(
						static function ( $ext ) {
							return $ext . ( extension_loaded( $ext ) ? ' ✓' : ' ✗' );
						},
						array( 'zlib', 'zip', 'bz2', 'ftp', 'openssl', 'curl', 'mysqli', 'sodium' )
					)
				),
				__( 'WP-Cron', 'backup-guru' )          => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? __( 'disabled (make sure a system cron calls wp-cron.php)', 'backup-guru' ) : __( 'enabled', 'backup-guru' ),
			);
			foreach ( $bguru_env as $bguru_k => $bguru_v ) {
				echo '<tr><th>' . esc_html( $bguru_k ) . '</th><td><code>' . esc_html( $bguru_v ) . '</code></td></tr>';
			}
			?>
		</tbody>
	</table>
</section>
