<?php

namespace BotbleServerSideTracking\Plugin\Services;

use BotbleServerSideTracking\Plugin\Support\TrackingSettings;
use Illuminate\Support\Facades\Http;

class MetaCapiClient
{
    public function __construct(protected TrackingSettings $settings, protected LicenseService $license)
    {
    }

    public function send(array $event): array
    {
        if (! $this->license->canTrack()) {
            return ['status' => null, 'body' => $this->license->skipReason(), 'success' => false, 'error' => $this->license->skipReason()];
        }

        $pixelId = trim((string) $this->settings->get('meta_pixel_id'));
        $token = trim((string) $this->settings->get('meta_capi_token'));
        $version = trim((string) $this->settings->get('meta_graph_version', 'v21.0')) ?: 'v21.0';

        if (! $pixelId || ! $token) {
            return ['status' => null, 'body' => 'Meta Pixel ID or CAPI access token is missing.', 'success' => false];
        }

        $payload = ['data' => [$event], 'access_token' => $token];
        $returnedPayload = ['data' => [$event], 'access_token' => '***redacted***'];

        if ($this->settings->bool('meta_test_mode') && $this->settings->get('meta_test_event_code')) {
            $payload['test_event_code'] = $this->settings->get('meta_test_event_code');
            $returnedPayload['test_event_code'] = $payload['test_event_code'];
        }

        try {
            $response = Http::timeout(10)->post("https://graph.facebook.com/{$version}/{$pixelId}/events", $payload);

            return [
                'status' => $response->status(),
                'body' => $response->body(),
                'success' => $response->successful(),
                'payload' => $returnedPayload,
            ];
        } catch (\Throwable $exception) {
            return ['status' => null, 'body' => null, 'success' => false, 'error' => $exception->getMessage(), 'payload' => $returnedPayload];
        }
    }
}
