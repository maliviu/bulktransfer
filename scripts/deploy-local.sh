#!/bin/sh
# SPDX-FileCopyrightText: 2026 maliviu
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Copy the app (runtime files only) into a local Nextcloud's custom_apps folder.
# Usage: sudo scripts/deploy-local.sh [/var/www/nextcloud]
set -eu
NC="${1:-/var/www/nextcloud}"
SRC="$(cd "$(dirname "$0")/.." && pwd)"
DEST="$NC/custom_apps/bulktransfer"
rsync -a --delete \
	--include='/appinfo/***' --include='/lib/***' --include='/templates/***' --include='/img/***' \
	--include='/js/***' --include='/css/***' --include='/l10n/***' \
	--include='/README.md' --include='/CHANGELOG.md' --include='/LICENSES/***' \
	--exclude='*' \
	"$SRC/" "$DEST/"
chown -R root:www-data "$DEST"
find "$DEST" -type d -exec chmod 755 {} +
find "$DEST" -type f -exec chmod 644 {} +
# Browsers keep app scripts for months, keyed on the app version. Bump the theming cache buster (part of every
# asset URL) so they load the new scripts even when the version did not change.
OWNER="$(stat -c %U "$NC/config/config.php")"
CB="$(runuser -u "$OWNER" -- php "$NC/occ" config:app:get theming cachebuster 2>/dev/null || echo 0)"
case "$CB" in '' | *[!0-9]*) CB=0 ;; esac
runuser -u "$OWNER" -- php "$NC/occ" config:app:set theming cachebuster --value="$((CB + 1))" >/dev/null ||
	echo "Could not bump the cache buster; reload the page without cache (Ctrl+Shift+R, Safari: Option+Cmd+R)"
# Nextcloud caches route lists and settings in APCu; reload PHP-FPM gracefully so new routes apply now.
if command -v systemctl >/dev/null 2>&1; then
	systemctl reload 'php*-fpm.service' 2>/dev/null || true
fi
echo "Deployed to $DEST"
