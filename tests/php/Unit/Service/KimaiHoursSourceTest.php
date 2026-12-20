<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceKimai\Tests\Unit\Service;

use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\ImportErrors;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionDirectory;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\TimeTrackerRules;
use OCA\LibreFinanceCooperativeProduction\Service\CustomerMappingService;
use OCA\LibreFinanceCooperativeProduction\Service\Hours\ActiveMembers;
use OCA\LibreFinanceCooperativeProduction\Service\Hours\KimaiHoursSource as ModuleKimaiHoursSource;
use OCA\LibreFinanceCooperativeProduction\Service\Kimai\KimaiClient as ModuleKimaiClient;
use OCA\LibreFinanceCooperativeProduction\Service\KimaiSettingsService;
use OCA\LibreFinanceCooperativeProduction\Service\MemberService;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;
use OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service\DatabaseTestCase;
use OCA\LibreFinanceKimai\Service\ConnectionService;
use OCA\LibreFinanceKimai\Service\CustomerMapService;
use OCA\LibreFinanceKimai\Service\KimaiClient;
use OCA\LibreFinanceKimai\Service\KimaiHoursSource;
use OCA\LibreFinanceKimai\Tests\Unit\Domain\TimesheetMapperTest;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\Security\ICredentialsManager;

/**
 * The connector's source against the production module's own kimai source,
 * on the same synthetic workspace (module tables lfcp_*, connector tables
 * lfkm_* holding the same connection, links and mappings) and the same fake
 * Kimai: every result and error must be identical.
 */
final class KimaiHoursSourceTest extends DatabaseTestCase {
	private const SPACE = 7;
	private const MONTH = '2026-03';
	private const H = 3600;
	private const EXTERNAL = 50;
	private const INTERNAL = 90;

	/** @var list<array<string, mixed>> */
	private array $timesheets = [];

	/** @var array<int, array<string, mixed>> Kimai project ID → detail */
	private array $projects = [];

	/** @var array<string, int> URL path → calls */
	private array $calls = [];

	protected function setUp(): void {
		$common = ['space_id' => self::SPACE, 'updated_by' => 'synthetic-manager', 'updated_at' => 1767225600];
		$member = static fn (int $id, int $contact, string $taxId, ?string $through): array => [
			'lfcp_members' => ['id' => $id, 'space_id' => self::SPACE, 'contact_id' => $contact, 'tax_id' => $taxId,
				'created_by' => 'synthetic-manager', 'created_at' => 1767225600],
			'lfcp_member_versions' => ['id' => $id, 'space_id' => self::SPACE, 'member_id' => $id, 'effective_from' => '2026-01',
				'dependents' => 0, 'weight' => '1', 'contracted_hours' => 160, 'active_from' => '2026-01',
				'active_through' => $through, 'capital_deduction_minor' => 0, 'created_by' => 'synthetic-manager',
				'created_at' => 1767225600],
		];
		$one = $member(1, 500, '12345678909', null);
		$two = $member(2, 501, '98765432100', '2026-02');
		$this->tables = [
			'lfcp_settings' => [['space_id' => self::SPACE, 'reference_percent' => '25', 'cap_multiplier' => '2',
				'hours_per_day' => 8, 'frra_divisor' => 12, 'allowance_percent' => '20',
				'internal_contact_ids' => json_encode([self::INTERNAL]), 'production_category_ids' => '[]',
				'payment_day' => null]],
			'lfcp_members' => [$one['lfcp_members'], $two['lfcp_members']],
			'lfcp_member_versions' => [$one['lfcp_member_versions'], $two['lfcp_member_versions']],
			// The module's copy of the Kimai settings ...
			'lfcp_kimai' => [$common + ['base_url' => 'https://kimai.example.invalid', 'user_field' => 'id']],
			'lfcp_member_links' => [$common + ['source' => 'kimai', 'member_id' => 1, 'external_id' => '10'],
				$common + ['source' => 'kimai', 'member_id' => 2, 'external_id' => '11']],
			'lfcp_customer_map' => [
				$common + ['id' => 1, 'source' => 'kimai', 'external_id' => '1000', 'external_name' => null, 'contact_id' => self::EXTERNAL],
				$common + ['id' => 2, 'source' => 'kimai', 'external_id' => '2000', 'external_name' => null, 'contact_id' => self::INTERNAL],
				$common + ['id' => 3, 'source' => 'csv', 'external_id' => '3000', 'external_name' => null, 'contact_id' => 51],
			],
			// ... and the connector's.
			'lfkm_connections' => [$common + ['base_url' => 'https://kimai.example.invalid', 'user_field' => 'id']],
			'lfkm_member_links' => [$common + ['member_id' => 1, 'external_id' => '10'],
				$common + ['member_id' => 2, 'external_id' => '11']],
			'lfkm_customer_map' => [
				$common + ['id' => 1, 'external_id' => '1000', 'external_name' => null, 'contact_id' => self::EXTERNAL],
				$common + ['id' => 2, 'external_id' => '2000', 'external_name' => null, 'contact_id' => self::INTERNAL],
			],
		];
		$this->projects = [
			100 => ['id' => 100, 'timeBudget' => 36 * self::H, 'start' => null, 'end' => null],
			101 => ['id' => 101, 'timeBudget' => 0, 'start' => null, 'end' => null],
			102 => ['id' => 102, 'timeBudget' => 10 * self::H, 'start' => '2026-04-01', 'end' => null],
		];
	}

	/** @return array{0: KimaiHoursSource, 1: ModuleKimaiHoursSource} */
	private function sources(): array {
		$db = $this->db();
		$finance = $this->createStub(FinanceApi::class);
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1767225600);
		$credentials = $this->createStub(ICredentialsManager::class);
		// The connector keeps the token with its base URL, the module keeps it alone.
		$credentials->method('retrieve')->willReturnCallback(static fn (string $uid, string $id): mixed
			=> str_starts_with($id, 'librefinance_kimai/')
				? ['baseUrl' => 'https://kimai.example.invalid', 'token' => 'synthetic-token'] : 'synthetic-token');
		$http = $this->createStub(IClient::class);
		$http->method('get')->willReturnCallback(function (string $url): IResponse {
			$path = (string)parse_url($url, PHP_URL_PATH);
			$this->calls[$path] = ($this->calls[$path] ?? 0) + 1;
			if ($path === '/api/timesheets') {
				return $this->response($this->timesheets, ['X-Total-Pages' => '1']);
			}
			if (preg_match('~^/api/projects/(\d+)$~', $path, $m) && isset($this->projects[(int)$m[1]])) {
				return $this->response($this->projects[(int)$m[1]]);
			}
			if (preg_match('~^/api/customers/(\d+)$~', $path, $m)) {
				return $this->response(['id' => (int)$m[1], 'timeBudget' => (int)$m[1] === 1000 ? 40 * self::H : 0]);
			}
			return $this->response(['message' => 'not found'], [], 404);
		});
		$clients = $this->createStub(IClientService::class);
		$clients->method('newClient')->willReturn($http);
		$members = new MemberService($db, $finance, $time);
		$active = new ActiveMembers($members);
		$directory = new ProductionDirectory($members, $active, $finance);
		$rules = new TimeTrackerRules(new SettingsService($db, $finance, $time));
		return [
			new KimaiHoursSource(new ConnectionService($db, $credentials, $time), new CustomerMapService($db, $directory, $time),
				new KimaiClient($clients), $directory, $rules),
			new ModuleKimaiHoursSource($active, new CustomerMappingService($db, $finance, $time),
				new KimaiSettingsService($db, $credentials, $time), new ModuleKimaiClient($clients), $rules),
		];
	}

	/** @param array<array-key, mixed> $body */
	private function response(array $body, array $headers = [], int $status = 200): IResponse {
		$response = $this->createStub(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn(json_encode($body));
		$response->method('getHeader')->willReturnCallback(static fn (string $key): string => $headers[$key] ?? '');
		return $response;
	}

	/**
	 * Both sources' answer (the module's raises its errors), and the Kimai calls of each.
	 *
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
	 */
	private function both(bool $contracted = true): array {
		[$connector, $module] = $this->sources();
		$this->calls = [];
		$mine = $connector->fetch(self::SPACE, self::MONTH, ['contracted' => $contracted]);
		$mine['calls'] = $this->calls;
		$this->calls = [];
		try {
			$theirs = $module->fetch(self::SPACE, self::MONTH, ['contracted' => $contracted]);
		} catch (ImportErrors $e) {
			$theirs = ['hours' => [], 'skipped' => 0, 'contracts' => null, 'errors' => $e->errors];
		}
		$theirs['calls'] = $this->calls;
		return [$mine, $theirs];
	}

	public function testCountsAndContractsAsTheModulesOwnSource(): void {
		$this->timesheets = [
			// 2 h on budgeted project 100 (36 h) of external customer 1000, 1 h on internal customer 2000,
			// 3 h on unbudgeted project 101 and 1 h on project 102 that starts next month (both dropped),
			// one running entry (skipped).
			TimesheetMapperTest::sheet(1, 10, 100, 1000, 2 * self::H),
			TimesheetMapperTest::sheet(2, 10, 200, 2000, self::H),
			TimesheetMapperTest::sheet(3, 10, 101, 1000, 3 * self::H),
			TimesheetMapperTest::sheet(4, 10, 102, 1000, self::H),
			TimesheetMapperTest::sheet(5, 10, 100, 1000, 0, end: null),
		];
		foreach ([true, false] as $contracted) {
			[$mine, $theirs] = $this->both($contracted);
			self::assertSame($theirs, $mine);
			self::assertSame([[1, self::EXTERNAL, 2 * self::H], [2, self::INTERNAL, self::H]],
				array_map(static fn (array $h): array => [$h['row'], $h['contactId'], $h['seconds']], $mine['hours']));
			self::assertSame(3, $mine['skipped']);
			// The customer budget (40 h) is above the project's (36 h) and the 2 h worked.
			self::assertSame($contracted ? [self::EXTERNAL => 40 * self::H] : null, $mine['contracts']);
			self::assertSame([], $mine['errors']);
			// Each project and customer detail is read once.
			self::assertSame(1, $mine['calls']['/api/projects/100']);
		}
	}

	public function testRefusesUnlinkedUsersUnmappedCustomersAsTheModulesOwnSource(): void {
		$this->timesheets = [
			TimesheetMapperTest::sheet(1, 12, 100, 1000, self::H),
			TimesheetMapperTest::sheet(2, 10, 100, 3000, self::H),
			TimesheetMapperTest::sheet(3, 12, 100, 3000, self::H),
		];
		[$mine, $theirs] = $this->both();
		self::assertSame($theirs, $mine);
		self::assertSame(['kimai_user_not_linked', 'customer_not_mapped'], array_column($mine['errors'], 'code'));
		self::assertSame([], $mine['hours']);
	}

	public function testRefusesAMemberInactiveInTheCompetenceAsTheModulesOwnSource(): void {
		$this->timesheets = [
			TimesheetMapperTest::sheet(1, 11, 100, 1000, self::H),
			TimesheetMapperTest::sheet(2, 11, 100, 1000, self::H),
			TimesheetMapperTest::sheet(3, 10, 100, 1000, self::H),
		];
		[$mine, $theirs] = $this->both();
		self::assertSame($theirs, $mine);
		self::assertSame([['row' => 1, 'column' => 'user', 'code' => 'member_inactive', 'reference' => '2']], $mine['errors']);
	}
}
