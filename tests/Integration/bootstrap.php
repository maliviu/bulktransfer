<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Integration tests run inside a Nextcloud server (the app in <server>/apps/bulktransfer, enabled) and
// talk to its real database. They empty the Bulk Transfer tables, so they must never run on an instance
// with real transfers.
if (getenv('BULKTRANSFER_INTEGRATION') !== '1') {
	fwrite(STDERR, "The integration tests delete all Bulk Transfer jobs of the Nextcloud instance they run in.\n"
		. "Run them only on a throwaway test instance, with BULKTRANSFER_INTEGRATION=1.\n");
	exit(1);
}

$serverRoot = getenv('NEXTCLOUD_ROOT') ?: dirname(__DIR__, 4);
require_once $serverRoot . '/lib/base.php';

if (!\OCP\Server::get(\OCP\App\IAppManager::class)->isEnabledForAnyone('bulktransfer')) {
	fwrite(STDERR, "Enable the app first: php occ app:enable bulktransfer\n");
	exit(1);
}
\OC_App::loadApp('bulktransfer');

require_once __DIR__ . '/DatabaseTestCase.php';
