<?php

namespace BotbleServerSideTracking\Plugin\Services;

use Botble\Ecommerce\Enums\OrderStatusEnum;
use Botble\Ecommerce\Models\Order;
use Botble\Payment\Enums\PaymentStatusEnum;
use Botble\Payment\Models\Payment;
use BotbleServerSideTracking\Plugin\LicenseManager\Support\LicenseSettingsKeys;
use BotbleServerSideTracking\Plugin\Models\EventLog;
use BotbleServerSideTracking\Plugin\Support\PurchaseDecision;
use BotbleServerSideTracking\Plugin\Support\TrackingSettings;
use Illuminate\Support\Carbon;

/**
 * THE ONE place that decides whether an order may generate a Purchase. Every path asks it: the four server triggers (through
 * PurchaseSender), the admin retry, and the browser Purchase handed to the order-success page (PageEvents).
 *
 * The rule, in this order:
 *
 *   1. plugin enabled and license active                                       (both channels)
 *   2. browser channel only: the master switch (Browser Purchase) is on
 *   3. denied states: payment failed / canceled / refunded / refunding / fraud, order canceled / returned  -> never
 *   4. a FREE order (amount 0) has no payment to confirm: the channel's "track free orders" switch alone decides
 *   5. otherwise PAYMENT MUST BE COMPLETED. This is mandatory and cannot be configured away: order status "processing" or
 *      "completed" never substitutes for it, it can only be an ADDITIONAL condition (step 7)
 *   6. automatic context + the channel's "manual only" switch: server = blocked; browser = allowed only for an order an admin armed
 *      (arming itself requires steps 1-5, so an unpaid order can never be armed into a real Purchase)
 *   7. automatic context: at least one enabled trigger of the channel is satisfied
 *        payment completed (already true at this point), OR order status processing, OR order status completed
 *   8. browser channel only: a server Meta Purchase, if one exists, must still be inside Meta's deduplication window
 *
 * Contexts: `automatic` = a trigger or a page render; `retry` = an admin re-sending a FAILED Purchase for a real order -- steps 1-5
 * apply in full (so a retry can never turn an unpaid order into a Purchase) but the channel's trigger switches and "manual only"
 * are what a retry exists to override. The admin's Purchase *test* tool is not a context here: it never sends a production Purchase
 * (see PurchaseSender::sendTest).
 *
 * Browser and server keep separate switches but share steps 1, 3, 4 and 5, so one cannot be looser than the other on payment.
 */
class PurchaseEligibility
{
    public const CHANNEL_SERVER = 'server';

    public const CHANNEL_BROWSER = 'browser';

    public const CONTEXT_AUTOMATIC = 'automatic';

    public const CONTEXT_RETRY = 'retry';

    /**
     * Meta deduplicates a browser and a server event with the same event_name + event_id only when they arrive within 48 hours of each
     * other (Meta's Conversions API "Handling duplicate events" documentation). A browser Purchase sent later than that would be counted
     * as a SECOND purchase, so it is never sent. The margin keeps clear of clock skew, retries and the gap between our event_time and
     * Meta's receipt time.
     */
    public const META_DEDUP_WINDOW_HOURS = 48;

    public const META_DEDUP_SAFETY_MARGIN_HOURS = 12;

    protected const DENIED_PAYMENT_STATUSES = [
        PaymentStatusEnum::FAILED,
        PaymentStatusEnum::CANCELED,
        PaymentStatusEnum::REFUNDED,
        PaymentStatusEnum::REFUNDING,
        PaymentStatusEnum::FRAUD,
    ];

    protected const DENIED_ORDER_STATUSES = [
        OrderStatusEnum::CANCELED,
        OrderStatusEnum::RETURNED,
    ];

    public function __construct(protected TrackingSettings $settings, protected PurchaseClaims $claims)
    {
    }

    public function decide(Order $order, string $channel, string $context = self::CONTEXT_AUTOMATIC): PurchaseDecision
    {
        if (! $this->settings->bool('enabled')) {
            return PurchaseDecision::deny('plugin_disabled');
        }

        if (! (bool) setting(LicenseSettingsKeys::isActive('botble-server-side-tracking'), false)) {
            return PurchaseDecision::deny('license_inactive');
        }

        if ($channel === self::CHANNEL_BROWSER && $this->settings->bool('disable_browser_purchase')) {
            return PurchaseDecision::deny('browser_purchase_disabled');
        }

        $paymentStatus = $this->paymentStatus($order);
        $orderStatus = $this->value($order->status);

        if (in_array($paymentStatus, self::DENIED_PAYMENT_STATUSES, true) || in_array($orderStatus, self::DENIED_ORDER_STATUSES, true)) {
            return PurchaseDecision::deny('not_purchasable');
        }

        $free = (float) $order->amount === 0.0;

        if ($free) {
            if (! $this->settings->bool($this->key($channel, 'purchase_track_free_orders'))) {
                return PurchaseDecision::deny('free_order_not_tracked');
            }
        } elseif ($paymentStatus !== PaymentStatusEnum::COMPLETED) {
            return PurchaseDecision::deny('payment_not_confirmed');
        }

        if ($context === self::CONTEXT_RETRY) {
            return $this->finalize($order, $channel, $free ? 'free_order' : 'payment_completed');
        }

        if ($this->settings->bool($this->key($channel, 'purchase_manual_only'))) {
            if ($channel !== self::CHANNEL_BROWSER || ! $this->claims->armed($order)) {
                return PurchaseDecision::deny('manual_only');
            }

            return $this->finalize($order, $channel, 'armed');
        }

        if ($free) {
            return $this->finalize($order, $channel, 'free_order');
        }

        if ($this->settings->bool($this->key($channel, 'purchase_on_payment_completed'))) {
            return $this->finalize($order, $channel, 'payment_completed');
        }

        if ($orderStatus === OrderStatusEnum::PROCESSING && $this->settings->bool($this->key($channel, 'purchase_on_order_processing'))) {
            return $this->finalize($order, $channel, 'order_processing');
        }

        if ($orderStatus === OrderStatusEnum::COMPLETED && $this->settings->bool($this->key($channel, 'purchase_on_order_completed'))) {
            return $this->finalize($order, $channel, 'order_completed');
        }

        return PurchaseDecision::deny('no_trigger_matches');
    }

    /**
     * The last check, browser channel only: if the server already sent a Meta Purchase for this order, a browser copy is only useful
     * (and only safe) while Meta can still pair the two. With no server Purchase there is nothing to double-count.
     */
    protected function finalize(Order $order, string $channel, string $reason): PurchaseDecision
    {
        if ($channel !== self::CHANNEL_BROWSER) {
            return PurchaseDecision::allow($reason);
        }

        $sentAt = EventLog::query()
            ->where('platform', 'meta')
            ->where('event_name', 'Purchase')
            ->where('order_code', (string) $order->code)
            ->where('success', true)
            ->where('duplicate_skipped', false)
            ->min('created_at');

        // the durable marker survives deleted logs; the earlier of the two is when Meta received the server Purchase
        $markedAt = $this->claims->sentAt($order, 'meta');

        if ($markedAt && (! $sentAt || Carbon::parse($markedAt)->lt(Carbon::parse($sentAt)))) {
            $sentAt = $markedAt;
        }

        if ($sentAt && now()->diffInSeconds(Carbon::parse($sentAt), true) > $this->safeDedupWindowSeconds()) {
            return PurchaseDecision::deny('meta_dedup_window_elapsed');
        }

        return PurchaseDecision::allow($reason);
    }

    public function safeDedupWindowSeconds(): int
    {
        return (self::META_DEDUP_WINDOW_HOURS - self::META_DEDUP_SAFETY_MARGIN_HOURS) * 3600;
    }

    /**
     * "purchase_on_payment_completed" for the server, "browser_purchase_on_payment_completed" for the browser.
     */
    protected function key(string $channel, string $setting): string
    {
        return $channel === self::CHANNEL_BROWSER ? 'browser_' . $setting : $setting;
    }

    /**
     * A fresh read, never the order's cached relation: the payment may have been confirmed a moment ago by another process.
     */
    protected function paymentStatus(Order $order): ?string
    {
        if (! $order->payment_id || ! class_exists(Payment::class)) {
            return null;
        }

        $status = Payment::query()->whereKey($order->payment_id)->value('status');

        return $status === null ? null : $this->value($status);
    }

    protected function value(mixed $status): string
    {
        return is_object($status) && method_exists($status, 'getValue') ? (string) $status->getValue() : (string) $status;
    }
}
