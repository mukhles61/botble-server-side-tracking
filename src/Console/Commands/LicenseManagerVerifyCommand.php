<?php

namespace BotbleServerSideTracking\Plugin\Console\Commands;

use BotbleServerSideTracking\Plugin\LicenseManager\Console\AbstractLicenseVerifyCommand;

/**
 * Registered hourly in BotbleServerSideTrackingServiceProvider -- nothing
 * else in the plugin should call LicenseManagerClient::verify() directly;
 * feature gates must read the cached setting instead. See
 * AbstractLicenseVerifyCommand for the actual verify logic.
 *
 * Distinct signature from hafsamart-products-feed's own
 * 'license-manager:verify' -- two plugins registering the same artisan
 * command name would collide.
 */
class LicenseManagerVerifyCommand extends AbstractLicenseVerifyCommand
{
    protected $signature = 'botble-server-side-tracking:license-verify';

    protected $description = 'Re-verify the Botble Server Side Tracking license with the License Manager server and cache the result.';

    protected function pluginSlug(): string
    {
        return 'botble-server-side-tracking';
    }
}
