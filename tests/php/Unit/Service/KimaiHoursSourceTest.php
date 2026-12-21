<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceKimai\Tests\Unit\Service;

use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionDirectory;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\RegisterProductionProvidersEvent;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\TimeTrackerPolicy;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\TimeTrackerRules;
use OCA\LibreFinanceCooperativeProduction\Service\Hours\ActiveMembers;
use OCA\LibreFinanceCooperativeProduction\Service\MemberService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\ProviderRegistry;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;
use OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service\DatabaseTestCase;
use OCA\LibreFinanceKimai\Service\ConnectionService;
use OCA\LibreFinanceKimai\Service\CustomerMapService;
use OCA\LibreFinanceKimai\Service\KimaiClient;
use OCA\LibreFinanceKimai\Service\KimaiHoursSource;
use OCA\LibreFinanceKimai\Tests\Unit\Domain\TimesheetMapperTest;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\Security\ICredentialsManager;

/**
 * The connector's source on a synthetic workspace (module tables lfcp_*,
 * connector tables lfkm_*) and a fake Kimai: it maps the entries, refuses
 * what it cannot map, and leaves which entries count and the contracts to
 * the module's time tracker rules, that is to the policy an app registered.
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
			// The connector's Kimai settings.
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

	/** The time tracker rules, with $policy registered by another app (or none). */
	private function rules(?TimeTrackerPolicy $policy): TimeTrackerRules {
		$db = $this->db();
		$finance = $this->createStub(FinanceApi::class);
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1767225600);
		$dispatcher = new class($policy) implements IEventDispatcher {
			public function __construct(private ?TimeTrackerPolicy $policy) {
			}

			public function dispatchTyped(Event $event): void {
				if ($this->policy !== null && $event instanceof RegisterProductionProvidersEvent) {
					$event->registerTimeTrackerPolicy($this->policy);
				}
			}
		};
		return new TimeTrackerRules(new SettingsService($db, $finance, $time), new ProviderRegistry($dispatcher));
	}

	private function source(?TimeTrackerPolicy $policy = null): KimaiHoursSource {
		$db = $this->db();
		$finance = $this->createStub(FinanceApi::class);
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1767225600);
		$credentials = $this->createStub(ICredentialsManager::class);
		$credentials->method('retrieve')->willReturn(['baseUrl' => 'https://kimai.example.invalid', 'token' => 'synthetic-token']);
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
		$directory = new ProductionDirectory($members, new ActiveMembers($members), $finance);
		return new KimaiHoursSource(new ConnectionService($db, $credentials, $time), new CustomerMapService($db, $directory, $time),
			new KimaiClient($clients), $directory, $this->rules($policy));
	}

	/** @param array<array-key, mixed> $body */
	private function response(array $body, array $headers = [], int $status = 200): IResponse {
		$response = $this->createStub(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn(json_encode($body));
		$response->method('getHeader')->willReturnCallback(static fn (string $key): string => $headers[$key] ?? '');
		return $response;
	}

	/** @return array<string, mixed> the source's answer and the Kimai calls */
	private function fetch(?TimeTrackerPolicy $policy = null, bool $contracted = true): array {
		$source = $this->source($policy);
		$this->calls = [];
		$result = $source->fetch(self::SPACE, self::MONTH, ['contracted' => $contracted]);
		$result['calls'] = $this->calls;
		return $result;
	}

	/** @return list<array<string, mixed>> */
	private function month(): array {
		// 2 h on budgeted project 100 of external customer 1000, 1 h on internal customer 2000, 3 h on
		// unbudgeted project 101 and 1 h on project 102 that starts next month, one running entry (skipped).
		return [
			TimesheetMapperTest::sheet(1, 10, 100, 1000, 2 * self::H),
			TimesheetMapperTest::sheet(2, 10, 200, 2000, self::H),
			TimesheetMapperTest::sheet(3, 10, 101, 1000, 3 * self::H),
			TimesheetMapperTest::sheet(4, 10, 102, 1000, self::H),
			TimesheetMapperTest::sheet(5, 10, 100, 1000, 0, end: null),
		];
	}

	public function testWithoutAPolicyEveryMappedEntryCountsAndNoContractIsDerived(): void {
		$this->timesheets = $this->month();
		$result = $this->fetch();
		self::assertSame([[1, self::EXTERNAL, 2 * self::H], [2, self::INTERNAL, self::H], [3, self::EXTERNAL, 3 * self::H],
			[4, self::EXTERNAL, self::H]],
			array_map(static fn (array $h): array => [$h['row'], $h['contactId'], $h['seconds']], $result['hours']));
		self::assertSame(1, $result['skipped']);
		self::assertNull($result['contracts']);
		self::assertSame([], $result['errors']);
		// No project or customer detail is read.
		self::assertSame(['/api/timesheets'], array_keys($result['calls']));
	}

	public function testTheRegisteredPolicyDecidesWhatCountsAndTheContracts(): void {
		$this->timesheets = $this->month();
		// A policy that keeps the entries of budgeted projects, reading each project and customer once.
		$policy = new class implements TimeTrackerPolicy {
			/** @var list<array<string, mixed>> */
			public array $seen = [];

			public function id(): string {
				return 'synthetic';
			}

			public function apply(int $spaceId, string $competence, array $entries, \Closure $project, \Closure $customer,
				bool $contracted, array $internal): array {
				$this->seen[] = [$spaceId, $competence, $contracted, $internal];
				$kept = [];
				$budgets = [];
				foreach ($entries as $e) {
					if (isset($internal[$e['contactId']])) {
						$kept[] = $e;
						continue;
					}
					$budgets[$e['projectId']] ??= (int)($project($e['projectId'])['timeBudget'] ?? 0);
					if ($budgets[$e['projectId']] > 0 && $e['projectId'] !== 102) {
						$kept[] = $e;
					}
				}
				$contracts = $contracted ? [$kept[0]['contactId'] => (int)$customer($kept[0]['customerId'])['timeBudget']] : null;
				return ['entries' => $kept, 'dropped' => count($entries) - count($kept), 'contracts' => $contracts];
			}
		};
		foreach ([true, false] as $contracted) {
			$result = $this->fetch($policy, $contracted);
			self::assertSame([[1, self::EXTERNAL, 2 * self::H], [2, self::INTERNAL, self::H]],
				array_map(static fn (array $h): array => [$h['row'], $h['contactId'], $h['seconds']], $result['hours']));
			// The running entry and the two the policy dropped.
			self::assertSame(3, $result['skipped']);
			self::assertSame($contracted ? [self::EXTERNAL => 40 * self::H] : null, $result['contracts']);
			self::assertSame([], $result['errors']);
			self::assertSame(1, $result['calls']['/api/projects/100']);
			self::assertSame($contracted ? 1 : null, $result['calls']['/api/customers/1000'] ?? null);
			// The workspace's internal contacts are passed to the policy.
			self::assertSame([self::SPACE, self::MONTH, $contracted, [self::INTERNAL => true]], end($policy->seen));
		}
	}

	public function testRefusesUnlinkedUsersAndUnmappedCustomers(): void {
		$this->timesheets = [
			TimesheetMapperTest::sheet(1, 12, 100, 1000, self::H),
			TimesheetMapperTest::sheet(2, 10, 100, 3000, self::H),
			TimesheetMapperTest::sheet(3, 12, 100, 3000, self::H),
		];
		$result = $this->fetch();
		self::assertSame(['kimai_user_not_linked', 'customer_not_mapped'], array_column($result['errors'], 'code'));
		self::assertSame([], $result['hours']);
	}

	public function testRefusesAMemberInactiveInTheCompetence(): void {
		$this->timesheets = [
			TimesheetMapperTest::sheet(1, 11, 100, 1000, self::H),
			TimesheetMapperTest::sheet(2, 11, 100, 1000, self::H),
			TimesheetMapperTest::sheet(3, 10, 100, 1000, self::H),
		];
		$result = $this->fetch();
		self::assertSame([['row' => 1, 'column' => 'user', 'code' => 'member_inactive', 'reference' => '2']], $result['errors']);
	}
}
