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
use OCA\BulkTransfer\Exception\ItemException;
use OCA\BulkTransfer\Exception\JobAbortedException;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Lock\LockedException;

/**
 * Processes one item: decides what to do with conflicts, copies, verifies and (for moves)
 * deletes the original.
 */
class Transferer {
	private const SAME_NODE = 'The source and the destination are the same file, reached through two different paths (for example a folder shared twice). Nothing was changed.';

	public function __construct(
		private StorageOps $ops,
		private ItemMapper $items,
		private JobMapper $jobs,
	) {
	}

	/**
	 * @throws ItemException|JobAbortedException
	 */
	public function process(TransferContext $ctx, Item $item): void {
		$job = $ctx->job;
		$relPath = $item->getRelPath();
		$sourcePath = $ctx->sourcePathOf($relPath);
		$targetPath = $ctx->targetPathOf($relPath);

		try {
			$source = $ctx->userFolder->get($sourcePath);
		} catch (NotFoundException) {
			$this->finish($ctx, $item, Item::STATUS_SKIPPED, 'The source no longer exists');
			return;
		}

		if ($job->getFastRename()) {
			$this->renameWhole($ctx, $item, $source, $targetPath);
			return;
		}

		if ($item->getIsDir()) {
			$ctx->startFile($sourcePath, 'creating', 0);
			$folder = $this->ops->ensureFolder($ctx, $targetPath);
			if (StorageOps::isSameNode($source, $folder)) {
				throw new ItemException(self::SAME_NODE, false);
			}
			$this->finish($ctx, $item, Item::STATUS_DONE, null);
			return;
		}
		if (!$source instanceof File) {
			throw new ItemException('Expected a file but found a folder; plan the transfer again', false);
		}

		$targetParent = $this->ops->ensureFolder($ctx, PathHelper::dirname($targetPath));
		$name = PathHelper::basename($targetPath);
		$this->ops->validateName($name);
		$existing = $this->ops->findExisting($targetParent, $name);

		// Never compare a file with itself: as "identical", a move would delete the only copy.
		if ($existing !== null && StorageOps::isSameNode($source, $existing)) {
			throw new ItemException(self::SAME_NODE, false);
		}

		$replace = null;
		$finalName = $name;
		if ($existing instanceof Folder) {
			throw new ItemException('A folder with the same name exists at the destination', false);
		}
		if ($existing instanceof File) {
			$policy = $job->getConflictPolicy();
			if ($policy === Job::POLICY_SKIP) {
				$this->finish($ctx, $item, Item::STATUS_SKIPPED, 'Already exists at the destination');
				return;
			}
			$sourceMtime = $this->mtimeOf($source);
			if ($this->identical($ctx, $source, $existing, $sourcePath)) {
				$this->ops->setMtime($ctx, $existing, $sourceMtime);
				if ($job->isMove()) {
					$ctx->setAction('deleting', 0);
					$this->ops->deleteSource($ctx, $source, $this->sizeOf($source), $sourceMtime);
				}
				$this->finish($ctx, $item, Item::STATUS_SKIPPED, 'Identical file already at the destination');
				return;
			}
			if ($policy === Job::POLICY_UPDATE) {
				$replace = $existing;
			} else {
				$finalName = PathHelper::uniqueName($name, static fn (string $candidate): bool => $targetParent->nodeExists($candidate));
				$this->ops->validateName($finalName);
			}
		}

		$copied = $this->ops->copyFile($ctx, $item, $source, $targetParent, $finalName, $replace, $sourcePath);
		if ($job->isMove()) {
			$ctx->setAction('deleting', 0);
			$this->ops->deleteSource($ctx, $source, $copied['size'], $copied['mtime']);
		}
		$this->finish($ctx, $item, Item::STATUS_DONE, $finalName !== $name ? 'Saved as “' . $finalName . '”' : null);
	}

	/**
	 * Same storage: move the whole source with a single rename (keeps file IDs, shares and versions).
	 */
	private function renameWhole(TransferContext $ctx, Item $item, Node $source, string $targetPath): void {
		$ctx->startFile($ctx->job->getSourcePath(), 'moving', 0);
		$targetParent = $this->ops->ensureFolder($ctx, PathHelper::dirname($targetPath));
		$name = PathHelper::basename($targetPath);
		if ($targetParent->nodeExists($name)) {
			throw new ItemException('Something with this name appeared at the destination; retry to merge into it', false);
		}
		try {
			$source->move($targetParent->getPath() . '/' . $name);
		} catch (LockedException $e) {
			throw new ItemException('The source is locked by another operation; it will be retried', true, $e);
		} catch (NotPermittedException $e) {
			throw new ItemException('Not permitted to move: ' . $e->getMessage(), false, $e);
		}
		$this->items->updateState((int)$item->getId(), Item::STATUS_DONE, (int)$item->getAttempts(), null);
		$this->jobs->addCounters($ctx->jobId(), 1, 0, 0, (int)$item->getSize());
		$ctx->endFile();
	}

	/**
	 * Same size, and either the same mtime (copies only) or the same content checksum.
	 * Moves always compare content, because the original is deleted afterwards.
	 */
	private function identical(TransferContext $ctx, File $source, File $target, string $displayPath): bool {
		$size = $this->sizeOf($source);
		if ($size !== $this->sizeOf($target)) {
			return false;
		}
		if (!$ctx->job->isMove() && $this->mtimeOf($source) === $this->mtimeOf($target)) {
			return true;
		}
		$ctx->startFile($displayPath, 'comparing', $size * 2);
		return hash_equals($this->ops->hashFile($ctx, $source), $this->ops->hashFile($ctx, $target));
	}

	private function sizeOf(File $file): int {
		$size = $file->getStorage()->filesize($file->getInternalPath());
		if ($size === false) {
			throw new ItemException('Could not read the size of ' . $file->getName());
		}
		return (int)$size;
	}

	private function mtimeOf(File $file): int {
		$mtime = $file->getStorage()->filemtime($file->getInternalPath());
		if ($mtime === false) {
			throw new ItemException('Could not read the modification time of ' . $file->getName());
		}
		return (int)$mtime;
	}

	private function finish(TransferContext $ctx, Item $item, int $status, ?string $message): void {
		$ctx->recordItem($item, $status, (int)$item->getAttempts(), $message);
		$ctx->endFile();
	}
}
