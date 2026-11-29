<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Service;

use OCA\BulkTransfer\Db\Item;
use OCA\BulkTransfer\Db\ItemMapper;
use OCA\BulkTransfer\Db\Job;
use OCA\BulkTransfer\Db\JobMapper;
use OCA\BulkTransfer\Exception\AccessDeniedException;
use OCA\BulkTransfer\Exception\ValidationException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IL10N;
use OCP\IUserManager;

/**
 * Creating and controlling jobs (used by the API and the occ commands).
 * The worker only ever reacts to the status set here.
 */
class JobService {
	/** Slowest allowed speed limit (bytes/s). Slower limits would make single reads sleep for minutes. */
	public const MIN_RATE = 100_000;
	/** Queued, running or paused transfers one user may have at a time. */
	public const MAX_ACTIVE_PER_USER = 100;

	public function __construct(
		private JobMapper $jobs,
		private ItemMapper $items,
		private AccessService $access,
		private SettingsService $settings,
		private NotificationService $notifications,
		private IRootFolder $rootFolder,
		private IUserManager $userManager,
		private ITimeFactory $time,
		private IL10N $l,
	) {
	}

	/**
	 * @param string $sourcePath file or folder to transfer, relative to the user's files
	 * @param string $targetFolder folder that will contain the transferred file or folder
	 * @param int|null $rateLimit bytes per second, 0 = unlimited, null = admin default
	 * @param bool|null $verify re-read and compare checksums after copying; null = on for moves
	 * @param bool $checkAccess false for admin tools (occ)
	 * @throws ValidationException|AccessDeniedException
	 */
	public function create(
		string $userId,
		string $sourcePath,
		string $targetFolder,
		string $mode,
		?int $rateLimit = null,
		string $policy = Job::POLICY_UPDATE,
		?bool $verify = null,
		bool $rescanTarget = true,
		bool $checkAccess = true,
	): Job {
		if ($checkAccess && !$this->access->canUse($userId)) {
			throw new AccessDeniedException($this->l->t('You are not allowed to use Bulk Transfer'));
		}
		if ($this->userManager->get($userId) === null) {
			throw new ValidationException($this->l->t('Unknown user “%s”', [$userId]));
		}
		if (!in_array($mode, Job::MODES, true)) {
			throw new ValidationException($this->l->t('Unknown mode “%s”', [$mode]));
		}
		if ($mode === Job::MODE_SCAN) {
			return $this->createReindex($userId, $sourcePath, $checkAccess);
		}
		if (trim($targetFolder) === '') {
			throw new ValidationException($this->l->t('Choose a destination folder'));
		}
		if (!in_array($policy, Job::POLICIES, true)) {
			throw new ValidationException($this->l->t('Unknown conflict policy “%s”', [$policy]));
		}
		if ($rateLimit !== null) {
			$this->validateRate($rateLimit);
		}
		try {
			$source = PathHelper::normalize($sourcePath);
			$target = PathHelper::normalize($targetFolder);
		} catch (\InvalidArgumentException) {
			throw new ValidationException($this->l->t('Invalid path'));
		}
		if ($source === '/') {
			throw new ValidationException($this->l->t('Choose a file or folder to transfer, not your whole Files folder'));
		}

		$userFolder = $this->rootFolder->getUserFolder($userId);
		try {
			$src = $userFolder->get($source);
		} catch (NotFoundException) {
			throw new ValidationException($this->l->t('“%s” does not exist', [$source]));
		}
		try {
			$dst = $userFolder->get($target);
		} catch (NotFoundException) {
			throw new ValidationException($this->l->t('The destination folder “%s” does not exist', [$target]));
		}
		if (!$dst instanceof Folder) {
			throw new ValidationException($this->l->t('The destination “%s” is not a folder', [$target]));
		}
		if (!$src->isReadable()) {
			throw new ValidationException($this->l->t('You are not allowed to read “%s”', [$source]));
		}
		if ($mode === Job::MODE_MOVE && !$src->isDeletable()) {
			throw new ValidationException($this->l->t('Moving “%s” requires permission to delete it, which you do not have. You can copy it instead.', [$source]));
		}
		if (!$dst->isCreatable()) {
			throw new ValidationException($this->l->t('You are not allowed to add files to “%s”', [$target]));
		}
		if ($mode === Job::MODE_MOVE && $src->getInternalPath() === '') {
			// The top folder (or file) of a share, group folder or external storage: Nextcloud would only
			// move the mount point, but moving the contents would delete them for everyone who has access.
			throw new ValidationException($this->l->t('“%s” is shared with you or is a group folder or external storage. Moving it would remove it for everyone; copy it instead, or move the items inside it.', [$source]));
		}
		if (PathHelper::isSameOrInside($target, $source)) {
			throw new ValidationException($this->l->t('The destination cannot be inside the source'));
		}
		if (PathHelper::dirname($source) === $target) {
			throw new ValidationException($this->l->t('“%1$s” is already in “%2$s”', [PathHelper::basename($source), $target]));
		}
		// Different paths can lead to the same files (a folder shared twice, upper/lower case on some
		// storages): compare identities too, not only path names.
		$node = $dst;
		for ($depth = 0; $depth < 1000; $depth++) {
			if (StorageOps::isSameNode($node, $src)) {
				throw new ValidationException($this->l->t('The destination cannot be inside the source'));
			}
			if ($node->getPath() === $userFolder->getPath()) {
				break;
			}
			$node = $node->getParent();
		}
		$name = PathHelper::basename($source);
		if ($dst->nodeExists($name) && StorageOps::isSameNode($dst->get($name), $src)) {
			throw new ValidationException($this->l->t('“%1$s” is already in “%2$s”', [$name, $target]));
		}

		$active = $this->jobs->findJobs($userId, true);
		if ($checkAccess && count($active) >= self::MAX_ACTIVE_PER_USER) {
			throw new ValidationException($this->l->t('You have too many unfinished transfers. Wait for some to finish, or cancel some.'));
		}
		foreach ($active as $other) {
			if ($other->getSourcePath() === $source) {
				throw new ValidationException($this->l->t('A transfer of “%s” is already in progress', [$source]));
			}
		}

		$now = $this->time->getTime();
		$job = new Job();
		$job->setUserId($userId);
		$job->setMode($mode);
		$job->setSourcePath($source);
		$job->setTargetPath($target);
		$job->setStatus(Job::STATUS_QUEUED);
		$job->setConflictPolicy($policy);
		$job->setRateLimit($rateLimit ?? $this->settings->getDefaultRateLimit());
		$job->setVerify(($verify ?? $mode === Job::MODE_MOVE) ? 1 : 0);
		$job->setRescanTarget($rescanTarget ? 1 : 0);
		$job->setSkipTrash($this->settings->getSkipTrash() ? 1 : 0);
		$job->setCreatedAt($now);
		$job->setUpdatedAt($now);
		return $this->jobs->insert($job);
	}

	/**
	 * Re-index a folder (or file): make Nextcloud notice what was added or removed outside it.
	 *
	 * @throws ValidationException
	 */
	private function createReindex(string $userId, string $sourcePath, bool $checkAccess): Job {
		try {
			$source = PathHelper::normalize($sourcePath);
		} catch (\InvalidArgumentException) {
			throw new ValidationException($this->l->t('Invalid path'));
		}
		if ($source === '/') {
			throw new ValidationException($this->l->t('Choose a folder to re-index, not your whole Files folder'));
		}
		try {
			$node = $this->rootFolder->getUserFolder($userId)->get($source);
		} catch (NotFoundException) {
			throw new ValidationException($this->l->t('“%s” does not exist. If Nextcloud does not show it yet, re-index the folder that contains it.', [$source]));
		}
		if (!$node->isReadable()) {
			throw new ValidationException($this->l->t('You are not allowed to read “%s”', [$source]));
		}
		$active = $this->jobs->findJobs($userId, true);
		if ($checkAccess && count($active) >= self::MAX_ACTIVE_PER_USER) {
			throw new ValidationException($this->l->t('You have too many unfinished transfers. Wait for some to finish, or cancel some.'));
		}
		foreach ($active as $other) {
			if ($other->isScan() && $other->getSourcePath() === $source) {
				throw new ValidationException($this->l->t('“%s” is already being re-indexed', [$source]));
			}
		}

		$now = $this->time->getTime();
		$job = new Job();
		$job->setUserId($userId);
		$job->setMode(Job::MODE_SCAN);
		$job->setSourcePath($source);
		$job->setTargetPath($source);
		$job->setStatus(Job::STATUS_QUEUED);
		$job->setConflictPolicy(Job::POLICY_UPDATE);
		$job->setRateLimit(0);
		$job->setVerify(0);
		$job->setRescanTarget(0);
		$job->setSkipTrash(0);
		$job->setCreatedAt($now);
		$job->setUpdatedAt($now);
		return $this->jobs->insert($job);
	}

	/**
	 * @throws DoesNotExistException|AccessDeniedException
	 */
	public function getForUser(string $userId, int $jobId): Job {
		$job = $this->jobs->find($jobId);
		if (!$this->access->canManageJob($userId, $job)) {
			// do not reveal that the job exists
			throw new DoesNotExistException('Job not found');
		}
		return $job;
	}

	/**
	 * @return Job[]
	 */
	public function listForUser(string $userId, bool $everyone, bool $activeOnly): array {
		$owner = ($everyone && $this->access->isAdmin($userId)) ? null : $userId;
		return $this->jobs->findJobs($owner, $activeOnly);
	}

	public function pause(Job $job): Job {
		$this->requireTransition($job, [Job::STATUS_QUEUED, Job::STATUS_PLANNING, Job::STATUS_RUNNING], Job::STATUS_PAUSED);
		return $this->jobs->find((int)$job->getId());
	}

	public function resume(Job $job): Job {
		$planned = $this->items->hasItems((int)$job->getId()) && (int)$job->getFilesTotal() > 0;
		$this->requireTransition($job, [Job::STATUS_PAUSED], $planned ? Job::STATUS_RUNNING : Job::STATUS_QUEUED, ['error' => null, 'restarts' => 0]);
		return $this->jobs->find((int)$job->getId());
	}

	public function cancel(Job $job): Job {
		$id = (int)$job->getId();
		// Not being worked on: cancel right away. Otherwise the worker finishes the cancellation.
		if (!$this->jobs->transition($id, [Job::STATUS_QUEUED, Job::STATUS_PAUSED], Job::STATUS_CANCELLED, [
			'finished_at' => $this->time->getTime(),
			'current_path' => null,
			'current_action' => null,
			'speed' => 0,
		])) {
			$this->requireTransition($job, [Job::STATUS_PLANNING, Job::STATUS_RUNNING], Job::STATUS_CANCELLING);
		}
		return $this->jobs->find($id);
	}

	/**
	 * Try failed files again. Jobs that failed before planning (or were a single rename) start over.
	 */
	public function retry(Job $job): Job {
		$id = (int)$job->getId();
		$from = [Job::STATUS_COMPLETED_WITH_ERRORS, Job::STATUS_FAILED, Job::STATUS_PAUSED];
		if ((int)$job->getFastRename() === 1 || !$this->items->hasItems($id)) {
			$this->requireTransition($job, $from, Job::STATUS_QUEUED, ['error' => null, 'finished_at' => 0, 'restarts' => 0]);
			return $this->jobs->find($id);
		}
		$failedBytes = $this->items->sumFileSizes($id, Item::STATUS_FAILED);
		$this->requireTransition($job, $from, Job::STATUS_RUNNING, [
			'error' => null,
			'finished_at' => 0,
			'restarts' => 0,
			'files_failed' => 0,
			'bytes_done' => max(0, (int)$job->getBytesDone() - $failedBytes),
		]);
		$this->items->resetFailed($id);
		$this->notifications->dismiss($job);
		return $this->jobs->find($id);
	}

	/**
	 * @param int $rateLimit bytes per second, 0 = unlimited (still capped by the admin limit)
	 */
	public function setRateLimit(Job $job, int $rateLimit): Job {
		if ($job->isScan()) {
			throw new ValidationException($this->l->t('Re-indexing has no speed limit'));
		}
		$this->validateRate($rateLimit);
		$this->jobs->setColumns((int)$job->getId(), ['rate_limit' => $rateLimit]);
		return $this->jobs->find((int)$job->getId());
	}

	/**
	 * Remove a finished job and its file list from the history.
	 */
	public function delete(Job $job): void {
		if (!$job->isFinished()) {
			throw new ValidationException($this->l->t('Only finished transfers can be removed; cancel it first'));
		}
		$this->items->deleteByJob((int)$job->getId());
		$this->jobs->deleteById((int)$job->getId());
		$this->notifications->dismiss($job);
	}

	/**
	 * @return Item[]
	 */
	public function listItems(Job $job, int $status, int $limit = 100, int $offset = 0): array {
		return $this->items->findByStatus((int)$job->getId(), $status, min(500, max(1, $limit)), max(0, $offset));
	}

	/**
	 * @throws ValidationException
	 */
	public function validateRate(int $rate): void {
		if ($rate < 0) {
			throw new ValidationException($this->l->t('The speed limit cannot be negative'));
		}
		if ($rate > 0 && $rate < self::MIN_RATE) {
			throw new ValidationException($this->l->t('The speed limit must be 0 (unlimited) or at least 0.1 MB/s'));
		}
	}

	/**
	 * @param string[] $from
	 * @param array<string, int|string|null> $set
	 * @throws ValidationException
	 */
	private function requireTransition(Job $job, array $from, string $to, array $set = []): void {
		if (!$this->jobs->transition((int)$job->getId(), $from, $to, $set)) {
			$current = $this->jobs->getControl((int)$job->getId());
			throw new ValidationException($this->l->t('This transfer cannot be changed while it is %s', [$current['status'] ?? 'removed']));
		}
	}
}
