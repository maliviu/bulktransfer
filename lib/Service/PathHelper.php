<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Service;

use InvalidArgumentException;

/**
 * Path helpers without any Nextcloud dependency (unit tested).
 *
 * "User paths" are relative to the user's files folder, always start with '/' and never end
 * with '/' (except the root itself, '/'). "Internal paths" are storage-relative and have no
 * leading slash; the storage root is ''.
 */
final class PathHelper {
	/**
	 * @throws InvalidArgumentException for '..' or '.' segments, NUL bytes or empty input
	 */
	public static function normalize(string $path): string {
		if ($path === '' || str_contains($path, "\0")) {
			throw new InvalidArgumentException('Invalid path');
		}
		$parts = [];
		foreach (explode('/', str_replace('\\', '/', $path)) as $part) {
			if ($part === '') {
				continue;
			}
			if ($part === '.' || $part === '..') {
				throw new InvalidArgumentException('Relative path segments are not allowed');
			}
			$parts[] = $part;
		}
		return '/' . implode('/', $parts);
	}

	public static function join(string $base, string $relative): string {
		$relative = trim($relative, '/');
		if ($relative === '') {
			return $base === '' ? '/' : $base;
		}
		return rtrim($base, '/') . '/' . $relative;
	}

	public static function joinInternal(string $base, string $name): string {
		$base = trim($base, '/');
		$name = trim($name, '/');
		if ($base === '') {
			return $name;
		}
		return $name === '' ? $base : $base . '/' . $name;
	}

	public static function dirname(string $path): string {
		$path = rtrim($path, '/');
		$pos = strrpos($path, '/');
		if ($pos === false || $pos === 0) {
			return '/';
		}
		return substr($path, 0, $pos);
	}

	public static function basename(string $path): string {
		$path = rtrim($path, '/');
		$pos = strrpos($path, '/');
		return $pos === false ? $path : substr($path, $pos + 1);
	}

	/**
	 * Is $path equal to $ancestor or somewhere below it?
	 */
	public static function isSameOrInside(string $path, string $ancestor): bool {
		if ($ancestor === '/') {
			return true;
		}
		return $path === $ancestor || str_starts_with($path, $ancestor . '/');
	}

	public static function depth(string $relativePath): int {
		return substr_count(trim($relativePath, '/'), '/');
	}

	/**
	 * "photo.jpg" -> "photo (2).jpg", "photo (3).jpg" ... until $exists() returns false.
	 * Dot files and names without extension get the suffix at the end.
	 *
	 * @param callable(string): bool $exists
	 */
	public static function uniqueName(string $name, callable $exists, int $maxTries = 1000): string {
		if (!$exists($name)) {
			return $name;
		}
		$dot = strrpos($name, '.');
		if ($dot === false || $dot === 0) {
			$stem = $name;
			$ext = '';
		} else {
			$stem = substr($name, 0, $dot);
			$ext = substr($name, $dot);
		}
		if (preg_match('/^(.*) \((\d+)\)$/', $stem, $m) === 1) {
			$stem = $m[1];
		}
		for ($i = 2; $i <= $maxTries; $i++) {
			$candidate = $stem . ' (' . $i . ')' . $ext;
			if (!$exists($candidate)) {
				return $candidate;
			}
		}
		throw new InvalidArgumentException('Could not find a free name for ' . $name);
	}
}
