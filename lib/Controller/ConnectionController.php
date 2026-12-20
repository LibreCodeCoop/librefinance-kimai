<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceKimai\Controller;

use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionDirectory;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionGate;
use OCA\LibreFinanceKimai\ResponseDefinitions;
use OCA\LibreFinanceKimai\Service\ConnectionService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceKimaiError from ResponseDefinitions
 * @psalm-import-type LibreFinanceKimaiConnection from ResponseDefinitions
 * @psalm-import-type LibreFinanceKimaiLinkList from ResponseDefinitions
 * @psalm-import-type LibreFinanceKimaiLinkResult from ResponseDefinitions
 */
final class ConnectionController extends ApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		ProductionGate $gate,
		private ConnectionService $connections,
		private ProductionDirectory $directory,
	) {
		parent::__construct($appName, $request, $gate);
	}

	/**
	 * Get the Kimai connection of a workspace; the API token is never returned
	 *
	 * @param int $spaceId Workspace identifier
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceKimaiConnection, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceKimaiError, array{}>
	 *
	 * 200: Base URL, member link field and whether a token is stored
	 * 401: Authentication required
	 * 403: Manager role required or cooperative production module disabled
	 * 404: Workspace or module not found
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/connection')]
	public function show(int $spaceId): JSONResponse {
		return $this->gated($spaceId, fn (): array => $this->connections->get($spaceId));
	}

	/**
	 * Save the Kimai connection of a workspace
	 *
	 * @param int $spaceId Workspace identifier
	 * @param string $baseUrl HTTPS address of the Kimai installation, without /api, query or credentials
	 * @param string $userField Kimai user attribute stored in the member links: id, username or accountNumber
	 * @param ?string $token Kimai API token, stored encrypted in the Nextcloud credentials manager; null keeps the stored token (refused with kimai_token_required when the base URL changes while a token is stored), an empty string removes it
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceKimaiConnection, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceKimaiError, array{}>
	 *
	 * 200: Connection saved
	 * 401: Authentication required
	 * 403: Manager role required or cooperative production module disabled
	 * 404: Workspace or module not found
	 * 409: Concurrent first save
	 * 422: Invalid base URL, user field or token, or a new base URL without a token
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/connection')]
	public function update(int $spaceId, string $baseUrl, string $userField = 'id',
		#[\SensitiveParameter] ?string $token = null): JSONResponse {
		return $this->gated($spaceId, fn (string $uid): array => $this->connections->save($spaceId, $baseUrl, $userField,
			$token, $uid));
	}

	/**
	 * List the links of members to Kimai users
	 *
	 * @param int $spaceId Workspace identifier
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceKimaiLinkList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceKimaiError, array{}>
	 *
	 * 200: Links ordered by member
	 * 401: Authentication required
	 * 403: Manager role required or cooperative production module disabled
	 * 404: Workspace or module not found
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/links')]
	public function links(int $spaceId): JSONResponse {
		return $this->gated($spaceId, fn (): array => ['links' => $this->connections->links($spaceId)]);
	}

	/**
	 * Link a cooperative member to a Kimai user, or remove the link
	 *
	 * @param int $spaceId Workspace identifier
	 * @param int $memberId Cooperative member identifier
	 * @param ?string $kimaiUser Value of the configured Kimai user field (id, username or accountNumber), at most 190 characters; null removes the link
	 * @return JSONResponse<Http::STATUS_OK, LibreFinanceKimaiLinkResult, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceKimaiError, array{}>
	 *
	 * 200: Link saved or removed
	 * 401: Authentication required
	 * 403: Manager role required or cooperative production module disabled
	 * 404: Workspace, module or member not found
	 * 409: Kimai user already linked to another member
	 * 422: Invalid Kimai user
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/members/{memberId}/link')]
	public function link(int $spaceId, int $memberId, ?string $kimaiUser = null): JSONResponse {
		return $this->gated($spaceId, function (string $uid) use ($spaceId, $memberId, $kimaiUser): array {
			$this->directory->requireMember($spaceId, $memberId);
			return $this->connections->link($spaceId, $memberId, $kimaiUser, $uid);
		});
	}
}
