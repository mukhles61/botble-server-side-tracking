<?php

namespace BotbleServerSideTracking\Plugin\Support;

/**
 * The outcome of one Purchase Protection check. `reason` is a stable machine code (see PurchaseEligibility), `message` is for humans.
 */
final class PurchaseDecision
{
    private const MESSAGES = [
        'plugin_disabled' => 'The plugin is disabled.',
        'license_inactive' => 'The plugin license is not active.',
        'browser_purchase_disabled' => 'Browser Purchase is switched off (Server-only Purchase).',
        'not_purchasable' => 'The order or its payment is cancelled, failed, refunded, refunding, fraud or returned.',
        'free_order_not_tracked' => 'Free orders are not tracked as Purchase events on this channel.',
        'payment_not_confirmed' => 'Payment is not confirmed (Payment status must be completed).',
        'manual_only' => 'Manual trigger only is on: automatic Purchase is blocked.',
        'no_trigger_matches' => 'Payment is confirmed but none of the enabled triggers matches this order.',
        'meta_dedup_window_elapsed' => 'The server Purchase was sent too long ago for Meta to still deduplicate a browser copy.',
    ];

    public function __construct(public readonly bool $allowed, public readonly string $reason)
    {
    }

    public static function allow(string $reason): self
    {
        return new self(true, $reason);
    }

    public static function deny(string $reason): self
    {
        return new self(false, $reason);
    }

    public function message(): string
    {
        return self::MESSAGES[$this->reason] ?? ($this->allowed ? 'Purchase allowed (' . $this->reason . ').' : 'Purchase not allowed (' . $this->reason . ').');
    }
}
