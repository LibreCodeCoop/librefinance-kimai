<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceKimai\Tests\Unit\Listener;

use OCA\LibreFinanceCooperativeProduction\PublicAPI\RegisterProductionProvidersEvent;
use OCA\LibreFinanceKimai\Listener\ProvidersListener;
use OCA\LibreFinanceKimai\Service\KimaiHoursSource;
use OCA\LibreFinanceKimai\Settings\KimaiSettings;
use PHPUnit\Framework\TestCase;

final class ProvidersListenerTest extends TestCase {
	public function testRegistersTheSourceAndTheSettingsScreens(): void {
		// The source's dependencies are irrelevant to its registration.
		$source = (new \ReflectionClass(KimaiHoursSource::class))->newInstanceWithoutConstructor();
		$event = new RegisterProductionProvidersEvent();
		(new ProvidersListener($source, new KimaiSettings()))->handle($event);

		self::assertSame(['kimai' => $source], $event->hoursSources());
		$settings = $event->settingsContributions();
		self::assertSame(['kimai'], array_keys($settings));
		self::assertSame(['connection', 'customers', 'links'], $settings['kimai']->capabilities(1));
	}
}
