<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Tests\Integration;

use OCA\BulkTransfer\Db\Item;

class ItemMapperTest extends DatabaseTestCase {
	private int $jobId;

	protected function setUp(): void {
		parent::setUp();
		$this->jobId = (int)$this->newJob()->getId();
	}

	/**
	 * 3 folders and $files files of 3 GB each (so totals exceed 32 bits).
	 */
	private function plan(int $files): void {
		$rows = [
			['relPath' => 'album', 'isDir' => true, 'size' => 0, 'mtime' => 1_700_000_000],
			['relPath' => 'album/2025', 'isDir' => true, 'size' => 0, 'mtime' => 1_700_000_000],
			['relPath' => 'album/mounted share', 'isDir' => true, 'size' => 0, 'mtime' => 0, 'status' => Item::STATUS_SKIPPED, 'error' => 'Mounted storage, not transferred'],
		];
		for ($i = 0; $i < $files; $i++) {
			$rows[] = ['relPath' => sprintf('album/2025/photo-%04d [ü].jpg', $i), 'isDir' => false, 'size' => 3_000_000_000, 'mtime' => 1_700_000_000 + $i];
		}
		$this->items->insertRows($this->jobId, $rows);
	}

	public function testInsertAndFindPendingInOrder(): void {
		$this->plan(1200);
		$this->assertTrue($this->items->hasItems($this->jobId));
		$this->assertFalse($this->items->hasItems($this->jobId + 1000));

		$pending = $this->items->findPending($this->jobId, 5);
		$this->assertCount(5, $pending);
		$this->assertSame('album', $pending[0]->getRelPath());
		$this->assertSame('album/2025', $pending[1]->getRelPath(), 'skipped rows are not pending');
		$this->assertSame('album/2025/photo-0000 [ü].jpg', $pending[2]->getRelPath());
		$this->assertSame(3_000_000_000, (int)$pending[2]->getSize());

		$this->assertCount(3, $this->items->findDirs($this->jobId));
	}

	public function testRetriesGoToTheEndOfTheQueue(): void {
		$this->plan(3);
		$first = $this->items->findPending($this->jobId, 1)[0];
		$this->items->updateState((int)$first->getId(), Item::STATUS_PENDING, 1, 'Locked, will retry');

		$pending = $this->items->findPending($this->jobId, 10);
		$last = $pending[count($pending) - 1];
		$this->assertSame('album', $last->getRelPath());
		$this->assertSame('Locked, will retry', $last->getError());
		$this->assertSame(1, (int)$last->getAttempts());
	}

	public function testUpdateStatesInBulk(): void {
		$this->plan(1200);
		$files = array_values(array_filter($this->items->findPending($this->jobId, 2000), static fn (Item $i): bool => !$i->getIsDir()));
		$this->assertCount(1200, $files);

		$states = [];
		foreach ($files as $n => $item) {
			$states[] = match (true) {
				$n < 1000 => [(int)$item->getId(), Item::STATUS_DONE, 0, null],
				$n < 1100 => [(int)$item->getId(), Item::STATUS_SKIPPED, 0, 'Identical file already at the destination'],
				$n < 1150 => [(int)$item->getId(), Item::STATUS_FAILED, 3, 'Not permitted'],
				default => [(int)$item->getId(), Item::STATUS_FAILED, 3, 'Storage not available'],
			};
		}
		$this->items->updateStates($states);

		$counts = $this->items->countFilesByStatus($this->jobId);
		ksort($counts);
		$this->assertSame([Item::STATUS_DONE => 1000, Item::STATUS_SKIPPED => 100, Item::STATUS_FAILED => 100], $counts);
		$this->assertSame(1000 * 3_000_000_000, $this->items->sumFileSizes($this->jobId, Item::STATUS_DONE));

		$this->assertSame([
			'files_done' => 1000,
			'files_skipped' => 100,
			'files_failed' => 100,
			'bytes_done' => 1200 * 3_000_000_000,
		], $this->items->aggregateFiles($this->jobId), 'folders are not counted');

		$failed = $this->items->findByStatus($this->jobId, Item::STATUS_FAILED, 30, 40);
		$this->assertCount(30, $failed);
		$this->assertSame('Not permitted', $failed[0]->getError());
		$this->assertSame('Storage not available', $failed[29]->getError());

		$this->assertSame(100, $this->items->resetFailed($this->jobId));
		$this->assertSame(100, count($this->items->findPending($this->jobId, 500)) - 2, 'the two pending folders plus the reset files');
		$this->assertNull($this->items->findPending($this->jobId, 500)[2]->getError());
	}

	public function testDeleteByJobKeepsOtherJobs(): void {
		$this->plan(2);
		$otherJob = (int)$this->newJob()->getId();
		$this->items->insertRows($otherJob, [['relPath' => 'x.txt', 'isDir' => false, 'size' => 1, 'mtime' => 1]]);

		$this->items->deleteByJob($this->jobId);
		$this->assertFalse($this->items->hasItems($this->jobId));
		$this->assertTrue($this->items->hasItems($otherJob));
	}
}
