<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceKimai\Controller;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionGate;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Every action passes the cooperative production module's gate
 * (ProductionGate: the module enabled in the workspace and the manager role)
 * before any work, as the module's own routes. Errors become stable
 * `{error: code}` bodies.
 */
abstract class ApiController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private ProductionGate $gate,
	) {
		parent::__construct($appName, $request);
	}

	/** @param callable(string): array<string, mixed> $work receives the current user ID */
	protected function gated(int $spaceId, callable $work): JSONResponse {
		try {
			return new JSONResponse($work($this->gate->require($spaceId)));
		} catch (DomainException $e) {
			return new JSONResponse(['error' => $e->getMessage()], self::status($e->getMessage()));
		}
	}

	public static function status(string $code): int {
		return match ($code) {
			'authentication_required' => 401,
			'permission_denied', 'module_disabled' => 403,
			'space_not_found', 'module_not_found', 'contact_not_found', 'member_not_found', 'mapping_not_found' => 404,
			'concurrent_change', 'kimai_user_conflict' => 409,
			default => 422,
		};
	}
}
