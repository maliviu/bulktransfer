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
 * Initial schema.
 *
 * Kept portable across SQLite, MySQL/MariaDB, PostgreSQL and Oracle:
 * identifiers <= 30 chars, no NOT NULL booleans (flags are smallints),
 * long strings are nullable TEXT columns (Oracle stores '' as NULL).
 */
class Version1000Date20261128000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('bulktransfer_jobs')) {
			$table = $schema->createTable('bulktransfer_jobs');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('mode', Types::STRING, ['notnull' => true, 'length' => 8]);
			$table->addColumn('source_path', Types::TEXT, ['notnull' => false]);
			$table->addColumn('target_path', Types::TEXT, ['notnull' => false]);
			$table->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 32]);
			$table->addColumn('conflict_policy', Types::STRING, ['notnull' => true, 'length' => 16]);
			$table->addColumn('rate_limit', Types::BIGINT, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$table->addColumn('verify', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('rescan_target', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
			$table->addColumn('skip_trash', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
			$table->addColumn('fast_rename', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('files_total', Types::BIGINT, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$table->addColumn('files_done', Types::BIGINT, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$table->addColumn('files_skipped', Types::BIGINT, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$table->addColumn('files_failed', Types::BIGINT, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$table->addColumn('bytes_total', Types::BIGINT, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$table->addColumn('bytes_done', Types::BIGINT, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$table->addColumn('current_bytes', Types::BIGINT, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$table->addColumn('current_total', Types::BIGINT, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$table->addColumn('current_path', Types::TEXT, ['notnull' => false]);
			$table->addColumn('current_action', Types::STRING, ['notnull' => false, 'length' => 16]);
			$table->addColumn('speed', Types::BIGINT, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$table->addColumn('inflight_path', Types::TEXT, ['notnull' => false]);
			$table->addColumn('error', Types::TEXT, ['notnull' => false]);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$table->addColumn('started_at', Types::BIGINT, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$table->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$table->addColumn('finished_at', Types::BIGINT, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['status'], 'bt_jobs_status');
			$table->addIndex(['user_id'], 'bt_jobs_user');
		}

		if (!$schema->hasTable('bulktransfer_items')) {
			$table = $schema->createTable('bulktransfer_items');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('job_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$table->addColumn('rel_path', Types::TEXT, ['notnull' => false]);
			$table->addColumn('is_dir', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('size', Types::BIGINT, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$table->addColumn('mtime', Types::BIGINT, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$table->addColumn('status', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('attempts', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('error', Types::TEXT, ['notnull' => false]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['job_id', 'status', 'attempts'], 'bt_items_job_status');
		}

		if (!$schema->hasTable('bulktransfer_locks')) {
			$table = $schema->createTable('bulktransfer_locks');
			$table->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 32]);
			$table->addColumn('owner', Types::STRING, ['notnull' => false, 'length' => 128]);
			$table->addColumn('expires', Types::BIGINT, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$table->setPrimaryKey(['name']);
		}

		return $schema;
	}
}
