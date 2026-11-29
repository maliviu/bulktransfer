<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Service;

use OCP\AppFramework\Services\IAppConfig;

/**
 * Admin settings. Rates are in bytes per second; 0 means unlimited.
 */
class SettingsService {
	public const KEY_GLOBAL_RATE = 'global_rate_limit';
	public const KEY_DEFAULT_RATE = 'default_rate_limit';
	public const KEY_ALLOWED_GROUPS = 'allowed_groups';
	public const KEY_SKIP_TRASH = 'skip_trash';

	public function __construct(
		private IAppConfig $appConfig,
	) {
	}

	public function getGlobalRateLimit(): int {
		return max(0, $this->appConfig->getAppValueInt(self::KEY_GLOBAL_RATE, 0));
	}

	public function setGlobalRateLimit(int $rate): void {
		$this->appConfig->setAppValueInt(self::KEY_GLOBAL_RATE, max(0, $rate));
	}

	public function getDefaultRateLimit(): int {
		return max(0, $this->appConfig->getAppValueInt(self::KEY_DEFAULT_RATE, 0));
	}

	public function setDefaultRateLimit(int $rate): void {
		$this->appConfig->setAppValueInt(self::KEY_DEFAULT_RATE, max(0, $rate));
	}

	/**
	 * @return list<string>
	 */
	public function getAllowedGroups(): array {
		$groups = $this->appConfig->getAppValueArray(self::KEY_ALLOWED_GROUPS, ['admin']);
		return array_values(array_unique(array_filter($groups, static fn ($g): bool => is_string($g) && $g !== '')));
	}

	/**
	 * @param list<string> $groups
	 */
	public function setAllowedGroups(array $groups): void {
		$groups = array_values(array_unique(array_filter($groups, static fn ($g): bool => is_string($g) && $g !== '')));
		$this->appConfig->setAppValueArray(self::KEY_ALLOWED_GROUPS, $groups);
	}

	/**
	 * When moving, delete originals permanently instead of putting them in the trash.
	 */
	public function getSkipTrash(): bool {
		return $this->appConfig->getAppValueBool(self::KEY_SKIP_TRASH, false);
	}

	public function setSkipTrash(bool $skip): void {
		$this->appConfig->setAppValueBool(self::KEY_SKIP_TRASH, $skip);
	}

	/**
	 * Combine a job's own limit with the global cap.
	 */
	public function effectiveRate(int $jobRate): int {
		$global = $this->getGlobalRateLimit();
		$jobRate = max(0, $jobRate);
		if ($global <= 0) {
			return $jobRate;
		}
		if ($jobRate <= 0) {
			return $global;
		}
		return min($global, $jobRate);
	}
}
