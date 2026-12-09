# AutoAlt TYPO3 1.0.11 release preparation

This branch prepares the approved upload-security, file-permission and
restricted-editor performance improvements for public version 1.0.11. See
[CHANGELOG.md](CHANGELOG.md) for release notes. Version 1.0.10 was withdrawn
and its release reference must not be reused for this source.

The public repository uses a protected main branch. A maintainer must review and
merge the synchronization PR before a public tag or GitHub release is created.
Opening this PR does not publish a Composer or TER release.

## Validation and packaging

Release preparation checks on 9 December 2026 passed on PHP 8.3.36 with
TYPO3 13.4.40 and 14.3.12: 103 unit tests / 5,630 assertions, 14 SQLite security
integration tests / 120 assertions, and 76 privacy checks on each version.
Composer validation and PHP/YAML lint passed. TYPO3 14 reports the existing
website-domain lookup deprecation. Composer plugins were disabled in the
isolated validation environment; these checks do not certify installer-plugin
behavior or replace the completed development-site manual testing.

Run `composer test` with `pdo_sqlite` enabled on supported TYPO3 13.4 and 14.3.
The suite includes unit, SQL security integration and mocked privacy checks.
Review file-mount visibility, frontend/backend uploads, field/language
permissions, live-workspace restrictions and normal generation on a development
installation. Automated tests must not use real API credits.

After the maintainer merges the public PR, create an unused annotated `v1.0.11`
tag from its public merge commit. Build the customer ZIP with `git archive`
from that tag, with extension files at the archive root. Verify integrity,
version, excluded development files and production-file equivalence with the
approved source. Publish the ZIP and SHA-256 checksum in the public GitHub
release, then verify Packagist resolution.

The extension owner uploads the final public-tag ZIP through their TYPO3 TER
account and verifies the listing separately. TER is not updated by GitHub or
Composer publication.

## Upgrade

No database schema migration is required. Rebuild the TYPO3 service container
and flush caches so new constructor dependencies are loaded:

```bash
vendor/bin/typo3 cache:flush
vendor/bin/typo3 cache:warmup
```

Automatic upload generation/renaming requires an authenticated backend request
and suitable permissions; frontend and CLI uploads do not trigger it. Metadata
generation/writes require the live workspace, permitted fields and target
languages. History and statistics respect file mounts. Existing diagnostic
consent and site-language selection remain unchanged.
