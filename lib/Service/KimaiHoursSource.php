<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceKimai\Service;

use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionDirectory;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\TimeTrackerRules;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\WorkHoursSource;
use OCA\LibreFinanceKimai\Domain\TimesheetMapper;

/**
 * The production module's `kimai` hours source: the competence's Kimai
 * timesheets, mapped to members (the user links) and LibreFinance contacts
 * (the customer mappings). Which entries count and the contracts (option
 * contracted, default true) are decided by the module's TimeTrackerRules,
 * reading each project and customer detail from Kimai once. The module calls
 * fetch() after its gate, for an open competence.
 */
final class KimaiHoursSource implements WorkHoursSource {
	public const ID = 'kimai';

	public function __construct(
		private ConnectionService $connections,
		private CustomerMapService $customers,
		private KimaiClient $client,
		private ProductionDirectory $directory,
		private TimeTrackerRules $rules,
	) {
	}

	public function id(): string {
		return self::ID;
	}

	public function fetch(int $spaceId, string $competence, array $options): array {
		$contracted = ($options['contracted'] ?? true) !== false;
		$connection = $this->connections->connection($spaceId);
		$members = $this->directory->members($spaceId, $competence);
		$base = $connection['baseUrl'];
		$token = $connection['token'];
		$mapped = TimesheetMapper::map($this->client->timesheets($base, $token, $competence), $competence,
			$connection['userField'], $this->connections->memberByKimaiUser($spaceId), $this->customers->contacts($spaceId));
		if ($mapped['errors'] !== []) {
			return ['hours' => [], 'skipped' => 0, 'contracts' => null, 'errors' => $mapped['errors']];
		}
		$errors = [];
		$reported = [];
		foreach ($mapped['entries'] as $e) {
			$code = !isset($members[$e['memberId']]) ? 'member_not_found' : ($members[$e['memberId']] ? null : 'member_inactive');
			if ($code !== null && !isset($reported[$code . $e['memberId']])) {
				$reported[$code . $e['memberId']] = true;
				$errors[] = ['row' => $e['row'], 'column' => 'user', 'code' => $code, 'reference' => (string)$e['memberId']];
			}
		}
		if ($errors !== []) {
			return ['hours' => [], 'skipped' => 0, 'contracts' => null, 'errors' => $errors];
		}
		$counted = $this->rules->apply($spaceId, $competence, $mapped['entries'],
			fn (int $id): array => $this->client->project($base, $token, $id),
			fn (int $id): array => $this->client->customer($base, $token, $id), $contracted);
		return [
			'hours' => array_map(static fn (array $e): array => ['row' => $e['row'], 'memberId' => $e['memberId'],
				'contactId' => $e['contactId'], 'seconds' => $e['seconds'], 'contactColumn' => 'customer'], $counted['entries']),
			'skipped' => $mapped['skipped'] + $counted['dropped'],
			'contracts' => $counted['contracts'],
			'errors' => [],
		];
	}
}
