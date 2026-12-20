<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
// Installed-Nextcloud suite, second part: run from apps/librefinance_kimai after
// tests/integration-setup.php and after enabling this app. Synthetic data only.
if (!defined('OC_CONSOLE')) {
	define('OC_CONSOLE', 1);
}
require_once dirname(__DIR__, 3) . '/lib/base.php';
require_once dirname(__DIR__, 2) . '/librefinance/tests/integration/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinanceKimai\Migration\CopyFromProductionModule;
use OCP\Migration\IOutput;
use OCP\Security\ICredentialsManager;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_kimai';
$module = 'librefinance_coop_production';
$state = json_decode((string)file_get_contents(sys_get_temp_dir() . '/lfkm-integration.json'), true, 8, JSON_THROW_ON_ERROR);
$spaceId = (int)$state['spaceId'];
$memberId = (int)$state['memberId'];
$contacts = $state['contacts'];
$base = '/spaces/' . $spaceId;
$credentials = \OCP\Server::get(ICredentialsManager::class);

// What enabling the app took over from the module.
$t->checkModule('connection copied from the module', $a, $app, 'GET', $base . '/connection', null, 200,
	static fn (array $v): bool => ($v['configured'] ?? null) === true && ($v['baseUrl'] ?? null) === 'https://kimai.example.invalid'
		&& ($v['userField'] ?? null) === 'username' && ($v['tokenSet'] ?? null) === true
		&& !str_contains(json_encode($v), $state['token']));
$t->record('token copied under the connector\'s key, the module\'s kept',
	$credentials->retrieve('', 'librefinance_kimai/connection/' . $spaceId)
		=== ['baseUrl' => 'https://kimai.example.invalid', 'token' => $state['token']]
	&& $credentials->retrieve('', 'librefinance_coop_production/kimai/' . $spaceId) === $state['token'], 'credentials');
$t->checkModule('member link copied', $a, $app, 'GET', $base . '/links', null, 200,
	static fn (array $v): bool => array_column($v['links'] ?? [], 'kimaiUser', 'memberId') === [$memberId => 'synthetic17']);
$customers = $t->checkModule('only the Kimai customer mapping copied', $a, $app, 'GET', $base . '/customers', null, 200,
	static fn (array $v): bool => count($v['customers'] ?? []) === 1 && ($v['customers'][0]['kimaiCustomerId'] ?? null) === '41'
		&& ($v['customers'][0]['contactId'] ?? null) === $contacts['external']
		&& ($v['customers'][0]['kimaiCustomerName'] ?? null) === 'Synthetic K');

// The module now uses the connector's source and leaves the Kimai settings to it.
$t->checkModule('the module offers the connector\'s kimai source and screens', $a, $module, 'GET', $base . '/capabilities', null, 200,
	static fn (array $v): bool => ($v['hoursSources'] ?? null) === ['csv', 'kimai']
		&& in_array(['key' => 'kimai', 'capabilities' => ['connection', 'customers', 'links']], $v['settings'] ?? [], true));
$t->checkModule('the module still reads its Kimai connection', $a, $module, 'GET', $base . '/kimai', null, 200);
$managed = static fn (array $v): bool => ($v['error'] ?? null) === 'kimai_managed_by_connector';
$t->checkModule('the module refuses to change the Kimai connection', $a, $module, 'PUT', $base . '/kimai',
	['baseUrl' => 'https://kimai.example.invalid', 'userField' => 'id'], 409, $managed);
$t->checkModule('the module refuses to change Kimai links', $a, $module, 'PUT', $base . '/members/' . $memberId . '/kimai',
	['kimaiUser' => 'synthetic18'], 409, $managed);
$t->checkModule('the module refuses to map Kimai customers', $a, $module, 'PUT', $base . '/customer-mappings',
	['source' => 'kimai', 'externalId' => '42', 'contactId' => $contacts['external']], 409, $managed);
$moduleMappings = $t->checkModule('module mappings', $a, $module, 'GET', $base . '/customer-mappings?source=kimai', null, 200);
$t->checkModule('the module refuses to remove a Kimai mapping', $a, $module, 'DELETE',
	$base . '/customer-mappings/' . (int)($moduleMappings['mappings'][0]['id'] ?? 0), null, 409, $managed);
$t->checkModule('the module still maps CSV customers', $a, $module, 'PUT', $base . '/customer-mappings',
	['source' => 'csv', 'externalId' => 'SYN2-' . $state['tag'], 'contactId' => $contacts['other']], 200);
$t->checkModule('an unreachable Kimai is a gateway error through the connector', $a, $module, 'POST',
	$base . '/hours/2026-05/kimai', [], 502, static fn (array $v): bool => in_array($v['error'] ?? null,
		['kimai_request_failed', 'kimai_unauthorized'], true) && !str_contains(json_encode($v), $state['token']));

// The connector's own routes.
$t->checkModule('plain HTTP refused', $a, $app, 'PUT', $base . '/connection',
	['baseUrl' => 'http://kimai.example.invalid', 'token' => 'x'], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'invalid_base_url');
$t->checkModule('unknown user field refused', $a, $app, 'PUT', $base . '/connection',
	['baseUrl' => 'https://kimai.example.invalid', 'userField' => 'email'], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'invalid_user_field');
$t->checkModule('changing the address without a token refused', $a, $app, 'PUT', $base . '/connection',
	['baseUrl' => 'https://other-kimai.example.invalid'], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'kimai_token_required');
$t->checkModule('remove the connector\'s token', $a, $app, 'PUT', $base . '/connection',
	['baseUrl' => 'https://kimai.example.invalid', 'userField' => 'username', 'token' => ''], 200,
	static fn (array $v): bool => ($v['tokenSet'] ?? null) === false);
// The module still holds its own token: refusing means the import went through the connector.
$t->checkModule('the import uses the connector\'s connection', $a, $module, 'POST', $base . '/hours/2026-05/kimai', [], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'kimai_not_configured');
$t->checkModule('link another Kimai user', $a, $app, 'PUT', $base . '/members/' . $memberId . '/link',
	['kimaiUser' => 'synthetic18'], 200, static fn (array $v): bool => ($v['kimaiUser'] ?? null) === 'synthetic18');
$t->checkModule('link of an unknown member refused', $a, $app, 'PUT', $base . '/members/99999999/link',
	['kimaiUser' => 'synthetic19'], 404, static fn (array $v): bool => ($v['error'] ?? null) === 'member_not_found');
$t->checkModule('invalid Kimai user refused', $a, $app, 'PUT', $base . '/members/' . $memberId . '/link',
	['kimaiUser' => " \t "], 422);
$t->checkModule('map a Kimai customer', $a, $app, 'PUT', $base . '/customers',
	['kimaiCustomerId' => '42', 'contactId' => $contacts['internal']], 200,
	static fn (array $v): bool => ($v['kimaiCustomerId'] ?? null) === '42' && ($v['kimaiCustomerName'] ?? null) === null);
$t->checkModule('Kimai customer ID must be numeric', $a, $app, 'PUT', $base . '/customers',
	['kimaiCustomerId' => 'abc', 'contactId' => $contacts['internal']], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'invalid_external_id');
$t->checkModule('mapping to an unknown contact refused', $a, $app, 'PUT', $base . '/customers',
	['kimaiCustomerId' => '43', 'contactId' => 99999999], 404);
$t->checkModule('remove a mapping', $a, $app, 'DELETE', $base . '/customers/' . (int)($customers['customers'][0]['id'] ?? 0),
	null, 200);
$t->checkModule('a removed mapping is gone', $a, $app, 'DELETE', $base . '/customers/' . (int)($customers['customers'][0]['id'] ?? 0),
	null, 404, static fn (array $v): bool => ($v['error'] ?? null) === 'mapping_not_found');

// Running the copy again changes nothing: the workspace already has the connector's data.
$output = new class implements IOutput {
	public function debug(string $message): void {
	}

	public function info($message): void {
	}

	public function warning($message): void {
	}

	public function startProgress($max = 0): void {
	}

	public function advance($step = 1, $description = ''): void {
	}

	public function finishProgress(): void {
	}
};
\OCP\Server::get(CopyFromProductionModule::class)->run($output);
$t->checkModule('copying again keeps the connector\'s data', $a, $app, 'GET', $base . '/customers', null, 200,
	static fn (array $v): bool => array_column($v['customers'] ?? [], 'kimaiCustomerId') === ['42']);
$t->checkModule('copying again keeps the removed token removed', $a, $app, 'GET', $base . '/connection', null, 200,
	static fn (array $v): bool => ($v['tokenSet'] ?? null) === false);

// Access: the module's gate (manager role, module enabled, workspace member).
$t->checkModule('unknown workspace', $a, $app, 'GET', '/spaces/99999999/connection', null, 404);
$t->checkModule('non-member cannot see the connection', $b, $app, 'GET', $base . '/connection', null, 404);
$t->check('grant B viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('viewer cannot read the connection', $b, $app, 'GET', $base . '/connection', null, 403);
$t->checkModule('viewer cannot read the links', $b, $app, 'GET', $base . '/links', null, 403);
$t->checkModule('viewer cannot read the customers', $b, $app, 'GET', $base . '/customers', null, 403);
$t->check('grant B operator', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$t->checkModule('operator cannot change the connection', $b, $app, 'PUT', $base . '/connection',
	['baseUrl' => 'https://kimai.example.invalid', 'token' => 'x'], 403);
$t->checkModule('operator cannot link members', $b, $app, 'PUT', $base . '/members/' . $memberId . '/link',
	['kimaiUser' => 'synthetic20'], 403);
$t->checkModule('operator cannot map customers', $b, $app, 'PUT', $base . '/customers',
	['kimaiCustomerId' => '44', 'contactId' => $contacts['internal']], 403);
$t->check('disable cooperative production', $a, 'PUT', $base . '/modules/' . $module, ['enabled' => false], 200);
$t->checkModule('disabled module denies the connection', $a, $app, 'GET', $base . '/connection', null, 403);
$t->checkModule('disabled module denies the customers', $a, $app, 'DELETE', $base . '/customers/1', null, 403);
$t->check('reactivate cooperative production', $a, 'PUT', $base . '/modules/' . $module, ['enabled' => true], 200);
$t->checkModule('reactivated module allows the connection', $a, $app, 'GET', $base . '/connection', null, 200);
$t->finish();
