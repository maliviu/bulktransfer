<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Tests\Integration;

use OCA\BulkTransfer\Db\Job;
use OCP\AppFramework\Db\DoesNotExistException;

class JobMapperTest extends DatabaseTestCase {
	public function testInsertUsesColumnDefaults(): void {
		$long = '/' . str_repeat('Ünïcødé folder/', 300) . 'end';
		$job = $this->newJob(Job::STATUS_QUEUED, 'alice', $long);

		$data = $job->jsonSerialize();
		$this->assertSame($long, $data['sourcePath'], 'long, non-ASCII paths survive (TEXT column)');
		$this->assertSame('queued', $data['status']);
		$this->assertSame(0, $data['filesDone']);
		$this->assertSame(0, $data['bytesTotal']);
		$this->assertNull($data['currentPath']);
		$this->assertNull($data['error']);
		$this->assertTrue($data['rescanTarget']);
		$this->assertFalse($data['verify']);
	}

	public function testTransitionOnlyFromExpectedStatus(): void {
		$id = (int)$this->newJob(Job::STATUS_RUNNING)->getId();

		$this->assertFalse($this->jobs->transition($id, [Job::STATUS_QUEUED], Job::STATUS_PAUSED));
		$this->assertSame(Job::STATUS_RUNNING, $this->jobs->find($id)->getStatus());

		$this->now += 5;
		$this->assertTrue($this->jobs->transition($id, [Job::STATUS_QUEUED, Job::STATUS_RUNNING], Job::STATUS_PAUSED, [
			'error' => 'Paused after 20 failures',
			'current_path' => null,
			'speed' => 0,
		]));
		$job = $this->jobs->find($id);
		$this->assertSame(Job::STATUS_PAUSED, $job->getStatus());
		$this->assertSame('Paused after 20 failures', $job->getError());
		$this->assertSame($this->now, (int)$job->getUpdatedAt());
	}

	public function testAddCountersIsCumulativeAndHandlesLargeNumbers(): void {
		$id = (int)$this->newJob(Job::STATUS_RUNNING)->getId();

		$this->jobs->addCounters($id, 2, 1, 0, 5_000_000_000);
		$this->jobs->addCounters($id, 1, 0, 3, 7_000_000_000);
		$this->jobs->addCounters($id, 0, 0, 0, 0);

		$job = $this->jobs->find($id);
		$this->assertSame(3, (int)$job->getFilesDone());
		$this->assertSame(1, (int)$job->getFilesSkipped());
		$this->assertSame(3, (int)$job->getFilesFailed());
		$this->assertSame(12_000_000_000, (int)$job->getBytesDone());
	}

	public function testProgressAndControl(): void {
		$id = (int)$this->newJob(Job::STATUS_RUNNING)->getId();
		$this->jobs->setColumns($id, ['rate_limit' => 60_000_000, 'bytes_total' => 22_000_000_000]);
		$this->jobs->updateProgress($id, 3_000_000_000, 22_000_000_000, '/vm/disk.vmdk', 'copying', 118_000_000);

		$this->assertSame(['status' => Job::STATUS_RUNNING, 'rateLimit' => 60_000_000], $this->jobs->getControl($id));
		$job = $this->jobs->find($id);
		$this->assertSame('/vm/disk.vmdk', $job->getCurrentPath());
		$this->assertSame(22_000_000_000, (int)$job->getBytesTotal());
		$this->assertSame(3_000_000_000, $job->progressBytes());

		$this->jobs->updateProgress($id, 0, 0, null, null, 0);
		$this->assertNull($this->jobs->find($id)->getCurrentPath());
	}

	public function testFindNextRunnablePrefersInterruptedWork(): void {
		$this->assertNull($this->jobs->findNextRunnable());

		$queued = $this->newJob(Job::STATUS_QUEUED);
		$this->newJob(Job::STATUS_PAUSED);
		$this->newJob(Job::STATUS_COMPLETED);
		$this->assertSame($queued->getId(), $this->jobs->findNextRunnable()?->getId());

		$running = $this->newJob(Job::STATUS_RUNNING);
		$this->assertSame($running->getId(), $this->jobs->findNextRunnable()?->getId(), 'a running job continues before older queued ones');
	}

	public function testFindJobsFiltersByUserAndActivity(): void {
		$a1 = $this->newJob(Job::STATUS_RUNNING, 'alice');
		$a2 = $this->newJob(Job::STATUS_COMPLETED, 'alice');
		$b1 = $this->newJob(Job::STATUS_PAUSED, 'bob');

		$ids = static fn (array $jobs): array => array_map(static fn (Job $j): int => (int)$j->getId(), $jobs);
		$this->assertSame([(int)$a2->getId(), (int)$a1->getId()], $ids($this->jobs->findJobs('alice', false)), 'newest first');
		$this->assertSame([(int)$a1->getId()], $ids($this->jobs->findJobs('alice', true)));
		$this->assertSame([(int)$b1->getId(), (int)$a1->getId()], $ids($this->jobs->findJobs(null, true)));
		$this->assertSame([], $this->jobs->findJobs('carol', false));
	}

	public function testDelete(): void {
		$id = (int)$this->newJob()->getId();
		$this->jobs->deleteById($id);
		$this->assertNull($this->jobs->getControl($id));
		$this->expectException(DoesNotExistException::class);
		$this->jobs->find($id);
	}
}
