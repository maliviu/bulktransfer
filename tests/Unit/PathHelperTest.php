<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Tests\Unit;

use InvalidArgumentException;
use OCA\BulkTransfer\Service\PathHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PathHelperTest extends TestCase {
	public static function normalizeProvider(): array {
		return [
			['/a/b', '/a/b'],
			['a/b/', '/a/b'],
			['//a///b//', '/a/b'],
			['/', '/'],
			['/x [AB1234_01]/images', '/x [AB1234_01]/images'],
			['\\a\\b', '/a/b'],
		];
	}

	#[DataProvider('normalizeProvider')]
	public function testNormalize(string $in, string $expected): void {
		$this->assertSame($expected, PathHelper::normalize($in));
	}

	public static function invalidProvider(): array {
		return [[''], ['/a/../b'], ['/a/./b'], ["/a\0b"], ['..']];
	}

	#[DataProvider('invalidProvider')]
	public function testNormalizeRejects(string $in): void {
		$this->expectException(InvalidArgumentException::class);
		PathHelper::normalize($in);
	}

	public function testJoinAndSplit(): void {
		$this->assertSame('/a/b/c', PathHelper::join('/a/b', 'c'));
		$this->assertSame('/c', PathHelper::join('/', 'c'));
		$this->assertSame('/a', PathHelper::join('/a', ''));
		$this->assertSame('dir/file', PathHelper::joinInternal('dir', 'file'));
		$this->assertSame('file', PathHelper::joinInternal('', 'file'));
		$this->assertSame('/a', PathHelper::dirname('/a/b'));
		$this->assertSame('/', PathHelper::dirname('/a'));
		$this->assertSame('b', PathHelper::basename('/a/b'));
		$this->assertSame(2, PathHelper::depth('a/b/c'));
		$this->assertSame(0, PathHelper::depth('a'));
	}

	public function testIsSameOrInside(): void {
		$this->assertTrue(PathHelper::isSameOrInside('/a/b', '/a'));
		$this->assertTrue(PathHelper::isSameOrInside('/a', '/a'));
		$this->assertFalse(PathHelper::isSameOrInside('/ab', '/a'));
		$this->assertFalse(PathHelper::isSameOrInside('/a', '/a/b'));
		$this->assertTrue(PathHelper::isSameOrInside('/anything', '/'));
	}

	public function testUniqueName(): void {
		$taken = ['photo.jpg', 'photo (2).jpg', 'README', '.hidden'];
		$exists = static fn (string $n): bool => in_array($n, $taken, true);
		$this->assertSame('free.jpg', PathHelper::uniqueName('free.jpg', $exists));
		$this->assertSame('photo (3).jpg', PathHelper::uniqueName('photo.jpg', $exists));
		$this->assertSame('photo (3).jpg', PathHelper::uniqueName('photo (2).jpg', $exists));
		$this->assertSame('README (2)', PathHelper::uniqueName('README', $exists));
		$this->assertSame('.hidden (2)', PathHelper::uniqueName('.hidden', $exists));
		$this->assertSame('archive.tar (2).gz', PathHelper::uniqueName('archive.tar.gz', static fn (string $n): bool => $n === 'archive.tar.gz'));
	}
}
