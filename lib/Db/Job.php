<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method string getMode()
 * @method void setMode(string $mode)
 * @method string getSourcePath()
 * @method void setSourcePath(string $sourcePath)
 * @method string getTargetPath()
 * @method void setTargetPath(string $targetPath)
 * @method string getStatus()
 * @method void setStatus(string $status)
 * @method string getConflictPolicy()
 * @method void setConflictPolicy(string $conflictPolicy)
 * @method int getRateLimit()
 * @method void setRateLimit(int $rateLimit)
 * @method int getVerify()
 * @method void setVerify(int $verify)
 * @method int getRescanTarget()
 * @method void setRescanTarget(int $rescanTarget)
 * @method int getSkipTrash()
 * @method void setSkipTrash(int $skipTrash)
 * @method int getFastRename()
 * @method void setFastRename(int $fastRename)
 * @method int getFilesTotal()
 * @method void setFilesTotal(int $filesTotal)
 * @method int getFilesDone()
 * @method void setFilesDone(int $filesDone)
 * @method int getFilesSkipped()
 * @method void setFilesSkipped(int $filesSkipped)
 * @method int getFilesFailed()
 * @method void setFilesFailed(int $filesFailed)
 * @method int getBytesTotal()
 * @method void setBytesTotal(int $bytesTotal)
 * @method int getBytesDone()
 * @method void setBytesDone(int $bytesDone)
 * @method int getCurrentBytes()
 * @method void setCurrentBytes(int $currentBytes)
 * @method int getCurrentTotal()
 * @method void setCurrentTotal(int $currentTotal)
 * @method string|null getCurrentPath()
 * @method void setCurrentPath(?string $currentPath)
 * @method string|null getCurrentAction()
 * @method void setCurrentAction(?string $currentAction)
 * @method int getSpeed()
 * @method void setSpeed(int $speed)
 * @method string|null getInflightPath()
 * @method void setInflightPath(?string $inflightPath)
 * @method string|null getError()
 * @method void setError(?string $error)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getStartedAt()
 * @method void setStartedAt(int $startedAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 * @method int getFinishedAt()
 * @method void setFinishedAt(int $finishedAt)
 * @method int getRestarts()
 * @method void setRestarts(int $restarts)
 */
class Job extends Entity implements JsonSerializable {
	public const MODE_COPY = 'copy';
	public const MODE_MOVE = 'move';
	/**
	 * Re-index: make Nextcloud notice files added to a folder outside it (FTP, directly on the
	 * server). Counter columns mean: files_total / files_done / files_failed = folders found /
	 * indexed / failed, bytes_total = files found, bytes_done = new entries. rate_limit holds the
	 * size the folder had in the index before re-indexing, plus one (0 = unknown).
	 */
	public const MODE_SCAN = 'scan';
	public const MODES = [self::MODE_COPY, self::MODE_MOVE, self::MODE_SCAN];

	public const STATUS_QUEUED = 'queued';
	public const STATUS_PLANNING = 'planning';
	public const STATUS_RUNNING = 'running';
	public const STATUS_PAUSED = 'paused';
	public const STATUS_CANCELLING = 'cancelling';
	public const STATUS_COMPLETED = 'completed';
	public const STATUS_COMPLETED_WITH_ERRORS = 'completed_with_errors';
	public const STATUS_FAILED = 'failed';
	public const STATUS_CANCELLED = 'cancelled';

	/** Statuses the engine works on. */
	public const RUNNABLE_STATUSES = [self::STATUS_QUEUED, self::STATUS_PLANNING, self::STATUS_RUNNING, self::STATUS_CANCELLING];
	/** Statuses that still need attention (shown as active). */
	public const ACTIVE_STATUSES = [self::STATUS_QUEUED, self::STATUS_PLANNING, self::STATUS_RUNNING, self::STATUS_PAUSED, self::STATUS_CANCELLING];
	public const FINISHED_STATUSES = [self::STATUS_COMPLETED, self::STATUS_COMPLETED_WITH_ERRORS, self::STATUS_FAILED, self::STATUS_CANCELLED];

	/** Skip identical files, replace different ones (like rsync). */
	public const POLICY_UPDATE = 'update';
	/** Skip identical files, keep both when different ("name (2).ext"). */
	public const POLICY_KEEP_BOTH = 'keep_both';
	/** Never touch files that already exist at the destination. */
	public const POLICY_SKIP = 'skip';
	public const POLICIES = [self::POLICY_UPDATE, self::POLICY_KEEP_BOTH, self::POLICY_SKIP];

	protected $userId;
	protected $mode;
	protected $sourcePath;
	protected $targetPath;
	protected $status;
	protected $conflictPolicy;
	protected $rateLimit;
	protected $verify;
	protected $rescanTarget;
	protected $skipTrash;
	protected $fastRename;
	protected $filesTotal;
	protected $filesDone;
	protected $filesSkipped;
	protected $filesFailed;
	protected $bytesTotal;
	protected $bytesDone;
	protected $currentBytes;
	protected $currentTotal;
	protected $currentPath;
	protected $currentAction;
	protected $speed;
	protected $inflightPath;
	protected $error;
	protected $createdAt;
	protected $startedAt;
	protected $updatedAt;
	protected $finishedAt;
	protected $restarts;

	public function __construct() {
		foreach ([
			'rateLimit', 'verify', 'rescanTarget', 'skipTrash', 'fastRename',
			'filesTotal', 'filesDone', 'filesSkipped', 'filesFailed',
			'bytesTotal', 'bytesDone', 'currentBytes', 'currentTotal', 'speed',
			'createdAt', 'startedAt', 'updatedAt', 'finishedAt', 'restarts',
		] as $field) {
			$this->addType($field, 'integer');
		}
		foreach (['userId', 'mode', 'sourcePath', 'targetPath', 'status', 'conflictPolicy', 'currentPath', 'currentAction', 'inflightPath', 'error'] as $field) {
			$this->addType($field, 'string');
		}
	}

	public function isMove(): bool {
		return $this->getMode() === self::MODE_MOVE;
	}

	public function isScan(): bool {
		return $this->getMode() === self::MODE_SCAN;
	}

	public function isFinished(): bool {
		return in_array($this->getStatus(), self::FINISHED_STATUSES, true);
	}

	/**
	 * Bytes to show as done in progress bars: finished files plus the part of the current file
	 * that is copied. A file whose copy is being checked counts as copied, so the bar does not
	 * jump back while a big file is read a second time.
	 */
	public function progressBytes(): int {
		$done = (int)$this->getBytesDone();
		$done += match ($this->getCurrentAction()) {
			'copying' => (int)$this->getCurrentBytes(),
			'verifying' => (int)$this->getCurrentTotal(),
			default => 0,
		};
		return min($done, max((int)$this->getBytesTotal(), (int)$this->getBytesDone()));
	}

	public function jsonSerialize(): array {
		$data = [
			'id' => $this->getId(),
			'userId' => $this->getUserId(),
			'mode' => $this->getMode(),
			'sourcePath' => $this->getSourcePath(),
			'targetPath' => $this->getTargetPath(),
			'status' => $this->getStatus(),
			'conflictPolicy' => $this->getConflictPolicy(),
			'rateLimit' => (int)$this->getRateLimit(),
			'verify' => (bool)$this->getVerify(),
			'rescanTarget' => (bool)$this->getRescanTarget(),
			'skipTrash' => (bool)$this->getSkipTrash(),
			'filesTotal' => (int)$this->getFilesTotal(),
			'filesDone' => (int)$this->getFilesDone(),
			'filesSkipped' => (int)$this->getFilesSkipped(),
			'filesFailed' => (int)$this->getFilesFailed(),
			'bytesTotal' => (int)$this->getBytesTotal(),
			'bytesDone' => (int)$this->getBytesDone(),
			'progressBytes' => $this->progressBytes(),
			'currentBytes' => (int)$this->getCurrentBytes(),
			'currentTotal' => (int)$this->getCurrentTotal(),
			'currentPath' => $this->getCurrentPath(),
			'currentAction' => $this->getCurrentAction(),
			'speed' => (int)$this->getSpeed(),
			'error' => $this->getError(),
			'createdAt' => (int)$this->getCreatedAt(),
			'startedAt' => (int)$this->getStartedAt(),
			'updatedAt' => (int)$this->getUpdatedAt(),
			'finishedAt' => (int)$this->getFinishedAt(),
		];
		if ($this->isScan()) {
			$data['foldersTotal'] = (int)$this->getFilesTotal();
			$data['foldersDone'] = (int)$this->getFilesDone();
			$data['foldersFailed'] = (int)$this->getFilesFailed();
			$data['filesFound'] = (int)$this->getBytesTotal();
			$data['newEntries'] = (int)$this->getBytesDone();
		}
		return $data;
	}
}
