<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Db;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Small database-backed leases. Portable across all supported databases and independent of
 * Nextcloud's background-job reservations (which are only released after 12 hours).
 *
 * - ENGINE: held by whoever is processing transfers right now (worker or cron ticker).
 * - WORKER: heartbeat of the optional dedicated worker, so the cron ticker can stand back.
 */
class LockMapper {
	public const ENGINE = 'engine';
	public const WORKER = 'worker';

	private const TABLE = 'bulktransfer_locks';

	public function __construct(
		private IDBConnection $db,
		private ITimeFactory $time,
	) {
	}

	public function acquire(string $name, string $owner, int $ttl): bool {
		$now = $this->time->getTime();
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('owner', $qb->createNamedParameter($owner))
			->set('expires', $qb->createNamedParameter($now + $ttl, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('name', $qb->createNamedParameter($name)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->lt('expires', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)),
				$qb->expr()->eq('owner', $qb->createNamedParameter($owner)),
			));
		if ($qb->executeStatement() > 0) {
			return true;
		}
		if ($this->isHeldBy($name, $owner)) {
			// MySQL reports 0 changed rows when the values did not change.
			return true;
		}
		$inserted = $this->db->insertIgnoreConflict(self::TABLE, [
			'name' => $name,
			'owner' => $owner,
			'expires' => $now + $ttl,
		]);
		return $inserted > 0;
	}

	/**
	 * Take over a lease from a holder that is known to be gone (its process no longer exists).
	 * Only succeeds if the lease is still held by exactly $deadOwner.
	 */
	public function takeOver(string $name, string $deadOwner, string $owner, int $ttl): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('owner', $qb->createNamedParameter($owner))
			->set('expires', $qb->createNamedParameter($this->time->getTime() + $ttl, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('name', $qb->createNamedParameter($name)))
			->andWhere($qb->expr()->eq('owner', $qb->createNamedParameter($deadOwner)));
		return $qb->executeStatement() > 0;
	}

	/**
	 * Owners look like "worker:<host>:<pid>" or "cron:<host>:<pid>". True when the owner ran on
	 * this host and that process is gone (e.g. killed or crashed), so waiting for the lease to
	 * expire is pointless. If unsure (other host, PID reused, no posix extension), returns false.
	 */
	public static function isDeadLocalOwner(?string $owner): bool {
		if ($owner === null || !function_exists('posix_kill')) {
			return false;
		}
		$parts = explode(':', $owner);
		if (count($parts) !== 3 || $parts[1] !== (string)gethostname() || !ctype_digit($parts[2])) {
			return false;
		}
		$pid = (int)$parts[2];
		if ($pid <= 0 || $pid === getmypid()) {
			return false;
		}
		// Signal 0 only checks existence. EPERM (process exists, other user) counts as alive.
		if (posix_kill($pid, 0)) {
			return false;
		}
		return posix_get_last_error() === 3; // ESRCH: no such process
	}

	public function renew(string $name, string $owner, int $ttl): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('expires', $qb->createNamedParameter($this->time->getTime() + $ttl, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('name', $qb->createNamedParameter($name)))
			->andWhere($qb->expr()->eq('owner', $qb->createNamedParameter($owner)));
		if ($qb->executeStatement() > 0) {
			return true;
		}
		return $this->isHeldBy($name, $owner);
	}

	public function release(string $name, string $owner): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('expires', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('name', $qb->createNamedParameter($name)))
			->andWhere($qb->expr()->eq('owner', $qb->createNamedParameter($owner)));
		$qb->executeStatement();
	}

	/**
	 * @return array{owner: string|null, expires: int}|null
	 */
	public function get(string $name): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('owner', 'expires')
			->from(self::TABLE)
			->where($qb->expr()->eq('name', $qb->createNamedParameter($name)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			return null;
		}
		return ['owner' => $row['owner'] === null ? null : (string)$row['owner'], 'expires' => (int)$row['expires']];
	}

	public function isAlive(string $name): bool {
		$lock = $this->get($name);
		return $lock !== null && $lock['expires'] >= $this->time->getTime();
	}

	/**
	 * True while a dedicated worker (occ bulktransfer:worker) runs. Its heartbeat is only refreshed
	 * between slices, so during a long file the engine lease it holds is what shows it is alive.
	 */
	public function isWorkerActive(): bool {
		if ($this->isAlive(self::WORKER)) {
			return true;
		}
		$engine = $this->get(self::ENGINE);
		return $engine !== null
			&& $engine['expires'] >= $this->time->getTime()
			&& str_starts_with((string)$engine['owner'], 'worker:');
	}

	public function deleteAll(): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE);
		$qb->executeStatement();
	}

	private function isHeldBy(string $name, string $owner): bool {
		$lock = $this->get($name);
		return $lock !== null && $lock['owner'] === $owner && $lock['expires'] >= $this->time->getTime();
	}
}
