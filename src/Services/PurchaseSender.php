<?php

namespace BotbleServerSideTracking\Plugin\Services;

use Botble\Ecommerce\Models\Order;
use BotbleServerSideTracking\Plugin\LicenseManager\Support\LicenseSettingsKeys;
use BotbleServerSideTracking\Plugin\Models\TrackingPayload;
use BotbleServerSideTracking\Plugin\Support\TrackingSettings;
use Illuminate\Support\Carbon;

class PurchaseSender
{
    protected const LICENSE_SLUG = 'botble-server-side-tracking';

    public function __construct(
        protected TrackingSettings $settings,
        protected PayloadBuilder $builder,
        protected MetaCapiClient $meta,
        protected Ga4Client $ga4,
        protected EventLogService $logs
    ) {
    }

    /**
     * The single choke point every purchase-triggering path funnels
     * through -- OrderObserver, PaymentObserver, and the admin
     * test/retry actions all call this rather than MetaCapiClient/
     * Ga4Client directly. Gating here (rather than route middleware,
     * which can't apply to a model-observer-triggered call with no HTTP
     * request/response cycle) is what makes the license check cover the
     * real dispatch, not just the public browser-event route.
     *
     * A license lapse doesn't just silently drop the event: it's logged
     * as a failed 'Purchase' entry (same shape sendMeta/sendGa4 already
     * use) so it shows up in Logs and can be replayed via the existing
     * retry action once the license is active again.
     */
    public function send(Order $order, string $trigger = 'manual'): array
    {
        if (! (bool) setting(LicenseSettingsKeys::isActive(self::LICENSE_SLUG), false)) {
            $this->logLicenseSkip($order);

            return ['sent' => false, 'reason' => 'License inactive'];
        }

        if (! $this->settings->bool('enabled')) {
            return ['sent' => false, 'reason' => 'Plugin disabled'];
        }

        if ($this->settings->bool('purchase_manual_only') && $trigger !== 'manual') {
            return ['sent' => false, 'reason' => 'Manual trigger only is enabled'];
        }

        $storedPayload = TrackingPayload::query()
            ->where('order_id', $order->id)
            ->latest()
            ->first();

        if ($storedPayload?->status === 'sent') {
            return $this->skipSentPayload($order, (string) $order->code);
        }

        $payloads = $this->builder->fromOrder($order, $storedPayload);
        $orderCode = (string) $order->code;
        $results = [];

        if ($this->settings->bool('meta_enabled') && $this->settings->bool('meta_server_purchase')) {
            $results['meta'] = $this->sendMeta($order, $orderCode, $payloads['meta']);
        }

        if ($this->settings->bool('ga4_enabled') && $this->settings->bool('ga4_send_purchase')) {
            $results['ga4'] = $this->sendGa4($order, $orderCode, $payloads['ga4']);
        }

        $successful = collect($results)->contains(fn ($result) => (bool) ($result['success'] ?? false));

        if ($storedPayload && $successful) {
            $storedPayload->update(['status' => 'sent', 'sent_at' => Carbon::now()]);
        }

        return ['sent' => $successful, 'results' => $results];
    }

    protected function logLicenseSkip(Order $order): void
    {
        $orderCode = (string) $order->code;

        if ($this->settings->bool('meta_enabled') && $this->settings->bool('meta_server_purchase')) {
            $this->logs->record('meta', 'Purchase', $orderCode, $order->id, $orderCode, [], null, null, false, 'License inactive -- purchase event not sent.');
        }

        if ($this->settings->bool('ga4_enabled') && $this->settings->bool('ga4_send_purchase')) {
            $this->logs->record('ga4', 'purchase', $orderCode, $order->id, $orderCode, [], null, null, false, 'License inactive -- purchase event not sent.');
        }
    }

    protected function skipSentPayload(Order $order, string $orderCode): array
    {
        $results = [];

        if ($this->settings->bool('meta_enabled') && $this->settings->bool('meta_server_purchase')) {
            $this->logs->duplicate('meta', 'Purchase', $orderCode, $order->id, $orderCode);
            $results['meta'] = ['success' => true, 'duplicate' => true];
        }

        if ($this->settings->bool('ga4_enabled') && $this->settings->bool('ga4_send_purchase')) {
            $this->logs->duplicate('ga4', 'purchase', $orderCode, $order->id, $orderCode);
            $results['ga4'] = ['success' => true, 'duplicate' => true];
        }

        return ['sent' => true, 'duplicate' => true, 'reason' => 'Tracking payload already sent.', 'results' => $results];
    }

    protected function sendMeta(Order $order, string $orderCode, array $payload): array
    {
        if ($this->logs->hasSuccessful('meta', 'Purchase', $orderCode, $orderCode)) {
            $this->logs->duplicate('meta', 'Purchase', $orderCode, $order->id, $orderCode);

            return ['success' => true, 'duplicate' => true];
        }

        $response = $this->meta->send($payload);

        $this->logs->record(
            'meta',
            'Purchase',
            $orderCode,
            $order->id,
            $orderCode,
            $response['payload'] ?? $payload,
            $response['status'] ?? null,
            $response['body'] ?? null,
            (bool) ($response['success'] ?? false),
            $response['error'] ?? null
        );

        return $response;
    }

    protected function sendGa4(Order $order, string $orderCode, array $payload): array
    {
        if ($this->logs->hasSuccessful('ga4', 'purchase', $orderCode, $orderCode)) {
            $this->logs->duplicate('ga4', 'purchase', $orderCode, $order->id, $orderCode);

            return ['success' => true, 'duplicate' => true];
        }

        $response = $this->ga4->send($payload);

        $this->logs->record(
            'ga4',
            'purchase',
            $orderCode,
            $order->id,
            $orderCode,
            $response['payload'] ?? $payload,
            $response['status'] ?? null,
            $response['body'] ?? null,
            (bool) ($response['success'] ?? false),
            $response['error'] ?? null
        );

        return $response;
    }
}
