<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<Item>
 */
class ItemMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'bulktransfer_items', Item::class);
	}

	/**
	 * Insert many rows in one transaction.
	 *
	 * @param list<array{relPath: string, isDir: bool, size: int, mtime: int, status?: int, error?: string|null}> $rows
	 */
	public function insertRows(int $jobId, array $rows): void {
		if ($rows === []) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->insert($this->getTableName())
			->values([
				'job_id' => $qb->createParameter('job_id'),
				'rel_path' => $qb->createParameter('rel_path'),
				'is_dir' => $qb->createParameter('is_dir'),
				'size' => $qb->createParameter('size'),
				'mtime' => $qb->createParameter('mtime'),
				'status' => $qb->createParameter('status'),
				'attempts' => $qb->createParameter('attempts'),
				'error' => $qb->createParameter('error'),
			]);
		$this->db->beginTransaction();
		try {
			foreach ($rows as $row) {
				$qb->setParameter('job_id', $jobId, IQueryBuilder::PARAM_INT);
				$qb->setParameter('rel_path', $row['relPath']);
				$qb->setParameter('is_dir', $row['isDir'] ? 1 : 0, IQueryBuilder::PARAM_INT);
				$qb->setParameter('size', max(0, $row['size']), IQueryBuilder::PARAM_INT);
				$qb->setParameter('mtime', max(0, $row['mtime']), IQueryBuilder::PARAM_INT);
				$qb->setParameter('status', $row['status'] ?? Item::STATUS_PENDING, IQueryBuilder::PARAM_INT);
				$qb->setParameter('attempts', 0, IQueryBuilder::PARAM_INT);
				$error = $row['error'] ?? null;
				$qb->setParameter('error', $error, $error === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR);
				$qb->executeStatement();
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/**
	 * Fresh items first, retries afterwards.
	 *
	 * @return Item[]
	 */
	public function findPending(int $jobId, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('job_id', $qb->createNamedParameter($jobId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(Item::STATUS_PENDING, IQueryBuilder::PARAM_INT)))
			->orderBy('attempts', 'ASC')
			->addOrderBy('id', 'ASC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/**
	 * @return Item[]
	 */
	public function findDirs(int $jobId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('job_id', $qb->createNamedParameter($jobId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('is_dir', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * @return Item[]
	 */
	public function findByStatus(int $jobId, int $status, int $limit, int $offset = 0): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('job_id', $qb->createNamedParameter($jobId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($status, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC')
			->setMaxResults($limit)
			->setFirstResult($offset);
		return $this->findEntities($qb);
	}

	public function updateState(int $itemId, int $status, int $attempts, ?string $error): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter($status, IQueryBuilder::PARAM_INT))
			->set('attempts', $qb->createNamedParameter($attempts, IQueryBuilder::PARAM_INT))
			->set('error', $qb->createNamedParameter($error, $error === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * Write many item outcomes in one transaction (one commit instead of one per item).
	 * Items with the same outcome share one UPDATE ... WHERE id IN (...).
	 *
	 * @param list<array{0: int, 1: int, 2: int, 3: ?string}> $states item id, status, attempts, error
	 */
	public function updateStates(array $states): void {
		if ($states === []) {
			return;
		}
		$groups = [];
		foreach ($states as [$id, $status, $attempts, $error]) {
			$key = $status . '|' . $attempts . '|' . ($error ?? "\0");
			$groups[$key] ??= ['status' => $status, 'attempts' => $attempts, 'error' => $error, 'ids' => []];
			$groups[$key]['ids'][] = $id;
		}
		$this->db->beginTransaction();
		try {
			foreach ($groups as $group) {
				foreach (array_chunk($group['ids'], 500) as $ids) {
					$qb = $this->db->getQueryBuilder();
					$qb->update($this->getTableName())
						->set('status', $qb->createNamedParameter($group['status'], IQueryBuilder::PARAM_INT))
						->set('attempts', $qb->createNamedParameter($group['attempts'], IQueryBuilder::PARAM_INT))
						->set('error', $qb->createNamedParameter($group['error'], $group['error'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR))
						->where($qb->expr()->in('id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
					$qb->executeStatement();
				}
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/**
	 * Counters recomputed from the items (files only), used when a job resumes.
	 *
	 * @return array{files_done: int, files_skipped: int, files_failed: int, bytes_done: int}
	 */
	public function aggregateFiles(int $jobId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('status')
			->selectAlias($qb->func()->count('id'), 'cnt')
			->selectAlias($qb->func()->sum('size'), 'bytes')
			->from($this->getTableName())
			->where($qb->expr()->eq('job_id', $qb->createNamedParameter($jobId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('is_dir', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->groupBy('status');
		$result = $qb->executeQuery();
		$totals = ['files_done' => 0, 'files_skipped' => 0, 'files_failed' => 0, 'bytes_done' => 0];
		while ($row = $result->fetch()) {
			$status = (int)$row['status'];
			$column = match ($status) {
				Item::STATUS_DONE => 'files_done',
				Item::STATUS_SKIPPED => 'files_skipped',
				Item::STATUS_FAILED => 'files_failed',
				default => null,
			};
			if ($column !== null) {
				$totals[$column] = (int)$row['cnt'];
				$totals['bytes_done'] += (int)$row['bytes'];
			}
		}
		$result->closeCursor();
		return $totals;
	}

	/**
	 * Put failed items back into the queue. Returns how many were reset.
	 */
	public function resetFailed(int $jobId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter(Item::STATUS_PENDING, IQueryBuilder::PARAM_INT))
			->set('attempts', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->set('error', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->where($qb->expr()->eq('job_id', $qb->createNamedParameter($jobId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(Item::STATUS_FAILED, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement();
	}

	/**
	 * Total size of the files (not folders) of a job in a given status.
	 */
	public function sumFileSizes(int $jobId, int $status): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->sum('size'))
			->from($this->getTableName())
			->where($qb->expr()->eq('job_id', $qb->createNamedParameter($jobId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($status, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('is_dir', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$value = $result->fetchOne();
		$result->closeCursor();
		return (int)$value;
	}

	/**
	 * @return array<int, int> status => number of files (folders not counted)
	 */
	public function countFilesByStatus(int $jobId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('status')
			->selectAlias($qb->func()->count('id'), 'cnt')
			->from($this->getTableName())
			->where($qb->expr()->eq('job_id', $qb->createNamedParameter($jobId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('is_dir', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->groupBy('status');
		$result = $qb->executeQuery();
		$counts = [];
		while ($row = $result->fetch()) {
			$counts[(int)$row['status']] = (int)$row['cnt'];
		}
		$result->closeCursor();
		return $counts;
	}

	/**
	 * Re-index, second pass: folders whose size must be recomputed, deepest (newest) first.
	 *
	 * @return Item[]
	 */
	public function findToResize(int $jobId, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('job_id', $qb->createNamedParameter($jobId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(Item::STATUS_DONE, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('size', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'DESC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/**
	 * Re-index: the size of this folder must be recomputed.
	 *
	 * @param bool $reopen also queue it again for the second pass if it was already sized there
	 *                     (a folder below it changed later, for example when failed folders are retried)
	 */
	public function markForResize(int $itemId, bool $reopen = false): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('size', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)));
		if ($reopen) {
			$qb->set('status', $qb->createNamedParameter(Item::STATUS_DONE, IQueryBuilder::PARAM_INT))
				->andWhere($qb->expr()->in('status', $qb->createNamedParameter([Item::STATUS_DONE, Item::STATUS_SIZED], IQueryBuilder::PARAM_INT_ARRAY)));
		}
		$qb->executeStatement();
	}

	/**
	 * @return array<int, int> status => number of items, folders included
	 */
	public function countByStatus(int $jobId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('status')
			->selectAlias($qb->func()->count('id'), 'cnt')
			->from($this->getTableName())
			->where($qb->expr()->eq('job_id', $qb->createNamedParameter($jobId, IQueryBuilder::PARAM_INT)))
			->groupBy('status');
		$result = $qb->executeQuery();
		$counts = [];
		while ($row = $result->fetch()) {
			$counts[(int)$row['status']] = (int)$row['cnt'];
		}
		$result->closeCursor();
		return $counts;
	}

	public function hasItems(int $jobId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->getTableName())
			->where($qb->expr()->eq('job_id', $qb->createNamedParameter($jobId, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$found = $result->fetchOne() !== false;
		$result->closeCursor();
		return $found;
	}

	public function deleteByJob(int $jobId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('job_id', $qb->createNamedParameter($jobId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function deleteAll(): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName());
		$qb->executeStatement();
	}
}
