<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceKimai\Migration;

use OCA\LibreFinanceKimai\Service\ConnectionService;
use OCA\LibreFinanceKimai\Service\CustomerMapService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use OCP\Security\ICredentialsManager;
use Throwable;

/**
 * Takes over the Kimai data the cooperative production module kept before
 * this app existed: per workspace, the connection (lfcp_kimai), the member
 * links and the Kimai customer mappings (rows of source kimai of
 * lfcp_member_links and lfcp_customer_map) and the API token. A workspace is
 * copied only while this app has nothing of it (no connection, link or
 * mapping), so running it again, or after the workspace was configured here,
 * changes nothing. The module's rows and token are left in place (read-only
 * for the module while this app is installed).
 */
final class CopyFromProductionModule implements IRepairStep {
	public const LEGACY_CREDENTIAL = 'librefinance_coop_production/kimai/';

	public function __construct(
		private IDBConnection $db,
		private ICredentialsManager $credentials,
	) {
	}

	public function getName(): string {
		return 'Copy the Kimai settings kept by the cooperative production module';
	}

	public function run(IOutput $output): void {
		if (!$this->db->tableExists('lfcp_kimai')) {
			return;
		}
		$spaces = [];
		foreach ([['lfcp_kimai', false], ['lfcp_member_links', true], ['lfcp_customer_map', true]] as [$table, $bySource]) {
			if (!$this->db->tableExists($table)) {
				continue;
			}
			$q = $this->db->getQueryBuilder();
			$q->selectDistinct('space_id')->from($table);
			if ($bySource) {
				$q->where($q->expr()->eq('source', $q->createNamedParameter('kimai')));
			}
			foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
				$spaces[(int)$row['space_id']] = true;
			}
		}
		ksort($spaces);
		$copied = 0;
		foreach (array_keys($spaces) as $spaceId) {
			if ($this->hasOwnData($spaceId)) {
				continue;
			}
			$this->db->beginTransaction();
			try {
				// The token is copied in the same transaction (the credentials
				// manager keeps it in the database): when it fails nothing is
				// kept, and the next run copies the workspace again.
				$this->copySpace($spaceId);
				$this->copyToken($spaceId);
				$this->db->commit();
			} catch (Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
			$copied++;
		}
		if ($copied > 0) {
			$output->info('Copied the Kimai settings of ' . $copied . ' workspace(s) from the cooperative production module');
		}
	}

	private function hasOwnData(int $spaceId): bool {
		foreach ([ConnectionService::TABLE, ConnectionService::LINKS, CustomerMapService::TABLE] as $table) {
			$q = $this->db->getQueryBuilder();
			$q->select('space_id')->from($table)
				->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
				->setMaxResults(1);
			if ($q->executeQuery()->fetchOne() !== false) {
				return true;
			}
		}
		return false;
	}

	private function copySpace(int $spaceId): void {
		$this->copy('lfcp_kimai', ConnectionService::TABLE, $spaceId, false,
			['space_id', 'base_url', 'user_field', 'updated_by', 'updated_at']);
		if ($this->db->tableExists('lfcp_member_links')) {
			$this->copy('lfcp_member_links', ConnectionService::LINKS, $spaceId, true,
				['space_id', 'member_id', 'external_id', 'updated_by', 'updated_at']);
		}
		if ($this->db->tableExists('lfcp_customer_map')) {
			$this->copy('lfcp_customer_map', CustomerMapService::TABLE, $spaceId, true,
				['space_id', 'external_id', 'external_name', 'contact_id', 'updated_by', 'updated_at']);
		}
	}

	/** @param list<string> $columns copied as they are (the mapping ids are new) */
	private function copy(string $from, string $to, int $spaceId, bool $bySource, array $columns): void {
		$q = $this->db->getQueryBuilder();
		$q->select(...$columns)->from($from)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
		if ($bySource) {
			$q->andWhere($q->expr()->eq('source', $q->createNamedParameter('kimai')));
		}
		foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
			$insert = $this->db->getQueryBuilder();
			$insert->insert($to);
			foreach ($columns as $column) {
				$value = $row[$column];
				$type = match (true) {
					$value === null => IQueryBuilder::PARAM_NULL,
					in_array($column, ['space_id', 'member_id', 'contact_id', 'updated_at'], true) => IQueryBuilder::PARAM_INT,
					default => IQueryBuilder::PARAM_STR,
				};
				$insert->setValue($column, $insert->createNamedParameter($type === IQueryBuilder::PARAM_INT ? (int)$value : $value, $type));
			}
			$insert->executeStatement();
		}
	}

	/** The module's token, bound to the base URL just copied; the module's own entry is kept. */
	private function copyToken(int $spaceId): void {
		$q = $this->db->getQueryBuilder();
		$q->select('base_url')->from(ConnectionService::TABLE)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
		$baseUrl = $q->executeQuery()->fetchOne();
		if (!is_string($baseUrl) || $baseUrl === '') {
			return;
		}
		$new = ConnectionService::credentialId($spaceId);
		if ($this->credentials->retrieve('', $new) !== null) {
			return;
		}
		$legacy = $this->credentials->retrieve('', self::LEGACY_CREDENTIAL . $spaceId);
		if (is_string($legacy) && $legacy !== '') {
			$this->credentials->store('', $new, ConnectionService::credential($baseUrl, $legacy));
		}
	}
}
