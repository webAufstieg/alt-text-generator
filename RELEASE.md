# AutoAlt TYPO3 1.0.12 release preparation

Version 1.0.12 fixes site-language resolution for referenced files in multi-site
installations and caches table-schema validation per HTTP request, mapped
connection and table. See [CHANGELOG.md](CHANGELOG.md) for the release notes.

## Validation and scope

Run `composer test` with `pdo_sqlite` enabled on supported TYPO3 13.4 and 14.3.
The suite covers ordinary and representative custom-table references, configured
language IDs, shared-site conflicts, fallback behaviour, generation workflows
and request-cache isolation. Provider, FAL and DataHandler boundaries are mocked;
these checks do not replace a full site's manual validation. The original fix's
German and English generation/history results were confirmed manually on TYPO3
14.3.5; the later cache follow-up has automated coverage.

The source schema check accepts registered TCA tables only, checks real uid/pid
columns, keeps record values bound, and skips unavailable references safely.
Only schema information is cached. File permissions, record lookups and language
selection remain fresh. Unreferenced multi-site uploads keep their previous
fallback; parent traversal for collection rows with pid 0 remains unsupported.

## Public publication

A maintainer must review and merge the synchronization PR before a public tag
or release is created. After the merge, create unused annotated tag `v1.0.12`
from that public merge commit. Build the customer ZIP with `git archive` from
the tag, with extension files at its root. Verify the version, archive integrity,
SHA-256 checksum, development-file exclusions and production-file equivalence
with the approved source. Publish the ZIP/checksum and verify Packagist indexes
the public commit. A GitHub release does not upload an extension to TYPO3 TER;
the extension owner uploads through their account and verifies TER separately.

## Upgrade

No database schema migration is required. Rebuild the service container and
flush TYPO3 caches after updating:

```bash
vendor/bin/typo3 cache:flush
vendor/bin/typo3 cache:warmup
```

Version 1.0.10 remains withdrawn; do not reuse its tag or release reference.
