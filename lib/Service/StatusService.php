<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Service;

use OCA\BulkTransfer\Db\LockMapper;
use OCP\IAppConfig;

/**
 * Information the web interface needs: permissions, defaults, and how transfers are processed.
 */
class StatusService {
	public function __construct(
		private AccessService $access,
		private SettingsService $settings,
		private StorageOps $ops,
		private LockMapper $locks,
		private IAppConfig $appConfig,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function forUser(string $userId): array {
		$isAdmin = $this->access->isAdmin($userId);
		$processing = $this->processing();
		if (!$isAdmin) {
			// host name and process ID of the worker are none of a regular user's business
			$processing['lastOwner'] = null;
		}
		return [
			'canUse' => $this->access->canUse($userId),
			'isAdmin' => $isAdmin,
			'defaultRateLimit' => $this->settings->getDefaultRateLimit(),
			'globalRateLimit' => $this->settings->getGlobalRateLimit(),
			'skipTrash' => $this->settings->getSkipTrash() && $this->ops->canSkipTrash(),
			'processing' => $processing,
		];
	}

	/**
	 * @return array{workerRunning: bool, cronMode: string, canProcess: bool, lastOwner: ?string, lastActive: int}
	 */
	public function processing(): array {
		$engine = $this->locks->get(LockMapper::ENGINE);
		$worker = $this->locks->isWorkerActive();
		$cronMode = $this->appConfig->getValueString('core', 'backgroundjobs_mode', 'ajax');
		return [
			'workerRunning' => $worker,
			'cronMode' => $cronMode,
			'canProcess' => $worker || $cronMode === 'cron',
			'lastOwner' => $engine['owner'] ?? null,
			'lastActive' => max(0, ($engine['expires'] ?? 0) - Engine::LEASE_TTL),
		];
	}
}
