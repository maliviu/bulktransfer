<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Settings;

use OCA\BulkTransfer\AppInfo\Application;
use OCA\BulkTransfer\Service\SettingsService;
use OCA\BulkTransfer\Service\StatusService;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IL10N;
use OCP\Settings\IDelegatedSettings;
use OCP\Util;

class Admin implements IDelegatedSettings {
	public function __construct(
		private SettingsService $settings,
		private StatusService $status,
		private IInitialState $initialState,
		private IL10N $l,
	) {
	}

	public function getForm(): TemplateResponse {
		$this->initialState->provideInitialState('admin-config', [
			'globalRateLimit' => $this->settings->getGlobalRateLimit(),
			'defaultRateLimit' => $this->settings->getDefaultRateLimit(),
			'allowedGroups' => $this->settings->getAllowedGroups(),
			'skipTrash' => $this->settings->getSkipTrash(),
			'processing' => $this->status->processing(),
		]);
		Util::addScript(Application::APP_ID, Application::APP_ID . '-admin');
		return new TemplateResponse(Application::APP_ID, 'admin');
	}

	public function getSection(): string {
		return Application::APP_ID;
	}

	public function getPriority(): int {
		return 10;
	}

	public function getName(): ?string {
		return $this->l->t('Bulk Transfer');
	}

	public function getAuthorizedAppConfig(): array {
		return [Application::APP_ID => ['/.*/']];
	}
}
