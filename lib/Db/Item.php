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
 * One file or folder of a job. `relPath` is relative to the parent folder of the job's source,
 * so it always starts with the source's own name.
 *
 * @method int getJobId()
 * @method void setJobId(int $jobId)
 * @method string getRelPath()
 * @method void setRelPath(string $relPath)
 * @method int getIsDir()
 * @method void setIsDir(int $isDir)
 * @method int getSize()
 * @method void setSize(int $size)
 * @method int getMtime()
 * @method void setMtime(int $mtime)
 * @method int getStatus()
 * @method void setStatus(int $status)
 * @method int getAttempts()
 * @method void setAttempts(int $attempts)
 * @method string|null getError()
 * @method void setError(?string $error)
 */
class Item extends Entity implements JsonSerializable {
	public const STATUS_PENDING = 0;
	public const STATUS_DONE = 1;
	public const STATUS_SKIPPED = 2;
	public const STATUS_FAILED = 3;

	public const MAX_ATTEMPTS = 3;

	protected $jobId;
	protected $relPath;
	protected $isDir;
	protected $size;
	protected $mtime;
	protected $status;
	protected $attempts;
	protected $error;

	public function __construct() {
		foreach (['jobId', 'isDir', 'size', 'mtime', 'status', 'attempts'] as $field) {
			$this->addType($field, 'integer');
		}
		$this->addType('relPath', 'string');
		$this->addType('error', 'string');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'relPath' => $this->getRelPath(),
			'isDir' => (bool)$this->getIsDir(),
			'size' => (int)$this->getSize(),
			'status' => (int)$this->getStatus(),
			'attempts' => (int)$this->getAttempts(),
			'error' => $this->getError(),
		];
	}
}
