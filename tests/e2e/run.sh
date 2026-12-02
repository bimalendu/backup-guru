#!/usr/bin/env bash
# End-to-end tests for Backup Guru on WordPress 7.0 (PHP 8.2 and PHP 7.4) and 7.1 (PHP 8.3).
#
# Covers, on every site:
#   - destination tests (S3-compatible via LocalStack, FTPS, SFTP)
#   - a backup in each format (zip, tar.gz, tar.bz2), each pushed to a different
#     remote, with a tiny time budget so every step pauses and resumes many times
#   - changing the site, deleting the local copy, and restoring from each remote
#   - S3 multipart upload (40 MB archive in 5 MiB parts), a request killed mid-upload,
#     a cancelled upload (no orphaned multipart upload), an import killed mid-transaction
#   - REST + loopback-driven backup and restore (no CLI driving the job)
#   - retention, scheduled backup, email notification
# Plus a cross-site restore (7.0 backup into 7.1 with a different table prefix).
#
# Usage: tests/e2e/run.sh [site ...]   (default: wp70 wp71 wp74)
# Env:   KEEP=1 to leave the containers running afterwards.
#        LOCALSTACK_IMAGE / LOCALSTACK_AUTH_TOKEN to use a newer LocalStack image.
set -euo pipefail
cd "$(dirname "$0")"

SITES=("$@")
[ ${#SITES[@]} -eq 0 ] && SITES=(wp70 wp71 wp74)
DC=(docker compose)
PLUGIN=/var/www/html/wp-content/plugins/backup-guru
LGURU=/var/www/html/wp-content/plugins/license-guru
# Backup Guru only boots while License Guru is active (sibling project folder by default).
LGURU_SRC=${LGURU_SRC:-../../../license-guru}
[ -f "$LGURU_SRC/license-guru.php" ] || { echo "License Guru not found at $LGURU_SRC (set LGURU_SRC)" >&2; exit 1; }

pass() { printf '\033[32m  ✓ %s\033[0m\n' "$*"; }
fail() { printf '\033[31m  ✗ %s\033[0m\n' "$*"; exit 1; }
step() { printf '\n\033[1m== %s\033[0m\n' "$*"; }
wp()   { local site=$1; shift; "${DC[@]}" exec -T -u www-data "$site" wp --path=/var/www/html "$@"; }
sh_in(){ local site=$1; shift; "${DC[@]}" exec -T -u www-data "$site" sh -c "$*"; }
drive(){ local site=$1; shift; wp "$site" eval-file "$PLUGIN/tests/e2e/drive.php" "$@" 2>/dev/null | tail -1; }
eq()   { [ "$1" = "$2" ] && pass "$3" || fail "$3 (expected '$2', got '$1')"; }

# Stage the plugin outside the project folder (see docker-compose.yml).
# Under $HOME (shared by Docker Desktop and Colima) but outside privacy-protected folders.
mkdir -p "$HOME/.cache"
BGURU_STAGE=$(mktemp -d "$HOME/.cache/bguru-e2e.XXXXXX")
export BGURU_STAGE
mkdir -p "$BGURU_STAGE/backup-guru/tests/e2e"
(cd ../.. && cp -R backup-guru.php uninstall.php readme.txt src assets vendor-prefixed "$BGURU_STAGE/backup-guru/")
cp setup.php drive.php ../../tools/restore-guru.php "$BGURU_STAGE/backup-guru/tests/e2e/"
cp mu-plugin.php "$BGURU_STAGE/"
mkdir -p "$BGURU_STAGE/license-guru"
(cd "$LGURU_SRC" && cp -R license-guru.php uninstall.php readme.txt includes languages "$BGURU_STAGE/license-guru/")
chmod -R a+rX "$BGURU_STAGE"

cleanup() {
	[ "${KEEP:-}" = "1" ] || { "${DC[@]}" down -v --remove-orphans >/dev/null 2>&1 || true; rm -rf "$BGURU_STAGE"; }
}
trap cleanup EXIT

step "Starting containers"
# Start clean: containers kept by an earlier KEEP=1 run still hold its database and backups.
"${DC[@]}" down -v --remove-orphans >/dev/null 2>&1 || true
"${DC[@]}" up -d --build --quiet-pull db s3 sftp ftp "${SITES[@]}" >/dev/null
# mysqladmin ping already answers during MySQL's first-start initialisation (before the
# root password is set), so wait for an authenticated query instead.
db_ready=""
for _ in $(seq 1 90); do
	if "${DC[@]}" exec -T db mysql -proot -e "SELECT 1" >/dev/null 2>&1; then
		db_ready=1
		break
	fi
	sleep 2
done
[ -n "$db_ready" ] || fail "MySQL did not become ready"
for site in "${SITES[@]}"; do
	"${DC[@]}" exec -T db mysql -proot -e "CREATE DATABASE IF NOT EXISTS ${site}" 2>/dev/null || fail "could not create database ${site}"
done
s3_ready=""
for _ in $(seq 1 60); do
	if "${DC[@]}" exec -T s3 curl -fs http://localhost:4566/_localstack/health 2>/dev/null | grep -Eq '"s3": *"(available|running)"'; then
		s3_ready=1
		break
	fi
	sleep 2
done
if [ -z "$s3_ready" ]; then
	"${DC[@]}" logs --tail 20 s3 || true
	fail "LocalStack S3 did not start. Newer LocalStack images need LOCALSTACK_AUTH_TOKEN; or set LOCALSTACK_IMAGE to an older community tag."
fi
pass "LocalStack S3 ready"

install_site() {
	local site=$1
	step "Installing ${site}"
	if [ "$site" = "wp74" ]; then
		# Docker creates the bind-mount parents (wp-content, plugins, mu-plugins) as root.
		"${DC[@]}" exec -T "$site" chown www-data:www-data /var/www /var/www/html /var/www/html/wp-content /var/www/html/wp-content/plugins /var/www/html/wp-content/mu-plugins
		wp "$site" core download --version=7.0 --skip-content --force >/dev/null
		wp "$site" config create --dbname=wp74 --dbuser=root --dbpass=root --dbhost=db --skip-check --force >/dev/null
		sh_in "$site" "mkdir -p /var/www/html/wp-content/themes/e2e-theme /var/www/html/wp-content/uploads && printf '/*\nTheme Name: E2E Theme\n*/\n' > /var/www/html/wp-content/themes/e2e-theme/style.css && echo '<?php echo 1;' > /var/www/html/wp-content/themes/e2e-theme/index.php"
	else
		for _ in $(seq 1 30); do sh_in "$site" "test -f /var/www/html/wp-config.php" && break; sleep 2; done
	fi
	wp "$site" config set WP_ENVIRONMENT_TYPE local >/dev/null
	wp "$site" core install --url="http://${site}" --title=E2E --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email >/dev/null
	[ "$site" = "wp74" ] && wp "$site" theme activate e2e-theme >/dev/null
	wp "$site" plugin activate license-guru >/dev/null
	wp "$site" plugin activate backup-guru >/dev/null
	pass "running $(wp "$site" eval 'echo "WordPress " . get_bloginfo("version") . " on PHP " . PHP_VERSION . ", exts: " . implode(" ", array_filter(["zip","zlib","bz2","ftp"], "extension_loaded"));')"
	local share="$site"
	[ "$site" = "wp71" ] && share="shared"
	[ "$site" = "wp70" ] && share="shared"
	wp "$site" eval-file "$PLUGIN/tests/e2e/setup.php" "$site" "$share" >/dev/null
	wp "$site" plugin activate e2e-sample >/dev/null
	pass "installed"
}

site_tests() {
	local site=$1
	local post; post=$(wp "$site" option get bguru_e2e_post)
	local upl; upl=$(wp "$site" eval 'echo wp_upload_dir(null,false)["basedir"];')
	local md5; md5=$(sh_in "$site" "md5sum '$upl/2026/11/big.bin' | cut -d' ' -f1")

	step "${site}: destination tests"
	# pure-ftpd generates TLS DH parameters on first start (slow under amd64 emulation).
	local svc
	for svc in ftp:21:220 sftp:22:SSH; do
		local host=${svc%%:*} rest=${svc#*:}
		local port=${rest%%:*} banner=${rest#*:} ok=""
		for _ in $(seq 1 150); do
			if sh_in "$site" "php -r '\$s = @fsockopen(\"$host\", $port, \$e, \$m, 2); if (!\$s) exit(1); stream_set_timeout(\$s, 3); exit(strpos((string) fgets(\$s), \"$banner\") === 0 ? 0 : 1);'" >/dev/null 2>&1; then
				ok=1
				break
			fi
			sleep 2
		done
		[ -n "$ok" ] || fail "$host server did not come up"
	done
	for d in local s3 ftp sftp; do
		wp "$site" backup-guru test "$d" >/dev/null && pass "$d connection" || fail "$d connection"
	done

	wp "$site" option update bguru_e2e_budget 0.3 >/dev/null # Force constant pause/resume.
	wp "$site" option update bguru_e2e_s3_part 5242880 >/dev/null # 5 MiB S3 parts and threshold.

	for pair in zip:s3 tar.gz:sftp tar.bz2:ftp; do
		local fmt=${pair%%:*} dest=${pair##*:}
		step "${site}: ${fmt} backup to local + ${dest}, restore from ${dest}"
		local t0=$SECONDS out
		out=$(wp "$site" backup-guru backup --format="$fmt" --destinations="local,$dest" --porcelain 2>&1)
		local id; id=$(printf '%s\n' "$out" | tail -1)
		[[ "$id" =~ _[0-9]{8}-[0-9]{6}_ ]] && pass "backup $id ($((SECONDS - t0)) s)" || fail "backup failed: $out"
		if [ "$dest" = "s3" ]; then
			local parts; parts=$(printf '%s\n' "$out" | sed -n 's/.*Uploaded to .* in \([0-9][0-9]*\) parts.*/\1/p' | tail -1)
			[ "${parts:-0}" -ge 8 ] && pass "multipart upload in $parts parts" || fail "expected >= 8 multipart parts, got '${parts}'"
		fi

		# The archive is readable by standard tools.
		local dir; dir=$(wp "$site" eval 'echo BackupGuru\Storage\BackupDir::backups();')
		case $fmt in
			zip)     sh_in "$site" "unzip -tq '$dir/$id.zip'" >/dev/null && pass "unzip -t OK" || fail "unzip -t" ;;
			tar.gz)  sh_in "$site" "tar -tzf '$dir/$id.tar.gz' >/dev/null" && pass "tar -tzf OK" || fail "tar -tzf" ;;
			tar.bz2) sh_in "$site" "tar -tjf '$dir/$id.tar.bz2' >/dev/null" && pass "tar -tjf OK" || fail "tar -tjf" ;;
		esac
		wp "$site" backup-guru list --destination="$dest" --format=ids | grep -q "$id" && pass "listed on $dest" || fail "not listed on $dest"
		local lsize rsize
		lsize=$(sh_in "$site" "stat -c %s '$dir/$id.$fmt'")
		rsize=$(drive "$site" remote-size "$dest" "$id.$fmt")
		eq "$rsize" "$lsize" "remote size matches the local archive"

		# Change the site, drop the local copy, restore from the remote.
		wp "$site" post delete "$post" --force >/dev/null
		wp "$site" option update blogname "Changed" >/dev/null
		wp "$site" post create --post_title="Created after backup" --post_status=publish >/dev/null
		sh_in "$site" "rm -f '$upl/2026/11/big.bin' && rm -rf /var/www/html/wp-content/plugins/e2e-sample"
		wp "$site" backup-guru delete "$id" --destination=local --yes >/dev/null
		t0=$SECONDS
		wp "$site" backup-guru restore "$id" --destination="$dest" --yes >/dev/null 2>&1 || fail "restore from $dest"
		pass "restored from $dest ($((SECONDS - t0)) s)"

		eq "$(wp "$site" post get "$post" --field=post_title)" "Original post" "deleted post is back"
		eq "$(wp "$site" post get "$post" --field=post_content)" "$(printf 'Quotes %s " backslash \\ newline\n emoji 🎉 null-ish \\0 percent 50%%' "'")" "special characters intact"
		eq "$(wp "$site" post meta get "$post" serialized --format=json)" '{"a":1,"b":["x","y"]}' "serialized meta intact"
		eq "$(wp "$site" option get blogname)" "E2E" "option restored"
		eq "$(wp "$site" post list --title='Created after backup' --format=count)" "0" "later post removed"
		eq "$(sh_in "$site" "md5sum '$upl/2026/11/big.bin' | cut -d' ' -f1")" "$md5" "40 MB media file restored byte-for-byte"
		sh_in "$site" "test -f '$upl/2026/11/note ünïcødé.txt'" && pass "unicode file name restored" || fail "unicode file"
		sh_in "$site" "test -f /var/www/html/wp-content/plugins/e2e-sample/inc/data.json" && pass "plugin folder restored" || fail "plugin folder"
		wp "$site" plugin is-active backup-guru && pass "Backup Guru still active" || fail "plugin deactivated"
		wp "$site" plugin is-active e2e-sample && pass "sample plugin active" || fail "sample plugin inactive"
		eq "$(wp "$site" user get admin --field=roles)" "administrator" "admin role intact"
		# Through $wpdb: the mysql CLI in the image rejects MySQL 8's self-signed certificate.
		eq "$(wp "$site" eval 'global $wpdb; echo count((array) $wpdb->get_col("SHOW TABLES LIKE \"bg%\""));')" "0" "no temporary tables left"
	done

	step "${site}: S3 multipart: request killed mid-upload, then resumed"
	wp "$site" option update bguru_e2e_no_loopback 1 >/dev/null
	wp "$site" option update bguru_e2e_budget 2 >/dev/null
	local job res
	job=$(drive "$site" backup zip local,s3)
	[ -n "$job" ] && pass "started $job" || fail "could not start backup"
	wp "$site" option update bguru_e2e_crash_after_part 3 >/dev/null
	drive "$site" finish "$job" >/dev/null # Exits from inside the tick after 3 parts.
	eq "$(wp "$site" option get bguru_e2e_crash_after_part 2>/dev/null)" "" "upload request killed after 3 parts"
	res=$(drive "$site" finish "$job")
	[[ "$res" == completed* ]] && pass "resumed and completed" || fail "after crash: $res"
	[[ "$res" == *"interrupted by the server"* ]] && pass "crash was detected" || fail "crash not detected: $res"
	[[ "$res" =~ in\ ([0-9]+)\ parts ]] && [ "${BASH_REMATCH[1]}" -ge 8 ] && pass "completed in ${BASH_REMATCH[1]} parts" || fail "multipart parts: $res"
	local mp_id; mp_id=$(printf '%s' "$res" | cut -d'|' -f2)
	local lsize rsize dir; dir=$(wp "$site" eval 'echo BackupGuru\Storage\BackupDir::backups();')
	lsize=$(sh_in "$site" "stat -c %s '$dir/$mp_id.zip'")
	rsize=$(drive "$site" remote-size s3 "$mp_id.zip")
	eq "$rsize" "$lsize" "S3 object size matches after resume"
	sh_in "$site" "rm -rf /tmp/bguru-dl && mkdir /tmp/bguru-dl"
	eq "$(drive "$site" download s3 "$mp_id.zip" /tmp/bguru-dl/a.zip)" "ok" "downloaded from S3"
	eq "$(sh_in "$site" "md5sum /tmp/bguru-dl/a.zip | cut -d' ' -f1")" "$(sh_in "$site" "md5sum '$dir/$mp_id.zip' | cut -d' ' -f1")" "downloaded S3 object is byte-identical"
	eq "$(drive "$site" uploads)" "0" "no orphaned multipart upload after the crash"

	step "${site}: S3 multipart: cancelled mid-upload"
	# 10 ms ticks: every step pauses after one unit of work (one file, one S3 part...),
	# so the job can be caught mid-upload. Ticks are cheap here (one PHP process).
	wp "$site" option update bguru_e2e_budget 0.01 >/dev/null
	job=$(drive "$site" backup zip local,s3)
	eq "$(drive "$site" until "$job" upload 2)" "running upload" "job is uploading (2+ parts sent)"
	wp "$site" option update bguru_e2e_budget 2 >/dev/null
	eq "$(drive "$site" cancel "$job")" "cancelled" "job cancelled"
	eq "$(drive "$site" uploads)" "0" "no multipart upload left on S3"

	step "${site}: database import killed mid-transaction, then resumed"
	local meta_before
	meta_before=$(wp "$site" eval 'global $wpdb; echo $wpdb->get_var("SELECT COUNT(*) FROM $wpdb->postmeta");')
	wp "$site" eval 'global $wpdb; $wpdb->query("DELETE FROM $wpdb->postmeta WHERE meta_key LIKE \"bulk\\_1%\"");'
	sh_in "$site" "rm -f /var/www/html/wp-content/bguru-e2e-import-crashed"
	wp "$site" option update bguru_e2e_crash_after_statements 12 >/dev/null
	job=$(drive "$site" restore "$mp_id.zip" local db)
	drive "$site" finish "$job" >/dev/null
	sh_in "$site" "test -f /var/www/html/wp-content/bguru-e2e-import-crashed" && pass "import request killed after 12 statements" || fail "import crash hook did not fire"
	res=$(drive "$site" finish "$job")
	[[ "$res" == completed* ]] && pass "restore resumed and completed" || fail "restore after crash: $res"
	eq "$(wp "$site" eval 'global $wpdb; echo $wpdb->get_var("SELECT COUNT(*) FROM $wpdb->postmeta");')" "$meta_before" "postmeta row count matches the backup (no duplicates, nothing lost)"
	wp "$site" option delete bguru_e2e_crash_after_statements >/dev/null 2>&1 || true
	wp "$site" option update bguru_e2e_no_loopback 0 >/dev/null

	step "${site}: REST + loopback driven backup and restore"
	wp "$site" option update bguru_e2e_budget 1 >/dev/null
	local app; app=$(wp "$site" user application-password create admin "e2e-$RANDOM" --porcelain)
	local resp; resp=$(sh_in "$site" "curl -s -u 'admin:$app' -H 'Content-Type: application/json' -d '{\"parts\":[\"db\",\"media\",\"plugins\",\"themes\"],\"format\":\"tar.gz\",\"destinations\":[\"local\"]}' http://localhost/?rest_route=/backup-guru/v1/backups")
	local job sig
	job=$(php -r '$d=json_decode($argv[1],true); echo $d["job"]["id"] ?? "";' "$resp")
	sig=$(php -r '$d=json_decode($argv[1],true); echo $d["sig"] ?? "";' "$resp")
	[ -n "$job" ] && pass "REST started job $job" || fail "REST start: $resp"
	wait_job "$site" "$job" "$sig"
	local web_id; web_id=$(wp "$site" backup-guru list --format=ids | tr ' ' '\n' | head -1)
	local dl; dl=$(sh_in "$site" "curl -s -u 'admin:$app' http://localhost/?rest_route=/backup-guru/v1/backups" | php -r '$id=$argv[1]; foreach (json_decode(stream_get_contents(STDIN),true) ?: [] as $b) { if (($b["id"] ?? "") === $id) { echo $b["download"]; } }' "$web_id")
	[[ "$dl" == *"&id=$web_id&"* && "$dl" == *"_wpnonce="* && "$dl" != *"&amp;"* ]] && pass "download link is a raw URL with id and nonce" || fail "download link: $dl"
	wp "$site" option update blogname "Changed again" >/dev/null
	resp=$(sh_in "$site" "curl -s -u 'admin:$app' -H 'Content-Type: application/json' -d '{\"source\":\"local\",\"archive\":\"$web_id.tar.gz\",\"parts\":[\"db\"]}' http://localhost/?rest_route=/backup-guru/v1/restores")
	job=$(php -r '$d=json_decode($argv[1],true); echo $d["job"]["id"] ?? "";' "$resp")
	sig=$(php -r '$d=json_decode($argv[1],true); echo $d["sig"] ?? "";' "$resp")
	[ -n "$job" ] && pass "REST started restore $job" || fail "REST restore: $resp"
	wait_job "$site" "$job" "$sig"
	eq "$(wp "$site" option get blogname)" "E2E" "database restored through the web path"

	step "${site}: retention, schedule, notifications"
	wp "$site" option update bguru_e2e_budget 5 >/dev/null
	wp "$site" eval '$s = BackupGuru\Settings::get(); $s["retain"] = 2; $s["notify_on"] = "always"; $s["notify_emails"] = "ops@example.com"; BackupGuru\Settings::save_settings($s);'
	for _ in 1 2 3; do wp "$site" backup-guru backup --parts=db --format=zip --porcelain >/dev/null 2>&1; sleep 1; done
	eq "$(wp "$site" backup-guru list --format=json | php -r '$l=json_decode(stream_get_contents(STDIN),true); echo count(array_filter($l, function($i){ return false !== strpos($i["stored"], "local"); }));')" "2" "retention keeps 2 local backups"
	eq "$(wp "$site" option get bguru_e2e_last_mail)" "[E2E] Backup completed" "notification email sent"
	wp "$site" eval 'BackupGuru\Settings::save_schedule(["enabled"=>1,"frequency"=>"daily","time"=>"03:00","parts"=>["db"],"format"=>"tar.bz2","destinations"=>["local","sftp"]]); BackupGuru\Scheduler::reschedule();'
	wp "$site" cron event list --hook=bguru_scheduled_backup --format=count | grep -q 1 && pass "daily event scheduled" || fail "no cron event"
	wp "$site" cron event run bguru_scheduled_backup >/dev/null
	wp "$site" eval '$j = BackupGuru\Job\Job::active(); if ($j) { $j = BackupGuru\Job\JobRunner::run_to_completion($j); echo $j->status . " " . $j->data["trigger"]; }' | grep -q "completed schedule" && pass "scheduled backup ran (tar.bz2 to sftp)" || fail "scheduled backup"
}

wait_job() {
	local site=$1 job=$2 sig=$3 status=""
	for _ in $(seq 1 180); do
		status=$(sh_in "$site" "curl -s -d 'action=bguru_status&job=$job&sig=$sig' http://localhost/wp-admin/admin-ajax.php" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo ($d["data"]["status"] ?? "?") . " " . ($d["data"]["percent"] ?? "") . " " . ($d["data"]["error"] ?? "");')
		case $status in
			completed*) pass "job finished via loopback/cron ($status)"; return ;;
			failed*|cancelled*) fail "job $job: $status" ;;
		esac
		sleep 2
	done
	fail "job $job timed out ($status)"
}

for site in "${SITES[@]}"; do install_site "$site"; done
for site in "${SITES[@]}"; do site_tests "$site"; done

if [[ " ${SITES[*]} " == *" wp70 "* && " ${SITES[*]} " == *" wp71 "* ]]; then
	step "Cross-site restore: WordPress 7.0 (prefix wp_) into 7.1 (prefix wpx_) via shared SFTP folder"
	wp wp70 option update bguru_e2e_budget 2 >/dev/null
	wp wp70 option update blogname "From seven-oh" >/dev/null
	pid=$(wp wp70 post create --post_title=Links --post_status=publish --post_content='<a href="http://wp70/hello">it'"'"'s here</a>' --porcelain)
	wp wp70 option update e2e_links '{"url":"http://wp70/x","n":1}' --format=json >/dev/null
	id=$(wp wp70 backup-guru backup --format=tar.gz --destinations=local,sftp --porcelain 2>/dev/null | tail -1)
	wp wp71 backup-guru list --destination=sftp --format=ids | grep -q "$id" && pass "wp71 sees wp70's backup on SFTP" || fail "shared listing"
	wp wp71 backup-guru restore "$id.tar.gz" --destination=sftp --parts=db,media --yes >/dev/null 2>&1 || fail "cross-site restore"
	eq "$(wp wp71 option get blogname)" "From seven-oh" "wp70 content now on wp71"
	eq "$(wp wp71 db prefix)" "wpx_" "wp71 keeps its table prefix"
	eq "$(wp wp71 option get siteurl) $(wp wp71 option get home)" "http://wp71 http://wp71" "siteurl and home are wp71's"
	eq "$(wp wp71 post get "$pid" --field=post_content)" '<a href="http://wp71/hello">it'"'"'s here</a>' "URLs in post content rewritten"
	eq "$(wp wp71 option pluck e2e_links url)" "http://wp71/x" "URL in a serialized option rewritten (length still valid)"
	wp wp71 post get "$pid" --field=guid | grep -q '^http://wp70/' && pass "post guid left unchanged" || fail "guid was rewritten"
	eq "$(wp wp71 user get admin --field=roles)" "administrator" "roles remapped to new prefix"
	eq "$(wp wp71 eval 'global $wpdb; echo count((array) $wpdb->get_col("SHOW TABLES LIKE \"wp\\\\_%\""));')" "0" "no tables with the old prefix"
	wp wp71 plugin is-active backup-guru && pass "Backup Guru active after migration" || fail "plugin inactive after migration"
	wp wp71 plugin is-active license-guru && pass "License Guru active after migration" || fail "License Guru inactive after migration"
fi

if [[ " ${SITES[*]} " == *" wp71 "* ]]; then
	step "Installer: restore-guru.php installs WordPress into an empty folder and restores a wp71 backup"
	fresh=/var/www/html/fresh
	wp wp71 option update blogname "Installer source" >/dev/null
	id=$(wp wp71 backup-guru backup --format=zip --destinations=local --porcelain 2>/dev/null | tail -1)
	src=$(wp wp71 eval 'echo BackupGuru\Storage\BackupDir::backups();')
	sh_in wp71 "mkdir -p $fresh && cp '$src/$id.zip' '$fresh/$id.zip.bguru' && cp $PLUGIN/tests/e2e/restore-guru.php $fresh/"
	sh_in wp71 "cd $PLUGIN && php -r '\$z = new ZipArchive(); \$z->open(\"$fresh/backup-guru-1.1.0.zip\", ZipArchive::CREATE); foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(\".\", FilesystemIterator::SKIP_DOTS)) as \$f) { \$p = substr(\$f->getPathname(), 2); if (preg_match(\"#^(backup-guru\\.php|uninstall\\.php|readme\\.txt|src/|assets/|vendor-prefixed/)#\", \$p)) { \$z->addFile(\$f->getPathname(), \"backup-guru/\" . \$p); } } \$z->close();'"
	sh_in wp71 "cd $LGURU && php -r '\$z = new ZipArchive(); \$z->open(\"$fresh/license-guru-1.0.0.zip\", ZipArchive::CREATE); foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(\".\", FilesystemIterator::SKIP_DOTS)) as \$f) { \$z->addFile(\$f->getPathname(), \"license-guru/\" . substr(\$f->getPathname(), 2)); } \$z->close();'"
	form=$(sh_in wp71 "curl -s http://localhost/fresh/restore-guru.php")
	[[ "$form" == *'name="php" value="/usr/local/bin/php"'* && "$form" == *"$id.zip.bguru"* ]] && pass "form lists the archive and detects the CLI PHP" || fail "installer form: $form"
	sh_in wp71 "curl -s -o /dev/null --data-urlencode action=start --data-urlencode url=http://wp71/fresh --data-urlencode db_host=db --data-urlencode db_name=fresh --data-urlencode db_user=root --data-urlencode db_pass=root --data-urlencode db_prefix=wpf_ --data-urlencode archive=$id.zip.bguru --data-urlencode plugin=backup-guru-1.1.0.zip --data-urlencode license=license-guru-1.0.0.zip --data-urlencode php=/usr/local/bin/php http://localhost/fresh/restore-guru.php"
	state=""
	for _ in $(seq 1 120); do
		state=$(sh_in wp71 "curl -s -w ' %{http_code}' 'http://localhost/fresh/restore-guru.php?status=1'" | php -r '$r = stream_get_contents(STDIN); $code = substr($r, -3); $d = json_decode(substr($r, 0, -4), true); echo "404" === $code ? "gone" : (($d["state"] ?? "?") . " " . ($d["step"] ?? "") . " " . ($d["message"] ?? ""));')
		case $state in
			gone*) break ;;
			failed*) sh_in wp71 "cat $fresh/.restore-guru/log.txt" | tail -30; fail "installer: $state" ;;
		esac
		sleep 2
	done
	[ "$state" = "gone" ] && pass "installer finished and deleted itself" || fail "installer did not finish ($state)"
	eq "$(sh_in wp71 "wp --path=$fresh option get siteurl")" "http://wp71/fresh" "installed site has its own URL"
	eq "$(sh_in wp71 "wp --path=$fresh option get blogname")" "Installer source" "installed site has the backup's content"
	sh_in wp71 "wp --path=$fresh plugin is-active backup-guru" && pass "Backup Guru active on the installed site" || fail "plugin inactive on installed site"
	sh_in wp71 "wp --path=$fresh plugin is-active license-guru" && pass "License Guru active on the installed site" || fail "License Guru inactive on installed site"
	sh_in wp71 "test ! -e $fresh/restore-guru.php && test ! -e $fresh/.restore-guru && test ! -e $fresh/backup-guru-1.1.0.zip && test ! -e $fresh/license-guru-1.0.0.zip && test -f $fresh/.htaccess" && pass "installer files removed, .htaccess written" || fail "installer leftovers"
fi

step "All end-to-end tests passed"
