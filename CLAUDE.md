# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

Backup Guru: WordPress backup/restore plugin (DB, media, plugins, themes → ZIP / TAR.GZ / TAR.BZ2 → local, S3, Google Drive, FTP/FTPS, SFTP). Developer overview: `README.md`.

## Constraints

- WordPress 7.0–7.1, PHP 7.4–8.5. No PHP 8-only syntax (`match`, enums, `readonly`, named args, promotion, union types, `str_contains`) (see the PHPCompatibility note below). Composer is pinned to `platform.php 7.4.33`.
- Prefix `bguru` / `BGURU` / `BackupGuru`, text domain `backup-guru`.
- URLs sent to JS or REST (such as the backup download link) are built with `add_query_arg` + `wp_create_nonce`, never `wp_nonce_url`. That function HTML-escapes `&` to `&amp;`, which breaks a link set with `setAttribute`.
- Safari unpacks downloaded `.zip` and `.tar.gz` files, so for Safari (`Util\Browser::unpacks_downloads`) the download name gets `Archive::DOWNLOAD_SUFFIX` (`.bguru`). Upload strips it with `Archive::strip_download_suffix` **before** `sanitize_file_name`, which would otherwise mangle `x.zip.bguru`. Keep the `application/octet-stream` Content-Type.
- No magic numbers: name them as class constants (byte sizes via `Util\Size`, tar layout in `Archive\TarFormat`). HTTP status codes and 0/1/-1 are fine inline.
- `tools/restore-guru.php` is a standalone installer: no WordPress, PHP 7.4 syntax, functions prefixed `rguru_`. It is never shipped inside the plugin zip, because a public installer inside `wp-content/plugins` would be a security hole. The DB password must stay off disk and off command lines (pass it through the environment and stdin). Its WP-CLI arguments are logged, so never pass secrets as arguments.
- `composer lint` uses PHPCompatibility 9.3.5, which predates PHP 8 and does **not** catch PHP 8-only syntax. The real check is the wp74 e2e run (PHP 7.4), or `php -l` in the `bguru-e2e-wp74` image.
- Runtime does not use Composer's autoloader: `backup-guru.php` autoloads `src/`, plus `vendor-prefixed/` (phpseclib under `BackupGuru\Vendor\`, produced by `bin/prefix-vendor.php` on `composer install`, which replaces Strauss because Strauss needs PHP 8). `vendor-prefixed/` is generated and git-ignored.

## Commands

```bash
composer test                              # unit tests (WordPress-free classes only)
vendor/bin/phpunit --filter <test_name>    # single test
composer lint / composer lint:fix          # WPCS + PHPCompatibilityWP
php tests/bench/archive.php [files] [MB]   # run before and after any performance change
tests/e2e/run.sh [wp70 wp71 wp74]          # Docker e2e; KEEP=1 keeps containers (wp71: localhost:8071, admin/admin)
bin/build-zip.sh                           # release zip, plus build/restore-guru.php beside it
```

E2E notes:
- `run.sh` copies the plugin to `~/.cache/bguru-e2e.*` before mounting it. Mounting the repo directly from `~/Downloads` is blocked by macOS and has wedged Colima.
- S3 uses LocalStack pinned to `4.12`; newer images need `LOCALSTACK_AUTH_TOKEN`. LocalStack does not verify SigV4, so `SigV4Test` is the only check on signing.
- `run.sh` tears down old containers and volumes before starting, so a run never reuses the database of an earlier `KEEP=1` run.
- `tests/e2e/drive.php` drives jobs tick by tick, for the crash, cancel and resume scenarios.
- Google Drive has no automated test.
- Local (Flywheel) on macOS: its PHP 8.2.29 build aborts php-fpm workers (objc "+[NSPlaceholderString initialize] … fork()", SIGABRT) on HTTPS calls to some hosts, such as `public-api.wordpress.com` and `woocommerce.com`. A restore that activates Jetpack or WooCommerce then gives 502 on `/wp-admin/`. It is not a plugin bug; switch the site to PHP 8.5. `Verify` warns when the backup's PHP is newer than the server's.

## Invariants (break these and backups or restores corrupt)

- **License Guru gate.** `backup-guru.php` boots `Plugin` on `plugins_loaded` only when `license_guru_is_unlocked( 'backup-guru' )` (from the sibling `license-guru` plugin) returns true. Otherwise it shows only a notice. The autoloader and the activation hooks stay at file level. The header has `Requires Plugins: license-guru`. A restore must never lock the plugin partway through:
  - `SwapTables` keeps License Guru active and keeps its `license_guru_%` options (and sitemeta on multisite).
  - `RestoreFiles` never replaces License Guru's folder.
  - `tools/restore-guru.php` installs the License Guru zip before Backup Guru.
  - The e2e `run.sh` stages it from `../license-guru` (override with `LGURU_SRC`).

- **Jobs are resumable steps.** The step lists are in `BackupService` (`BACKUP_STEPS`, `RESTORE_STEPS`), with metadata in `StepRegistry`.
  - `Step::run()` returns `false` to continue later.
  - All resume state goes in `$job->cursor`.
  - Assume any request can be killed at any point.
  - Job state lives in JSON files, never in the DB, because a restore replaces the DB.
- **Minimum progress.** Every loop that checks the deadline (`JobRunner::run_steps`, steps, destinations) must do at least one unit of work per call. Otherwise a slow connection setup stalls the job forever.
- **Committed bytes.** Output goes through `Util/ResumableFile`, which truncates to the committed length on resume.
  - Its write buffer is only safe because `JobRunner::on_shutdown` reloads the job from disk rather than saving in-memory state.
- **ZipWriter**
  - Hold the last chunk back in `$pending`: `deflate_add('')` ignores flush modes on PHP 8.5.
  - CRC comes from `Crc32::of` and is chained across chunks with `Crc32::combine`.
- **MemberStream** checks for the bzip2 end-of-stream marker, because `bzdecompress()` returns partial data for truncated input.
- **DB import**
  - Each tick is one transaction.
  - The dump position is stored in `Importer::state_table()` inside that transaction, and is saved before and after every DDL statement (DDL commits implicitly).
  - `CREATE TABLE` is rewritten to `IF NOT EXISTS`.
  - The state table is dropped only by `SwapTables` and `drop_temp_tables()`.
  - `autocommit` must be restored afterwards, because wpdb shares the connection.
- **Restore**
  - `SwapTables` preserves the `bguru_%` options, the plugin's active state and the admin's sessions.
  - Maintenance mode uses its own flag file, because core's `.maintenance` would block the plugin's own AJAX ticks.
  - Extracted paths must pass `Archive::is_safe_path`.
  - **Restoring to another site rewrites URLs.** `Verify` stores `url_map` (old home and site URL => this site's), and `Importer` passes each INSERT line through `Database\UrlRewriter` as it is imported.
    - This is replay-safe only because the original dump line is rewritten inside the tick's transaction. Never rewrite in a separate pass over the tables without a transactional cursor: a new URL that contains the old one would be rewritten twice.
    - Serialized values are edited with `Util\SerializedText`. Never `unserialize()` restored data.
    - `guid` columns and array keys are left alone. `SwapTables` copies the live `siteurl` and `home` exactly.
- **FTPS** uses `FtpsCurl` when ext/curl is available, because ext/ftp fails on TLS 1.3 data channels.
  - Use `CURLOPT_WRITEFUNCTION`, never `CURLOPT_FILE`.
  - Set the base options before per-call options.
- **S3 multipart**
  - `etags` is a map from part number to ETag.
  - An unsaved `upload_id` is recovered by adopting the in-progress upload for the same key.
  - Cancel or failure aborts the upload through `Upload::abort_pending`.

## Status (as of 2026-11-30)

- Version 1.1.0, feature-complete:
  - three archive formats and all destinations
  - S3 multipart (parallel parts, resume, adopt and abort)
  - FTPS over curl
  - one-click restore and cross-site restore
  - WP-CLI, schedules, email notifications
- Unit tests (45) and lint are green. The full e2e run (253 checks) passes on wp70, wp71 and wp74, plus the cross-site restore.
- Download links were fixed on 2026-11-30. Before the fix they hit "The link you followed has expired" because of the `&amp;` problem. An e2e check now covers the link.
- Restoring to another site rewrites its URLs (added 2026-11-30). Before, `siteurl` and `home` kept pointing at the old site. The e2e cross-site block checks post content, a serialized option and the guid. Multisite network domains (`blogs.domain`, `site.domain`) are not changed; a warning is logged.
- Latest e2e run (2026-11-30): wp70 + wp71 with the cross-site block, 177 checks, all pass. wp74 has not been re-run since the download-link and URL-rewrite changes.
- `tools/restore-guru.php` installer (added 2026-11-30): a web form plus a background WP-CLI worker installs WordPress into an empty folder, then installs the plugin and restores. Covered by the e2e "Installer" block on wp71. The `wp-cli.phar` download path (no `wp` on PATH) and the DB-error form were checked by hand in wp71 only; there is no e2e check for them.
- `.gitignore` (updated 2026-12-01) keeps dependencies (`vendor/`, `vendor-prefixed/`, `node_modules/`), build output, zips, test and lint caches, logs, `.env` and editor files out of git. `composer.lock` and the `*.dist` configs are tracked.
- Readability pass done:
  - Magic numbers are named constants.
  - The long `run()` methods of `CreateArchive`, `Exporter`, `Importer`, `FileScanner`, `SwapTables` and `Verify` are split into named private helpers.
- Nothing is committed yet: `main` has no commits and every file is untracked.

## Pending

- **Slow TAR.BZ2 restore over FTP on PHP 8:** 161 s on wp71, against 19 s on wp74 (PHP 7.4), under the e2e 0.3 s tick budget.
  - Suspected cause: `MemberStream` decompresses the current bzip2 member again on every tick.
  - Not investigated yet. Profile it before changing anything.
- **Google Drive is untested.** It has no e2e or unit coverage, so it needs a manual test against a real account.
- **DB export and import speed-ups are unbenchmarked.** `tests/bench/archive.php` only covers archives.
- **TAR.BZ2 backup is bound by `bzcompress`** (about 58 s per 200 MB in the bench). There is no fix in PHP; it is listed only as a known limit.
- **WordPress 7.2 is due 2026-12-08.** After testing against it, bump `Tested up to` and `Requires at least` (the supported range becomes 7.1–7.2).
