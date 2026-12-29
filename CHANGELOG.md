# Changelog

## 1.1.0 — 2026-12-29

- Raised the minimum TYPO3 version to 13.4 LTS; supported range is
  `>=13.4 <14.4` (Extension Manager: 13.4.0–14.3.99). TYPO3 13.0–13.3
  installations must stay on the previous extension release.

- Added administrator-controlled Folder Restrictions under Settings > Automation,
  with multiple FAL folder selections and optional recursive subfolders.
  All folders remains the default for new and existing installations.
- Applied the policy to dashboard statistics, eligible bulk/Filelist selections,
  single-image generation, backend upload automation, history retries,
  translations and AI filename generation, alongside existing TYPO3 permissions.
- Blocked generation when selected mode has no valid, available folders.
  Excluded files do not trigger generation/translation API calls or consume
  generation credits. Existing metadata and history are retained.
- Added English/German labels, settings persistence and workflow regression tests.
  Folder identifiers are excluded from diagnostic reports.
- Evaluated the installation-wide folder policy independently of the current
  editor's parent-folder access. Editors mounted below a selected recursive
  folder can generate permitted images; native file and metadata permissions
  remain enforced.
- Loaded the folder picker independently of other settings controls and prevented
  duplicate handlers/dialogs when its module is evaluated through multiple URLs.
- No database schema migration is required. Rebuild the TYPO3 service container
  and flush caches after deploying the complete extension.

## 1.0.12 — 2026-12-10

- Fixed multi-site language resolution for files referenced by TCA-backed records
  whose system `pid` field is not declared in TCA `columns`. Referenced files use
  the resolved site's source language and configured translation language IDs.
- Validate actual database `uid`/`pid` columns and skip unavailable reference
  tables or fields without discarding other valid references. Corrected the Core
  `SiteNotFoundException` import so out-of-site references are handled properly.
- Cache valid and invalid reference-table schemas per HTTP request, mapped
  connection and table; new requests and CLI calls validate afresh. File
  permissions, record lookups and site-language selections remain uncached.
- Added regression coverage for shared-site conflicts, configured language IDs,
  generation entry points and schema-cache isolation. Existing single-site and
  unresolved-file fallback behaviour is preserved; collection rows with `pid = 0`
  still do not infer a site through their parent record.
- No database schema migration is required. Flush TYPO3 caches and rebuild the
  service container after updating.

## 1.0.11 — 2026-12-09

- Restricted upload automation to authenticated backend requests with generation
  and per-file metadata permissions; frontend uploads and imports without backend
  request context no longer trigger paid generation or automatic renaming.
- Checked file read and rename permissions before AI filename requests and again
  when renaming, including rejection of missing backend users.
- Applied file access restrictions to generation/rename history, language filters,
  dashboard statistics, totals, and pagination; inaccessible or missing files are
  hidden from restricted editors.
- Enforced file, table, excluded-field and language permissions for metadata
  writes and before generation/translation requests. Metadata generation and
  writing require the live workspace; workspace/version records are rejected.
- Bounded folder discovery itself to 5,000 examined files across a selection,
  with paged non-recursive traversal, duplicate/cycle detection, and a folder
  traversal budget. Reaching a budget conservatively marks selection truncated.
- Verified `media_management` exists in both TYPO3 13.4 and 14.3 and retained the
  AJAX module-access inheritance. Added unit and database-backed security tests.
- Cached file-read permissions per backend request and user, and reused the
  permission-filtered query across poor-filename scan chunks. Generation,
  renaming and metadata-write permissions are still checked before each action.
- Added English and German messages explaining that metadata generation and
  writes require the live workspace, and verified authenticated CLI behavior.
- Added request/user isolation and permission-count regression tests, and
  benchmarked restricted-editor pages with 20,000 indexed images.
- No database schema change is required. Rebuild the TYPO3 service container and
  flush caches after updating so new service dependencies are loaded.

## 1.0.10 — withdrawn

- The earlier 1.0.10 release was withdrawn. Its security changes and subsequent
  review improvements are included in 1.0.11; the 1.0.10 reference is not reused.

## 1.0.9 — 2026-10-30

- Added a complete German backend catalogue while preserving English labels and
  TYPO3's normal backend-user language selection and fallback behavior.
- Localized progress counts, notifications, history language names, filename-audit
  accessibility labels, and extension-owned error messages at the display layer.
- Added the missing invalid-connection label and documented the distinction
  between the backend interface language and AI-generated content language.
- Added TYPO3 localization, catalogue-completeness and Fluid parser checks.

## 1.0.8 — 2026-10-28

- Restyled the diagnostic review page with the shared backend stylesheet, a
  scrollable report preview, concise privacy guidance, clear confirmation actions,
  and distinct success/failure screens with an explicit retry action.
- Limited the diagnostic report preview to a scrollable maximum height of 17rem.
- Placed Telemetry & Privacy below Error Logs in the settings side column, with
  a styled toggle, expandable data details and a distinct one-time support area.
- Added administrator-controlled diagnostic sharing, disabled by default for new
  installations and upgrades, with fresh database consent checks before collection
  and transmission.
- Added a separate, expiring support-report review and POST confirmation with
  backend administrator checks, form tokens, cancellation, and replay protection.
- Replaced diagnostic configuration/log dumps with an explicit safe field list;
  authentication remains in HTTPS headers. Removed unused remote-settings sync.
- Removed upstream error bodies and underlying HTTP exceptions from API error logs.
- Added mocked privacy behavior checks and documented external services, exact
  payloads, deployment checks, and the pending backend-retention requirement.
- Preserved the public repository's PHPUnit tests, updated diagnostic payload
  assertions for the safe field list, and added the privacy behavior suite.

## 1.0.7

- Restored the AutoAlt.ai backend module placement in TYPO3 13 while retaining
  its TYPO3 14 Media-module placement.
- Made Filelist bulk-generation progress handling compatible with TYPO3 13
  progress-bar elements.
- Updated the single-image metadata control to use the TYPO3 13-compatible
  FormEngine validation API.
- Updated the backend module icon and release/update documentation.
- No manual data migration or configuration change is required. Existing
  AutoAlt.ai settings, history, and API connections remain unchanged.

## 1.0.6

- Added automatic uninstall cleanup for TYPO3 13 Extension Manager and
  Composer package removal.
- Removes the AutoAlt.ai configuration, generation history, rename history,
  error-log tables, legacy settings, and related TYPO3 system-log entries.
- Reinstalling the extension now starts with newly created, empty tables.

## 1.0.5

- Added safe plugin data synchronization with AutoAlt.ai.
- Added automatic SEO-friendly filename generation after image upload.
- Added the Automatically Rename Uploaded Image Files setting.
- Improved compatibility with warmed TYPO3 controller caches.

## 1.0.4

Historical feature summary retained from the supplied documentation.
The automatic-upload-rename item below overlaps the 1.0.5 entry; its original
introduction version requires confirmation.

- Provides the AutoAlt.ai backend module under **Media > AutoAlt.ai**.
- Generates alternative text, titles, and descriptions for individual
    images, selected Filelist items, uploads, or bulk media-library batches.
- Supports per-field **Generate**, **Keep**, and **Clear** actions in the
    Bulk Alt Text Generator.
- Includes configurable writing style, length, keywords, negative keywords,
    custom instructions, upload automation, and error logging.
- Adds generation history with filtering, inline review, and retry support.
- Adds Bulk Rename Images with filename audit, manual and AI-assisted
    renaming, history, and supported undo operations.
- Adds an opt-in automatic rename workflow for newly uploaded eligible
    images, using TYPO3 FAL to retain file references and resolve conflicts.
- Respects TYPO3 FAL file mounts and metadata permissions and offers
    TSconfig-based feature permissions.
- Supports TYPO3 13.0.0 through 14.3.99 and PHP 8.2 or later.

## 1.0.0

Initial public release of the AutoAlt.ai TYPO3 extension.
