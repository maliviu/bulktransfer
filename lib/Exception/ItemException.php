<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Exception;

/**
 * One file or folder could not be processed. Retryable errors are tried again later,
 * up to Item::MAX_ATTEMPTS times.
 */
class ItemException extends \Exception {
	public function __construct(
		string $message,
		private bool $retryable = true,
		?\Throwable $previous = null,
	) {
		parent::__construct($message, 0, $previous);
	}

	public function isRetryable(): bool {
		return $this->retryable;
	}
}
