<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Exception;

/**
 * Stop working on the current job right away (the current file is abandoned and cleaned up).
 */
class JobAbortedException extends \Exception {
	/** The user cancelled the job. */
	public const CANCEL = 'cancel';
	/** The user paused the job while a large file was being copied. */
	public const PAUSE = 'pause';
	/** The worker process is shutting down (SIGTERM) or the slice must end. */
	public const STOP = 'stop';
	/** Another process took over the engine lease (we were stalled too long). */
	public const LOCK_LOST = 'lock_lost';

	public function __construct(
		private string $reason,
	) {
		parent::__construct('Job aborted: ' . $reason);
	}

	public function getReason(): string {
		return $this->reason;
	}
}
