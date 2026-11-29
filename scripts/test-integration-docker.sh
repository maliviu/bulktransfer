#!/bin/sh
# SPDX-FileCopyrightText: 2026 maliviu
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Run the integration tests in throwaway containers: the official Nextcloud image plus, if asked,
# a PostgreSQL or MariaDB container. Nothing outside the containers is touched.
#
# Usage: scripts/test-integration-docker.sh [sqlite|pgsql|mysql] [nextcloud image tag, default 35-apache]
set -eu

DB=${1:-sqlite}
TAG=${2:-35-apache}
DOCKER=${DOCKER:-docker}
APP_DIR=$(cd "$(dirname "$0")/.." && pwd)
NET=bt-it-$$
DBC=bt-it-db-$$

mkdir -p "$APP_DIR/build"
if [ ! -f "$APP_DIR/build/phpunit.phar" ]; then
	curl -sSfLo "$APP_DIR/build/phpunit.phar" https://phar.phpunit.de/phpunit-11.phar
fi

cleanup() {
	$DOCKER rm -f "$DBC" >/dev/null 2>&1 || true
	$DOCKER network rm "$NET" >/dev/null 2>&1 || true
}
trap cleanup EXIT INT TERM
$DOCKER network create "$NET" >/dev/null

case $DB in
	sqlite)
		INSTALL="--database=sqlite"
		WAIT="true"
		;;
	pgsql)
		$DOCKER run -d --name "$DBC" --network "$NET" -e POSTGRES_USER=nc -e POSTGRES_PASSWORD=nc -e POSTGRES_DB=nextcloud postgres:16-alpine >/dev/null
		INSTALL="--database=pgsql --database-host=$DBC --database-name=nextcloud --database-user=nc --database-pass=nc"
		WAIT="php -r 'new PDO(\"pgsql:host=$DBC;dbname=nextcloud\", \"nc\", \"nc\");'"
		;;
	mysql)
		$DOCKER run -d --name "$DBC" --network "$NET" -e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=nextcloud -e MARIADB_USER=nc -e MARIADB_PASSWORD=nc mariadb:11 >/dev/null
		INSTALL="--database=mysql --database-host=$DBC --database-name=nextcloud --database-user=nc --database-pass=nc"
		WAIT="php -r 'new PDO(\"mysql:host=$DBC;dbname=nextcloud\", \"nc\", \"nc\");'"
		;;
	*)
		echo "Unknown database: $DB (use sqlite, pgsql or mysql)" >&2
		exit 2
		;;
esac

$DOCKER run --rm --network "$NET" -v "$APP_DIR":/app:ro -e BULKTRANSFER_INTEGRATION=1 --entrypoint sh "nextcloud:$TAG" -c "
	set -e
	cp -r /usr/src/nextcloud /tmp/nc
	mkdir /tmp/nc/apps/bulktransfer
	tar -C /app --exclude=./node_modules --exclude=./vendor -cf - . | tar -C /tmp/nc/apps/bulktransfer -xf -
	cd /tmp/nc
	for i in \$(seq 1 60); do $WAIT 2>/dev/null && break; sleep 2; done
	php occ maintenance:install $INSTALL --admin-user=admin --admin-pass=admin --data-dir=/tmp/nc/data >/tmp/install.log 2>&1 || { cat /tmp/install.log; exit 1; }
	php occ app:enable --force bulktransfer
	echo \"Nextcloud \$(php occ status --output=json | php -r 'echo json_decode(stream_get_contents(STDIN))->versionstring;'), PHP \$(php -r 'echo PHP_VERSION;'), database $DB\"
	cd apps/bulktransfer
	php build/phpunit.phar -c tests/phpunit.integration.xml --do-not-cache-result
"
