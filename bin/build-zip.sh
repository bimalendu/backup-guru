#!/usr/bin/env bash
# Build an installable plugin zip in build/backup-guru-<version>.zip.
# Ships runtime files only (no tests, Composer dev dependencies or tooling).
set -euo pipefail
cd "$(dirname "$0")/.."

composer install --no-dev --no-interaction --quiet
version=$(sed -n 's/^ \* Version: *//p' backup-guru.php | tr -d '[:space:]')
out=build/backup-guru
rm -rf build && mkdir -p "$out"
cp -R backup-guru.php uninstall.php readme.txt src assets vendor-prefixed "$out/"
[ -f LICENSE ] && cp LICENSE "$out/"
(cd build && zip -qr "backup-guru-${version}.zip" backup-guru)
rm -rf "$out"
composer install --no-interaction --quiet # Restore dev dependencies.
cp tools/restore-guru.php build/ # Shipped beside the zip, never inside it (see CLAUDE.md).
echo "Built build/backup-guru-${version}.zip and build/restore-guru.php"
