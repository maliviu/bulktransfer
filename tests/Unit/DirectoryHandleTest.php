<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Tests\Unit;

use OCA\BulkTransfer\Service\StorageOps;
use PHPUnit\Framework\TestCase;

class DirectoryHandleTest extends TestCase {
	private string $dir;

	protected function setUp(): void {
		if (!is_dir('/proc/self/fd')) {
			$this->markTestSkipped('Needs /proc/self/fd to see open handles');
		}
		$this->dir = sys_get_temp_dir() . '/bt-dirhandle-' . bin2hex(random_bytes(4));
		mkdir($this->dir);
	}

	protected function tearDown(): void {
		if (isset($this->dir) && is_dir($this->dir)) {
			rmdir($this->dir);
		}
	}

	/** Lists a directory the way Nextcloud's Common::getDirectoryContent() does: no closedir(). */
	private static function listWithoutClosing(string $dir): \Generator {
		$handle = opendir($dir);
		while (($entry = readdir($handle)) !== false) {
			yield $entry;
		}
	}

	private function isOpen(): bool {
		foreach (glob('/proc/self/fd/*') ?: [] as $fd) {
			if (@readlink($fd) === $this->dir) {
				return true;
			}
		}
		return false;
	}

	public function testReleasesTheLastOpenedDirectory(): void {
		foreach (self::listWithoutClosing($this->dir) as $entry) {
			// consume fully
		}
		$this->assertTrue($this->isOpen(), 'PHP keeps the last opened directory open (precondition)');

		StorageOps::releaseDirectoryHandle();

		$this->assertFalse($this->isOpen());
	}
}
