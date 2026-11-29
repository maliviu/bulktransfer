<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Tests\Unit;

use OCA\BulkTransfer\Service\StorageOps;
use OCP\Files\File;
use OCP\Files\Storage\IStorage;
use PHPUnit\Framework\TestCase;

class StorageOpsTest extends TestCase {
	/** What Nextcloud's PermissionsMask wrapper treats as an upload's partial file. */
	private const CORE_PART_PATTERN = '/\.ocTransferId\d+\.part$/i';

	public function testTemporaryNameFollowsNextcloudsUploadNaming(): void {
		$name = StorageOps::temporaryName('photo 1.jpg', 6545);
		$this->assertSame('photo 1.jpg.ocTransferId6545.part', $name);
		$this->assertMatchesRegularExpression(self::CORE_PART_PATTERN, $name);
		$this->assertSame('part', pathinfo($name, PATHINFO_EXTENSION), 'the scanner ignores .part files');
	}

	public function testTemporaryNameStaysWithinNameLengthLimits(): void {
		$name = StorageOps::temporaryName(str_repeat('a', 245) . '.jpg', 12);
		$this->assertLessThanOrEqual(255, strlen($name));
		$this->assertMatchesRegularExpression(self::CORE_PART_PATTERN, $name);
	}

	private function node(int $id, string $storageId, string $internalPath): File {
		$storage = $this->createMock(IStorage::class);
		$storage->method('getId')->willReturn($storageId);
		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn($id);
		$node->method('getStorage')->willReturn($storage);
		$node->method('getInternalPath')->willReturn($internalPath);
		return $node;
	}

	public function testSameNodeByFileId(): void {
		// a folder shared twice: two mounts, two storage ids, one file
		$this->assertTrue(StorageOps::isSameNode($this->node(7, 'shared::/P', 'Sub/f.txt'), $this->node(7, 'shared::/Sub', 'f.txt')));
	}

	public function testSameNodeByPathIgnoringCase(): void {
		// a case-insensitive storage: the cache can hold an alias with another id
		$this->assertTrue(StorageOps::isSameNode($this->node(7, 'smb::x', 'Docs/A.txt'), $this->node(9, 'smb::x', 'docs/a.TXT')));
	}

	public function testDifferentNodes(): void {
		$this->assertFalse(StorageOps::isSameNode($this->node(7, 'home::a', 'files/a.txt'), $this->node(8, 'home::a', 'files/b.txt')));
		$this->assertFalse(StorageOps::isSameNode($this->node(7, 'home::a', 'files/a.txt'), $this->node(8, 'home::b', 'files/a.txt')));
	}
}
