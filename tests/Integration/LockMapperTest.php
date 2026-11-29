<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Tests\Integration;

use OCA\BulkTransfer\Db\LockMapper;

class LockMapperTest extends DatabaseTestCase {
	public function testOnlyOneHolderUntilExpiry(): void {
		$this->assertNull($this->locks->get(LockMapper::ENGINE));
		$this->assertTrue($this->locks->acquire(LockMapper::ENGINE, 'worker:a:1', 300), 'first acquire inserts the row');
		$this->assertSame(['owner' => 'worker:a:1', 'expires' => $this->now + 300], $this->locks->get(LockMapper::ENGINE));

		$this->assertTrue($this->locks->acquire(LockMapper::ENGINE, 'worker:a:1', 300), 'the holder may re-acquire in the same second (MySQL reports 0 changed rows)');
		$this->assertFalse($this->locks->acquire(LockMapper::ENGINE, 'cron:a:2', 300));
		$this->assertTrue($this->locks->isAlive(LockMapper::ENGINE));

		$this->now += 301;
		$this->assertFalse($this->locks->isAlive(LockMapper::ENGINE));
		$this->assertTrue($this->locks->acquire(LockMapper::ENGINE, 'cron:a:2', 300), 'an expired lease can be taken');
		$this->assertSame('cron:a:2', $this->locks->get(LockMapper::ENGINE)['owner']);
	}

	public function testRenewAndRelease(): void {
		$this->locks->acquire(LockMapper::ENGINE, 'worker:a:1', 300);
		$this->assertFalse($this->locks->renew(LockMapper::ENGINE, 'cron:a:2', 300));

		$this->now += 10;
		$this->assertTrue($this->locks->renew(LockMapper::ENGINE, 'worker:a:1', 300));
		$this->assertTrue($this->locks->renew(LockMapper::ENGINE, 'worker:a:1', 300), 'renewing twice in one second still counts');
		$this->assertSame($this->now + 300, $this->locks->get(LockMapper::ENGINE)['expires']);

		$this->locks->release(LockMapper::ENGINE, 'cron:a:2');
		$this->assertTrue($this->locks->isAlive(LockMapper::ENGINE), 'only the holder can release');
		$this->locks->release(LockMapper::ENGINE, 'worker:a:1');
		$this->assertFalse($this->locks->isAlive(LockMapper::ENGINE));
		$this->assertTrue($this->locks->acquire(LockMapper::ENGINE, 'cron:a:2', 300));
	}

	public function testTakeOverOnlyFromTheNamedOwner(): void {
		$this->locks->acquire(LockMapper::ENGINE, 'worker:a:1', 300);
		$this->assertFalse($this->locks->takeOver(LockMapper::ENGINE, 'worker:a:9', 'worker:a:2', 300));
		$this->assertTrue($this->locks->takeOver(LockMapper::ENGINE, 'worker:a:1', 'worker:a:2', 300));
		$this->assertSame('worker:a:2', $this->locks->get(LockMapper::ENGINE)['owner']);
	}

	public function testWorkerActivity(): void {
		$this->assertFalse($this->locks->isWorkerActive());

		$this->locks->acquire(LockMapper::ENGINE, 'cron:a:5', 300);
		$this->assertFalse($this->locks->isWorkerActive(), 'cron holding the engine is not a worker');

		$this->now += 301;
		$this->locks->acquire(LockMapper::ENGINE, 'worker:a:6', 300);
		$this->assertTrue($this->locks->isWorkerActive(), 'a worker busy with a long file holds the engine lease');

		$this->locks->release(LockMapper::ENGINE, 'worker:a:6');
		$this->locks->acquire(LockMapper::WORKER, 'worker:a:6', 120);
		$this->assertTrue($this->locks->isWorkerActive(), 'an idle worker keeps its heartbeat');

		$this->now += 121;
		$this->assertFalse($this->locks->isWorkerActive());
	}
}
