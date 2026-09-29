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

    /** the trigger name an admin retry sends with; every other trigger is an automatic one */
    public const TRIGGER_RETRY = 'retry';

    public function __construct(
        protected TrackingSettings $settings,
        protected PayloadBuilder $builder,
        protected MetaCapiClient $meta,
        protected Ga4Client $ga4,
        protected EventLogService $logs,
        protected PurchaseEligibility $eligibility,
        protected PurchaseClaims $claims
    ) {
    }

    /**
     * The single choke point every production Purchase funnels through -- OrderObserver, PaymentObserver, the placed-order listeners and
     * the admin retry all call this rather than MetaCapiClient / Ga4Client directly. It asks PurchaseEligibility first, so no trigger
     * can send a Purchase for an order whose payment is not confirmed (or that is denied / free-and-untracked), and it is the same
     * decision the browser Purchase is subject to.
     *
     * A license lapse doesn't just silently drop the event: it's logged as a failed 'Purchase' entry so it shows up in Logs and can be
     * replayed via the retry action once the license is active again.
     *
     * Duplicates are prevented per DESTINATION, not per order: Meta and GA4 each have their own atomic claim and their own successful-log
     * check, so if Meta succeeds and GA4 fails a retry sends GA4 only, and two racing triggers cannot both send.
     */
    public function send(Order $order, string $trigger): array
    {
        $decision = $this->eligibility->decide(
            $order,
            PurchaseEligibility::CHANNEL_SERVER,
            $trigger === self::TRIGGER_RETRY ? PurchaseEligibility::CONTEXT_RETRY : PurchaseEligibility::CONTEXT_AUTOMATIC
        );

        if (! $decision->allowed) {
            if ($decision->reason === 'license_inactive' && $this->settings->bool('enabled')) {
                $this->logLicenseSkip($order);
            }

            return ['sent' => false, 'reason' => $decision->message(), 'decision' => $decision->reason];
        }

        $storedPayload = TrackingPayload::query()
            ->where('order_id', $order->id)
            ->latest()
            ->first();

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
        $complete = $results !== [] && collect($results)->every(fn ($result) => (bool) ($result['success'] ?? false));

        // advisory only: the per-destination claims and logs decide what is sent, never this flag
        if ($complete) {
            TrackingPayload::query()->where('order_id', $order->id)->update(['status' => 'sent', 'sent_at' => Carbon::now()]);
        }

        return ['sent' => $successful, 'results' => $results];
    }

    /**
     * The admin's "Send test Purchase". A test is NOT a production Purchase: it bypasses eligibility so an admin can check the
     * connection with any order, and to keep that bypass from ever polluting real data it is confined --
     *   - only while Meta Test Mode is ON with a test event code, so Meta files it under Test Events;
     *   - Meta only (GA4's Measurement Protocol has no test mode, so nothing is sent to GA4);
     *   - under its own event_id (`test_<order code>`) and with no order code on the log, so it can never satisfy or block the real
     *     Purchase's duplicate check, and it takes no claim.
     */
    public function sendTest(Order $order): array
    {
        if (! (bool) setting(LicenseSettingsKeys::isActive(self::LICENSE_SLUG), false)) {
            return ['sent' => false, 'reason' => 'The plugin license is not active.'];
        }

        if (! $this->settings->bool('enabled') || ! $this->settings->bool('meta_enabled')) {
            return ['sent' => false, 'reason' => 'The plugin and Meta must be enabled.'];
        }

        if (! $this->settings->bool('meta_test_mode') || trim((string) $this->settings->get('meta_test_event_code')) === '') {
            return ['sent' => false, 'reason' => 'A test Purchase is only sent while Meta Test Mode is ON with a test event code. To send a real Purchase for a paid order use Retry in the Logs.'];
        }

        $payload = $this->builder->fromOrder($order, TrackingPayload::query()->where('order_id', $order->id)->latest()->first())['meta'];
        $payload['event_id'] = 'test_' . $order->code;

        $response = $this->meta->send($payload);

        $this->logs->record(
            'meta',
            'Purchase',
            $payload['event_id'],
            $order->id,
            null,
            $response['payload'] ?? $payload,
            $response['status'] ?? null,
            $response['body'] ?? null,
            (bool) ($response['success'] ?? false),
            $response['error'] ?? null
        );

        return ['sent' => (bool) ($response['success'] ?? false), 'test' => true, 'results' => ['meta' => $response]];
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

    protected function sendMeta(Order $order, string $orderCode, array $payload): array
    {
        return $this->sendOnce($order, 'meta', 'Purchase', $orderCode, $payload, fn (array $body) => $this->meta->send($body));
    }

    protected function sendGa4(Order $order, string $orderCode, array $payload): array
    {
        return $this->sendOnce($order, 'ga4', 'purchase', $orderCode, $payload, fn (array $body) => $this->ga4->send($body));
    }

    /**
     * One destination, at most once per order: skip if it already succeeded, otherwise win the atomic claim (the loser of a race stands
     * down), send, log, and give the claim back if the send failed so a retry can try again.
     *
     * "Already succeeded" is the durable sent marker on the order's claims row (PurchaseClaims::SENT). The successful-log check is kept
     * for orders sent before that marker existed and records the marker when it finds one, so deleting logs later cannot re-open the order.
     */
    protected function sendOnce(Order $order, string $destination, string $eventName, string $orderCode, array $payload, callable $send): array
    {
        if ($this->claims->sent($order, $destination)) {
            $this->logs->duplicate($destination, $eventName, $orderCode, $order->id, $orderCode);

            return ['success' => true, 'duplicate' => true];
        }

        if ($this->logs->hasSuccessful($destination, $eventName, $orderCode, $orderCode)) {
            $this->claims->markSent($order, $destination);
            $this->logs->duplicate($destination, $eventName, $orderCode, $order->id, $orderCode);

            return ['success' => true, 'duplicate' => true];
        }

        if (! $this->claims->claimDestination($order, $destination)) {
            return ['success' => false, 'in_progress' => true];
        }

        $success = false;

        try {
            $response = $send($payload);
            $success = (bool) ($response['success'] ?? false);

            if ($success) {
                $this->claims->markSent($order, $destination);
            }

            $this->logs->record(
                $destination,
                $eventName,
                $orderCode,
                $order->id,
                $orderCode,
                $response['payload'] ?? $payload,
                $response['status'] ?? null,
                $response['body'] ?? null,
                $success,
                $response['error'] ?? null
            );

            return $response;
        } finally {
            if (! $success) {
                $this->claims->releaseDestination($order, $destination);
            }
        }
    }
}
