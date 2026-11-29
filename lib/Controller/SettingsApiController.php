<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Controller;

use OCA\BulkTransfer\AppInfo\Application;
use OCA\BulkTransfer\Service\JobService;
use OCA\BulkTransfer\Service\SettingsService;
use OCA\BulkTransfer\Service\StatusService;
use OCA\BulkTransfer\Settings\Admin;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCSController;
use OCP\IGroupManager;
use OCP\IRequest;

/**
 * Admin settings (admins and delegated admins of this settings page only).
 */
class SettingsApiController extends OCSController {
	public function __construct(
		IRequest $request,
		private SettingsService $settings,
		private StatusService $status,
		private IGroupManager $groupManager,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[AuthorizedAdminSetting(settings: Admin::class)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/settings')]
	public function get(): DataResponse {
		return new DataResponse($this->data());
	}

	/**
	 * @param int|null $globalRateLimit bytes per second, 0 = unlimited
	 * @param int|null $defaultRateLimit bytes per second, 0 = unlimited
	 * @param list<string>|null $allowedGroups group IDs that may use the app (admins always can)
	 * @param bool|null $skipTrash delete originals of moves permanently
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/settings')]
	public function update(?int $globalRateLimit = null, ?int $defaultRateLimit = null, ?array $allowedGroups = null, ?bool $skipTrash = null): DataResponse {
		foreach ([$globalRateLimit, $defaultRateLimit] as $rate) {
			if ($rate !== null && ($rate < 0 || ($rate > 0 && $rate < JobService::MIN_RATE))) {
				throw new OCSBadRequestException('Speed limits must be 0 (unlimited) or at least 0.1 MB/s');
			}
		}
		if ($globalRateLimit !== null) {
			$this->settings->setGlobalRateLimit($globalRateLimit);
		}
		if ($defaultRateLimit !== null) {
			$this->settings->setDefaultRateLimit($defaultRateLimit);
		}
		if ($allowedGroups !== null) {
			$groups = array_values(array_filter(array_map('strval', $allowedGroups), fn (string $gid): bool => $this->groupManager->groupExists($gid)));
			$this->settings->setAllowedGroups($groups);
		}
		if ($skipTrash !== null) {
			$this->settings->setSkipTrash($skipTrash);
		}
		return new DataResponse($this->data());
	}

	/**
	 * @return array<string, mixed>
	 */
	private function data(): array {
		return [
			'globalRateLimit' => $this->settings->getGlobalRateLimit(),
			'defaultRateLimit' => $this->settings->getDefaultRateLimit(),
			'allowedGroups' => $this->settings->getAllowedGroups(),
			'skipTrash' => $this->settings->getSkipTrash(),
			'processing' => $this->status->processing(),
		];
	}
}
