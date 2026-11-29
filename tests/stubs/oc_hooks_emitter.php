<?php

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Psalm stub: OCP\Files\IRootFolder extends this private server interface.
 */

namespace OC\Hooks;

interface Emitter {
	public function listen($scope, $method, callable $callback);

	public function removeListener($scope = null, $method = null, ?callable $callback = null);
}
