<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Service;

use Closure;
use OCA\BulkTransfer\Db\Item;
use OCA\BulkTransfer\Db\ItemMapper;
use OCA\BulkTransfer\Db\Job;
use OCA\BulkTransfer\Db\JobMapper;
use OCA\BulkTransfer\Db\LockMapper;
use OCA\BulkTransfer\Exception\JobAbortedException;
use OCP\Files\Cache\IPropagator;
use OCP\Files\Folder;
use OCP\Files\Storage\IStorage;

/**
 * Runtime state of one job while the engine works on it: rate limiter, progress reporting,
 * lease renewal and reaction to pause/cancel/stop requests.
 *
 * Database writes are expensive on many servers (every commit waits for the disk), so small
 * per-file bookkeeping is buffered and written about once a second in one transaction:
 * item states, counters, progress, and the folder size/etag propagation of the file cache
 * (through IPropagator batches). Nothing is lost on a crash: unflushed items are still
 * "pending" and are simply processed again, and counters are recomputed from the items
 * when a job resumes.
 */
class TransferContext {
	/** When paused during a file with more than this left, abandon the file instead of finishing it. */
	public const PAUSE_ABORT_THRESHOLD = 1024 * 1024 * 1024;
	/** Files at least this big are reported (and tracked for crash cleanup) immediately. */
	public const BIG_FILE = 64 * 1024 * 1024;
	private const FLUSH_INTERVAL = 1.0;
	private const RENEW_INTERVAL = 10.0;
	private const MAX_BUFFERED_ITEMS = 200;
	private const FOLDER_CACHE_SIZE = 256;

	public readonly RateLimiter $limiter;
	/** Set when the user paused while a (small) file was in progress: stop after it. */
	public bool $pauseAfterItem = false;
	public int $consecutiveFailures = 0;

	private int $currentBytes = 0;
	private int $currentTotal = 0;
	private ?string $currentPath = null;
	private ?string $currentAction = null;
	private float $lastFlush;
	private float $lastRenew;
	private int $bytesSinceFlush = 0;
	private float $speed = 0.0;
	/** @var array<string, Folder> */
	private array $folderCache = [];
	/** @var array<string, IPropagator> storage id => propagator in batch mode */
	private array $propagators = [];
	/** @var list<array{0: int, 1: int, 2: int, 3: ?string}> item id, status, attempts, error */
	private array $bufferedStates = [];
	private int $deltaFilesDone = 0;
	private int $deltaFilesSkipped = 0;
	private int $deltaFilesFailed = 0;
	private int $deltaBytes = 0;
	/** @var array<string, int> other counter columns => amount (re-index jobs) */
	private array $counterDeltas = [];

	public function __construct(
		public readonly Job $job,
		public readonly Folder $userFolder,
		private JobMapper $jobs,
		private ItemMapper $items,
		private LockMapper $locks,
		private SettingsService $settings,
		private string $owner,
		private int $leaseTtl,
		private ?Closure $stopRequested = null,
	) {
		$this->limiter = new RateLimiter($settings->effectiveRate((int)$job->getRateLimit()));
		$this->lastFlush = microtime(true);
		$this->lastRenew = $this->lastFlush;
	}

	public function jobId(): int {
		return (int)$this->job->getId();
	}

	public function sourcePathOf(string $relPath): string {
		return PathHelper::join(PathHelper::dirname($this->job->getSourcePath()), $relPath);
	}

	public function targetPathOf(string $relPath): string {
		return PathHelper::join($this->job->getTargetPath(), $relPath);
	}

	public function isBigFile(int $size): bool {
		return $size >= self::BIG_FILE;
	}

	public function startFile(string $displayPath, string $action, int $total): void {
		$this->currentPath = $displayPath;
		$this->setAction($action, $total);
	}

	public function setAction(string $action, int $total): void {
		$this->currentAction = $action;
		$this->currentTotal = max(0, $total);
		$this->currentBytes = 0;
		if ($this->isBigFile($this->currentTotal)) {
			$this->persist();
		}
	}

	public function endFile(): void {
		$this->currentPath = null;
		$this->currentAction = null;
		$this->currentBytes = 0;
		$this->currentTotal = 0;
	}

	/** The job stopped moving data (paused); report no speed instead of the last measurement. */
	public function clearSpeed(): void {
		$this->speed = 0.0;
	}

	public function addBytes(int $bytes): void {
		$this->currentBytes += $bytes;
		$this->bytesSinceFlush += $bytes;
		$this->checkpoint();
	}

	/**
	 * Remember the outcome of an item; written with the next flush.
	 */
	public function recordItem(Item $item, int $status, int $attempts, ?string $error): void {
		$this->bufferedStates[] = [(int)$item->getId(), $status, $attempts, $error];
		if (!$item->getIsDir() && $status !== Item::STATUS_PENDING) {
			match ($status) {
				Item::STATUS_DONE => $this->deltaFilesDone++,
				Item::STATUS_SKIPPED => $this->deltaFilesSkipped++,
				default => $this->deltaFilesFailed++,
			};
			$this->deltaBytes += (int)$item->getSize();
		}
		if (count($this->bufferedStates) >= self::MAX_BUFFERED_ITEMS) {
			$this->flushRecords();
		}
	}

	/**
	 * Add to counter columns with the next flush (see JobMapper::increment()).
	 *
	 * @param array<string, int> $deltas
	 */
	public function addCounterDeltas(array $deltas): void {
		foreach ($deltas as $column => $delta) {
			$this->counterDeltas[$column] = ($this->counterDeltas[$column] ?? 0) + $delta;
		}
	}

	/**
	 * Put the file cache propagation of this storage into batch mode until the next flush.
	 * Must be called before any cache update on that storage.
	 */
	public function batchPropagation(IStorage $storage): void {
		$id = $storage->getId();
		if (!isset($this->propagators[$id])) {
			$propagator = $storage->getUpdater()->getPropagator();
			$propagator->beginBatch();
			$this->propagators[$id] = $propagator;
		}
	}

	/**
	 * Write buffered item states, counters and folder propagation.
	 */
	public function flushRecords(): void {
		$propagators = $this->propagators;
		$this->propagators = [];
		foreach ($propagators as $propagator) {
			$propagator->commitBatch();
		}
		if ($this->bufferedStates !== []) {
			$states = $this->bufferedStates;
			$this->bufferedStates = [];
			$this->items->updateStates($states);
		}
		if ($this->deltaFilesDone !== 0 || $this->deltaFilesSkipped !== 0 || $this->deltaFilesFailed !== 0 || $this->deltaBytes !== 0) {
			$this->jobs->addCounters($this->jobId(), $this->deltaFilesDone, $this->deltaFilesSkipped, $this->deltaFilesFailed, $this->deltaBytes);
			$this->deltaFilesDone = $this->deltaFilesSkipped = $this->deltaFilesFailed = $this->deltaBytes = 0;
		}
		if ($this->counterDeltas !== []) {
			$deltas = $this->counterDeltas;
			$this->counterDeltas = [];
			$this->jobs->increment($this->jobId(), $deltas);
		}
	}

	/**
	 * Called often (every chunk and between items). Cheap unless a flush or lease renewal is due.
	 *
	 * @throws JobAbortedException
	 */
	public function checkpoint(): void {
		if ($this->stopRequested !== null && ($this->stopRequested)()) {
			throw new JobAbortedException(JobAbortedException::STOP);
		}
		$now = microtime(true);
		if ($now - $this->lastRenew >= self::RENEW_INTERVAL) {
			if (!$this->locks->renew(LockMapper::ENGINE, $this->owner, $this->leaseTtl)) {
				throw new JobAbortedException(JobAbortedException::LOCK_LOST);
			}
			$this->lastRenew = $now;
		}
		if ($now - $this->lastFlush >= self::FLUSH_INTERVAL) {
			$this->measure($now);
			$this->flushRecords();
			$this->persist();
			$this->applyControl(true);
		}
	}

	/**
	 * Between items: re-read status and speed limit. Returns the status.
	 */
	public function refreshControl(): ?string {
		$this->checkpoint();
		return $this->applyControl(false);
	}

	public function failureStreak(): int {
		return $this->consecutiveFailures;
	}

	public function getCachedFolder(string $path): ?Folder {
		return $this->folderCache[$path] ?? null;
	}

	public function rememberFolder(string $path, Folder $folder): void {
		if (count($this->folderCache) >= self::FOLDER_CACHE_SIZE) {
			array_shift($this->folderCache);
		}
		$this->folderCache[$path] = $folder;
	}

	public function forgetFolders(): void {
		$this->folderCache = [];
	}

	public function persist(): void {
		$this->jobs->updateProgress(
			$this->jobId(),
			$this->currentBytes,
			$this->currentTotal,
			$this->currentPath,
			$this->currentAction,
			(int)round($this->speed),
		);
	}

	private function measure(float $now): void {
		$elapsed = $now - $this->lastFlush;
		if ($elapsed <= 0) {
			return;
		}
		$instant = (float)$this->bytesSinceFlush / $elapsed;
		$this->speed = $this->speed <= 0 ? $instant : 0.7 * $this->speed + 0.3 * $instant;
		$this->bytesSinceFlush = 0;
		$this->lastFlush = $now;
	}

	/**
	 * @param bool $midFile true while a file is being transferred (pause may abort it)
	 * @throws JobAbortedException
	 */
	private function applyControl(bool $midFile): ?string {
		$control = $this->jobs->getControl($this->jobId());
		if ($control === null) {
			throw new JobAbortedException(JobAbortedException::CANCEL);
		}
		$this->limiter->setRate($this->settings->effectiveRate($control['rateLimit']));
		$status = $control['status'];
		if ($status === Job::STATUS_CANCELLING || $status === Job::STATUS_CANCELLED) {
			throw new JobAbortedException(JobAbortedException::CANCEL);
		}
		if ($status === Job::STATUS_PAUSED) {
			if ($midFile && $this->currentTotal - $this->currentBytes > self::PAUSE_ABORT_THRESHOLD) {
				throw new JobAbortedException(JobAbortedException::PAUSE);
			}
			$this->pauseAfterItem = true;
		}
		return $status;
	}
}
