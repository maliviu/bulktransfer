<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Exception;

/**
 * The user may not use Bulk Transfer, or may not touch this job.
 */
class AccessDeniedException extends \Exception {
}
