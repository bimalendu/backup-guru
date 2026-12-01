<?php
/**
 * Schedule tab.
 *
 * @package BackupGuru
 */

defined( 'ABSPATH' ) || exit;

$bguru_schedule  = \BackupGuru\Settings::schedule();
$bguru_next      = wp_next_scheduled( \BackupGuru\Scheduler::HOOK );
$bguru_available = \BackupGuru\Destinations\Destinations::available();
?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bguru-card">
	<input type="hidden" name="action" value="bguru_save_schedule">
	<?php wp_nonce_field( 'bguru_save_schedule' ); ?>
	<h2><?php esc_html_e( 'Scheduled backups', 'backup-guru' ); ?></h2>
	<?php if ( $bguru_next ) : ?>
		<p>
			<?php
			/* translators: %s: date and time */
			printf( esc_html__( 'Next backup: %s', 'backup-guru' ), '<strong>' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $bguru_next ) ) . '</strong>' );
			?>
		</p>
	<?php endif; ?>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><?php esc_html_e( 'Enabled', 'backup-guru' ); ?></th>
			<td><label><input type="checkbox" name="bguru[enabled]" value="1" <?php checked( $bguru_schedule['enabled'] ); ?>> <?php esc_html_e( 'Run backups automatically', 'backup-guru' ); ?></label></td>
		</tr>
		<tr>
			<th scope="row"><label for="bguru-frequency"><?php esc_html_e( 'Frequency', 'backup-guru' ); ?></label></th>
			<td>
				<select name="bguru[frequency]" id="bguru-frequency">
					<option value="daily" <?php selected( $bguru_schedule['frequency'], 'daily' ); ?>><?php esc_html_e( 'Daily', 'backup-guru' ); ?></option>
					<option value="weekly" <?php selected( $bguru_schedule['frequency'], 'weekly' ); ?>><?php esc_html_e( 'Weekly', 'backup-guru' ); ?></option>
					<option value="monthly" <?php selected( $bguru_schedule['frequency'], 'monthly' ); ?>><?php esc_html_e( 'Monthly', 'backup-guru' ); ?></option>
				</select>
				<?php esc_html_e( 'at', 'backup-guru' ); ?>
				<input type="time" name="bguru[time]" value="<?php echo esc_attr( $bguru_schedule['time'] ); ?>">
				<p class="description">
					<?php
					/* translators: %s: timezone name */
					printf( esc_html__( 'Site time zone: %s. WP-Cron runs when the site gets traffic; for exact timing, trigger wp-cron.php from a real cron job.', 'backup-guru' ), esc_html( wp_timezone_string() ) );
					?>
				</p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Include', 'backup-guru' ); ?></th>
			<td><?php \BackupGuru\Admin\Page::parts_checkboxes( 'bguru[parts]', (array) $bguru_schedule['parts'] ); ?></td>
		</tr>
		<tr>
			<th scope="row"><label for="bguru-sformat"><?php esc_html_e( 'Compression', 'backup-guru' ); ?></label></th>
			<td>
				<select name="bguru[format]" id="bguru-sformat">
					<?php foreach ( \BackupGuru\Archive\Archive::formats() as $bguru_id => $bguru_label ) : ?>
						<option value="<?php echo esc_attr( $bguru_id ); ?>" <?php selected( $bguru_schedule['format'], $bguru_id ); ?> <?php disabled( '' !== \BackupGuru\Archive\Archive::missing_extension( $bguru_id ) ); ?>><?php echo esc_html( $bguru_label ); ?></option>
					<?php endforeach; ?>
				</select>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Store in', 'backup-guru' ); ?></th>
			<td>
				<?php foreach ( \BackupGuru\Destinations\Destinations::labels() as $bguru_id => $bguru_label ) : ?>
					<label class="bguru-check<?php echo in_array( $bguru_id, $bguru_available, true ) ? '' : ' bguru-muted'; ?>">
						<input type="checkbox" name="bguru[destinations][]" value="<?php echo esc_attr( $bguru_id ); ?>" <?php checked( in_array( $bguru_id, (array) $bguru_schedule['destinations'], true ) || 'local' === $bguru_id ); ?> <?php disabled( 'local' === $bguru_id ); ?>>
						<?php echo esc_html( $bguru_label ); ?>
					</label>
				<?php endforeach; ?>
				<p class="description"><?php esc_html_e( 'Destinations that are not set up are skipped. Retention (how many backups to keep) is under Settings.', 'backup-guru' ); ?></p>
			</td>
		</tr>
	</table>
	<?php submit_button( __( 'Save schedule', 'backup-guru' ) ); ?>
</form>
