<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Migration;

use OCA\BulkTransfer\AppInfo\Application;
use OCA\BulkTransfer\Db\ItemMapper;
use OCA\BulkTransfer\Db\JobMapper;
use OCA\BulkTransfer\Db\LockMapper;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Remove queued jobs and settings when the app is uninstalled. The (empty) tables stay, as
 * Nextcloud keeps track of executed migrations.
 */
class UninstallCleanup implements IRepairStep {
	public function __construct(
		private JobMapper $jobs,
		private ItemMapper $items,
		private LockMapper $locks,
		private IAppConfig $appConfig,
	) {
	}

	public function getName(): string {
		return 'Remove Bulk Transfer jobs and settings';
	}

	public function run(IOutput $output): void {
		$this->items->deleteAll();
		$this->jobs->deleteAll();
		$this->locks->deleteAll();
		$this->appConfig->deleteApp(Application::APP_ID);
	}
}
