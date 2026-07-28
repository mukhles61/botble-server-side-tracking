<?php

namespace BotbleServerSideTracking\Plugin\LicenseManager\Http\Controllers;

use Botble\Base\Http\Controllers\BaseController;
use BotbleServerSideTracking\Plugin\LicenseManager\Http\Requests\LicenseActivateRequest;
use BotbleServerSideTracking\Plugin\LicenseManager\LicenseManagerClient;
use BotbleServerSideTracking\Plugin\LicenseManager\Support\LicenseSettingsKeys;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Shared license activation/updates admin page pattern. A consuming
 * plugin's own controller extends this with its slug, lang namespace,
 * view name, installed-version resolution, and (optionally) an
 * environment capability check for the "Update now" auto-updater --
 * leaving checkEnvironment() at its default (null) means the view only
 * ever offers manual download, which is correct for any plugin that
 * doesn't carry its own PluginSelfUpdateService.
 *
 * updateNow() is intentionally NOT defined here -- it depends on a
 * plugin-specific self-update service. A plugin that has one adds its own
 * updateNow() action and route; a plugin that doesn't simply never renders
 * the button (checkEnvironment() returning null keeps can_auto_update
 * false in the view).
 *
 * Vendored from https://github.com/mukhles61/hafsamart-license-manager --
 * see LicenseManagerClient's docblock for why.
 */
abstract class AbstractLicenseManagerController extends BaseController
{
    protected LicenseManagerClient $client;

    public function __construct()
    {
        $this->client = new LicenseManagerClient($this->pluginSlug());
    }

    abstract protected function pluginSlug(): string;

    /**
     * e.g. 'plugins/hafsamart-products-feed::hafsamart-products-feed' --
     * the trans() namespace this plugin's own lang file's `license.*` and
     * `menu.license` keys live under.
     */
    abstract protected function transPrefix(): string;

    /** e.g. 'plugins/hafsamart-products-feed::admin.license-manager' */
    abstract protected function viewName(): string;

    abstract protected function currentVersion(): string;

    /**
     * The plugin's own verify command signature (each plugin registers
     * its own AbstractLicenseVerifyCommand subclass with a distinct
     * signature -- this must match whatever that plugin chose).
     */
    abstract protected function verifyCommandSignature(): string;

    protected function checkEnvironment(?int $downloadSizeBytes): ?array
    {
        return null;
    }

    public function index()
    {
        $slug = $this->pluginSlug();

        $this->pageTitle(trans($this->transPrefix() . '.menu.license'));

        $licenseData = setting(LicenseSettingsKeys::data($slug));

        $license = [
            'code' => setting(LicenseSettingsKeys::code($slug)),
            'is_active' => (bool) setting(LicenseSettingsKeys::isActive($slug), false),
            'has_activation' => ! empty($licenseData),
            'last_verified_at' => setting(LicenseSettingsKeys::lastVerifiedAt($slug)),
        ];

        $currentVersion = $this->currentVersion();

        $update = $this->client->checkUpdate($currentVersion);

        $environment = null;

        if (! empty($update['update_available']) && empty($update['error']) && ! empty($licenseData)) {
            $updateId = $update['update_id'] ?? $update['version'] ?? null;
            $sizeBytes = $updateId ? $this->client->getDownloadSize($updateId, $licenseData) : null;
            $environment = $this->checkEnvironment($sizeBytes);
        }

        return view($this->viewName(), [
            'license' => $license,
            'currentVersion' => $currentVersion,
            'update' => $update,
            'environment' => $environment,
            'transPrefix' => $this->transPrefix(),
            'routePrefix' => $slug,
        ]);
    }

    public function activate(LicenseActivateRequest $request)
    {
        $slug = $this->pluginSlug();
        $licenseCode = $request->validated()['license_code'];
        $clientName = theme_option('site_title', config('app.name'));

        $result = $this->client->activate($licenseCode, $clientName);

        if (empty($result['is_active'])) {
            Log::warning("License activation failed ({$slug})", [
                'status' => $result['http_status'] ?? null,
                'message' => $result['message'] ?? null,
            ]);

            return $this->httpResponse()
                ->setError()
                ->setMessage($result['message'] ?: trans($this->transPrefix() . '.license.activate_failed'));
        }

        $licenseData = Arr::get($result, 'data.license_data') ?: Arr::get($result, 'lic_response');

        try {
            setting()
                ->set(LicenseSettingsKeys::code($slug), $licenseCode)
                ->set(LicenseSettingsKeys::clientName($slug), $clientName)
                ->set(LicenseSettingsKeys::data($slug), $licenseData)
                ->set(LicenseSettingsKeys::isActive($slug), true)
                ->set(LicenseSettingsKeys::lastVerifiedAt($slug), now()->toDateTimeString())
                ->save();
        } catch (Throwable $e) {
            Log::error("LicenseManagerController::activate settings persist failed ({$slug})", [
                'exception' => $e->getMessage(),
            ]);

            return $this->httpResponse()
                ->setError()
                ->setMessage(trans($this->transPrefix() . '.license.activate_failed'));
        }

        return $this->httpResponse()
            ->setMessage(trans($this->transPrefix() . '.license.activated'));
    }

    public function deactivate()
    {
        $slug = $this->pluginSlug();
        $licenseData = setting(LicenseSettingsKeys::data($slug));

        if (empty($licenseData)) {
            setting()
                ->set(LicenseSettingsKeys::isActive($slug), false)
                ->set(LicenseSettingsKeys::data($slug), null)
                ->save();

            return $this->httpResponse()
                ->setMessage(trans($this->transPrefix() . '.license.deactivated'));
        }

        $result = $this->client->deactivate($licenseData, setting(LicenseSettingsKeys::clientName($slug)));

        $status = $result['http_status'] ?? 0;
        $succeeded = empty($result['error']) && $status >= 200 && $status < 300;

        if (! $succeeded) {
            Log::warning("License deactivation failed ({$slug})", [
                'status' => $status,
                'message' => $result['message'] ?? null,
            ]);

            return $this->httpResponse()
                ->setError()
                ->setMessage(trans($this->transPrefix() . '.license.deactivate_failed'));
        }

        setting()
            ->set(LicenseSettingsKeys::isActive($slug), false)
            ->set(LicenseSettingsKeys::data($slug), null)
            ->set(LicenseSettingsKeys::lastVerifiedAt($slug), now()->toDateTimeString())
            ->save();

        return $this->httpResponse()
            ->setMessage(trans($this->transPrefix() . '.license.deactivated'));
    }

    public function reverify()
    {
        $slug = $this->pluginSlug();

        if (empty(setting(LicenseSettingsKeys::data($slug)))) {
            return $this->httpResponse()
                ->setError()
                ->setMessage(trans($this->transPrefix() . '.license.not_activated'));
        }

        Artisan::call($this->verifyCommandSignature());

        $isActive = (bool) setting(LicenseSettingsKeys::isActive($slug), false);

        return $this->httpResponse()
            ->setMessage(
                $isActive
                    ? trans($this->transPrefix() . '.license.reverified_active')
                    : trans($this->transPrefix() . '.license.reverified_inactive')
            );
    }

    public function downloadUpdate(string $version)
    {
        $slug = $this->pluginSlug();
        $licenseData = setting(LicenseSettingsKeys::data($slug));

        if (empty($licenseData) || ! (bool) setting(LicenseSettingsKeys::isActive($slug), false)) {
            abort(403);
        }

        $response = $this->client->downloadUpdate($version, $licenseData);

        if (! $response || ! $response->successful()) {
            abort(502, 'Could not download the update package from the license server.');
        }

        $filename = $slug . '-' . $version . '.zip';

        return new StreamedResponse(function () use ($response): void {
            echo $response->body();
        }, 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }
}
