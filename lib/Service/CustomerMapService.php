<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceKimai\Service;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionDirectory;
use OCA\LibreFinanceKimai\ResponseDefinitions;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Mapping of Kimai customers (by their numeric Kimai ID) to active
 * LibreFinance contacts of the workspace (lfkm_customer_map). Callers pass
 * the production module's gate first.
 *
 * @psalm-import-type LibreFinanceKimaiCustomer from ResponseDefinitions
 */
final class CustomerMapService {
	public const TABLE = 'lfkm_customer_map';

	public function __construct(
		private IDBConnection $db,
		private ProductionDirectory $directory,
		private ITimeFactory $time,
	) {
	}

	/** @return list<LibreFinanceKimaiCustomer> ordered by Kimai customer ID */
	public function list(int $spaceId): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::TABLE)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
		$rows = array_map(self::customer(...), $q->executeQuery()->fetchAllAssociative());
		usort($rows, static fn (array $a, array $b): int => strlen($a['kimaiCustomerId']) <=> strlen($b['kimaiCustomerId'])
			?: strcmp($a['kimaiCustomerId'], $b['kimaiCustomerId']));
		return $rows;
	}

	/** @return array<string, int> Kimai customer ID → contact ID */
	public function contacts(int $spaceId): array {
		$map = [];
		foreach ($this->list($spaceId) as $m) {
			$map[$m['kimaiCustomerId']] = $m['contactId'];
		}
		return $map;
	}

	/**
	 * Create or replace the mapping of a Kimai customer.
	 *
	 * @return LibreFinanceKimaiCustomer
	 * @throws DomainException invalid_external_id, invalid_external_name, contact_not_found, concurrent_change
	 */
	public function save(int $spaceId, string $kimaiCustomerId, int $contactId, ?string $name, string $uid): array {
		$kimaiCustomerId = trim($kimaiCustomerId);
		if (!preg_match('/^[1-9][0-9]{0,17}$/D', $kimaiCustomerId)) {
			throw new DomainException('invalid_external_id');
		}
		if ($name !== null) {
			$name = trim($name);
			if (mb_strlen($name) > 255 || preg_match('/[\x00-\x1F\x7F]/', $name)) {
				throw new DomainException('invalid_external_name');
			}
			$name = $name === '' ? null : $name;
		}
		$this->directory->requireActiveContact($spaceId, $contactId);
		$now = $this->time->getTime();
		$nameType = $name === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR;
		$update = $this->db->getQueryBuilder();
		$update->update(self::TABLE)
			->set('contact_id', $update->createNamedParameter($contactId, IQueryBuilder::PARAM_INT))
			->set('external_name', $update->createNamedParameter($name, $nameType))
			->set('updated_by', $update->createNamedParameter($uid))
			->set('updated_at', $update->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($update->expr()->eq('space_id', $update->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($update->expr()->eq('external_id', $update->createNamedParameter($kimaiCustomerId)));
		if ($update->executeStatement() === 0) {
			$insert = $this->db->getQueryBuilder();
			$insert->insert(self::TABLE)->values([
				'space_id' => $insert->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
				'external_id' => $insert->createNamedParameter($kimaiCustomerId),
				'external_name' => $insert->createNamedParameter($name, $nameType),
				'contact_id' => $insert->createNamedParameter($contactId, IQueryBuilder::PARAM_INT),
				'updated_by' => $insert->createNamedParameter($uid),
				'updated_at' => $insert->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			]);
			try {
				$insert->executeStatement();
			} catch (DbException $e) {
				if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw new DomainException('concurrent_change', previous: $e);
				}
				throw $e;
			}
		}
		foreach ($this->list($spaceId) as $m) {
			if ($m['kimaiCustomerId'] === $kimaiCustomerId) {
				return $m;
			}
		}
		throw new DomainException('mapping_not_found');
	}

	/** @throws DomainException mapping_not_found */
	public function delete(int $spaceId, int $mappingId): void {
		$q = $this->db->getQueryBuilder();
		$q->delete(self::TABLE)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('id', $q->createNamedParameter($mappingId, IQueryBuilder::PARAM_INT)));
		if ($q->executeStatement() === 0) {
			throw new DomainException('mapping_not_found');
		}
	}

	/**
	 * @param array<string, mixed> $row
	 * @return LibreFinanceKimaiCustomer
	 */
	private static function customer(array $row): array {
		return [
			'id' => (int)$row['id'],
			'kimaiCustomerId' => (string)$row['external_id'],
			'kimaiCustomerName' => $row['external_name'] === null ? null : (string)$row['external_name'],
			'contactId' => (int)$row['contact_id'],
			'updatedBy' => (string)$row['updated_by'],
			'updatedAt' => (int)$row['updated_at'],
		];
	}
}
