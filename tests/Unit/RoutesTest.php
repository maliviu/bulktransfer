<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Guards the route attributes against mistakes that only show up on a live server.
 */
class RoutesTest extends TestCase {
	/** Placeholders Nextcloud's router consumes itself, so the controller never receives them. */
	private const RESERVED = ['action', 'caller', 'file', '_route'];
	private const ROUTE_ATTRIBUTES = [
		'OCP\AppFramework\Http\Attribute\ApiRoute',
		'OCP\AppFramework\Http\Attribute\FrontpageRoute',
	];

	/**
	 * @return array<string, array{string, string, string}> name => [class, method, url]
	 */
	public static function routeProvider(): array {
		$routes = [];
		foreach (glob(__DIR__ . '/../../lib/Controller/*.php') ?: [] as $file) {
			$class = 'OCA\\BulkTransfer\\Controller\\' . basename($file, '.php');
			foreach ((new ReflectionClass($class))->getMethods() as $method) {
				foreach ($method->getAttributes() as $attribute) {
					if (!in_array($attribute->getName(), self::ROUTE_ATTRIBUTES, true)) {
						continue;
					}
					$args = $attribute->getArguments();
					$url = (string)($args['url'] ?? $args[1] ?? '');
					$routes[$method->class . '::' . $method->name . ' ' . $url] = [$method->class, $method->name, $url];
				}
			}
		}
		return $routes;
	}

	public function testControllersHaveRoutes(): void {
		$this->assertNotEmpty(self::routeProvider());
	}

	#[DataProvider('routeProvider')]
	public function testPlaceholdersAreUsableParameters(string $class, string $method, string $url): void {
		$this->assertStringStartsWith('/', $url, "{$class}::{$method}: route URL must start with a slash");
		preg_match_all('/\{([^}]+)\}/', $url, $matches);
		$parameters = array_map(
			static fn (\ReflectionParameter $p): string => $p->getName(),
			(new \ReflectionMethod($class, $method))->getParameters(),
		);
		foreach ($matches[1] as $placeholder) {
			$this->assertNotContains($placeholder, self::RESERVED, "{$class}::{$method}: route placeholder {{$placeholder}} is reserved by Nextcloud's router");
			$this->assertContains($placeholder, $parameters, "{$class}::{$method}: route placeholder {{$placeholder}} has no matching method parameter");
		}
	}
}
