<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceKimai\Listener;

use OCA\LibreFinanceCooperativeProduction\PublicAPI\RegisterProductionProvidersEvent;
use OCA\LibreFinanceKimai\Service\KimaiHoursSource;
use OCA\LibreFinanceKimai\Settings\KimaiSettings;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Registers the `kimai` hours source of the cooperative production module and
 * the `kimai` settings screens.
 *
 * @template-implements IEventListener<RegisterProductionProvidersEvent>
 */
final class ProvidersListener implements IEventListener {
	public function __construct(
		private KimaiHoursSource $source,
		private KimaiSettings $settings,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof RegisterProductionProvidersEvent) {
			$event->registerHoursSource($this->source);
			$event->registerSettings($this->settings);
		}
	}
}
