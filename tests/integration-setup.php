<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
// Installed-Nextcloud suite, first part: run from apps/librefinance_kimai with LibreFinance and the
// cooperative production module 0.8 installed and THIS APP NOT YET ENABLED. It configures Kimai in the
// module (as before this app existed); tests/integration.php then checks what enabling this app
// took over. Synthetic data only.
if (!defined('OC_CONSOLE')) {
	define('OC_CONSOLE', 1);
}
require_once dirname(__DIR__, 3) . '/lib/base.php';
require_once dirname(__DIR__, 2) . '/librefinance/tests/integration/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$module = 'librefinance_coop_production';
$tag = bin2hex(random_bytes(4));
$space = $t->check('create synthetic cooperative workspace', $a, 'POST', '/spaces',
	['name' => 'Synthetic Kimai connector ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$base = '/spaces/' . (int)$space['id'];
$t->check('enable cooperative production', $a, 'PUT', $base . '/modules/' . $module, ['enabled' => true], 200);
$contacts = [];
foreach (['member', 'external', 'internal', 'other'] as $name) {
	$contacts[$name] = (int)$t->check('create synthetic ' . $name . ' contact', $a, 'POST', $base . '/contacts',
		['name' => 'Synthetic ' . $name . ' ' . $tag, 'kind' => $name === 'member' ? 'vendor' : 'customer'], 201)['id'];
}
$cpf = (static function (string $body): string {
	for ($round = 0; $round < 2; $round++) {
		$sum = 0;
		$length = strlen($body);
		for ($i = 0; $i < $length; $i++) {
			$sum += (int)$body[$i] * ($length + 1 - $i);
		}
		$rest = $sum % 11;
		$body .= (string)($rest < 2 ? 0 : 11 - $rest);
	}
	return $body;
})('9' . (string)random_int(10000000, 99999999));
$member = $t->checkModule('register synthetic member', $a, $module, 'POST', $base . '/members',
	['contactId' => $contacts['member'], 'taxId' => $cpf, 'weight' => '1', 'contractedHours' => 160,
		'activeFrom' => '2026-01', 'dependents' => 0], 201);
$memberId = (int)($member['member']['id'] ?? 0);
$token = 'synthetic-' . bin2hex(random_bytes(12));
$t->checkModule('module saves the Kimai connection', $a, $module, 'PUT', $base . '/kimai',
	['baseUrl' => 'https://kimai.example.invalid', 'userField' => 'username', 'token' => $token], 200,
	static fn (array $v): bool => ($v['tokenSet'] ?? null) === true);
$t->checkModule('module links the member to a Kimai user', $a, $module, 'PUT', $base . '/members/' . $memberId . '/kimai',
	['kimaiUser' => 'synthetic17'], 200);
$t->checkModule('module maps a Kimai customer', $a, $module, 'PUT', $base . '/customer-mappings',
	['source' => 'kimai', 'externalId' => '41', 'contactId' => $contacts['external'], 'externalName' => 'Synthetic K'], 200);
$t->checkModule('module maps a CSV customer', $a, $module, 'PUT', $base . '/customer-mappings',
	['source' => 'csv', 'externalId' => 'SYN-' . $tag, 'contactId' => $contacts['other']], 200);
$t->checkModule('without the connector the module offers its own kimai source', $a, $module, 'GET', $base . '/capabilities',
	null, 200, static fn (array $v): bool => ($v['hoursSources'] ?? null) === ['csv', 'kimai']);
file_put_contents(sys_get_temp_dir() . '/lfkm-integration.json', json_encode([
	'spaceId' => (int)$space['id'], 'memberId' => $memberId, 'contacts' => $contacts, 'tag' => $tag, 'token' => $token,
], JSON_THROW_ON_ERROR));
$t->finish();
