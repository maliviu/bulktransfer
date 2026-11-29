<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Tests\Unit;

use OCA\BulkTransfer\Db\Job;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class JobTest extends TestCase {
	public static function progressProvider(): array {
		// action, bytesTotal, bytesDone, currentBytes, currentTotal, expected
		return [
			'idle' => [null, 1000, 300, 0, 0, 300],
			'copying counts the copied part' => ['copying', 1000, 300, 200, 500, 500],
			'verifying counts the whole file' => ['verifying', 1000, 300, 100, 500, 800],
			'other actions add nothing' => ['deleting', 1000, 300, 50, 500, 300],
			'never above the total' => ['copying', 1000, 900, 400, 400, 1000],
			'grown sources keep what is done' => [null, 1000, 1200, 0, 0, 1200],
		];
	}

	#[DataProvider('progressProvider')]
	public function testProgressBytes(?string $action, int $total, int $done, int $current, int $currentTotal, int $expected): void {
		$job = new Job();
		$job->setCurrentAction($action);
		$job->setBytesTotal($total);
		$job->setBytesDone($done);
		$job->setCurrentBytes($current);
		$job->setCurrentTotal($currentTotal);
		$this->assertSame($expected, $job->progressBytes());
		$this->assertSame($expected, $job->jsonSerialize()['progressBytes']);
	}
}
