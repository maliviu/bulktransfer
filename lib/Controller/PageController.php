<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Controller;

use OCA\BulkTransfer\AppInfo\Application;
use OCA\BulkTransfer\Service\StatusService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IL10N;
use OCP\IRequest;
use OCP\Util;

class PageController extends Controller {
	public function __construct(
		IRequest $request,
		private StatusService $status,
		private IInitialState $initialState,
		private IL10N $l,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/')]
	public function index(): TemplateResponse {
		$status = $this->userId === null ? null : $this->status->forUser($this->userId);
		if ($status === null || !$status['canUse']) {
			$response = new TemplateResponse('core', '403', ['message' => $this->l->t('Bulk Transfer is not enabled for your account')], TemplateResponse::RENDER_AS_GUEST);
			$response->setStatus(Http::STATUS_FORBIDDEN);
			return $response;
		}
		$this->initialState->provideInitialState('page-config', $status);
		Util::addScript(Application::APP_ID, Application::APP_ID . '-main');
		return new TemplateResponse(Application::APP_ID, 'main');
	}
}
