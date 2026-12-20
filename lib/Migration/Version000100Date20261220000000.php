<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceKimai\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * The Kimai connection of each workspace (the API token is not stored here:
 * it lives encrypted in the Nextcloud credentials manager), the link of
 * each cooperative member to a Kimai user and the mapping of Kimai customers
 * to LibreFinance contacts. Timestamps are BIGINT Unix seconds, as in the
 * production module.
 */
final class Version000100Date20261220000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('lfkm_connections')) {
			$t = $schema->createTable('lfkm_connections');
			$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('base_url', 'string', ['notnull' => true, 'length' => 255]);
			$t->addColumn('user_field', 'string', ['notnull' => true, 'length' => 16]);
			$t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('updated_at', 'bigint', ['notnull' => true]);
			$t->setPrimaryKey(['space_id']);
		}

		if (!$schema->hasTable('lfkm_member_links')) {
			$t = $schema->createTable('lfkm_member_links');
			$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('member_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('external_id', 'string', ['notnull' => true, 'length' => 190]);
			$t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('updated_at', 'bigint', ['notnull' => true]);
			$t->setPrimaryKey(['space_id', 'member_id']);
			$t->addUniqueIndex(['space_id', 'external_id'], 'lfkm_ml_ext');
		}

		if (!$schema->hasTable('lfkm_customer_map')) {
			$t = $schema->createTable('lfkm_customer_map');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('external_id', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('external_name', 'string', ['notnull' => false, 'length' => 255]);
			$t->addColumn('contact_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('updated_at', 'bigint', ['notnull' => true]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['space_id', 'external_id'], 'lfkm_cm_ext');
		}

		return $schema;
	}
}
