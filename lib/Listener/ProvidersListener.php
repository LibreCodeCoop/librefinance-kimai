<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceKimai\Listener;

use OCA\LibreFinanceCooperativeProduction\PublicAPI\RegisterProductionProvidersEvent;
use OCA\LibreFinanceKimai\Service\KimaiHoursSource;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Registers the `kimai` hours source of the cooperative production module.
 *
 * @template-implements IEventListener<RegisterProductionProvidersEvent>
 */
final class ProvidersListener implements IEventListener {
	public function __construct(
		private KimaiHoursSource $source,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof RegisterProductionProvidersEvent) {
			$event->registerHoursSource($this->source);
		}
	}
}
