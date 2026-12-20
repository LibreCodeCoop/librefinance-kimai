<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceKimai\Controller;

use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionGate;
use OCA\LibreFinanceKimai\ResponseDefinitions;
use OCA\LibreFinanceKimai\Service\CustomerMapService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceKimaiError from ResponseDefinitions
 * @psalm-import-type LibreFinanceKimaiCustomer from ResponseDefinitions
 * @psalm-import-type LibreFinanceKimaiCustomerList from ResponseDefinitions
 */
final class CustomerController extends ApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		ProductionGate $gate,
		private CustomerMapService $customers,
	) {
		parent::__construct($appName, $request, $gate);
	}

	/**
	 * List the mappings of Kimai customers to LibreFinance contacts
	 *
	 * @param int $spaceId Workspace identifier
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceKimaiCustomerList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceKimaiError, array{}>
	 *
	 * 200: Mappings ordered by Kimai customer ID
	 * 401: Authentication required
	 * 403: Manager role required or cooperative production module disabled
	 * 404: Workspace or module not found
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/customers')]
	public function index(int $spaceId): JSONResponse {
		return $this->gated($spaceId, fn (): array => ['customers' => $this->customers->list($spaceId)]);
	}

	/**
	 * Map a Kimai customer to an active LibreFinance contact, replacing its previous mapping
	 *
	 * @param int $spaceId Workspace identifier
	 * @param string $kimaiCustomerId Numeric Kimai customer ID
	 * @param int $contactId Active LibreFinance contact of the workspace
	 * @param ?string $kimaiCustomerName Optional label of the Kimai customer, at most 255 characters
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceKimaiCustomer, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceKimaiError, array{}>
	 *
	 * 200: Mapping saved
	 * 401: Authentication required
	 * 403: Manager role required or cooperative production module disabled
	 * 404: Workspace, module or contact not found
	 * 409: Concurrent first save
	 * 422: Invalid Kimai customer ID or name
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/customers')]
	public function save(int $spaceId, string $kimaiCustomerId, int $contactId,
		?string $kimaiCustomerName = null): JSONResponse {
		return $this->gated($spaceId, fn (string $uid): array => $this->customers->save($spaceId, $kimaiCustomerId,
			$contactId, $kimaiCustomerName, $uid));
	}

	/**
	 * Remove a Kimai customer mapping
	 *
	 * @param int $spaceId Workspace identifier
	 * @param int $mappingId Mapping identifier
	 * @return JSONResponse<Http::STATUS_OK, array{deleted: bool}, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceKimaiError, array{}>
	 *
	 * 200: Mapping removed; imported hours keep their contact
	 * 401: Authentication required
	 * 403: Manager role required or cooperative production module disabled
	 * 404: Workspace, module or mapping not found
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/customers/{mappingId}')]
	public function delete(int $spaceId, int $mappingId): JSONResponse {
		return $this->gated($spaceId, function () use ($spaceId, $mappingId): array {
			$this->customers->delete($spaceId, $mappingId);
			return ['deleted' => true];
		});
	}
}
