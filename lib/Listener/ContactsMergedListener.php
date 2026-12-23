<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceKimai\Listener;

use DomainException;
use OCA\LibreFinance\PublicAPI\ContactsMergedEvent;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IDBConnection;

/**
 * When LibreFinance merges duplicate contacts, this app's records of the merged
 * contacts move to the kept one, in the core's transaction. Two records that
 * would become one are refused, so the whole merge is rolled back.
 *
 * @template-implements IEventListener<Event>
 */
final class ContactsMergedListener implements IEventListener {
	/** Tables of this app that keep a LibreFinance contact id: table => column. */
	public const REFERENCES = [
		'lfkm_customer_map' => 'contact_id',
	];

	public function __construct(private IDBConnection $db) {}

	public function handle(Event $event): void {
		if (!$event instanceof ContactsMergedEvent) {
			return;
		}
		$merged = array_values(array_map('intval', $event->mergedContactIds));
		if ($merged === []) {
			return;
		}
		foreach (self::REFERENCES as $table => $column) {
			$q = $this->db->getQueryBuilder();
			$q->update($table)->set($column, $q->createNamedParameter($event->keptContactId, IQueryBuilder::PARAM_INT))
				->where($q->expr()->eq('space_id', $q->createNamedParameter($event->spaceId, IQueryBuilder::PARAM_INT)))
				->andWhere($q->expr()->in($column, $q->createNamedParameter($merged, IQueryBuilder::PARAM_INT_ARRAY)));
			try {
				$q->executeStatement();
			} catch (DbException $e) {
				if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw new DomainException('contact_merge_conflict', previous: $e);
				}
				throw $e;
			}
		}
	}
}
