<?php

namespace BotbleServerSideTracking\Plugin\LicenseManager;

use Botble\Base\Supports\Helper;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Thin wrapper around Botble License Manager's External API
 * (https://docs.botble.com/license-manager/api.html#external-api).
 *
 * This class, and everything else under LicenseManager/, is vendored from
 * the shared https://github.com/mukhles61/hafsamart-license-manager
 * package rather than pulled in via Composer -- this project's
 * `composer update` cannot resolve ANY package (platform/core has no
 * version/branch-alias, so a full solve always conflicts on
 * botble/platform ^7.0 vs dev-main), confirmed unrelated to this package.
 * A future fix to that should let this be replaced with a real
 * `require: hafsamart/license-manager`. Until then, apply any bugfix to
 * the upstream repo first, then copy it into every plugin that vendors
 * it (this one and botble-server-side-tracking).
 *
 * Scoped to one plugin's own config('plugins.<slug>.license-manager.*')
 * via $pluginSlug. Never bind this class in the container by class name
 * if more than one plugin ever vendors it into the same app (each would
 * fight over the singleton) -- always `new` it with the plugin's slug.
 *
 * Every public method catches connection/server failures and returns an
 * array shaped like a failed API response (is_active: false) instead of
 * throwing, so callers (admin UI, scheduled command) never hard-crash on a
 * license-server outage.
 */
class LicenseManagerClient
{
    public function __construct(protected string $pluginSlug)
    {
    }

    protected function config(string $key): mixed
    {
        return config("plugins.{$this->pluginSlug}.license-manager.{$key}");
    }

    protected function client(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) $this->config('api_url'), '/') . '/api/external')
            ->withHeaders([
                'X-API-KEY' => $this->config('api_key'),
                'X-API-URL' => rtrim(url('/'), '/'),
                'X-API-IP' => Helper::getIpFromThirdParty(),
                'X-API-LANGUAGE' => 'english',
                'Content-Type' => 'application/json',
            ])
            ->asJson()
            ->acceptJson()
            ->timeout(15);
    }

    public function activate(string $licenseCode, ?string $clientName = null): array
    {
        return $this->request('post', '/license/activate', [
            'product_id' => $this->config('product_id'),
            'license_code' => $licenseCode,
            'client_name' => $clientName,
            'verify_type' => 'non_envato',
        ]);
    }

    public function verify(string $licenseData, ?string $clientName = null): array
    {
        return $this->request('post', '/license/verify', [
            'product_id' => $this->config('product_id'),
            'license_data' => $licenseData,
            'client_name' => $clientName,
        ]);
    }

    public function deactivate(string $licenseData, ?string $clientName = null): array
    {
        return $this->request('post', '/license/deactivate', [
            'product_id' => $this->config('product_id'),
            'license_data' => $licenseData,
            'client_name' => $clientName,
        ]);
    }

    public function checkUpdate(string $currentVersion): array
    {
        return $this->request('post', '/update/check', [
            'product_id' => $this->config('product_id'),
            'current_version' => $currentVersion,
        ]);
    }

    public function getLatestVersion(): array
    {
        return $this->request('post', '/update/latest', [
            'product_id' => $this->config('product_id'),
        ]);
    }

    /**
     * Returns the update package's byte size (from the Content-Length
     * response header), or null if it can't be determined. Deliberately
     * does NOT go through request(), which decodes the body as JSON --
     * this endpoint returns an empty body with size info only in headers.
     *
     * Uses HEAD, not GET: the /size endpoint answers GET with the full
     * package body (matching the real download's byte count) rather than
     * an empty headers-only response, which truncates mid-transfer on a
     * GET (cURL error 18). HEAD gets the same headers with no body to
     * truncate. Confirmed against the real license server.
     */
    public function getDownloadSize(string $version, string $licenseData, string $type = 'main'): ?int
    {
        try {
            $response = $this->client()->head("/update/{$version}/download/{$type}/size", [
                'product_id' => $this->config('product_id'),
                'license_data' => $licenseData,
            ]);
        } catch (Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $contentLength = $response->header('Content-Length');

        return $contentLength !== null && $contentLength !== '' ? (int) $contentLength : null;
    }

    /**
     * Fetches the update package for manual download by the admin. Unlike
     * the other methods this returns the raw HTTP client response (or null
     * on failure) so the controller can stream the body back to the
     * browser. Note this does NOT stream from the license server itself --
     * Illuminate\Support\Facades\Http::post() fully buffers the response
     * body in memory before returning, so the whole package is held in
     * memory once here and again while the controller re-emits it.
     */
    public function downloadUpdate(string $version, string $licenseData, string $type = 'main'): ?Response
    {
        try {
            return $this->client()->post("/update/{$version}/download/{$type}", [
                'product_id' => $this->config('product_id'),
                'license_data' => $licenseData,
            ]);
        } catch (Throwable) {
            return null;
        }
    }

    protected function request(string $method, string $path, array $data = []): array
    {
        try {
            $response = $this->client()->{$method}($path, $data);
        } catch (Throwable) {
            return [
                'is_active' => false,
                'message' => 'Could not connect to the license server. Please try again later.',
                'error' => true,
            ];
        }

        $payload = (array) $response->json();

        if (! array_key_exists('is_active', $payload)) {
            $payload['is_active'] = false;
        }

        if (! array_key_exists('message', $payload)) {
            $payload['message'] = $response->successful()
                ? null
                : 'The license server returned an unexpected response.';
        }

        $payload['http_status'] = $response->status();

        return $payload;
    }
}
