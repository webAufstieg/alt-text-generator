# Security regression tests

`composer test` includes unit tests, SQL integration tests and the privacy suite.
PHP 8.2+, the extension's normal TYPO3 dependencies, and `pdo_sqlite` are required
to execute all suites. The SQL tests explicitly skip when SQLite is unavailable;
such a run is not complete release validation.

```bash
vendor/bin/phpunit --testsuite Unit
vendor/bin/phpunit --testsuite SecurityIntegration
php Tests/Privacy/run.php
```

The unit tests exercise real extension services, TYPO3 requests and upload events,
with HTTP, persistence and FAL adapters mocked. They cover frontend/anonymous
upload denial, authorized metadata generation and rename, configuration controls,
permission revocation during API requests, metadata table/field/language/workspace
restrictions, bounded folder discovery, duplicate/cycle detection, and Core AJAX
module registrations. No production image or real API request is involved.

The SQL integration suite uses real TYPO3/Doctrine queries against in-memory
SQLite, with FAL access mocked. It verifies restricted history, matching totals,
pagination, filters, language choices, rename/dashboard statistics, missing files,
and localized metadata updates without altering the source record. These tests
do not boot a full TYPO3 backend or an EXT:form frontend upload.

TYPO3 14.3 reports a pre-existing deprecation in the unchanged website-domain
lookup (`GeneralUtility::getIndpEnv()`). It does not cause test failures, but
needs replacing before support for TYPO3 15.
