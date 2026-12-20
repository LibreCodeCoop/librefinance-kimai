<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceKimai;

/**
 * Native OpenAPI response types of the Kimai connector.
 *
 * @psalm-type LibreFinanceKimaiError = array{error: string}
 *
 * @psalm-type LibreFinanceKimaiConnection = array{
 *     configured: bool,
 *     baseUrl: ?string,
 *     userField: 'id'|'username'|'accountNumber',
 *     tokenSet: bool,
 *     updatedBy: ?string,
 *     updatedAt: ?int,
 * }
 *
 * @psalm-type LibreFinanceKimaiLink = array{
 *     memberId: int,
 *     kimaiUser: string,
 *     updatedBy: string,
 *     updatedAt: int,
 * }
 *
 * @psalm-type LibreFinanceKimaiLinkList = array{
 *     links: list<LibreFinanceKimaiLink>,
 * }
 *
 * @psalm-type LibreFinanceKimaiLinkResult = array{
 *     memberId: int,
 *     kimaiUser: ?string,
 * }
 *
 * @psalm-type LibreFinanceKimaiCustomer = array{
 *     id: int,
 *     kimaiCustomerId: string,
 *     kimaiCustomerName: ?string,
 *     contactId: int,
 *     updatedBy: string,
 *     updatedAt: int,
 * }
 *
 * @psalm-type LibreFinanceKimaiCustomerList = array{
 *     customers: list<LibreFinanceKimaiCustomer>,
 * }
 */
final class ResponseDefinitions {
}
