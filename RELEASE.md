# Releasing Alt Text Generator - AutoAlt.ai

Version **1.0.10** prepares the upload and permission security fixes recorded in
CHANGELOG.md. Upload automation requires an authenticated, authorized backend
request. Metadata writes respect file/table/field/language permissions and are
restricted to the live workspace. History, statistics and pagination are scoped
to readable files. Folder discovery has a shared 5,000 examined-file budget.

No schema migration is required. Flush TYPO3 caches and rebuild the service
container after installing the update. Editors requesting image titles need
permission to edit the title field; target languages must also be permitted.
Site-language selection and default-off telemetry consent remain unchanged.

## Validate

Install development dependencies and run `composer test` on TYPO3 13.4 and the
supported TYPO3 14.3 release. Enable `pdo_sqlite` so SecurityIntegration executes
instead of skipping. Automated tests mock external requests and use no credits.
The SQL integration suite uses real queries against in-memory SQLite with FAL
access adapters mocked. See Tests/Unit/Security/README.md.

Before publishing, verify actual EXT:form frontend uploads produce no requests or
renames, authorized backend uploads still work, limited file mounts restrict all
history/statistics, field/language restrictions block writes and paid requests,
non-live workspaces cannot write metadata, and large selections are bounded and
report truncation. Smoke-test generation, translations, rename/undo, diagnostics
and German/English interfaces. Automated service and SQL tests do not replace
these staging checks.

## Publish approved source

1. Review approved development changes in the release branch while preserving
   this repository's history, tests and public documentation. Compare production
   file contents with the approved source; investigate any difference.
2. Run both test matrices and inspect the package for internal reports, local
   paths or credentials. Keep all customer links pointed at this public repo.
3. Merge the release branch, create a new immutable `v1.0.10` tag and build a
   root-layout ZIP with `git archive`. Include composer.json, ext_emconf.php,
   Classes, Configuration, Resources and other required extension files.
4. Verify ZIP integrity, versions, production-file equivalence and SHA-256.
   Tests stay in Git but are excluded from the distribution archive.
5. Publish the GitHub Release with the ZIP and checksum. Verify Packagist indexes
   1.0.10 at the intended public commit. GitHub publication does not upload to TER.
6. The extension owner uploads the public ZIP through the TYPO3 TER account and
   verifies the public listing separately.

The package name is `autoaltai/alt-text-generator`; the extension key remains
`alt_text_generator`. Never move published tags or replace release source with
unreviewed changes. Until publication completes, this branch is release
preparation rather than an available Composer/TER release.
