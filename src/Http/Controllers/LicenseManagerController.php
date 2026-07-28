<?php

namespace BotbleServerSideTracking\Plugin\Http\Controllers;

use BotbleServerSideTracking\Plugin\LicenseManager\Http\Controllers\AbstractLicenseManagerController;

/**
 * No PluginSelfUpdateService here -- this plugin doesn't have a
 * self-updater yet (checkEnvironment() stays at the shared default of
 * null), so the admin view only ever offers manual "Download update",
 * never "Update now". See LicenseManagerClient's docblock for why the
 * shared logic is vendored rather than pulled via Composer.
 */
class LicenseManagerController extends AbstractLicenseManagerController
{
    protected function pluginSlug(): string
    {
        return 'botble-server-side-tracking';
    }

    protected function transPrefix(): string
    {
        return 'plugins/botble-server-side-tracking::botble-server-side-tracking';
    }

    protected function viewName(): string
    {
        return 'plugins/botble-server-side-tracking::admin.license-manager';
    }

    protected function currentVersion(): string
    {
        return '1.0.0';
    }

    protected function verifyCommandSignature(): string
    {
        return 'botble-server-side-tracking:license-verify';
    }
}
