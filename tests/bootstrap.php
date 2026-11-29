<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

$loader = require __DIR__ . '/../vendor/autoload.php';
// The public API stubs, so tests can reflect on classes that extend OCP types.
$loader->addPsr4('OCP\\', __DIR__ . '/../vendor/nextcloud/ocp/OCP/');
