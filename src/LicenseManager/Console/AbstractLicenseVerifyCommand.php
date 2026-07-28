<?php

namespace BotbleServerSideTracking\Plugin\LicenseManager\Console;

use Carbon\Carbon;
use BotbleServerSideTracking\Plugin\LicenseManager\LicenseManagerClient;
use BotbleServerSideTracking\Plugin\LicenseManager\Support\LicenseSettingsKeys;
use Illuminate\Console\Command;

/**
 * Re-verifies a plugin's cached license activation and updates the cached
 * is_active flag + last_verified_at timestamp. A concrete subclass
 * supplies its own $signature and pluginSlug().
 *
 * A transport/server failure never directly demotes is_active -- that
 * would take the gated feature down on a transient license-server outage.
 * Cached state is only demoted once it's older than verify_cache_hours
 * with no successful re-verify in between.
 *
 * Vendored from https://github.com/mukhles61/hafsamart-license-manager --
 * see LicenseManagerClient's docblock for why.
 */
abstract class AbstractLicenseVerifyCommand extends Command
{
    abstract protected function pluginSlug(): string;

    public function handle(): int
    {
        $slug = $this->pluginSlug();
        $client = new LicenseManagerClient($slug);

        $licenseData = setting(LicenseSettingsKeys::data($slug));

        if (empty($licenseData)) {
            setting()->set(LicenseSettingsKeys::isActive($slug), false)->save();

            $this->info('No license activated -- nothing to verify.');

            return self::SUCCESS;
        }

        $result = $client->verify($licenseData, setting(LicenseSettingsKeys::clientName($slug)));

        if (! empty($result['error'])) {
            $graceHours = (int) config("plugins.{$slug}.license-manager.verify_cache_hours", 6);
            $lastVerifiedAt = setting(LicenseSettingsKeys::lastVerifiedAt($slug));

            $isStale = ! $lastVerifiedAt
                || Carbon::parse($lastVerifiedAt)->addHours($graceHours)->isPast();

            if ($isStale) {
                setting()->set(LicenseSettingsKeys::isActive($slug), false)->save();

                $this->warn("License server unreachable and cached state is stale beyond {$graceHours}h -- demoting to inactive.");
            } else {
                $this->warn("License server unreachable -- keeping cached state (within {$graceHours}h grace window).");
            }

            return self::SUCCESS;
        }

        setting()
            ->set(LicenseSettingsKeys::isActive($slug), (bool) ($result['is_active'] ?? false))
            ->set(LicenseSettingsKeys::lastVerifiedAt($slug), now()->toDateTimeString())
            ->save();

        $this->info($result['message'] ?? 'License verified.');

        return self::SUCCESS;
    }
}
