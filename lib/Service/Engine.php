<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Service;

use Closure;
use OCA\BulkTransfer\AppInfo\Application;
use OCA\BulkTransfer\Db\Item;
use OCA\BulkTransfer\Db\ItemMapper;
use OCA\BulkTransfer\Db\Job;
use OCA\BulkTransfer\Db\JobMapper;
use OCA\BulkTransfer\Db\LockMapper;
use OCA\BulkTransfer\Exception\ItemException;
use OCA\BulkTransfer\Exception\JobAbortedException;
use OCA\BulkTransfer\Exception\JobFailedException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Folder;
use OCP\Files\ForbiddenException;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\StorageNotAvailableException;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * Processes transfer jobs, one at a time. Used by both the dedicated worker command and the
 * cron ticker; whoever holds the ENGINE lease does the work. All progress lives in the
 * database, so any run can pick up where a previous (crashed) run stopped.
 */
class Engine {
	/** Lease length; renewed every ~10 s while working. A crashed run is taken over after this. */
	public const LEASE_TTL = 300;
	private const ITEM_BATCH = 200;
	private const MAX_CONSECUTIVE_FAILURES = 20;

	private ?string $lastError = null;

	public function __construct(
		private JobMapper $jobs,
		private ItemMapper $items,
		private LockMapper $locks,
		private SettingsService $settings,
		private Planner $planner,
		private Transferer $transferer,
		private StorageOps $ops,
		private NotificationService $notifications,
		private IRootFolder $rootFolder,
		private IUserManager $userManager,
		private IConfig $config,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Work on the next job for about $maxSeconds. Time is checked between files, so a large
	 * file in progress is allowed to finish.
	 *
	 * @param Closure(): bool|null $stopRequested
	 * @return bool whether there was something to do
	 */
	public function runSlice(string $owner, int $maxSeconds, ?Closure $stopRequested = null): bool {
		if ($this->config->getSystemValueBool('maintenance', false)) {
			return false;
		}
		if (!$this->locks->acquire(LockMapper::ENGINE, $owner, self::LEASE_TTL)) {
			// The previous holder may have crashed on this very machine: no need to wait for its lease.
			$holder = $this->locks->get(LockMapper::ENGINE)['owner'] ?? null;
			if (!LockMapper::isDeadLocalOwner($holder)
				|| !$this->locks->takeOver(LockMapper::ENGINE, (string)$holder, $owner, self::LEASE_TTL)) {
				return false;
			}
			$this->logger->info('Took over the Bulk Transfer engine from crashed process ' . $holder, ['app' => Application::APP_ID]);
		}
		try {
			$job = $this->jobs->findNextRunnable();
			if ($job === null) {
				return false;
			}
			$this->work($job, $owner, $this->time->getTime() + max(1, $maxSeconds), $stopRequested);
			return true;
		} finally {
			$this->locks->release(LockMapper::ENGINE, $owner);
		}
	}

	private function work(Job $job, string $owner, int $deadline, ?Closure $stopRequested): void {
		$jobId = (int)$job->getId();
		if ($this->userManager->get($job->getUserId()) === null) {
			$this->fail($jobId, 'The user who started this transfer no longer exists');
			return;
		}
		try {
			$userFolder = $this->rootFolder->getUserFolder($job->getUserId());
		} catch (\Throwable $e) {
			$this->fail($jobId, 'Could not open the files of ' . $job->getUserId() . ': ' . $e->getMessage());
			return;
		}

		$ctx = new TransferContext($job, $userFolder, $this->jobs, $this->items, $this->locks, $this->settings, $owner, self::LEASE_TTL, $stopRequested);
		try {
			$this->ops->cleanupInflight($ctx);
			switch ($job->getStatus()) {
				case Job::STATUS_CANCELLING:
					$this->finishCancelled($jobId);
					return;
				case Job::STATUS_QUEUED:
				case Job::STATUS_PLANNING:
					$started = (int)$job->getStartedAt() > 0 ? (int)$job->getStartedAt() : $this->time->getTime();
					if (!$this->jobs->transition($jobId, [Job::STATUS_QUEUED, Job::STATUS_PLANNING], Job::STATUS_PLANNING, ['started_at' => $started, 'error' => null])) {
						return;
					}
					$this->planner->plan($ctx);
					if (!$this->jobs->transition($jobId, [Job::STATUS_PLANNING], Job::STATUS_RUNNING)) {
						// paused or cancelled while planning; the next run handles it
						return;
					}
					// Planning changed the job (totals, single-rename decision): continue with a fresh copy.
					$ctx->flushRecords();
					$ctx = new TransferContext($this->jobs->find($jobId), $userFolder, $this->jobs, $this->items, $this->locks, $this->settings, $owner, self::LEASE_TTL, $stopRequested);
					break;
				case Job::STATUS_RUNNING:
					// Buffered outcomes of a crashed run were lost; recount from the items.
					$this->jobs->setColumns($jobId, $this->items->aggregateFiles($jobId));
					break;
			}
			$this->transferLoop($ctx, $deadline);
		} catch (JobAbortedException $e) {
			if ($e->getReason() === JobAbortedException::CANCEL) {
				$this->finishCancelled($jobId);
			}
			// PAUSE: the job is already paused. STOP / LOCK_LOST: another run continues later.
		} catch (JobFailedException $e) {
			$this->fail($jobId, $e->getMessage());
		} catch (\Throwable $e) {
			$this->logger->error('Bulk transfer job ' . $jobId . ' failed unexpectedly', ['app' => Application::APP_ID, 'exception' => $e]);
			$this->fail($jobId, 'Unexpected error: ' . $e->getMessage());
		} finally {
			$ctx->endFile();
			// Planning and rescans list folders too; do not keep the last one open while idle.
			StorageOps::releaseDirectoryHandle();
			try {
				$ctx->flushRecords();
				// Keep the speed only while the job goes on in the next slice; a paused or
				// finished job must not keep showing its last measurement.
				$status = $this->jobs->getControl($jobId)['status'] ?? null;
				if ($status !== Job::STATUS_RUNNING && $status !== Job::STATUS_PLANNING) {
					$ctx->clearSpeed();
				}
				$ctx->persist();
			} catch (\Throwable $e) {
				// the job may have been deleted meanwhile
				$this->logger->debug('Could not save the final progress of bulk transfer job ' . $jobId, ['app' => Application::APP_ID, 'exception' => $e]);
			}
		}
	}

	private function transferLoop(TransferContext $ctx, int $deadline): void {
		$jobId = $ctx->jobId();
		while (true) {
			// Outcomes are buffered: write them before asking which items are still pending.
			$ctx->flushRecords();
			$items = $this->items->findPending($jobId, self::ITEM_BATCH);
			if ($items === []) {
				$this->complete($ctx);
				return;
			}
			foreach ($items as $item) {
				if ($this->time->getTime() >= $deadline) {
					return;
				}
				$status = $ctx->refreshControl();
				if ($status !== Job::STATUS_RUNNING || $ctx->pauseAfterItem) {
					return;
				}
				try {
					$this->transferer->process($ctx, $item);
					$ctx->consecutiveFailures = 0;
				} catch (JobAbortedException $e) {
					throw $e;
				} catch (ItemException $e) {
					$this->itemFailed($ctx, $item, $e->getMessage(), $e->isRetryable(), $e);
				} catch (LockedException $e) {
					$this->itemFailed($ctx, $item, 'The file is locked by another operation', true, $e);
				} catch (StorageNotAvailableException $e) {
					$this->itemFailed($ctx, $item, 'Storage not available: ' . $e->getMessage(), true, $e);
				} catch (NotPermittedException|ForbiddenException $e) {
					$this->itemFailed($ctx, $item, 'Not permitted: ' . $e->getMessage(), false, $e);
				} catch (\Throwable $e) {
					$this->logger->error('Bulk transfer job ' . $jobId . ': unexpected error on ' . $item->getRelPath(), ['app' => Application::APP_ID, 'exception' => $e]);
					$this->itemFailed($ctx, $item, $e->getMessage(), true, $e);
				} finally {
					StorageOps::releaseDirectoryHandle();
				}
				if ($ctx->failureStreak() >= self::MAX_CONSECUTIVE_FAILURES) {
					$this->jobs->transition($jobId, [Job::STATUS_RUNNING], Job::STATUS_PAUSED, [
						'error' => sprintf('Paused after %d failures in a row. Fix the problem and resume. Last error: %s',
							self::MAX_CONSECUTIVE_FAILURES, (string)$this->lastError),
					]);
					return;
				}
			}
		}
	}

	private function itemFailed(TransferContext $ctx, Item $item, string $message, bool $retryable, \Throwable $e): void {
		$attempts = (int)$item->getAttempts() + 1;
		$final = !$retryable || $attempts >= Item::MAX_ATTEMPTS;
		$ctx->consecutiveFailures++;
		$ctx->forgetFolders();
		$ctx->endFile();
		$this->lastError = $item->getRelPath() . ': ' . $message;
		$ctx->recordItem($item, $final ? Item::STATUS_FAILED : Item::STATUS_PENDING, $attempts, $message);
		$this->logger->warning(sprintf('Bulk transfer job %d: %s: %s%s', $ctx->jobId(), $item->getRelPath(), $message, $final ? '' : ' (will retry)'), [
			'app' => Application::APP_ID,
			'exception' => $e,
		]);
		if (!$final) {
			$this->waitBeforeRetry($ctx, min(30, 5 * $attempts));
		}
	}

	private function waitBeforeRetry(TransferContext $ctx, int $seconds): void {
		for ($i = 0; $i < $seconds; $i++) {
			$ctx->checkpoint();
			sleep(1);
		}
	}

	private function complete(TransferContext $ctx): void {
		$jobId = $ctx->jobId();
		$ctx->flushRecords();
		if ($ctx->job->isMove() && !$ctx->job->getFastRename()) {
			$ctx->startFile($ctx->job->getSourcePath(), 'cleaning', 0);
			$this->removeEmptySourceFolders($ctx);
			$ctx->flushRecords();
		}
		$hasFailures = $this->items->findByStatus($jobId, Item::STATUS_FAILED, 1) !== [];
		$status = $hasFailures ? Job::STATUS_COMPLETED_WITH_ERRORS : Job::STATUS_COMPLETED;
		if ($this->jobs->transition($jobId, [Job::STATUS_RUNNING], $status, $this->finishedColumns())) {
			$this->notifications->jobFinished($this->jobs->find($jobId));
		}
	}

	/**
	 * Deepest folders first; only folders that are really empty are removed.
	 */
	private function removeEmptySourceFolders(TransferContext $ctx): void {
		$dirs = $this->items->findDirs($ctx->jobId());
		usort($dirs, static fn (Item $a, Item $b): int => PathHelper::depth($b->getRelPath()) <=> PathHelper::depth($a->getRelPath()));
		foreach ($dirs as $dir) {
			$ctx->checkpoint();
			try {
				$node = $ctx->userFolder->get($ctx->sourcePathOf($dir->getRelPath()));
			} catch (NotFoundException) {
				continue;
			}
			if (!$node instanceof Folder) {
				continue;
			}
			try {
				$this->ops->removeFolderIfEmpty($ctx, $node);
			} catch (\Throwable $e) {
				$this->logger->warning('Bulk transfer job ' . $ctx->jobId() . ': could not remove source folder ' . $dir->getRelPath(), ['app' => Application::APP_ID, 'exception' => $e]);
			}
		}
	}

	private function finishCancelled(int $jobId): void {
		$this->jobs->transition($jobId, [
			Job::STATUS_CANCELLING, Job::STATUS_RUNNING, Job::STATUS_PLANNING, Job::STATUS_QUEUED, Job::STATUS_PAUSED,
		], Job::STATUS_CANCELLED, $this->finishedColumns());
	}

	private function fail(int $jobId, string $message): void {
		$columns = $this->finishedColumns();
		$columns['error'] = $message;
		if ($this->jobs->transition($jobId, Job::RUNNABLE_STATUSES, Job::STATUS_FAILED, $columns)) {
			$this->notifications->jobFinished($this->jobs->find($jobId));
		}
	}

	/**
	 * @return array<string, int|null>
	 */
	private function finishedColumns(): array {
		return [
			'finished_at' => $this->time->getTime(),
			'current_path' => null,
			'current_action' => null,
			'current_bytes' => 0,
			'current_total' => 0,
			'speed' => 0,
		];
	}
}
