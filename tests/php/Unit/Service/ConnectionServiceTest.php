<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceKimai\Tests\Unit\Service;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service\DatabaseTestCase;
use OCA\LibreFinanceKimai\Service\ConnectionService;
use OCA\LibreFinanceKimai\Service\KimaiClient;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Security\ICredentialsManager;
use ReflectionMethod;
use SensitiveParameter;

/** Kimai connection storage against an in-memory database; synthetic URLs and tokens only. */
final class ConnectionServiceTest extends DatabaseTestCase {
	private const SPACE = 7;
	private const BASE = 'https://kimai.example.invalid';
	private const TOKEN = 'synthetic-token-old';

	/** @var array<string, mixed> credential identifier → stored value */
	private array $credentials = [];
	private bool $failStore = false;

	private function service(): ConnectionService {
		$credentials = $this->createStub(ICredentialsManager::class);
		$credentials->method('retrieve')->willReturnCallback(fn (string $uid, string $id): mixed => $this->credentials[$id] ?? null);
		$credentials->method('store')->willReturnCallback(function (string $uid, string $id, mixed $value): void {
			if ($this->failStore) {
				throw new \RuntimeException('synthetic credentials failure');
			}
			$this->credentials[$id] = $value;
		});
		$credentials->method('delete')->willReturnCallback(function (string $uid, string $id): int {
			$had = isset($this->credentials[$id]);
			unset($this->credentials[$id]);
			return $had ? 1 : 0;
		});
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1767225600);
		return new ConnectionService($this->db(), $credentials, $time);
	}

	private function configured(): ConnectionService {
		$service = $this->service();
		$service->save(self::SPACE, self::BASE, 'id', self::TOKEN, 'synthetic-manager');
		$this->writes = [];
		return $service;
	}

	private function storedToken(): ?string {
		return $this->credentials['librefinance_kimai/connection/' . self::SPACE]['token'] ?? null;
	}

	public function testTheTokenIsStoredWithItsBaseUrl(): void {
		$this->configured();
		self::assertSame(['baseUrl' => self::BASE, 'token' => self::TOKEN],
			$this->credentials['librefinance_kimai/connection/' . self::SPACE]);
	}

	public function testATokenSavedForAnotherAddressIsNeverUsed(): void {
		$service = $this->configured();
		// What a fetch overlapping a change of address could read: the new
		// address with the token of the old one.
		$this->credentials['librefinance_kimai/connection/' . self::SPACE]
			= ['baseUrl' => 'https://old.example.invalid', 'token' => 'synthetic-token-other'];
		self::assertFalse($service->get(self::SPACE)['tokenSet']);
		try {
			$service->connection(self::SPACE);
			self::fail('expected kimai_not_configured');
		} catch (DomainException $e) {
			self::assertSame('kimai_not_configured', $e->getMessage());
		}
		// A plain token without its address is not used either.
		$this->credentials['librefinance_kimai/connection/' . self::SPACE] = 'synthetic-token-plain';
		self::assertFalse($service->get(self::SPACE)['tokenSet']);
	}

	public function testAFailedTokenWriteKeepsTheSavedConnection(): void {
		$service = $this->configured();
		$this->failStore = true;
		try {
			$service->save(self::SPACE, 'https://kimai2.example.invalid', 'username', 'synthetic-token-new', 'synthetic-manager');
			self::fail('expected the credentials failure');
		} catch (\RuntimeException $e) {
			self::assertSame('synthetic credentials failure', $e->getMessage());
		}
		self::assertSame(['baseUrl' => self::BASE, 'userField' => 'id', 'token' => self::TOKEN],
			$service->connection(self::SPACE));
	}

	public function testChangingTheBaseUrlWithoutATokenIsRefusedAndChangesNothing(): void {
		$service = $this->configured();
		foreach (['https://attacker.example.invalid', 'https://kimai.example.invalid/other', 'https://kimai.example.invalid:8443'] as $url) {
			try {
				$service->save(self::SPACE, $url, 'username', null, 'synthetic-manager');
				self::fail('expected kimai_token_required for ' . $url);
			} catch (DomainException $e) {
				self::assertSame('kimai_token_required', $e->getMessage());
			}
		}
		self::assertSame([], $this->writes);
		self::assertSame(self::TOKEN, $this->storedToken());
		$settings = $service->get(self::SPACE);
		self::assertSame(self::BASE, $settings['baseUrl']);
		self::assertSame('id', $settings['userField']);
		self::assertSame(self::BASE, $service->connection(self::SPACE)['baseUrl']);
	}

	public function testSameNormalizedBaseUrlKeepsTheStoredToken(): void {
		$service = $this->configured();
		$settings = $service->save(self::SPACE, ' ' . self::BASE . '/api/ ', 'username', null, 'synthetic-manager');
		self::assertTrue($settings['tokenSet']);
		self::assertSame('username', $settings['userField']);
		self::assertSame(['baseUrl' => self::BASE, 'userField' => 'username', 'token' => self::TOKEN],
			$service->connection(self::SPACE));
	}

	public function testNewBaseUrlWithNewTokenReplacesBoth(): void {
		$service = $this->configured();
		$service->save(self::SPACE, 'https://kimai2.example.invalid', 'id', 'synthetic-token-new', 'synthetic-manager');
		self::assertSame(['baseUrl' => 'https://kimai2.example.invalid', 'userField' => 'id', 'token' => 'synthetic-token-new'],
			$service->connection(self::SPACE));
	}

	public function testNewBaseUrlWithEmptyTokenRemovesIt(): void {
		$service = $this->configured();
		$settings = $service->save(self::SPACE, 'https://kimai2.example.invalid', 'id', '', 'synthetic-manager');
		self::assertFalse($settings['tokenSet']);
		self::assertSame('https://kimai2.example.invalid', $settings['baseUrl']);
		self::assertNull($this->storedToken());
		// Without a stored token there is nothing to leak: the address may change again without one.
		$settings = $service->save(self::SPACE, 'https://kimai3.example.invalid', 'id', null, 'synthetic-manager');
		self::assertSame('https://kimai3.example.invalid', $settings['baseUrl']);
		self::assertFalse($settings['tokenSet']);
	}

	public function testFirstSaveWithoutTokenIsAllowed(): void {
		$settings = $this->service()->save(self::SPACE, self::BASE, 'id', null, 'synthetic-manager');
		self::assertTrue($settings['configured']);
		self::assertFalse($settings['tokenSet']);
	}

	public function testTokenRequiredRule(): void {
		self::assertTrue(ConnectionService::tokenRequired(self::BASE, true, 'https://other.example.invalid', null));
		self::assertFalse(ConnectionService::tokenRequired(self::BASE, true, self::BASE, null));
		self::assertFalse(ConnectionService::tokenRequired(self::BASE, true, 'https://other.example.invalid', 'synthetic'));
		self::assertFalse(ConnectionService::tokenRequired(self::BASE, true, 'https://other.example.invalid', ''));
		self::assertFalse(ConnectionService::tokenRequired(self::BASE, false, 'https://other.example.invalid', null));
		self::assertFalse(ConnectionService::tokenRequired(null, true, self::BASE, null));
	}

	public function testTokenParametersAreSensitive(): void {
		$methods = [[ConnectionService::class, 'save'], [ConnectionService::class, 'tokenRequired'],
			[KimaiClient::class, 'timesheets'], [KimaiClient::class, 'customer'], [KimaiClient::class, 'project'],
			[KimaiClient::class, 'collection'], [KimaiClient::class, 'detail'], [KimaiClient::class, 'get']];
		foreach ($methods as [$class, $method]) {
			$tokens = array_values(array_filter((new ReflectionMethod($class, $method))->getParameters(),
				static fn (\ReflectionParameter $p): bool => $p->getName() === 'token'));
			self::assertCount(1, $tokens, $class . '::' . $method);
			self::assertCount(1, $tokens[0]->getAttributes(SensitiveParameter::class), $class . '::' . $method);
		}
	}
}
