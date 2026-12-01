<?php
/**
 * Backups tab. Mostly rendered by assets/admin.js.
 *
 * @package BackupGuru
 */

defined( 'ABSPATH' ) || exit;

$bguru_defaults = \BackupGuru\Settings::get();
?>
<div class="bguru-grid">
	<section class="bguru-card" id="bguru-new">
		<h2><?php esc_html_e( 'Back up now', 'backup-guru' ); ?></h2>
		<form id="bguru-backup-form">
			<fieldset>
				<legend><?php esc_html_e( 'What to include', 'backup-guru' ); ?></legend>
				<?php \BackupGuru\Admin\Page::parts_checkboxes( 'parts', (array) $bguru_defaults['default_parts'] ); ?>
			</fieldset>
			<fieldset>
				<legend><?php esc_html_e( 'Compression', 'backup-guru' ); ?></legend>
				<select name="format" id="bguru-format">
					<?php foreach ( \BackupGuru\Archive\Archive::formats() as $bguru_id => $bguru_label ) : ?>
						<?php $bguru_missing = \BackupGuru\Archive\Archive::missing_extension( $bguru_id ); ?>
						<option value="<?php echo esc_attr( $bguru_id ); ?>" <?php selected( $bguru_defaults['default_format'], $bguru_id ); ?> <?php disabled( '' !== $bguru_missing ); ?>>
							<?php
							echo esc_html( $bguru_label );
							if ( '' !== $bguru_missing ) {
								/* translators: %s: PHP extension name */
								echo esc_html( ' — ' . sprintf( __( 'needs PHP %s', 'backup-guru' ), $bguru_missing ) );
							}
							?>
						</option>
					<?php endforeach; ?>
				</select>
			</fieldset>
			<fieldset>
				<legend><?php esc_html_e( 'Store in', 'backup-guru' ); ?></legend>
				<?php
				$bguru_available = \BackupGuru\Destinations\Destinations::available();
				foreach ( \BackupGuru\Destinations\Destinations::labels() as $bguru_id => $bguru_label ) :
					$bguru_on = in_array( $bguru_id, $bguru_available, true );
					?>
					<label class="bguru-check<?php echo $bguru_on ? '' : ' bguru-muted'; ?>">
						<input type="checkbox" name="destinations[]" value="<?php echo esc_attr( $bguru_id ); ?>" <?php checked( 'local' === $bguru_id ); ?> <?php disabled( ! $bguru_on || 'local' === $bguru_id ); ?>>
						<?php echo esc_html( $bguru_label ); ?>
						<?php if ( ! $bguru_on ) : ?>
							<a href="<?php echo esc_url( \BackupGuru\Plugin::admin_url( 'destinations' ) ); ?>"><?php esc_html_e( 'set up', 'backup-guru' ); ?></a>
						<?php endif; ?>
					</label>
				<?php endforeach; ?>
				<p class="description">
					<?php
					echo $bguru_defaults['keep_local']
						? esc_html__( 'A copy is always kept on this server.', 'backup-guru' )
						: esc_html__( 'The server copy is deleted after a successful upload (see Settings).', 'backup-guru' );
					?>
				</p>
			</fieldset>
			<p><button type="submit" class="button button-primary button-hero" id="bguru-start"><?php esc_html_e( 'Start backup', 'backup-guru' ); ?></button></p>
		</form>
	</section>

	<section class="bguru-card bguru-hidden" id="bguru-progress" aria-live="polite">
		<h2 id="bguru-progress-title"><?php esc_html_e( 'Working…', 'backup-guru' ); ?></h2>
		<div class="bguru-bar"><div class="bguru-bar-fill" id="bguru-bar-fill"></div></div>
		<p><strong id="bguru-step"></strong> <span id="bguru-message"></span></p>
		<p class="description"><?php esc_html_e( 'You can leave this page; the job keeps running on the server.', 'backup-guru' ); ?></p>
		<p>
			<button type="button" class="button" id="bguru-cancel"><?php esc_html_e( 'Cancel', 'backup-guru' ); ?></button>
			<button type="button" class="button bguru-hidden" id="bguru-dismiss"><?php esc_html_e( 'Close', 'backup-guru' ); ?></button>
		</p>
		<details open><summary><?php esc_html_e( 'Log', 'backup-guru' ); ?></summary><ol class="bguru-log" id="bguru-log"></ol></details>
	</section>
</div>

<section class="bguru-card">
	<div class="bguru-toolbar">
		<h2><?php esc_html_e( 'Backups', 'backup-guru' ); ?></h2>
		<label>
			<?php esc_html_e( 'Show backups stored in', 'backup-guru' ); ?>
			<select id="bguru-source">
				<option value=""><?php esc_html_e( 'All known backups', 'backup-guru' ); ?></option>
				<?php foreach ( \BackupGuru\Destinations\Destinations::available() as $bguru_id ) : ?>
					<option value="<?php echo esc_attr( $bguru_id ); ?>"><?php echo esc_html( \BackupGuru\Destinations\Destinations::get( $bguru_id )->label() ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<label class="button" for="bguru-upload-input"><?php esc_html_e( 'Upload a backup…', 'backup-guru' ); ?></label>
		<input type="file" id="bguru-upload-input" accept=".zip,.gz,.bz2,.bguru" class="screen-reader-text">
		<span id="bguru-upload-status"></span>
	</div>
	<?php if ( \BackupGuru\Util\Browser::unpacks_downloads( \BackupGuru\Admin\Page::user_agent() ) ) : ?>
		<p class="description"><?php esc_html_e( 'Safari downloads end in .bguru so that Safari does not unpack them. Upload the file as it is to restore it, or remove .bguru from the name to open it.', 'backup-guru' ); ?></p>
	<?php endif; ?>
	<table class="widefat striped" id="bguru-table">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Date', 'backup-guru' ); ?></th>
				<th><?php esc_html_e( 'Contents', 'backup-guru' ); ?></th>
				<th><?php esc_html_e( 'Format', 'backup-guru' ); ?></th>
				<th><?php esc_html_e( 'Size', 'backup-guru' ); ?></th>
				<th><?php esc_html_e( 'Stored in', 'backup-guru' ); ?></th>
				<th><?php esc_html_e( 'Actions', 'backup-guru' ); ?></th>
			</tr>
		</thead>
		<tbody><tr><td colspan="6"><?php esc_html_e( 'Loading…', 'backup-guru' ); ?></td></tr></tbody>
	</table>
</section>

<dialog id="bguru-restore-dialog" class="bguru-dialog">
	<form method="dialog" id="bguru-restore-form">
		<h2><?php esc_html_e( 'Restore backup', 'backup-guru' ); ?></h2>
		<p id="bguru-restore-name"></p>
		<fieldset id="bguru-restore-parts"><legend><?php esc_html_e( 'Restore these parts', 'backup-guru' ); ?></legend></fieldset>
		<p class="bguru-warning"><?php esc_html_e( 'The selected parts of this site will be replaced. Visitors see a maintenance page while the restore runs.', 'backup-guru' ); ?></p>
		<p>
			<label for="bguru-restore-confirm">
				<?php
				/* translators: %s: site host name */
				printf( esc_html__( 'Type %s to confirm:', 'backup-guru' ), '<code>' . esc_html( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) . '</code>' );
				?>
			</label><br>
			<input type="text" id="bguru-restore-confirm" class="regular-text" autocomplete="off">
		</p>
		<p>
			<button type="submit" value="restore" class="button button-primary" id="bguru-restore-go" disabled><?php esc_html_e( 'Restore', 'backup-guru' ); ?></button>
			<button type="submit" value="cancel" class="button"><?php esc_html_e( 'Cancel', 'backup-guru' ); ?></button>
		</p>
	</form>
</dialog>
