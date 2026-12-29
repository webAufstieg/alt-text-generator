..  include:: /Includes.rst.txt
..  _changelog:

=========
Changelog
=========

See the root CHANGELOG.md for the maintained Markdown history. Earlier release
notes are preserved below.

1.1.0 — 29 December 2026
-----------------------

- Raised the minimum TYPO3 version to 13.4 LTS; supported range is
  ``>=13.4 <14.4`` (Extension Manager: 13.4.0 through 14.3.99).
  TYPO3 13.0–13.3 installations must stay on the previous extension release.

- Added administrator-controlled Folder Restrictions with multiple FAL folder
  selections and optional subfolders. All folders remains the default.
- Applied scope to image statistics, bulk/Filelist selections, single-image
  generation, backend upload automation, history retries, translations and AI
  filenames. Existing TYPO3 permissions remain required.
- Empty or unavailable selections in selected mode block generation. Excluded
  files cause no generation/translation requests or generation credit usage.
  Existing metadata and history remain available under TYPO3 permissions.
- Added English/German labels, persistence and workflow regression coverage.
  Folder identifiers are excluded from diagnostics.
- Evaluated folder scope independently of editor parent-folder access, so an
  editor mounted below a selected recursive folder can process permitted files.
  Native file and metadata permissions remain enforced.
- Loaded the folder picker independently and prevented duplicate dialogs across
  multiple module evaluations.
- No database schema migration is required. Rebuild the TYPO3 service container
  and flush caches after deploying the complete extension.

1.0.12 — 10 December 2026
-------------------------

- Fixed site-language resolution for referenced images in multi-site installations
  when TCA does not explicitly declare the system ``pid`` field.
- Validate database ``uid``/``pid`` fields and safely skip unavailable reference
  tables/fields. Corrected the Core ``SiteNotFoundException`` import so a page
  without a configured site does not discard another valid reference.
- Cache reference-table schemas per HTTP request, mapped connection and table,
  including invalid schemas. New requests and CLI calls validate afresh; file
  permissions, record lookups and language selections remain uncached.
- Added language, shared-site, generation-workflow and cache-isolation tests.
  Existing single-site and unresolved-file fallback behaviour is unchanged.
  Parent traversal for collection records with ``pid = 0`` remains unsupported.
- No database schema migration is required. Flush caches and rebuild the TYPO3
  service container after updating.

1.0.11 — 9 December 2026
------------------------

- Restricted upload automation to authorized, authenticated backend requests.
- Checked read/rename access before paid AI filename requests and at rename time.
- Applied file access to history, statistics, filters, totals and pagination.
- Enforced metadata table, field, language and file permissions; writes are
  restricted to the live workspace and reject workspace/version records.
- Bounded folder selection discovery to 5,000 examined files, with paged folder
  traversal, duplicate detection, a folder budget and truncation reporting.
- Verified Filelist AJAX module access on TYPO3 13.4 and 14.3 and added security
  unit tests and SQL integration tests. No database schema change is required.
- Cached file-read permissions per backend request and user, and reused the
  filtered query across poor-filename scan chunks. Generation, renaming and
  metadata-write authorization remains fresh for each action.
- Added clearer English and German live-workspace messages and verified
  authenticated CLI behavior.
- Added request/user isolation and permission-count regression tests, and
  benchmarked restricted-editor pages with 20,000 indexed images.
- Rebuild the TYPO3 service container and flush caches after updating so new
  service dependencies are loaded.

1.0.10 — withdrawn
------------------

- The earlier 1.0.10 release was withdrawn. Its security changes and subsequent
  review improvements are included in 1.0.11; the 1.0.10 reference is not reused.

1.0.9 — 30 October 2026
----------------------

- Added all 562 German backend labels with English as the source and fallback.
- Localized progress counts, settings notifications, history language names,
  writing-style labels, error presentation and completion emails.
- Added the missing invalid-connection label and translated accessibility text.
- Documented backend-user language selection separately from site content and
  AI generation languages. Existing generation-language behavior is preserved.
- Added localization completeness, TYPO3 13/14 language-resolution and Fluid
  parser tests. No database migration is required; clear TYPO3 caches after updating.

1.0.8 — 28 October 2026
----------------------

- Added administrator-controlled, default-off telemetry with fresh consent checks.
- Added one-time support diagnostics with an exact report preview, explicit POST
  confirmation, CSRF protection, expiry, cancellation and replay protection.
- Removed API keys, free-text settings and raw error logs from diagnostic payloads.
- Improved Telemetry & Privacy placement and the diagnostic review/result screens;
  the JSON preview scrolls within a maximum height of 17rem.
- Added external-services documentation and privacy behavior checks. Maximum
  90-day backend retention remains pending and is not guaranteed by this release.
- No new database schema or manual SQL migration is required. Apply normal
  extension setup and clear TYPO3 caches after updating.

1.0.7
-----

- Restored the AutoAlt.ai backend module placement in TYPO3 13 while retaining
  its TYPO3 14 Media-module placement.
- Made Filelist bulk-generation progress handling compatible with TYPO3 13
  progress-bar elements.
- Updated the single-image metadata control to use the TYPO3 13-compatible
  FormEngine validation API.
- Updated the backend module icon and release/update documentation.
- No manual data migration or configuration change is required. Existing
  AutoAlt.ai settings, history, and API connections remain unchanged.

1.0.6
-----

- Added automatic uninstall cleanup for TYPO3 13 Extension Manager and
  Composer package removal.
- Removes the AutoAlt.ai configuration, generation history, rename history,
  error-log tables, legacy settings, and related TYPO3 system-log entries.
- Reinstalling the extension now starts with newly created, empty tables.

1.0.5
-----

- Added safe plugin data synchronization with AutoAlt.ai.
- Added automatic SEO-friendly filename generation after image upload.
- Added the Automatically Rename Uploaded Image Files setting.
- Improved compatibility with warmed TYPO3 controller caches.

1.0.4
-----

Historical feature summary retained from the supplied documentation.
The automatic-upload-rename item below overlaps the 1.0.5 entry; its original
introduction version requires confirmation.

*   Provides the AutoAlt.ai backend module under **Media > AutoAlt.ai**.
*   Generates alternative text, titles, and descriptions for individual
    images, selected Filelist items, uploads, or bulk media-library batches.
*   Supports per-field **Generate**, **Keep**, and **Clear** actions in the
    Bulk Alt Text Generator.
*   Includes configurable writing style, length, keywords, negative keywords,
    custom instructions, upload automation, and error logging.
*   Adds generation history with filtering, inline review, and retry support.
*   Adds Bulk Rename Images with filename audit, manual and AI-assisted
    renaming, history, and supported undo operations.
*   Adds an opt-in automatic rename workflow for newly uploaded eligible
    images, using TYPO3 FAL to retain file references and resolve conflicts.
*   Respects TYPO3 FAL file mounts and metadata permissions and offers
    TSconfig-based feature permissions.
*   Supports TYPO3 13.0.0 through 14.3.99 and PHP 8.2 or later.

1.0.0
-----

Initial public release of the AutoAlt.ai TYPO3 extension.
