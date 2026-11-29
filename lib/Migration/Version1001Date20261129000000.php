<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Count how often the process working on a job died, so a job that crashes the worker every
 * time (for example by running out of memory) is stopped instead of blocking the queue.
 */
class Version1001Date20261129000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('bulktransfer_jobs');
		if ($table->hasColumn('restarts')) {
			return null;
		}
		$table->addColumn('restarts', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
		return $schema;
	}
}
