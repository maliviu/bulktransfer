<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Service;

use OCA\BulkTransfer\Db\Item;
use OCA\BulkTransfer\Db\ItemMapper;
use OCA\BulkTransfer\Db\JobMapper;
use OCA\BulkTransfer\Exception\ItemException;
use OCA\BulkTransfer\Exception\JobFailedException;
use OCP\Files\Cache\IScanner;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\IL10N;
use OCP\Util;

/**
 * Builds the list of items of a job: rescans the destination (optional), checks free space and
 * walks the source tree. Planning always starts from scratch, so an interrupted planning run
 * is simply repeated.
 */
class Planner {
	private const BATCH = 500;

	public function __construct(
		private ItemMapper $items,
		private JobMapper $jobs,
		private StorageOps $ops,
		private IL10N $l,
	) {
	}

	/**
	 * @throws JobFailedException
	 */
	public function plan(TransferContext $ctx): void {
		$job = $ctx->job;
		$jobId = $ctx->jobId();

		try {
			$source = $ctx->userFolder->get($job->getSourcePath());
		} catch (NotFoundException) {
			throw new JobFailedException($this->l->t('The source “%s” no longer exists', [$job->getSourcePath()]));
		}
		try {
			$target = $ctx->userFolder->get($job->getTargetPath());
		} catch (NotFoundException) {
			$target = null;
		}
		if (!$target instanceof Folder) {
			throw new JobFailedException($this->l->t('The destination folder “%s” no longer exists', [$job->getTargetPath()]));
		}

		$name = $source->getName();
		$this->items->deleteByJob($jobId);
		$ctx->startFile($job->getSourcePath(), 'planning', 0);

		// Same storage and nothing in the way: a move is a plain rename, no copying needed.
		if ($job->isMove() && !$target->nodeExists($name) && $this->sameMount($source, $target)) {
			$this->items->insertRows($jobId, [[
				'relPath' => $name,
				'isDir' => $source instanceof Folder,
				'size' => (int)$source->getSize(),
				'mtime' => (int)$source->getMTime(),
			]]);
			$this->jobs->setColumns($jobId, $this->totals(1, (int)$source->getSize(), 0, true));
			return;
		}

		if ($job->getRescanTarget()) {
			$ctx->setAction('rescanning', 0);
			$this->rescanDestination($target, $name);
			$ctx->setAction('planning', 0);
		}

		$needed = (int)$source->getSize();
		$free = $target->getFreeSpace();
		if ($free >= 0 && $free < $needed) {
			throw new JobFailedException($this->l->t('Not enough free space at the destination: %1$s needed, %2$s available', [
				Util::humanFileSize($needed),
				Util::humanFileSize((int)$free),
			]));
		}

		if ($source instanceof File) {
			$this->items->insertRows($jobId, [[
				'relPath' => $name,
				'isDir' => false,
				'size' => (int)$source->getSize(),
				'mtime' => (int)$source->getMTime(),
			]]);
			$this->jobs->setColumns($jobId, $this->totals(1, (int)$source->getSize(), 0, false));
			return;
		}
		if (!$source instanceof Folder) {
			throw new JobFailedException($this->l->t('The source “%s” cannot be transferred', [$job->getSourcePath()]));
		}

		// Create the top folder through the regular node API so the activity stream shows one entry for it.
		if (!$target->nodeExists($name)) {
			try {
				$this->ops->validateName($name);
				$target->newFolder($name);
			} catch (ItemException $e) {
				throw new JobFailedException($e->getMessage());
			} catch (\Throwable $e) {
				throw new JobFailedException($this->l->t('Could not create “%s” at the destination: %s', [$name, $e->getMessage()]));
			}
		}

		$rootMount = $source->getMountPoint()->getMountPoint();
		$rows = [['relPath' => $name, 'isDir' => true, 'size' => 0, 'mtime' => (int)$source->getMTime()]];
		$files = 0;
		$bytes = 0;
		$skipped = 0;
		/** @var list<array{Folder, string}> $stack */
		$stack = [[$source, $name]];
		$isMove = $ctx->job->isMove();
		while ($stack !== []) {
			[$folder, $relPath] = array_pop($stack);
			$seen = [];
			foreach ($folder->getDirectoryListing() as $child) {
				$childPath = $relPath . '/' . $child->getName();
				$isDir = $child instanceof Folder;
				$lower = mb_strtolower($child->getName(), 'UTF-8');
				$caseTwin = $isMove && isset($seen[$lower]);
				$seen[$lower] = true;
				if ($caseTwin) {
					// Storages that ignore upper/lower case (SMB, macOS, Windows) would make the two
					// overwrite each other at the destination, and a move then deletes both originals.
					$rows[] = [
						'relPath' => $childPath,
						'isDir' => $isDir,
						'size' => 0,
						'mtime' => 0,
						'status' => Item::STATUS_SKIPPED,
						'error' => 'Not moved: another item in the same folder has the same name apart from upper/lower case. Move it separately.',
					];
					if (!$isDir) {
						$skipped++;
					}
				} elseif ($child->getMountPoint()->getMountPoint() !== $rootMount) {
					$rows[] = [
						'relPath' => $childPath,
						'isDir' => $isDir,
						'size' => 0,
						'mtime' => 0,
						'status' => Item::STATUS_SKIPPED,
						'error' => 'Skipped: a share or external storage mounted inside the source is not transferred',
					];
					if (!$isDir) {
						$skipped++;
					}
				} elseif ($isDir) {
					$rows[] = ['relPath' => $childPath, 'isDir' => true, 'size' => 0, 'mtime' => (int)$child->getMTime()];
					$stack[] = [$child, $childPath];
				} else {
					$size = (int)$child->getSize();
					$rows[] = ['relPath' => $childPath, 'isDir' => false, 'size' => $size, 'mtime' => (int)$child->getMTime()];
					$files++;
					$bytes += $size;
				}
				if (count($rows) >= self::BATCH) {
					$this->items->insertRows($jobId, $rows);
					$rows = [];
					$ctx->checkpoint();
				}
			}
		}
		$this->items->insertRows($jobId, $rows);
		$this->jobs->setColumns($jobId, $this->totals($files + $skipped, $bytes, $skipped, false));
	}

	/**
	 * Index files that exist at the destination but are unknown to Nextcloud (for example left
	 * behind by an interrupted copy), so they can be compared instead of being overwritten blindly.
	 */
	private function rescanDestination(Folder $target, string $name): void {
		$storage = $target->getStorage();
		$internal = PathHelper::joinInternal($target->getInternalPath(), $name);
		if ($storage->file_exists($internal)) {
			$storage->getScanner()->scan($internal, IScanner::SCAN_RECURSIVE);
		}
	}

	private function sameMount(Node $source, Folder $target): bool {
		return $source->getMountPoint()->getMountPoint() === $target->getMountPoint()->getMountPoint();
	}

	/**
	 * @return array<string, int>
	 */
	private function totals(int $files, int $bytes, int $skipped, bool $fastRename): array {
		return [
			'fast_rename' => $fastRename ? 1 : 0,
			'files_total' => $files,
			'bytes_total' => $bytes,
			'files_done' => 0,
			'files_skipped' => $skipped,
			'files_failed' => 0,
			'bytes_done' => 0,
		];
	}
}
