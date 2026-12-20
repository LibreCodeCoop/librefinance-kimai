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

## Development

```sh
composer install
composer run lint
composer run test:unit
(cd vendor-bin/openapi-extractor && composer install) && composer run openapi
```

Unit tests use synthetic data only.
