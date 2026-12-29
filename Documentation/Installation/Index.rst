..  include:: /Includes.rst.txt
..  _installation:

============
Installation
============

This chapter is for TYPO3 administrators. Editors can start at
:doc:`/Usage/Index` once the extension is installed and connected.

Compatibility for 1.1.0
======================

Version 1.1.0 requires TYPO3 ``>=13.4 <14.4``
(Extension Manager: 13.4.0 through 14.3.99), starting with TYPO3 13.4 LTS.
Installations on TYPO3 13.0–13.3 must stay on the previous extension release
until TYPO3 is upgraded. This does not certify the previous release on every
older TYPO3 version. PHP remains ``^8.2``; also satisfy the PHP requirements
of your installed TYPO3 version.

Install with Composer
=====================

Install the public Composer package from the TYPO3 project root:

..  code-block:: bash

    composer require autoaltai/alt-text-generator:^1.1

Composer installs the package and publishes its TYPO3 public assets. If the
extension is not activated automatically, activate all newly installed
extensions:

..  code-block:: bash

    vendor/bin/typo3 extension:setup

Apply the database schema
=========================

The extension stores its configuration, generation history, error log, and
rename history in TYPO3 database tables. Apply the database changes before
opening the module:

* In the TYPO3 backend, open **Admin Tools > Maintenance > Analyze Database
  Structure** and apply the suggested changes; or
* Run the following command, which activates newly installed extensions and
  performs their database migrations:

  ..  code-block:: bash

      vendor/bin/typo3 extension:setup

..  important::

    If settings cannot be saved or the module reports that the schema is
    missing, return to the Database Analyzer and apply the extension tables.

Open the module
===============

Sign in as a TYPO3 administrator. In the backend navigation, open:

..  code-block:: text

    File (TYPO3 13) / Media (TYPO3 14) > AutoAlt.ai > Extension Configuration

The first page shows the connection card and the current configuration.

Connect an existing AutoAlt.ai account
======================================

#. Obtain an API key from your `AutoAlt.ai account
   <https://www.autoalt.ai/account/api-keys>`__.
#. In the **Connect with API key** card, paste the API key.
#. Select **Connect & Save**.
#. Check that the status changes to **Connected** and that a credit balance is
   displayed.

Register or sign in with email
==============================

If you do not already have an API key:

#. Open **File (TYPO3 13) / Media (TYPO3 14) > AutoAlt.ai > Extension Configuration**.
#. In the **Login / Register** card, enter your email address.
#. Select **Send verification code**.
#. Enter the six-digit code sent to your email.
#. Select **Verify code**.

The extension creates or connects the account and saves the resulting API key
in its TYPO3 configuration.

First-run checklist
===================

Before processing a complete media library:

#. Review the options in :doc:`/Configuration/Index`, especially the allowed
   image types, overwrite setting, title/description generation, and keywords.
#. Start with a small set of test images using **Bulk Alt Text Generator**.
#. Review the generated values in the TYPO3 File List or **Alt Text History**.
#. Adjust your instructions if needed.
#. Enable automatic generation on upload only after you are satisfied with the
   output.

Security of API keys
====================

Never commit an AutoAlt.ai API key to Git, a deployment script, a screenshot,
or a support ticket. If it has been exposed, revoke or rotate it in AutoAlt.ai
and save a replacement in the extension configuration.

Upgrading
=========

For every extension update:

#. Update the Composer package.
#. Run ``vendor/bin/typo3 extension:setup``.
#. Review and apply any proposed changes in the Database Analyzer.
#. Flush TYPO3 caches if the backend does not show the new assets or module
   changes.

See :doc:`/Troubleshooting/Index` when an update does not complete as expected.

Uninstalling
============

Uninstalling AutoAlt.ai removes all data owned by the extension. This includes
the configuration, generation history, rename history, error-log tables,
legacy extension configuration, and AutoAlt.ai entries in TYPO3's system log.
It does not undo generated values in ``sys_file_metadata`` or rename files,
because those records and files are owned by TYPO3 and may have been edited
after generation.

For a Composer installation, register the following root-project Composer
script. Composer intentionally runs only scripts declared by the root project,
not scripts from dependencies. The extension does not register this in your
root project automatically. Add it to the root project before running
``composer remove autoaltai/alt-text-generator``:

..  code-block:: json

    {
      "scripts": {
        "pre-package-uninstall": "AutoAltAi\\AltTextGenerator\\Composer\\UninstallCleanup::onPrePackageUninstall"
      }
    }

The bridge calls ``vendor/bin/typo3 autoalt:cleanup`` while the extension is
still available, before Composer deletes its package files.

In TYPO3 13, Extension Manager deactivation invokes the same cleanup through
the package-deactivation event. If an installation has disabled Composer
scripts, run the command manually before removing the package:

..  code-block:: bash

    vendor/bin/typo3 autoalt:cleanup

The command is idempotent: it succeeds when some or all AutoAlt.ai tables have
already been removed. A later installation followed by the normal schema setup
creates empty tables, so no previous AutoAlt.ai history is restored.
