<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceKimai\Tests\Unit\Listener;

use OCA\LibreFinanceKimai\Listener\ContactsMergedListener;
use PHPUnit\Framework\TestCase;

/** Moving the rows runs against LibreFinance; here, that every contact column of this app is moved. */
final class ContactsMergedListenerTest extends TestCase {
	/** A new table of this app that keeps a contact id must follow merges, or it would point to a deleted contact. */
	public function testEveryContactColumnFollowsTheMerge(): void {
		$found = [];
		foreach (glob(dirname(__DIR__, 4) . '/lib/Migration/Version*.php') ?: [] as $file) {
			$table = null;
			foreach (file($file) ?: [] as $line) {
				if (preg_match("~(?:createTable|getTable)\\('([a-z_]+)'\\)~", $line, $m)) {
					$table = $m[1];
				}
				if ($table !== null && preg_match("~(?:addColumn\\('|^\\s*')([a-z_]*contact_id)'~", $line, $m)) {
					$found[$table] = $m[1];
				}
			}
		}
		ksort($found);
		$covered = ContactsMergedListener::REFERENCES;
		ksort($covered);
		self::assertSame($found, $covered);
	}
}
