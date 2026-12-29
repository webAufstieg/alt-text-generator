..  include:: /Includes.rst.txt
..  _configuration:

=============
Configuration
=============

All extension settings are managed in **File (TYPO3 13) / Media (TYPO3 14) > AutoAlt.ai > Extension
Configuration**. They are global extension settings, so give access only to
trusted administrators or backend user groups.

Connection
==========

Use the connection card to add, replace, or remove the AutoAlt.ai API key.
The card also displays the connection state and available credit balance.

..  warning::

    A valid API key and available credits are required for AI generation and
    AI filename generation.

Data sent for generation
=========================

To generate text, the extension sends the image content to the AutoAlt.ai
service together with the generation settings needed for the request. Depending
on the action, this can include the image filename, site language, requested
metadata fields, writing style, character limits, keywords, negative keywords,
prefix/suffix, and custom prompt.

Account and settings workflows send optional diagnostics only after an
administrator enables **Share diagnostic data with AutoAlt.ai** and saves.
Missing or invalid consent is disabled, and upgrades never enable it. Disable
the checkbox and save to stop future optional submissions. Reports contain the
website domain, TYPO3/extension/PHP versions, aggregate image counts and selected
feature switches and numeric settings. API keys, prompts, keywords, notification
email addresses and error logs are excluded from reports. The saved API key is
used only in diagnostic request authentication headers.
Administrators can also choose **Send diagnostic data to support**, review the
exact report and confirm or cancel. Nothing is sent before confirmation; this
one-time action does not enable ongoing telemetry. Reviews expire in 15 minutes.
See the README's **External services** section for the complete payload.
The request timeout is fixed at 30 seconds, API-error logging is always on,
and image content is sent rather than public image URLs.

Review the `AutoAlt.ai Privacy Policy <https://www.autoalt.ai/privacy-policy/>`__
and your organisation's data-protection requirements before enabling the
extension. Do not use prompts or metadata to transmit passwords, API keys, or
unnecessary personal or confidential information.

Automation and file selection
=============================

Extension enabled
-----------------

Turns AutoAlt.ai workflows on or off. Disable the extension temporarily to
pause generation without removing its history or settings.

Auto-generate on upload
-----------------------

Enabled by default. Newly added supported files can be processed automatically. Use
a small test library first, because each eligible generation can use credits.

Automatically Rename Uploaded Image Files
-----------------------------------------

This option is disabled by default. When enabled, AutoAlt.ai requests an
SEO-friendly filename for each newly uploaded eligible image. TYPO3 FAL then
renames the physical file while retaining its file extension and keeping TYPO3
file references connected. If the requested filename is already used in the
same folder, the extension creates an available name using a numeric suffix.

When **Auto-generate on upload** is also enabled, one AutoAlt.ai image-analysis
request is used for both metadata and filename generation. Completed FAL rename
attempts are kept in the Bulk Rename Images history; errors are also written to
TYPO3 logs. Test this feature in a non-production folder before enabling it for
a complete media library.

Overwrite existing alternative text
-----------------------------------

When enabled, generation is allowed to replace existing alternative text.
Disable it to protect editor-written text and fill only empty values.

Short alt-text length
---------------------

Choose the threshold used to flag short alternative text in the dashboard and
Bulk Alt Text Generator. A short value is a review signal, not proof that the
text is wrong.

Allowed image extensions
------------------------

Enter a comma-separated list such as:

..  code-block:: text

    jpg,jpeg,png,webp,gif,avif,svg

Only listed file extensions are eligible for generation. Use this setting to
avoid processing formats your editorial workflow does not use.

..  _configuration-folder-restrictions:

Folder restrictions
-------------------

An administrator can configure folder restrictions under
**Settings > Automation > Folder Restrictions**. The policy applies to the
whole installation, including administrators. Delegated settings editors
cannot view or change the selected folder identifiers.

#. Choose **All folders** (the default) or **Selected folders only**.
#. In selected mode, click **Select folders** to open TYPO3's folder browser.
   Add one or more folders, up to 100. Repeat the selection to add folders
   from other FAL storages as needed; use **Remove** to delete a selection.
#. Choose **Include subfolders recursively**. Enabled includes all descendants;
   disabled includes only files directly inside each selected folder.
#. Save settings and reload the page to confirm the saved selection.

Folders are stored as FAL storage/folder identifiers, for example
``1:/campaign/``. Do not enter physical server paths. Storage identity and
folder boundaries matter: selecting ``1:/customer-a/`` does not allow
``1:/customer-ab/`` or the same path in a different storage.

**All folders** preserves existing behaviour. Selecting folders never grants
additional TYPO3 permissions: editors still need their file mounts, generation
permissions and metadata access.

With **Selected folders only** and no valid, available folders, generation is
blocked. An invalid or unreadable folder submitted through Settings is rejected
without saving the change. If a saved folder is later removed or its storage
becomes unavailable, it grants no generation access; other valid selections
continue to apply.

The restrictions apply to:

* dashboard image statistics and eligible bulk image counts;
* bulk and Filelist generation, including folder selections;
* single-image generation and history regeneration/retry;
* automatic metadata and AI filename generation on backend upload; and
* AI filename generation and generated-metadata translations.

Excluded images do not trigger generation or translation API calls and consume
no generation credits. Opening Settings may still retrieve account or credit
information; those requests are separate from image generation.

Existing metadata and history are retained. History visibility still follows
TYPO3 permissions, while retry checks the file's current folder. Manual metadata
editing, manual renaming and supported rename undo are unaffected by this policy.
The selected folder identifiers are excluded from diagnostic reports.

Settings use the existing configuration storage. No new database table or API
change is needed. Rebuild the TYPO3 service container and flush caches after
deploying this feature so that the new dependencies and JavaScript are loaded.

Generation defaults
===================

Writing style
-------------

Choose the writing style that best matches your editorial tone. The setting
guides the generated output; editors should still review results in context.

Preferred character range
-------------------------

Set the minimum and maximum number of characters requested for alternative
text. The extension shows a recommended range in the backend. Do not force a
description to a target length when the image needs a shorter or longer human
written alternative.

Prefix and suffix
-----------------

Optionally add fixed text before or after generated alternative text. Use this
sparingly: repeating a brand name in every alternative text is usually not
useful for screen-reader users.

Generate title and description
------------------------------

Choose whether the extension may generate TYPO3 image **Title** and
**Description** metadata in addition to alternative text. In a bulk run, the
editor can override this individually with **Generate**, **Keep**, or
**Clear**.

SEO guidance and custom instructions
====================================

SEO keywords
------------

Enter up to six relevant words or short phrases, separated by commas. They
provide optional context to AutoAlt.ai; they do not replace a meaningful image
description.

Negative keywords
-----------------

Enter words or phrases that should be avoided. Do not include the same term in
both keyword fields.

Custom prompt
-------------

Use the custom prompt for stable editorial context, for example:

..  code-block:: text

    Describe the product clearly. Include material and colour only when they
    are visible. Do not make claims that cannot be seen in the image.

Do not put passwords, API keys, personal data, or confidential business data
in a custom prompt.

Bulk completion notification
============================

Enable **Email notification on bulk completion** and provide a recipient
address if an administrator should be notified after a bulk run finishes.
The TYPO3 installation must have working mail transport for this feature.

Error logs
==========

The settings page displays recent AutoAlt.ai errors and provides a **Clear
logs** action. Errors are also sent to TYPO3's standard logging system and can
be reviewed in **System > Log**. See :doc:`/Troubleshooting/Index` for common
causes.

Language behaviour
==================

Backend interface language
--------------------------

The AutoAlt.ai backend interface includes English and German translations.
It follows the language selected in the current TYPO3 backend user's settings.
Select German (Deutsch), save your user settings, and reload the backend to
use the German interface. English remains the source and fallback language.
The extension includes its German labels; no extension-specific language
setting or additional translation download is required.

The site's default content language does not determine the backend user's
interface language. Configuring German as a site language alone therefore
does not switch the AutoAlt.ai interface to German. Existing TYPO3 translation
overrides and centrally downloaded language packs may override bundled labels;
check those overrides if an installation still displays older wording.

After updating the extension, clear TYPO3 caches and reload the backend so that
cached labels and JavaScript labels are refreshed.

Generated content language
--------------------------

The extension uses the TYPO3 site's default language as the source for
generation and can create translations for active site languages. Existing
editor-written translations are protected unless an overwrite option applies.
Review translated content for terminology, product names, and legal wording.
Changing a backend user's interface language does not change the language
requested from the AI or translate existing image metadata.
