<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Listener;

use OCA\BulkTransfer\AppInfo\Application;
use OCA\BulkTransfer\Service\StatusService;
use OCA\Files\Event\LoadAdditionalScriptsEvent;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IUserSession;
use OCP\Util;

/**
 * Adds the "Background copy/move…" action to the Files app for users who may use the app.
 *
 * @template-implements IEventListener<LoadAdditionalScriptsEvent>
 */
class LoadFilesScripts implements IEventListener {
	public function __construct(
		private IUserSession $userSession,
		private StatusService $status,
		private IInitialState $initialState,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof LoadAdditionalScriptsEvent) {
			return;
		}
		$user = $this->userSession->getUser();
		if ($user === null) {
			return;
		}
		$status = $this->status->forUser($user->getUID());
		if (!$status['canUse']) {
			return;
		}
		$this->initialState->provideInitialState('files-config', $status);
		Util::addScript(Application::APP_ID, Application::APP_ID . '-files');
	}
}
