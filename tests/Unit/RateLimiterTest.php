<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Tests\Unit;

use OCA\BulkTransfer\Service\RateLimiter;
use PHPUnit\Framework\TestCase;

class RateLimiterTest extends TestCase {
	private float $now = 1000.0;
	private float $slept = 0.0;

	private function limiter(int $rate): RateLimiter {
		return new RateLimiter(
			$rate,
			fn (): float => $this->now,
			function (float $seconds): void {
				$this->slept += $seconds;
				$this->now += $seconds;
			},
		);
	}

	public function testUnlimitedNeverSleeps(): void {
		$limiter = $this->limiter(0);
		for ($i = 0; $i < 1000; $i++) {
			$limiter->consume(10 * 1024 * 1024);
		}
		$this->assertSame(0.0, $this->slept);
		$this->assertSame(1024 * 1024, $limiter->chunkSize());
	}

	public function testSustainedRateIsRespected(): void {
		$rate = 5_000_000; // 5 MB/s
		$limiter = $this->limiter($rate);
		$chunk = $limiter->chunkSize();
		$total = 0;
		$start = $this->now;
		while ($total < 100_000_000) { // 100 MB, no time passes except through sleeping
			$limiter->consume($chunk);
			$total += $chunk;
		}
		$elapsed = $this->now - $start;
		$achieved = $total / $elapsed;
		// within 3% of the limit (the only slack is the initial burst allowance)
		$this->assertEqualsWithDelta($rate, $achieved, $rate * 0.03);
	}

	public function testSlowProducerIsNotThrottled(): void {
		$limiter = $this->limiter(10_000_000);
		for ($i = 0; $i < 50; $i++) {
			$this->now += 1.0;           // one second of "work" per chunk
			$limiter->consume(1_000_000); // far below 10 MB/s
		}
		$this->assertSame(0.0, $this->slept);
	}

	public function testRateChangeAppliesImmediately(): void {
		$limiter = $this->limiter(10_000_000);
		$limiter->setRate(1_000_000);
		$start = $this->now;
		for ($i = 0; $i < 20; $i++) {
			$limiter->consume(500_000);
		}
		// 10 MB at 1 MB/s takes ~10 s (minus the small burst allowance)
		$this->assertGreaterThan(9.0, $this->now - $start);
		$this->assertSame(1_000_000, $limiter->getRate());
		$this->assertSame(250_000, $limiter->chunkSize());
	}

	public function testChunkSizeBounds(): void {
		$this->assertSame(64 * 1024, $this->limiter(100_000)->chunkSize());
		$this->assertSame(1024 * 1024, $this->limiter(100_000_000)->chunkSize());
	}
}
