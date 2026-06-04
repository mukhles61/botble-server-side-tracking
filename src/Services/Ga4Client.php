<?php

namespace BotbleServerSideTracking\Plugin\Services;

use BotbleServerSideTracking\Plugin\Support\TrackingSettings;
use Illuminate\Support\Facades\Http;

class Ga4Client
{
    public function __construct(protected TrackingSettings $settings, protected LicenseService $license)
    {
    }

    public function send(array $payload): array
    {
        if (! $this->license->canTrack()) {
            return ['status' => null, 'body' => $this->license->skipReason(), 'success' => false, 'error' => $this->license->skipReason(), 'payload' => $payload];
        }

        $measurementId = trim((string) $this->settings->get('ga4_measurement_id'));
        $secret = trim((string) $this->settings->get('ga4_api_secret'));

        if (! $measurementId || ! $secret) {
            return ['status' => null, 'body' => 'GA4 Measurement ID or API Secret is missing.', 'success' => false];
        }

        $query = http_build_query(['measurement_id' => $measurementId, 'api_secret' => $secret]);

        try {
            $response = Http::timeout(10)->post("https://www.google-analytics.com/mp/collect?{$query}", $payload);

            return [
                'status' => $response->status(),
                'body' => $response->body(),
                'success' => $response->status() === 204,
                'payload' => $payload,
            ];
        } catch (\Throwable $exception) {
            return ['status' => null, 'body' => null, 'success' => false, 'error' => $exception->getMessage(), 'payload' => $payload];
        }
    }
}
