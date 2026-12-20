<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceKimai\Settings;

use OCA\LibreFinanceCooperativeProduction\PublicAPI\SettingsContribution;

/**
 * The screens of this app: the Kimai connection, the member links and the
 * customer mappings. The module lists them in its capabilities, so the
 * LibreFinance screens call this app's routes instead of the module's.
 */
final class KimaiSettings implements SettingsContribution {
	public const KEY = 'kimai';
	public const SCREENS = ['connection', 'customers', 'links'];

	public function key(): string {
		return self::KEY;
	}

	public function capabilities(int $spaceId): array {
		return self::SCREENS;
	}
}
