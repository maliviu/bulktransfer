<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Exception;

/**
 * Invalid request (bad path, missing permission...). The message is translated and safe to show to users.
 */
class ValidationException extends \Exception {
}
