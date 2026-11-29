<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Service;

use OCA\BulkTransfer\AppInfo\Application;
use OCA\BulkTransfer\Db\Item;
use OCA\BulkTransfer\Db\ItemMapper;
use OCA\BulkTransfer\Db\Job;
use OCA\BulkTransfer\Db\JobMapper;
use OCA\BulkTransfer\Exception\JobAbortedException;
use OCA\BulkTransfer\Exception\JobFailedException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Cache\IScanner;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\IStorage;
use OCP\Files\StorageNotAvailableException;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * Re-index jobs: make Nextcloud notice files that were added to (or removed from) a folder
 * outside Nextcloud, for example over FTP or directly on the server.
 *
 * Pass 1 goes through the folders top-down, one folder per item. Each folder gets a shallow scan,
 * so its new files show up right away, and its subfolders are queued. Folders whose contents changed
 * are marked, and their new etag is passed up to the storage's root so sync clients notice. Pass 2 goes
 * bottom-up through the marked folders (and, through them, their parents) and recomputes their sizes from
 * their now correct subfolders. At the end only the size difference of the selected folder is added to
 * the folders above it, the way Nextcloud handles a write: re-reading those folders could turn their
 * size into "unknown" because of unrelated subfolders. Everything goes through Nextcloud's own scanner,
 * one folder at a time, so the job can be paused, cancelled and resumed between folders.
 *
 * Items: one per folder. `size` = 1 while the folder's size must be recomputed, `mtime` = id of the
 * parent folder's item (0 for the selected folder).
 */
class Reindexer {
	private const BATCH = 100;

	/** @var array{0: int, 1: IStorage, 2: string, 3: string}|null job id, storage, internal path and item path of the selected folder */
	private ?array $root = null;

	public function __construct(
		private ItemMapper $items,
		private JobMapper $jobs,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Queue the selected folder, or re-index a selected file right away.
	 *
	 * @return bool true when the job is already done (a single file)
	 * @throws JobFailedException
	 */
	public function start(TransferContext $ctx): bool {
		$jobId = $ctx->jobId();
		$this->items->deleteByJob($jobId);
		$this->jobs->setColumns($jobId, [
			'files_total' => 0, 'files_done' => 0, 'files_skipped' => 0, 'files_failed' => 0,
			'bytes_total' => 0, 'bytes_done' => 0,
		]);
		$path = $ctx->job->getSourcePath();
		try {
			$node = $ctx->userFolder->get($path);
		} catch (NotFoundException) {
			throw new JobFailedException('“' . $path . '” does not exist (any more)');
		}
		if ($node instanceof File) {
			$storage = $node->getStorage();
			$internal = $node->getInternalPath();
			$known = $storage->getCache()->inCache($internal);
			// Rescans the file and passes its size change on to the folders above it.
			$storage->getUpdater()->update($internal);
			$ctx->addCounterDeltas(['bytes_total' => 1, 'bytes_done' => $known ? 0 : 1]);
			return true;
		}
		$entry = $node->getStorage()->getCache()->get($node->getInternalPath());
		$oldSize = $entry instanceof ICacheEntry ? (int)$entry->getSize() : -1;
		$this->jobs->setColumns($jobId, ['rate_limit' => $oldSize >= 0 ? $oldSize + 1 : 0]);
		$this->items->insertRows($jobId, [['relPath' => PathHelper::basename($path), 'isDir' => true, 'size' => 0, 'mtime' => 0]]);
		$ctx->addCounterDeltas(['files_total' => 1]);
		return false;
	}

	/**
	 * Pass 1. Returns true when every folder was indexed, false when the time slice ended or the
	 * job was paused (it continues in a later slice).
	 *
	 * @throws JobAbortedException
	 */
	public function indexFolders(TransferContext $ctx, int $deadline): bool {
		return $this->forEachItem($ctx, $deadline,
			fn (): array => $this->items->findPending($ctx->jobId(), self::BATCH),
			fn (Item $item) => $this->indexFolder($ctx, $item),
		);
	}

	/**
	 * Pass 2. Returns true when all folder sizes are up to date.
	 *
	 * @throws JobAbortedException
	 */
	public function updateSizes(TransferContext $ctx, int $deadline): bool {
		return $this->forEachItem($ctx, $deadline,
			fn (): array => $this->items->findToResize($ctx->jobId(), self::BATCH),
			fn (Item $item) => $this->resizeFolder($ctx, $item),
		);
	}

	/**
	 * Folder counters recomputed from the items (after a crash lost buffered counts). The file
	 * counts cannot be recomputed and stay as they are.
	 *
	 * @return array<string, int>
	 */
	public function recount(int $jobId): array {
		$counts = $this->items->countByStatus($jobId);
		return [
			'files_total' => array_sum($counts),
			'files_done' => ($counts[Item::STATUS_DONE] ?? 0) + ($counts[Item::STATUS_SIZED] ?? 0),
			'files_failed' => $counts[Item::STATUS_FAILED] ?? 0,
		];
	}

	/**
	 * @param callable(): Item[] $next
	 * @param callable(Item): void $process
	 * @throws JobAbortedException
	 */
	private function forEachItem(TransferContext $ctx, int $deadline, callable $next, callable $process): bool {
		while (true) {
			// Item states are buffered: write them before asking which items are left.
			$ctx->flushRecords();
			$items = $next();
			if ($items === []) {
				return true;
			}
			foreach ($items as $item) {
				if ($this->time->getTime() >= $deadline) {
					return false;
				}
				$status = $ctx->refreshControl();
				if ($status !== Job::STATUS_RUNNING || $ctx->pauseAfterItem) {
					return false;
				}
				try {
					$process($item);
				} catch (JobAbortedException $e) {
					throw $e;
				} catch (NotFoundException) {
					$ctx->recordItem($item, Item::STATUS_SKIPPED, (int)$item->getAttempts(), 'The folder no longer exists');
				} catch (\Throwable $e) {
					$this->folderFailed($ctx, $item, $e);
				} finally {
					$ctx->endFile();
					StorageOps::releaseDirectoryHandle();
				}
			}
		}
	}

	/**
	 * Storage and internal path of an item's folder. Folders are queued only from the cache of the
	 * selected folder's storage, so they all live on that storage. Working on the storage directly
	 * (instead of through the node API, which scans unknown folders on access) keeps the counts right.
	 *
	 * @return array{0: IStorage, 1: string}
	 * @throws NotFoundException
	 */
	private function locate(TransferContext $ctx, Item $item): array {
		if ($this->root === null || $this->root[0] !== $ctx->jobId()) {
			$folder = $ctx->userFolder->get($ctx->job->getSourcePath());
			if (!$folder instanceof Folder) {
				throw new NotFoundException($ctx->job->getSourcePath());
			}
			$this->root = [$ctx->jobId(), $folder->getStorage(), $folder->getInternalPath(), PathHelper::basename($ctx->job->getSourcePath())];
		}
		[, $storage, $rootInternal, $rootRel] = $this->root;
		$rest = substr($item->getRelPath(), strlen($rootRel));
		return [$storage, PathHelper::joinInternal($rootInternal, $rest)];
	}

	/**
	 * @throws NotFoundException
	 */
	private function indexFolder(TransferContext $ctx, Item $item): void {
		$ctx->startFile($ctx->sourcePathOf($item->getRelPath()), 'indexing', 0);
		[$storage, $internal] = $this->locate($ctx, $item);
		if (!$storage->is_dir($internal)) {
			// gone, or replaced by a file: the parent's scan takes care of the index
			throw new NotFoundException($internal);
		}
		$cache = $storage->getCache();

		$before = $cache->get($internal);
		$childrenBefore = $before instanceof ICacheEntry ? count($cache->getFolderContentsById($before->getId())) : 0;
		$storage->getScanner()->scan($internal, IScanner::SCAN_SHALLOW, IScanner::REUSE_ETAG | IScanner::REUSE_SIZE);
		$after = $cache->get($internal);
		if (!$after instanceof ICacheEntry) {
			throw new NotFoundException($internal);
		}

		// Storages mounted inside this folder (shares, external storages) have their own cache,
		// so they are not among these children and are not entered.
		$children = $cache->getFolderContentsById($after->getId());
		$rows = [];
		$files = 0;
		foreach ($children as $child) {
			if ($child->getMimeType() === ICacheEntry::DIRECTORY_MIMETYPE) {
				$rows[] = ['relPath' => $item->getRelPath() . '/' . $child->getName(), 'isDir' => true, 'size' => 0, 'mtime' => (int)$item->getId()];
			} else {
				$files++;
			}
		}
		// Queue the subfolders before this folder is recorded as done, so a crash cannot lose them.
		$this->items->insertRows($ctx->jobId(), $rows);

		$changed = !$before instanceof ICacheEntry
			|| count($children) !== $childrenBefore
			|| $before->getSize() !== $after->getSize()
			|| $before->getEtag() !== $after->getEtag();
		if ($changed) {
			$this->items->markForResize((int)$item->getId());
			// new etags for the folders above, so sync clients look again (sizes follow in pass 2)
			$ctx->batchPropagation($storage);
			$storage->getPropagator()->propagateChange($internal, $this->time->getTime(), 0);
		}
		$ctx->addCounterDeltas([
			'files_total' => count($rows),
			'files_done' => 1,
			'bytes_total' => $files,
			'bytes_done' => max(0, count($children) - $childrenBefore),
		]);
		$ctx->recordItem($item, Item::STATUS_DONE, (int)$item->getAttempts(), null);
	}

	/**
	 * Recompute one folder's size from its children (its subfolders are done by now: they come later
	 * in pass 1, so they have higher item ids and are handled first here), then queue its parent.
	 *
	 * @throws NotFoundException
	 */
	private function resizeFolder(TransferContext $ctx, Item $item): void {
		$ctx->startFile($ctx->sourcePathOf($item->getRelPath()), 'sizing', 0);
		$parentItem = (int)$item->getMtime();
		[$storage, $internal] = $this->locate($ctx, $item);
		if ($storage->is_dir($internal)) {
			$storage->getScanner()->scan($internal, IScanner::SCAN_SHALLOW, IScanner::REUSE_ETAG | IScanner::REUSE_SIZE);
			if ($parentItem === 0) {
				$this->propagateSize($ctx, $storage, $internal);
			}
		}
		if ($parentItem > 0) {
			$this->items->markForResize($parentItem, true);
		}
		$ctx->recordItem($item, Item::STATUS_SIZED, (int)$item->getAttempts(), null);
	}

	/**
	 * Add the selected folder's size change to the folders above it, up to the storage's root (whose
	 * size quotas use).
	 */
	private function propagateSize(TransferContext $ctx, IStorage $storage, string $internal): void {
		$stored = (int)$this->jobs->find($ctx->jobId())->getRateLimit();
		$entry = $storage->getCache()->get($internal);
		$newSize = $entry instanceof ICacheEntry ? (int)$entry->getSize() : -1;
		if ($stored === 0 || $newSize < 0) {
			return; // a size was unknown: nothing reliable to add
		}
		$difference = $newSize - ($stored - 1);
		if ($difference !== 0) {
			$ctx->batchPropagation($storage);
			$storage->getPropagator()->propagateChange($internal, $this->time->getTime(), $difference);
		}
	}

	private function folderFailed(TransferContext $ctx, Item $item, \Throwable $e): void {
		// Retried like files: locks and unavailable storages are usually temporary.
		$attempts = (int)$item->getAttempts() + 1;
		$final = $attempts >= Item::MAX_ATTEMPTS;
		$message = match (true) {
			$e instanceof LockedException => 'The folder is locked by another operation',
			$e instanceof StorageNotAvailableException => 'The storage is not available',
			default => 'Could not read the folder; the details are in the Nextcloud log',
		};
		$ctx->recordItem($item, $final ? Item::STATUS_FAILED : Item::STATUS_PENDING, $attempts, $message);
		if ($final) {
			$ctx->addCounterDeltas(['files_failed' => 1]);
		}
		$this->logger->warning(sprintf('Bulk transfer re-index job %d: %s: %s%s', $ctx->jobId(), $item->getRelPath(), $message, $final ? '' : ' (will retry)'), [
			'app' => Application::APP_ID,
			'exception' => $e,
		]);
	}
}
