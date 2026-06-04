<?php

namespace BotbleServerSideTracking\Plugin\Services;

use BotbleServerSideTracking\Plugin\Support\TrackingSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class BrowserEventService
{
    public const ALLOWED_EVENTS = ['PageView', 'ViewContent', 'AddToCart', 'InitiateCheckout'];

    public function __construct(
        protected TrackingSettings $settings,
        protected PayloadBuilder $builder,
        protected MetaCapiClient $meta,
        protected EventLogService $logs,
        protected LicenseService $license
    ) {
    }

    public function handle(Request $request): array
    {
        if (! $this->settings->bool('enabled')) {
            return ['accepted' => false, 'message' => 'Tracking disabled'];
        }

        $eventName = (string) $request->input('event_name');

        if (! in_array($eventName, self::ALLOWED_EVENTS, true)) {
            return ['accepted' => false, 'message' => 'Event is not allowed'];
        }

        if (! $this->license->canTrack()) {
            $reason = $this->license->skipReason();
            $this->logs->skipped('meta', $eventName, $reason, (string) $request->input('event_id'));

            return ['accepted' => false, 'message' => 'Tracking disabled by license.', 'reason' => $reason];
        }

        if (! $this->domainAllowed($request)) {
            return ['accepted' => false, 'message' => 'Domain is not allowed'];
        }

        if (! $this->settings->bool('meta_enabled') || ! $this->serverEventEnabled($eventName)) {
            return ['accepted' => true, 'message' => 'Server copy disabled'];
        }

        $payload = $this->builder->browserEvent($request);
        $eventId = (string) $payload['event_id'];

        if ($eventId && $this->logs->hasSuccessful('meta', $eventName, $eventId)) {
            $this->logs->duplicate('meta', $eventName, $eventId);

            return ['accepted' => true, 'duplicate' => true];
        }

        $response = $this->meta->send($payload);

        $this->logs->record(
            'meta',
            $eventName,
            $eventId,
            null,
            null,
            $response['payload'] ?? $payload,
            $response['status'] ?? null,
            $response['body'] ?? null,
            (bool) ($response['success'] ?? false),
            $response['error'] ?? null
        );

        return ['accepted' => true, 'success' => (bool) ($response['success'] ?? false)];
    }

    protected function serverEventEnabled(string $eventName): bool
    {
        return match ($eventName) {
            'PageView' => $this->settings->bool('meta_server_page_view'),
            'ViewContent' => $this->settings->bool('meta_server_view_content'),
            'AddToCart' => $this->settings->bool('meta_server_add_to_cart'),
            'InitiateCheckout' => $this->settings->bool('meta_server_initiate_checkout'),
            default => false,
        };
    }

    protected function domainAllowed(Request $request): bool
    {
        $allowed = $this->settings->allowedDomains();

        if (! $allowed) {
            return true;
        }

        $host = Str::lower((string) parse_url((string) $request->headers->get('origin', $request->headers->get('referer')), PHP_URL_HOST));

        return $host && in_array($host, $allowed, true);
    }
}
