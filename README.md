# Backup Guru

A WordPress plugin for full-site backup and restore. For each backup you choose:

- **Parts:** any mix of the database, media, plugins and themes.
- **Format:** ZIP, TAR.GZ or TAR.BZ2.
- **Destinations:** this server, S3 or S3-compatible storage, Google Drive, FTP/FTPS, or SFTP.

It also has scheduled backups with retention, one-click restore, email notifications and WP-CLI commands.

It supports **WordPress 7.0 and 7.1** (the last two major versions) on **PHP 7.4 – 8.5**.

The end-user documentation is in [`readme.txt`](readme.txt).

## How it works

```
backup:  prepare → dump_db → scan_files → archive → upload → retention → finish_backup
restore: fetch → verify → extract → maintenance_on → import_db → swap_tables → restore_files → finish_restore
```

- **Resumable jobs** (`src/Job`). Every step and destination makes at least one unit of progress per call (a file, a statement, an upload part), however short the time budget, so slow connections or a slow site bootstrap can never stall a job.
- **How ticks run.** Each step works for a short time slice, by default `min(20s, max_execution_time − 10s)`. It then saves its cursor to a JSON file in the backup directory and returns. Three drivers keep the job moving: a self-chaining non-blocking loopback request, the admin page polling, and a WP-Cron watchdog that runs every minute. A global `flock()` makes sure only one tick runs at a time. If a tick is killed (fatal error or time limit), the next tick detects it, shrinks the time slice and retries, giving up after four attempts.
- **Append-only, crash-safe output.** Every writer records how many bytes it has committed. On resume it truncates the file back to that length (`Util/ResumableFile`), so a request that died halfway can never corrupt the archive. Small writes are coalesced in a 1 MB buffer.
- **ZIP** (`Archive/ZipWriter`). This is a custom streaming writer, because `ZipArchive` rewrites the whole archive on every `close()`. Entries use data descriptors. Deflate output is full-flushed between requests and continued in a fresh context. CRC-32 is computed per chunk with zlib's CRC (`Util/Crc32::of`, read from a level-0 `gzencode()` trailer, many times faster than PHP's own `crc32()` on builds without hardware CRC) and chained across chunks and requests with `crc32_combine`. ZIP64 is supported.
- **TAR.GZ / TAR.BZ2** (`Archive/TarWriter`). The writer produces ustar with GNU long-name and base-256 extensions. Headers are built with a single `pack()`. Output is compressed in independent gzip/bzip2 members of about 8 MB each, which standard `tar` tools read normally. When reading, it resumes by decompressing a single member rather than the whole file (`Archive/MemberStream`). gzip members are inflated incrementally and `inflate_get_read_len()` gives the exact member end; bzip2 boundaries are found with `strpos()` and each member is checked for the end-of-stream marker, because `bzdecompress()` returns partial data for truncated input.
- **Files.** The scan uses one `lstat()` per entry and a stack of directories in the cursor. Files up to 4 MB are read with a single `file_get_contents()`.
- **Database.** The export reads rows straight from wpdb's mysqli connection with `mysqli_fetch_all()`, escapes with `mysqli_real_escape_string()`, sizes each SELECT at about 4 MB from the table's average row length, uses keyset pagination on the primary key, writes binary columns as hex, and puts one statement per line. On restore, the dump is imported into `bgt_*` tables. Each import tick is one transaction, and the position in the dump is saved in a one-row table inside that transaction, so a killed request rolls back cleanly and never replays rows. The importer renames foreign-key constraints so they stay unique and rewrites collations the server doesn't support. One atomic `RENAME TABLE` then swaps the tables in, so the live site is untouched until the import has fully succeeded. If the table prefix changed, prefixed keys are remapped. The plugin's own settings, its active state and the admin's session are preserved.
- **Destinations** (`src/Destinations`):
  - S3 uses an in-house SigV4 signer (verified against the AWS documentation example). Files over 8 MB use multipart upload: up to 3 parts in parallel (curl_multi through WordPress's Requests library), `Content-MD5` on every part, part numbers kept in the job state, a `ListParts` check before completing, and no orphaned uploads (aborted on cancel or failure; abandoned ones older than a day are aborted during retention).
  - Google Drive uses OAuth with your own client, plus resumable upload sessions.
  - FTP uploads 16 MB slices with REST+STOR (falling back to APPE when the server does not support REST). FTPS goes through libcurl when ext/curl is available (`Destinations/FtpsCurl`): PHP's ftp extension fails on TLS 1.3 data connections with "failed to retrieve the existing SSL session" (after php-src GH-9348). Filter `bguru_ftps_use_curl` to opt out.
  - SFTP uses a bundled, namespace-prefixed copy of phpseclib 3, with host-key pinning. Uploads stream from the file handle through a callback until the deadline.

## Development

```bash
composer install          # also writes vendor-prefixed/ (phpseclib under BackupGuru\Vendor\)
composer test             # unit tests: archive round trips, crash recovery, ZIP64, SigV4, S3 multipart layout…
composer lint             # WordPress Coding Standards + PHPCompatibility (PHP 7.4+)
php tests/bench/archive.php [files] [MB]   # scan / write / read timings for every format
tests/e2e/run.sh          # Docker: WP 7.0/PHP 8.2, WP 7.1/PHP 8.3, WP 7.0/PHP 7.4 + LocalStack S3, FTPS, SFTP
bin/build-zip.sh          # build/backup-guru-<version>.zip for distribution
```

`vendor/` and `vendor-prefixed/` are generated and not in git (see `.gitignore`). A plugin checked out from git only runs after `composer install`; otherwise install the release zip.

Notes:

- The end-to-end suite needs Docker and a local `php` binary on the host.
- S3 tests run against LocalStack, pinned to `localstack/localstack:4.12`: since 2026-03-23 newer LocalStack images need an auth token. Set `LOCALSTACK_IMAGE` and `LOCALSTACK_AUTH_TOKEN` to use a newer one. LocalStack does not verify SigV4 signatures; `tests/unit/SigV4Test.php` covers signing against the AWS documentation vectors.
- `KEEP=1 tests/e2e/run.sh wp71` leaves the containers running. WordPress is then at http://localhost:8071 (user `admin`, password `admin`).
- Google Drive cannot be tested without real Google credentials. Connect it manually from the Destinations tab.

## WP-CLI

```bash
wp backup-guru backup [--parts=db,media,plugins,themes] [--format=zip|tar.gz|tar.bz2] [--destinations=local,s3,gdrive,ftp,sftp] [--porcelain]
wp backup-guru list [--destination=<id>] [--format=table|json|csv|yaml|ids]
wp backup-guru restore <backup-id|archive> [--destination=<id>] [--parts=…] [--yes]
wp backup-guru delete <backup-id> [--destination=<id>] [--yes]
wp backup-guru test <destination>
wp backup-guru status
```

## Restore onto a new server

`tools/restore-guru.php` installs WordPress into an empty web root and restores a backup there. `bin/build-zip.sh` copies it to `build/restore-guru.php`, next to the plugin zip; it is never inside the plugin zip.

1. Upload three files into the empty web root (with FTP or SSH): `restore-guru.php`, `backup-guru-x.y.z.zip`, and the backup archive. The archive may end in `.bguru`, as Safari downloads do.
2. Open `https://your-site/restore-guru.php`. Enter the site URL and the database details, then choose the archive. The database is created if it does not exist and the user is allowed to create it.
3. The page shows progress while a background PHP process runs WP-CLI:
   - `core download`, `config create` and `core install`;
   - `plugin install`;
   - `backup-guru restore`.
   URLs are rewritten to the new site URL.
4. When it finishes, the script deletes itself, its working folder and the plugin zip. Log in with an account from the **original** site.

Requirements:
- `proc_open()` enabled, a command line PHP and the mysqli extension.
- WP-CLI on `PATH`, or internet access to download `wp-cli.phar`.

The database password is passed to the worker in its environment and to WP-CLI on stdin. It is never written to disk or put on a command line. If you stop before the restore finishes, delete `restore-guru.php` yourself.

## Hooks

| Filter | Purpose |
| --- | --- |
| `bguru_tick_budget` | Seconds of work per web request (default 20). |
| `bguru_cli_tick_budget` | Seconds per tick under WP-CLI (default 30). |
| `bguru_disable_loopback` | Return `true` to rely only on browser polling and cron. |
| `bguru_s3_multipart_threshold` | Files larger than this use S3 multipart upload (default 8 MB, minimum 5 MiB). |
| `bguru_s3_part_size` | Preferred S3 part size (default 8 MB; grown automatically to stay within 10,000 parts). |
| `bguru_s3_concurrency` | S3 parts sent in parallel (default 3; capped so at most 64 MB of parts are in memory). |

| Action | Fires |
| --- | --- |
| `bguru_s3_parts_uploaded` | After each batch of S3 parts (`$parts`, `$state`). |
| `bguru_import_progress` | After each imported SQL statement (`$cursor`), inside the tick's transaction. |

| Constant | Purpose |
| --- | --- |
| `BGURU_ENCRYPTION_KEY` | Your own key for encrypting stored credentials, instead of the salts. |
| `BGURU_BACKUP_DIR` | Store backups in a custom absolute path, e.g. outside the web root. |
