<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Service;

use OCA\BulkTransfer\Db\Item;
use OCA\BulkTransfer\Db\JobMapper;
use OCA\BulkTransfer\Exception\ItemException;
use OCA\Files_Trashbin\Trash\ITrashManager;
use OCP\App\IAppManager;
use OCP\Files\Cache\IScanner;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\InvalidPathException;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\ILockingStorage;
use OCP\Files\Storage\ISharedStorage;
use OCP\Files\Storage\IStorage;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Server;
use Psr\Log\LoggerInterface;

/**
 * File operations at the storage level of Nextcloud's virtual filesystem.
 *
 * Going through the storage (instead of the high-level node API) mirrors what Nextcloud
 * itself does for cross-storage copies: every storage wrapper still applies (permissions,
 * group folder ACLs, quota, encryption, antivirus, access control, collaborative locks),
 * the file cache is updated through the storage's updater exactly like View does, and file
 * locks use the same keys as the rest of Nextcloud. What we avoid is one activity entry and
 * one set of events per file, which would flood the activity stream on large transfers.
 *
 * Data is written to "<name>.ocTransferId<n>.part" next to the destination and renamed into
 * place only after it has been checked, the same naming Nextcloud uses for uploads: the scanner
 * never indexes such files (nobody sees half-written data), permission masks allow them in
 * create-only folders, and server-side encryption derives the right key from the final name.
 */
class StorageOps {
	private bool $trashManagerResolved = false;
	private ?ITrashManager $trashManager = null;

	public function __construct(
		private ILockingProvider $lockingProvider,
		private IFilenameValidator $filenameValidator,
		private IAppManager $appManager,
		private JobMapper $jobs,
		private SettingsService $settings,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Whether two nodes are the same file or folder, possibly reached through different paths
	 * (for example a folder shared twice, or different upper/lower case on a storage that ignores case).
	 */
	public static function isSameNode(Node $a, Node $b): bool {
		$idA = $a->getId();
		if ($idA > 0 && $idA === $b->getId()) {
			return true;
		}
		return $a->getStorage()->getId() === $b->getStorage()->getId()
			&& strcasecmp($a->getInternalPath(), $b->getInternalPath()) === 0;
	}

	/**
	 * Temporary name for a file while it is copied (see the class comment).
	 */
	public static function temporaryName(string $finalName, int $itemId): string {
		$suffix = '.ocTransferId' . $itemId . '.part';
		// Keep within the usual 255-byte name limit; such long names lose the final-name prefix.
		return strlen($finalName) + strlen($suffix) <= 250 ? $finalName . $suffix : '.bulktransfer' . $suffix;
	}

	public function validateName(string $name): void {
		try {
			$this->filenameValidator->validateFilename($name);
		} catch (InvalidPathException $e) {
			throw new ItemException(sprintf('“%s” is not an allowed name: %s', $name, $e->getMessage()), false, $e);
		}
	}

	/**
	 * Make sure a folder exists at the given user path, creating missing parents.
	 */
	public function ensureFolder(TransferContext $ctx, string $path): Folder {
		if ($path === '/' || $path === '') {
			return $ctx->userFolder;
		}
		$cached = $ctx->getCachedFolder($path);
		if ($cached !== null) {
			return $cached;
		}
		try {
			$node = $ctx->userFolder->get($path);
		} catch (NotFoundException) {
			$node = null;
		}
		if ($node instanceof Folder) {
			$ctx->rememberFolder($path, $node);
			return $node;
		}
		if ($node !== null) {
			throw new ItemException(sprintf('Cannot create the folder “%s” because a file with that name exists', $path), false);
		}

		$parent = $this->ensureFolder($ctx, PathHelper::dirname($path));
		$name = PathHelper::basename($path);
		$this->validateName($name);
		$storage = $parent->getStorage();
		$internal = PathHelper::joinInternal($parent->getInternalPath(), $name);
		if (!$storage->is_dir($internal)) {
			if (!$parent->isCreatable()) {
				throw new ItemException(sprintf('No permission to create folders in “%s”', PathHelper::dirname($path)), false);
			}
			if (!$storage->mkdir($internal) && !$storage->is_dir($internal)) {
				throw new ItemException(sprintf('Could not create the folder “%s”', $path));
			}
		}
		$ctx->batchPropagation($storage);
		$storage->getUpdater()->update($internal, time(), 0);
		$folder = $parent->get($name);
		if (!$folder instanceof Folder) {
			throw new ItemException(sprintf('Could not create the folder “%s”', $path));
		}
		$ctx->rememberFolder($path, $folder);
		return $folder;
	}

	/**
	 * Return the node called $name in $parent. If it exists on disk but is missing from the
	 * file cache (left behind outside Nextcloud), index it first so it can be compared.
	 */
	public function findExisting(Folder $parent, string $name): ?Node {
		if ($parent->nodeExists($name)) {
			return $parent->get($name);
		}
		$storage = $parent->getStorage();
		$internal = PathHelper::joinInternal($parent->getInternalPath(), $name);
		if (!$storage->file_exists($internal)) {
			return null;
		}
		$storage->getScanner()->scan($internal, IScanner::SCAN_RECURSIVE);
		try {
			return $parent->get($name);
		} catch (NotFoundException) {
			return null;
		}
	}

	/**
	 * Copy one file into $dstParent under $finalName.
	 *
	 * @param File|null $replace existing file at the destination that may be replaced; it goes to
	 *                           the trash once the new copy has been checked
	 * @return array{size: int, mtime: int} the source size and mtime that were copied
	 * @throws ItemException
	 */
	public function copyFile(TransferContext $ctx, Item $item, File $src, Folder $dstParent, string $finalName, ?File $replace, string $displayPath): array {
		$srcStorage = $src->getStorage();
		$srcInternal = $src->getInternalPath();
		$dstStorage = $dstParent->getStorage();
		$dirInternal = $dstParent->getInternalPath();
		$tmpName = self::temporaryName($finalName, (int)$item->getId());
		$tmpInternal = PathHelper::joinInternal($dirInternal, $tmpName);
		$finalInternal = PathHelper::joinInternal($dirInternal, $finalName);

		$srcSize = $srcStorage->filesize($srcInternal);
		$srcMtime = $srcStorage->filemtime($srcInternal);
		if ($srcSize === false || $srcMtime === false) {
			throw new ItemException('Could not read the source file');
		}
		$srcSize = (int)$srcSize;
		$srcMtime = (int)$srcMtime;

		if ($replace !== null && !$replace->isDeletable()) {
			throw new ItemException('Not replaced: you are not allowed to delete the existing file. Choose “keep both” to copy it next to it.', false);
		}
		// Nextcloud does not apply quota to ".part" files while they are written (uploads check the
		// quota up front instead), so check it here, for every file.
		$free = $dstParent->getFreeSpace();
		$needed = $srcSize - ($replace !== null ? max(0, (int)$replace->getSize()) : 0);
		if ($free >= 0 && $needed > $free) {
			throw new ItemException(sprintf('Not enough free space or quota at the destination (%d bytes needed, %d available)', $needed, (int)$free), false);
		}

		$ctx->startFile($displayPath, 'copying', $srcSize);
		// Remember big files in progress so a crash leaves no large hidden leftovers. Small ones are
		// not worth a database write: the same item reuses the same temporary name when it is retried.
		$trackInflight = $ctx->isBigFile($srcSize);
		if ($trackInflight) {
			$this->jobs->setColumns($ctx->jobId(), ['inflight_path' => $this->userPathOf($ctx, $dstParent, $tmpName)]);
		}
		$srcLocked = false;
		try {
			$this->lock($srcStorage, $srcInternal, ILockingProvider::LOCK_SHARED);
			$srcLocked = true;
			if ($dstStorage->file_exists($tmpInternal)) {
				$dstStorage->unlink($tmpInternal);
			}
			$in = $srcStorage->fopen($srcInternal, 'r');
			if (!is_resource($in)) {
				throw new ItemException('Could not open the source file for reading');
			}
			$out = $dstStorage->fopen($tmpInternal, 'w');
			if (!is_resource($out)) {
				fclose($in);
				throw new ItemException('Could not create the file at the destination');
			}

			$hash = hash_init('xxh128');
			$copied = 0;
			$complete = false;
			$closed = false;
			try {
				$copied = $this->pump($ctx, $in, $out, $hash);
				$complete = true;
			} finally {
				fclose($in);
				$closed = fclose($out);
				if (!$complete) {
					$this->quietUnlink($dstStorage, $tmpInternal);
				}
			}
			if (!$closed) {
				$this->quietUnlink($dstStorage, $tmpInternal);
				throw new ItemException('Finishing the file at the destination failed');
			}
			$digest = hash_final($hash);

			$written = $dstStorage->filesize($tmpInternal);
			if ($copied !== $srcSize || $written === false || (int)$written !== $copied) {
				$this->quietUnlink($dstStorage, $tmpInternal);
				throw new ItemException(sprintf(
					'Size mismatch after copying (source %d bytes, read %d, written %s)',
					$srcSize, $copied, $written === false ? 'unknown' : (string)(int)$written,
				));
			}

			if ($ctx->job->getVerify()) {
				$ctx->setAction('verifying', $copied);
				$check = $this->hashInternal($ctx, $dstStorage, $tmpInternal);
				if ($check !== $digest) {
					$this->quietUnlink($dstStorage, $tmpInternal);
					throw new ItemException('The copy does not match the original (checksum mismatch)');
				}
			}

			$this->finalize($ctx, $dstStorage, $tmpInternal, $finalInternal, $replace, $copied, $srcMtime);
		} catch (LockedException $e) {
			throw new ItemException('The file is locked by another operation; it will be retried', true, $e);
		} finally {
			if ($srcLocked) {
				$this->unlock($srcStorage, $srcInternal, ILockingProvider::LOCK_SHARED);
			}
			if ($trackInflight) {
				$this->jobs->setColumns($ctx->jobId(), ['inflight_path' => null]);
			}
		}

		return ['size' => $srcSize, 'mtime' => $srcMtime];
	}

	/**
	 * Content checksum of a file, read through the rate limiter.
	 */
	public function hashFile(TransferContext $ctx, File $file): string {
		$storage = $file->getStorage();
		$internal = $file->getInternalPath();
		try {
			$this->lock($storage, $internal, ILockingProvider::LOCK_SHARED);
		} catch (LockedException $e) {
			throw new ItemException('The file is locked by another operation; it will be retried', true, $e);
		}
		try {
			return $this->hashInternal($ctx, $storage, $internal);
		} finally {
			$this->unlock($storage, $internal, ILockingProvider::LOCK_SHARED);
		}
	}

	/**
	 * Give an existing destination file the source's modification time.
	 */
	public function setMtime(TransferContext $ctx, File $file, int $mtime): void {
		$storage = $file->getStorage();
		$internal = $file->getInternalPath();
		if ((int)$storage->filemtime($internal) === $mtime) {
			return;
		}
		$ctx->batchPropagation($storage);
		$storage->touch($internal, $mtime);
		$storage->getUpdater()->update($internal, time(), 0);
	}

	/**
	 * Delete the source of a move, after checking that it did not change since it was copied.
	 */
	public function deleteSource(TransferContext $ctx, File $src, int $expectedSize, int $expectedMtime): void {
		$storage = $src->getStorage();
		$internal = $src->getInternalPath();
		try {
			$this->lock($storage, $internal, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException $e) {
			throw new ItemException('The source file is locked; it will be deleted on retry', true, $e);
		}
		try {
			$ctx->batchPropagation($storage);
			$size = $storage->filesize($internal);
			if ($size === false) {
				$storage->getUpdater()->remove($internal);
				return;
			}
			$mtime = $storage->filemtime($internal);
			if ((int)$size !== $expectedSize || (int)$mtime !== $expectedMtime) {
				throw new ItemException('The source file changed during the transfer; it will be transferred again');
			}
			$deleted = $this->withTrashPaused($this->skipTrashFor($ctx, $src), static fn (): bool => $storage->unlink($internal));
			if (!$deleted) {
				throw new ItemException('Could not delete the source file after copying it');
			}
			$storage->getUpdater()->remove($internal);
		} finally {
			$this->unlock($storage, $internal, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/**
	 * Let go of the directory handle PHP keeps for the last opendir() call.
	 *
	 * Nextcloud lists folders (scans, cache updates) with opendir() and never calls closedir(); PHP
	 * then keeps the most recently opened directory open as its default for readdir(). In a web
	 * request that ends quickly, but a long-running worker would hold the last folder it touched
	 * open for as long as it idles, and SMB/CIFS servers refuse to delete a folder that is open.
	 * Opening and explicitly closing another directory replaces and then clears that default.
	 */
	public static function releaseDirectoryHandle(): void {
		$handle = @opendir(__DIR__);
		if (is_resource($handle)) {
			closedir($handle);
		}
	}

	/**
	 * Remove a source folder at the end of a move, only if it is really empty
	 * (nothing on disk and nothing mounted inside it).
	 */
	public function removeFolderIfEmpty(TransferContext $ctx, Folder $folder): bool {
		$storage = $folder->getStorage();
		$internal = $folder->getInternalPath();
		if ($internal === '' || $folder->getDirectoryListing() !== []) {
			return false;
		}
		$handle = $storage->opendir($internal);
		if ($handle === false) {
			return false;
		}
		$empty = true;
		while (($entry = readdir($handle)) !== false) {
			if ($entry !== '.' && $entry !== '..') {
				$empty = false;
				break;
			}
		}
		closedir($handle);
		if (!$empty) {
			return false;
		}
		$ctx->batchPropagation($storage);
		$removed = $this->withTrashPaused($this->skipTrashFor($ctx, $folder), static fn (): bool => $storage->rmdir($internal));
		if ($removed) {
			$storage->getUpdater()->remove($internal);
		}
		return $removed;
	}

	/**
	 * After a crash, remove the half-written ".part" file of the interrupted item.
	 */
	public function cleanupInflight(TransferContext $ctx): void {
		$path = $ctx->job->getInflightPath();
		if ($path === null || $path === '') {
			return;
		}
		try {
			$parent = $ctx->userFolder->get(PathHelper::dirname($path));
			if ($parent instanceof Folder) {
				$internal = PathHelper::joinInternal($parent->getInternalPath(), PathHelper::basename($path));
				$this->quietUnlink($parent->getStorage(), $internal);
			}
		} catch (NotFoundException) {
			// the folder is gone, nothing to clean up
		} catch (\Throwable $e) {
			$this->logger->warning('Could not clean up interrupted transfer file ' . $path, ['app' => 'bulktransfer', 'exception' => $e]);
		}
		$this->jobs->setColumns($ctx->jobId(), ['inflight_path' => null]);
	}

	/**
	 * Delete a moved original without the trash only if the job asked for it, the admin setting
	 * still allows it, and the original is not in a share received from someone else (the owner
	 * keeps a way back).
	 */
	private function skipTrashFor(TransferContext $ctx, Node $node): bool {
		return (bool)$ctx->job->getSkipTrash()
			&& $this->settings->getSkipTrash()
			&& !$node->getStorage()->instanceOfStorage(ISharedStorage::class);
	}

	/**
	 * Whether originals of a move can be deleted without going to the trash on this server.
	 */
	public function canSkipTrash(): bool {
		return $this->getTrashManager() !== null;
	}

	/**
	 * @param resource $in
	 * @param resource|null $out
	 */
	private function pump(TransferContext $ctx, $in, $out, \HashContext $hash): int {
		$total = 0;
		$stalls = 0;
		while (!feof($in)) {
			$ctx->checkpoint();
			$data = fread($in, $ctx->limiter->chunkSize());
			if ($data === false) {
				throw new ItemException('Reading the source failed');
			}
			$length = strlen($data);
			if ($length === 0) {
				if (feof($in)) {
					break;
				}
				if (++$stalls > 3000) {
					throw new ItemException('Reading the source stalled');
				}
				usleep(10000);
				continue;
			}
			$stalls = 0;
			$ctx->limiter->consume($length);
			if ($out !== null) {
				$offset = 0;
				while ($offset < $length) {
					$written = fwrite($out, $offset === 0 ? $data : substr($data, $offset));
					if ($written === false || $written === 0) {
						throw new ItemException('Writing to the destination failed (disk full, quota exceeded or connection lost?)');
					}
					$offset += $written;
				}
			}
			hash_update($hash, $data);
			$total += $length;
			$ctx->addBytes($length);
		}
		return $total;
	}

	private function hashInternal(TransferContext $ctx, IStorage $storage, string $internal): string {
		$in = $storage->fopen($internal, 'r');
		if (!is_resource($in)) {
			throw new ItemException('Could not open a file to compare it');
		}
		$hash = hash_init('xxh128');
		try {
			$this->pump($ctx, $in, null, $hash);
		} finally {
			fclose($in);
		}
		return hash_final($hash);
	}

	/**
	 * Move the checked ".part" file into place and update the file cache.
	 *
	 * @param File|null $replace existing file to replace; it is moved to the trash first
	 * @param int $size size of the new file; passed to the updater as the size difference so parent
	 *                  folder sizes are adjusted by the (batched) propagator instead of being recomputed
	 * @param int $mtime modification time to give the file. It is set after the rename: SMB clients
	 *                   keep the written handle open briefly after fclose() ("deferred close") and the
	 *                   server stamps the current time when that handle really closes, which the
	 *                   rename forces. A time set before the rename would be lost.
	 */
	private function finalize(TransferContext $ctx, IStorage $storage, string $tmpInternal, string $finalInternal, ?File $replace, int $size, int $mtime): void {
		if ($replace !== null && $storage->file_exists($finalInternal)) {
			// Through the node API, so the replaced file goes to the trash (with its versions) and the
			// deletion shows up in the activity stream and audit log, as when a user deletes it.
			try {
				$replace->delete();
			} catch (\Throwable $e) {
				$this->quietUnlink($storage, $tmpInternal);
				throw new ItemException('Could not move the existing file to the trash to replace it: ' . $e->getMessage(), true, $e);
			}
		}
		$this->lock($storage, $finalInternal, ILockingProvider::LOCK_EXCLUSIVE);
		try {
			if ($storage->file_exists($finalInternal)) {
				$this->quietUnlink($storage, $tmpInternal);
				throw new ItemException('A file with this name appeared at the destination during the transfer');
			}
			$ctx->batchPropagation($storage);
			$renamed = $storage->rename($tmpInternal, $finalInternal);
			if (!$renamed) {
				$this->quietUnlink($storage, $tmpInternal);
				throw new ItemException('Could not put the file in place at the destination');
			}
			if (!$storage->touch($finalInternal, $mtime) || (int)$storage->filemtime($finalInternal) !== $mtime) {
				// one more try, e.g. if a storage applied pending metadata late
				$storage->touch($finalInternal, $mtime);
			}
			$storage->getUpdater()->update($finalInternal, time(), $size);
		} finally {
			$this->unlock($storage, $finalInternal, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	private function userPathOf(TransferContext $ctx, Folder $folder, string $name): string {
		$relative = $ctx->userFolder->getRelativePath($folder->getPath()) ?? '/';
		return PathHelper::join($relative, $name);
	}

	/**
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 */
	private function withTrashPaused(bool $pause, callable $operation): mixed {
		$trash = $pause ? $this->getTrashManager() : null;
		if ($trash === null) {
			return $operation();
		}
		$trash->pauseTrash();
		try {
			return $operation();
		} finally {
			$trash->resumeTrash();
		}
	}

	private function getTrashManager(): ?ITrashManager {
		if (!$this->trashManagerResolved) {
			$this->trashManagerResolved = true;
			if ($this->appManager->isEnabledForAnyone('files_trashbin') && interface_exists(ITrashManager::class)) {
				try {
					$this->trashManager = Server::get(ITrashManager::class);
				} catch (\Throwable $e) {
					$this->logger->info('Trash bin manager not available; moved originals will go to the trash', ['app' => 'bulktransfer', 'exception' => $e]);
				}
			}
		}
		return $this->trashManager;
	}

	/**
	 * @throws LockedException
	 */
	private function lock(IStorage $storage, string $internal, int $type): void {
		if ($storage instanceof ILockingStorage) {
			$storage->acquireLock($internal, $type, $this->lockingProvider);
		}
	}

	private function unlock(IStorage $storage, string $internal, int $type): void {
		if ($storage instanceof ILockingStorage) {
			try {
				$storage->releaseLock($internal, $type, $this->lockingProvider);
			} catch (\Throwable $e) {
				$this->logger->debug('Could not release lock on ' . $internal, ['app' => 'bulktransfer', 'exception' => $e]);
			}
		}
	}

	private function quietUnlink(IStorage $storage, string $internal): void {
		try {
			if ($storage->file_exists($internal)) {
				$storage->unlink($internal);
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Could not remove temporary file ' . $internal, ['app' => 'bulktransfer', 'exception' => $e]);
		}
	}
}
