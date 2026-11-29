<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Service;

/**
 * Token bucket in bytes per second. A rate of 0 means unlimited.
 * The clock and sleep functions are injectable so the limiter can be unit tested.
 */
final class RateLimiter {
	private float $tokens = 0.0;
	private float $last;
	/** @var callable(): float */
	private $clock;
	/** @var callable(float): void */
	private $sleeper;

	/**
	 * @param callable(): float|null $clock seconds as float
	 * @param callable(float): void|null $sleeper sleeps the given number of seconds
	 */
	public function __construct(
		private int $rate = 0,
		?callable $clock = null,
		?callable $sleeper = null,
	) {
		$this->clock = $clock ?? static fn (): float => microtime(true);
		$this->sleeper = $sleeper ?? static function (float $seconds): void {
			if ($seconds > 0) {
				usleep((int)round($seconds * 1_000_000.0));
			}
		};
		$this->last = ($this->clock)();
	}

	public function getRate(): int {
		return $this->rate;
	}

	public function setRate(int $rate): void {
		$rate = max(0, $rate);
		if ($rate !== $this->rate) {
			$this->rate = $rate;
			$this->tokens = min($this->tokens, (float)$this->burst());
		}
	}

	/**
	 * Read/write chunk size that keeps the limiter smooth: about a quarter second of data,
	 * between 64 KiB and 1 MiB.
	 */
	public function chunkSize(): int {
		if ($this->rate <= 0) {
			return 1024 * 1024;
		}
		return max(64 * 1024, min(1024 * 1024, intdiv($this->rate, 4)));
	}

	/**
	 * Account for $bytes and sleep as long as needed to stay at or below the rate.
	 */
	public function consume(int $bytes): void {
		$now = ($this->clock)();
		if ($this->rate <= 0) {
			$this->last = $now;
			return;
		}
		$elapsed = max(0.0, $now - $this->last);
		$this->last = $now;
		$this->tokens = min((float)$this->burst(), $this->tokens + $elapsed * (float)$this->rate);
		$this->tokens -= (float)$bytes;
		if ($this->tokens < 0) {
			($this->sleeper)(-$this->tokens / (float)$this->rate);
			$this->tokens = 0.0;
			$this->last = ($this->clock)();
		}
	}

	/**
	 * Allow at most half a second worth of burst.
	 */
	private function burst(): int {
		return max(64 * 1024, intdiv($this->rate, 2));
	}
}
