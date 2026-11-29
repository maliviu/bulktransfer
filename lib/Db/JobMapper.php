<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * All status changes are conditional UPDATEs ("compare and set") so the web UI and the
 * worker never overwrite each other's decisions.
 *
 * @template-extends QBMapper<Job>
 */
class JobMapper extends QBMapper {
	public function __construct(
		IDBConnection $db,
		private ITimeFactory $time,
	) {
		parent::__construct($db, 'bulktransfer_jobs', Job::class);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function find(int $id): Job {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/**
	 * @param string|null $userId null = all users
	 * @return Job[]
	 */
	public function findJobs(?string $userId, bool $activeOnly, int $limit = 200): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->orderBy('id', 'DESC')
			->setMaxResults($limit);
		if ($userId !== null) {
			$qb->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		}
		if ($activeOnly) {
			$qb->andWhere($qb->expr()->in('status', $qb->createNamedParameter(Job::ACTIVE_STATUSES, IQueryBuilder::PARAM_STR_ARRAY)));
		}
		return $this->findEntities($qb);
	}

	/**
	 * Interrupted work is resumed first, then the oldest queued job starts.
	 */
	public function findNextRunnable(): ?Job {
		$groups = [
			[Job::STATUS_CANCELLING, Job::STATUS_RUNNING, Job::STATUS_PLANNING],
			[Job::STATUS_QUEUED],
		];
		foreach ($groups as $statuses) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')
				->from($this->getTableName())
				->where($qb->expr()->in('status', $qb->createNamedParameter($statuses, IQueryBuilder::PARAM_STR_ARRAY)))
				->orderBy('id', 'ASC')
				->setMaxResults(1);
			$jobs = $this->findEntities($qb);
			if ($jobs !== []) {
				return $jobs[0];
			}
		}
		return null;
	}

	/**
	 * Change the status only if the job is currently in one of $from.
	 *
	 * @param string[] $from
	 * @param array<string, int|string|null> $set extra columns to set
	 */
	public function transition(int $id, array $from, string $to, array $set = []): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter($to))
			->set('updated_at', $qb->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('status', $qb->createNamedParameter($from, IQueryBuilder::PARAM_STR_ARRAY)));
		$this->applySet($qb, $set);
		return $qb->executeStatement() > 0;
	}

	/**
	 * @param array<string, int|string|null> $set
	 */
	public function setColumns(int $id, array $set): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('updated_at', $qb->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$this->applySet($qb, $set);
		$qb->executeStatement();
	}

	public function updateProgress(int $id, int $currentBytes, int $currentTotal, ?string $currentPath, ?string $currentAction, int $speed): void {
		$this->setColumns($id, [
			'current_bytes' => max(0, $currentBytes),
			'current_total' => max(0, $currentTotal),
			'current_path' => $currentPath,
			'current_action' => $currentAction,
			'speed' => max(0, $speed),
		]);
	}

	/**
	 * Atomically add to the counters (safe while the UI reads or the user pauses).
	 */
	public function addCounters(int $id, int $filesDone, int $filesSkipped, int $filesFailed, int $bytesDone): void {
		$this->increment($id, ['files_done' => $filesDone, 'files_skipped' => $filesSkipped, 'files_failed' => $filesFailed, 'bytes_done' => $bytesDone]);
	}

	/** Counter columns that may be incremented. */
	private const COUNTERS = ['files_total', 'files_done', 'files_skipped', 'files_failed', 'bytes_total', 'bytes_done'];

	/**
	 * Atomically add to counter columns.
	 *
	 * @param array<string, int> $deltas column => amount
	 */
	public function increment(int $id, array $deltas): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('updated_at', $qb->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		foreach ($deltas as $column => $delta) {
			if (!in_array($column, self::COUNTERS, true)) {
				throw new \InvalidArgumentException('Not a counter column: ' . $column);
			}
			if ($delta !== 0) {
				$qb->set($column, $qb->createFunction(
					$qb->getColumnName($column) . ' + ' . (string)$qb->createNamedParameter($delta, IQueryBuilder::PARAM_INT)
				));
			}
		}
		$qb->executeStatement();
	}

	/**
	 * Count one more unexpected end of the process working on this job. Returns the new count.
	 */
	public function addRestart(int $id): int {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('restarts', $qb->createFunction($qb->getColumnName('restarts') . ' + 1'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
		return (int)$this->find($id)->getRestarts();
	}

	/**
	 * @return array{status: string, rateLimit: int}|null null when the job was deleted
	 */
	public function getControl(int $id): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('status', 'rate_limit')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			return null;
		}
		return ['status' => (string)$row['status'], 'rateLimit' => (int)$row['rate_limit']];
	}

	public function deleteById(int $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function deleteAll(): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName());
		$qb->executeStatement();
	}

	/**
	 * @param array<string, int|string|null> $set
	 */
	private function applySet(IQueryBuilder $qb, array $set): void {
		foreach ($set as $column => $value) {
			if ($value === null) {
				$qb->set($column, $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL));
			} elseif (is_int($value)) {
				$qb->set($column, $qb->createNamedParameter($value, IQueryBuilder::PARAM_INT));
			} else {
				$qb->set($column, $qb->createNamedParameter($value));
			}
		}
	}
}
