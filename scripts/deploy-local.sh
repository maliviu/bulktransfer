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
# Nextcloud caches route lists in APCu for up to an hour; reload PHP-FPM gracefully so new routes apply now.
if command -v systemctl >/dev/null 2>&1; then
	systemctl reload 'php*-fpm.service' 2>/dev/null || true
fi
echo "Deployed to $DEST"
