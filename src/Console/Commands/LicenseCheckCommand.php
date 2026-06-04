<?php

namespace BotbleServerSideTracking\Plugin\Console\Commands;

use BotbleServerSideTracking\Plugin\Services\LicenseService;
use Illuminate\Console\Command;

class LicenseCheckCommand extends Command
{
    protected $signature = 'botble-sst:license-check {--force : Check even when the configured interval is not due}';

    protected $description = 'Check Botble Server Side Tracking license status when due.';

    public function handle(LicenseService $license): int
    {
        if ($this->option('force')) {
            $license->refresh();
        } else {
            $license->checkRemoteIfDue();
        }

        $status = $license->getStatus();

        $this->info(sprintf('License status: %s', $status['status'] ?? 'unknown'));
        $this->info(sprintf('Tracking: %s', ($status['can_track'] ?? false) ? 'allowed' : 'disabled'));

        if (! empty($status['message'])) {
            $this->info(sprintf('Message: %s', $status['message']));
        }

        if (! empty($status['last_successful_check_at'])) {
            $this->info(sprintf('Last successful check: %s', $status['last_successful_check_at']));
        }

        return self::SUCCESS;
    }
}
