<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Service;

use OCA\BulkTransfer\AppInfo\Application;
use OCA\BulkTransfer\Db\Job;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Notification\IManager;
use Psr\Log\LoggerInterface;

class NotificationService {
	public function __construct(
		private IManager $manager,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Tell the owner that a job finished, finished with errors, or failed.
	 */
	public function jobFinished(Job $job): void {
		try {
			$notification = $this->manager->createNotification();
			$notification->setApp(Application::APP_ID)
				->setUser($job->getUserId())
				->setDateTime($this->time->getDateTime())
				->setObject('job', (string)$job->getId())
				->setSubject($job->getStatus(), [
					'mode' => $job->getMode(),
					'name' => PathHelper::basename($job->getSourcePath()),
					'target' => $job->getTargetPath(),
					'files' => (int)$job->getFilesDone() + (int)$job->getFilesSkipped(),
					'failed' => (int)$job->getFilesFailed(),
					// re-index jobs (see Job::MODE_SCAN for what the columns mean there)
					'found' => (int)$job->getBytesTotal(),
					'new' => (int)$job->getBytesDone(),
					'error' => mb_substr((string)$job->getError(), 0, 500),
				]);
			$this->manager->notify($notification);
		} catch (\Throwable $e) {
			$this->logger->warning('Could not send the Bulk Transfer notification', ['app' => Application::APP_ID, 'exception' => $e]);
		}
	}

	public function dismiss(Job $job): void {
		try {
			$notification = $this->manager->createNotification();
			$notification->setApp(Application::APP_ID)
				->setUser($job->getUserId())
				->setObject('job', (string)$job->getId());
			$this->manager->markProcessed($notification);
		} catch (\Throwable $e) {
			$this->logger->debug('Could not dismiss the Bulk Transfer notification', ['app' => Application::APP_ID, 'exception' => $e]);
		}
	}
}
