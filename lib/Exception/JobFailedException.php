<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Exception;

/**
 * The whole job cannot continue (e.g. the source disappeared). The message is shown to the user.
 */
class JobFailedException extends \Exception {
}
