<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# LibreFinance Kimai

Nextcloud app that connects a LibreFinance workspace to a
[Kimai](https://www.kimai.org/) time tracker for the
[cooperative production module](https://github.com/LibreCodeCoop/librefinance-cooperative-production).

It keeps, per workspace, the Kimai address and API token (the token only in
the Nextcloud credentials manager), the link of each cooperative member to a
Kimai user and the mapping of Kimai customers to LibreFinance contacts, and
registers the `kimai` hours source of the module: the module's
`POST /hours/{competence}/kimai` imports the month's timesheets through it.

Requires LibreFinance and LibreFinance Cooperative Production (0.8.5 or
later). Development preview.

## API

Every route passes the cooperative production module's gate (the module
enabled in the workspace and the manager role). See `openapi.json`.

| Route | |
| --- | --- |
| `GET`/`PUT /api/spaces/{spaceId}/connection` | Kimai address, member link field (`id`, `username` or `accountNumber`) and token (never returned) |
| `GET /api/spaces/{spaceId}/links`, `PUT /api/spaces/{spaceId}/members/{memberId}/link` | Link of each member to a Kimai user |
| `GET`/`PUT /api/spaces/{spaceId}/customers`, `DELETE /api/spaces/{spaceId}/customers/{mappingId}` | Kimai customer → LibreFinance contact |

The app lists these screens (`kimai`: `connection`, `customers`, `links`) in
the module's `GET /capabilities`, so the LibreFinance screens call these
routes instead of the module's.

The hours are imported with the module's `POST /hours/{competence}/kimai`.
Which entries count and the contracts derived from the Kimai time budgets
are the module's rules (`TimeTrackerRules`); this app only reads Kimai and
maps users and customers.

## Taking over from the module

Before this app, the module kept the Kimai settings itself. Installing or
upgrading this app copies, for each workspace this app has nothing of yet,
the module's Kimai connection, member links, Kimai customer mappings and API
token (the token under this app's credential key). The module's copy is left
in place; while this app is installed the module refuses to change it
(`409 kimai_managed_by_connector`) and imports through this app.

## Development

```sh
composer install
composer run lint
composer run test:unit
(cd vendor-bin/openapi-extractor && composer install) && composer run openapi
```

Unit tests use synthetic data only. They run against the module's code
(a development dependency), and check that this app's hours source answers
exactly as the module's own Kimai source. The installed-Nextcloud suite is
`tests/integration-setup.php` (before enabling this app) then
`tests/integration.php`.
