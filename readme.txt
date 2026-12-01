=== Backup Guru ===
Contributors: bimalendubehera
Tags: backup, restore, s3, google drive, sftp
Requires at least: 7.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Back up and restore your whole site. Choose the database, media, plugins and themes, the compression format, and where to store it.

== Description ==

Backup Guru creates full or partial backups of your WordPress site and restores them in one click.

* **Choose what to back up:** database, media (uploads), plugins and themes, in any combination.
* **Choose the compression:** ZIP (deflate), TAR.GZ (gzip) or TAR.BZ2 (bzip2). Archives open with standard tools (`unzip`, `tar`).
* **Choose where to store it:** this server, Amazon S3 or any S3-compatible service (Wasabi, Backblaze B2, DigitalOcean Spaces, Cloudflare R2, MinIO…), Google Drive, FTP/FTPS, and SFTP. Pick one or several per backup.
* **Scheduled backups:** daily, weekly or monthly, with retention (keep the newest N backups).
* **One-click restore:** restore all of a backup or just some parts, from the server or straight from any destination. The database is imported into temporary tables and swapped in atomically, so a failed import never breaks your site.
* **Email notifications:** after every job, or only on failure.
* **WP-CLI:** `wp backup-guru backup|list|restore|delete|test|status`.

Large sites are handled safely. Every backup and restore runs as a resumable job made of short steps, so PHP time limits on shared hosting do not stop it. The job keeps going after you close the browser tab.

= Security =

* Credentials are encrypted at rest with libsodium, using a key derived from your site's secret salts. Define `BGURU_ENCRYPTION_KEY` in wp-config.php to use your own key.
* Backups are stored in a randomly named directory inside wp-content, protected by deny rules for Apache, Nginx (no directory listing) and IIS. Downloads go through an authenticated admin link.
* The SFTP host key is pinned on first connection.
* Only administrators can use the plugin (super admins on multisite).

== Installation ==

1. Upload the `backup-guru` folder to `/wp-content/plugins/` or install the zip from Plugins → Add New.
2. Activate the plugin.
3. Open **Backup Guru** in the admin menu and click **Start backup**.
4. Optional: set up remote destinations under **Destinations**, and automatic backups under **Schedule**.

= Google Drive =

1. In the Google Cloud console, create a project and enable the **Google Drive API**.
2. Create an **OAuth client ID** of type *Web application*. Add the redirect URI shown on the Destinations tab.
3. Paste the client ID and secret, save, then click **Connect Google Drive**.

The plugin uses the `drive.file` scope, so it can only see files it created.

= Nginx =

Nginx ignores .htaccess. The backup folder name is random and the files cannot be listed, but you can also block it explicitly:

`location ~* /wp-content/backup-guru- { deny all; }`

== Frequently Asked Questions ==

= Which PHP extensions are needed? =

`zlib` (ZIP and TAR.GZ). `zip` is needed to restore ZIP archives, `bz2` for TAR.BZ2, and `ftp` for FTP/FTPS. Options whose extension is missing are disabled, and the Settings tab shows what is available.

= Can I move a site to a new domain? =

You can restore a backup made on another site, including one with a different table prefix. URLs inside the content are not rewritten in this version.

= What is not backed up? =

WordPress core files and wp-config.php (they are reinstalled with WordPress), the `wp-content/upgrade` folder, cache folders, and anything matching your exclusion patterns.

= Scheduled backups run late. =

WP-Cron only runs when someone visits the site. For exact timing, set `DISABLE_WP_CRON` and call `wp-cron.php` from a system cron job every few minutes.

== Changelog ==

= 1.1.0 =
* Faster: native PHP functions in the hot paths: zlib CRC-32, mysqli bulk export, single-call reads of small files, one lstat() per file in the scan, and incremental gzip decoding on restore.
* S3: multipart uploads send parts in parallel with Content-MD5 checks, verify the part list before completing, and never leave orphaned uploads behind.
* Database restores are crash-safe: each step commits in one transaction together with its position.
* Truncated TAR.BZ2 archives are now detected instead of being read partially.
* FTPS: transfers use libcurl when available, fixing uploads to servers using TLS 1.3 ("failed to retrieve the existing SSL session").
* Uploads, downloads and every backup step always make progress, even when connecting uses up most of a short time slice.
* An S3 upload interrupted right after it started is resumed instead of being left behind.

= 1.0.0 =
* First release.
