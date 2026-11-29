<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Listener;

use OCA\BulkTransfer\AppInfo\Application;
use OCA\BulkTransfer\Service\AccessService;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\INavigationManager;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\L10N\IFactory;

/**
 * Show the app in the top menu only to users who may use it.
 *
 * @template-implements IEventListener<BeforeTemplateRenderedEvent>
 */
class AddNavigationEntry implements IEventListener {
	public function __construct(
		private IUserSession $userSession,
		private AccessService $access,
		private INavigationManager $navigationManager,
		private IURLGenerator $url,
		private IFactory $l10nFactory,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof BeforeTemplateRenderedEvent || !$event->isLoggedIn()) {
			return;
		}
		$user = $this->userSession->getUser();
		if ($user === null || !$this->access->canUse($user->getUID())) {
			return;
		}
		$this->navigationManager->add(fn (): array => [
			'id' => Application::APP_ID,
			'order' => 80,
			'href' => $this->url->linkToRoute('bulktransfer.page.index'),
			'icon' => $this->url->imagePath(Application::APP_ID, 'app.svg'),
			'name' => $this->l10nFactory->get(Application::APP_ID)->t('Bulk Transfer'),
			'type' => 'link',
			'app' => Application::APP_ID,
		]);
	}
}
