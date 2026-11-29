<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Service;

use OCA\BulkTransfer\Db\Job;
use OCP\IGroupManager;

class AccessService {
	public function __construct(
		private IGroupManager $groupManager,
		private SettingsService $settings,
	) {
	}

	public function isAdmin(string $userId): bool {
		return $this->groupManager->isAdmin($userId);
	}

	/**
	 * Admins always, others when they are in one of the allowed groups.
	 */
	public function canUse(string $userId): bool {
		if ($this->isAdmin($userId)) {
			return true;
		}
		foreach ($this->settings->getAllowedGroups() as $groupId) {
			if ($this->groupManager->isInGroup($userId, $groupId)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Users manage their own jobs; admins can see and manage everyone's.
	 */
	public function canManageJob(string $userId, Job $job): bool {
		return $job->getUserId() === $userId || $this->isAdmin($userId);
	}
}
