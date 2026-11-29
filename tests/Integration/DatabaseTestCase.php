<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Tests\Integration;

use OCA\BulkTransfer\Db\ItemMapper;
use OCA\BulkTransfer\Db\Job;
use OCA\BulkTransfer\Db\JobMapper;
use OCA\BulkTransfer\Db\LockMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Runs the mappers against the real database of the test instance (SQLite, MySQL/MariaDB,
 * PostgreSQL or Oracle), with a clock the tests control.
 */
abstract class DatabaseTestCase extends TestCase {
	protected IDBConnection $db;
	protected JobMapper $jobs;
	protected ItemMapper $items;
	protected LockMapper $locks;
	protected int $now = 1_800_000_000;

	protected function setUp(): void {
		parent::setUp();
		$this->db = Server::get(IDBConnection::class);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$this->jobs = new JobMapper($this->db, $time);
		$this->items = new ItemMapper($this->db);
		$this->locks = new LockMapper($this->db, $time);
		$this->items->deleteAll();
		$this->jobs->deleteAll();
		$this->locks->deleteAll();
	}

	protected function tearDown(): void {
		$this->items->deleteAll();
		$this->jobs->deleteAll();
		$this->locks->deleteAll();
		parent::tearDown();
	}

	/**
	 * Same fields as JobService::create(); everything else comes from the column defaults.
	 */
	protected function newJob(string $status = Job::STATUS_QUEUED, string $user = 'alice', string $source = '/Photos/2025'): Job {
		$job = new Job();
		$job->setUserId($user);
		$job->setMode(Job::MODE_COPY);
		$job->setSourcePath($source);
		$job->setTargetPath('/Archive');
		$job->setStatus($status);
		$job->setConflictPolicy(Job::POLICY_UPDATE);
		$job->setRateLimit(0);
		$job->setVerify(0);
		$job->setRescanTarget(1);
		$job->setSkipTrash(1);
		$job->setCreatedAt($this->now);
		$job->setUpdatedAt($this->now);
		$inserted = $this->jobs->insert($job);
		return $this->jobs->find((int)$inserted->getId());
	}
}
