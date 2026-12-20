<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
// The production module (a development dependency) brings its minimal OCP and LibreFinance
// stand-ins for unit tests outside Nextcloud; this app uses the same ones.
$module = __DIR__ . '/../vendor/librecodecoop/librefinance-cooperative-production/tests/stubs';
require_once $module . '/ocp-http-client.php';
require_once $module . '/ocp-db.php';
