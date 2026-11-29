<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Notification;

use OCA\BulkTransfer\AppInfo\Application;
use OCA\BulkTransfer\Db\Job;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

class Notifier implements INotifier {
	public function __construct(
		private IFactory $l10nFactory,
		private IURLGenerator $url,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return $this->l10nFactory->get(Application::APP_ID)->t('Bulk Transfer');
	}

	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID) {
			throw new UnknownNotificationException();
		}
		$l = $this->l10nFactory->get(Application::APP_ID, $languageCode);
		$params = $notification->getSubjectParameters();
		$name = (string)($params['name'] ?? '');
		$files = (int)($params['files'] ?? 0);
		$failed = (int)($params['failed'] ?? 0);
		$isMove = ($params['mode'] ?? '') === Job::MODE_MOVE;

		if (($params['mode'] ?? '') === Job::MODE_SCAN) {
			$new = (int)($params['new'] ?? 0);
			switch ($notification->getSubject()) {
				case Job::STATUS_COMPLETED:
					$subject = $l->n('Re-indexed “%1$s”: %n new file or folder found', 'Re-indexed “%1$s”: %n new files or folders found', $new, [$name]);
					break;
				case Job::STATUS_COMPLETED_WITH_ERRORS:
					$subject = $l->n('Re-indexing “%1$s” finished, but %n folder could not be read', 'Re-indexing “%1$s” finished, but %n folders could not be read', $failed, [$name]);
					break;
				case Job::STATUS_FAILED:
					$subject = $l->t('Re-indexing “%1$s” failed', [$name]);
					$error = (string)($params['error'] ?? '');
					if ($error !== '') {
						$notification->setParsedMessage($error);
					}
					break;
				default:
					throw new UnknownNotificationException();
			}
			return $this->finish($notification, $subject);
		}

		switch ($notification->getSubject()) {
			case Job::STATUS_COMPLETED:
				$subject = $isMove
					? $l->n('Moved “%1$s” (%n file)', 'Moved “%1$s” (%n files)', $files, [$name])
					: $l->n('Copied “%1$s” (%n file)', 'Copied “%1$s” (%n files)', $files, [$name]);
				break;
			case Job::STATUS_COMPLETED_WITH_ERRORS:
				$subject = $isMove
					? $l->n('Moving “%1$s” finished, but %n file failed', 'Moving “%1$s” finished, but %n files failed', $failed, [$name])
					: $l->n('Copying “%1$s” finished, but %n file failed', 'Copying “%1$s” finished, but %n files failed', $failed, [$name]);
				break;
			case Job::STATUS_FAILED:
				$subject = $isMove
					? $l->t('Moving “%1$s” failed', [$name])
					: $l->t('Copying “%1$s” failed', [$name]);
				$error = (string)($params['error'] ?? '');
				if ($error !== '') {
					$notification->setParsedMessage($error);
				}
				break;
			default:
				throw new UnknownNotificationException();
		}

		return $this->finish($notification, $subject);
	}

	private function finish(INotification $notification, string $subject): INotification {
		$notification->setParsedSubject($subject);
		$notification->setIcon($this->url->getAbsoluteURL($this->url->imagePath(Application::APP_ID, 'app-dark.svg')));
		$notification->setLink($this->url->linkToRouteAbsolute('bulktransfer.page.index'));
		return $notification;
	}
}
