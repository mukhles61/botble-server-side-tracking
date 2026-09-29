<?php

namespace BotbleServerSideTracking\Plugin\Services;

use Botble\Ecommerce\Models\Order;
use BotbleServerSideTracking\Plugin\Models\TrackingPayload;
use Illuminate\Support\Facades\Schema;

/**
 * Durable, atomic Purchase claims, stored on the order's botble_sst_payloads row. Every claim is one
 * `UPDATE ... WHERE id = <canonical row> AND <column> IS NULL` and is decided by the affected-row count, so two racing requests can
 * never both win, and nothing depends on the cache driver (a cache clear cannot forget a claim).
 *
 * The canonical row is the order's OLDEST row (lowest id). order_id is not unique and row()'s firstOrCreate is not atomic, so racing
 * first triggers on an order that had no row can each insert one. Claiming "whatever rows match the order" then let every racer win its
 * own row (several server Purchases), and requiring exactly one matched row made every later claim fail (no Purchase at all). All
 * racers now contend on the same single row. Markers and "already claimed" checks read every row of the order.
 *
 *  - browser:      one browser Purchase per order, forever (browser_purchase_at). Taken only AFTER eligibility succeeded.
 *  - meta / ga4:   "a server send is in progress or done". Released again when the send fails so it can be retried; a claim
 *                  older than STALE_SECONDS is taken over (a process that died mid-send must not block the order for good).
 *  - sent markers: "the destination accepted this order's Purchase" (meta_purchase_sent_at / ga4_purchase_sent_at). Set on success,
 *                  never cleared; a marked destination can never be claimed again, whatever happened to the event logs.
 */
class PurchaseClaims
{
    public const STALE_SECONDS = 120;

    public const DESTINATIONS = [
        'meta' => 'meta_purchase_claimed_at',
        'ga4' => 'ga4_purchase_claimed_at',
    ];

    /**
     * "The destination accepted this order's Purchase": set once, never cleared. A claim alone is not enough after a success, because a
     * claim older than STALE_SECONDS is taken over; without this marker only the event logs (which an admin can delete) stood between a
     * later trigger and a second Purchase.
     */
    public const SENT = [
        'meta' => 'meta_purchase_sent_at',
        'ga4' => 'ga4_purchase_sent_at',
    ];

    protected static bool $markersReady = false;

    public function claimBrowser(Order $order): bool
    {
        $id = $this->canonicalId($order);

        if ($this->browserClaimed($order)) {
            return false;
        }

        return TrackingPayload::query()
            ->whereKey($id)
            ->whereNull('browser_purchase_at')
            ->update(['browser_purchase_at' => now()]) === 1;
    }

    public function browserClaimed(Order $order): bool
    {
        return TrackingPayload::query()->where('order_id', $order->getKey())->whereNotNull('browser_purchase_at')->exists();
    }

    public function arm(Order $order): void
    {
        $this->row($order);

        TrackingPayload::query()->where('order_id', $order->getKey())->update(['browser_purchase_armed_at' => now()]);
    }

    public function armed(Order $order): bool
    {
        return TrackingPayload::query()->where('order_id', $order->getKey())->whereNotNull('browser_purchase_armed_at')->exists();
    }

    public function claimDestination(Order $order, string $destination): bool
    {
        $column = self::DESTINATIONS[$destination];
        $id = $this->canonicalId($order);

        return TrackingPayload::query()
            ->whereKey($id)
            ->when($this->markersReady(), fn ($query) => $query->whereNull(self::SENT[$destination]))
            ->where(fn ($query) => $query->whereNull($column)->orWhere($column, '<', now()->subSeconds(self::STALE_SECONDS)))
            ->update([$column => now()]) === 1;
    }

    /**
     * The claim is only given back while the destination has not accepted the Purchase: a failed send must be retryable, a sent one never.
     */
    public function releaseDestination(Order $order, string $destination): void
    {
        TrackingPayload::query()
            ->where('order_id', $order->getKey())
            ->when($this->markersReady(), fn ($query) => $query->whereNull(self::SENT[$destination]))
            ->update([self::DESTINATIONS[$destination] => null]);
    }

    public function markSent(Order $order, string $destination): void
    {
        if (! $this->markersReady()) {
            return;
        }

        $this->row($order);

        TrackingPayload::query()
            ->where('order_id', $order->getKey())
            ->whereNull(self::SENT[$destination])
            ->update([self::SENT[$destination] => now()]);
    }

    public function sent(Order $order, string $destination): bool
    {
        return $this->sentAt($order, $destination) !== null;
    }

    /** when the destination accepted this order's Purchase, or null */
    public function sentAt(Order $order, string $destination): ?string
    {
        if (! $this->markersReady()) {
            return null;
        }

        $value = TrackingPayload::query()->where('order_id', $order->getKey())->min(self::SENT[$destination]);

        return $value === null ? null : (string) $value;
    }

    /**
     * Code deployed before `php artisan migrate` ran must not break a courier webhook or the order-success page: until the sent-marker
     * columns exist, claims behave exactly as before (claim + successful-log check). A found column is remembered for the process.
     */
    protected function markersReady(): bool
    {
        if (self::$markersReady) {
            return true;
        }

        try {
            return self::$markersReady = Schema::hasColumn((new TrackingPayload())->getTable(), self::SENT['meta']);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The order's tracking row. Orders placed before the plugin, or created in the admin, have none; a claim-only row is made for them
     * (it carries no attribution data, exactly like the empty context the server Purchase already falls back to).
     */
    protected function row(Order $order): TrackingPayload
    {
        return TrackingPayload::query()->firstOrCreate(
            ['order_id' => $order->getKey()],
            ['order_code' => (string) $order->code, 'payload' => ['claim_only' => true], 'status' => 'pending']
        );
    }

    /** The row every claim of this order is decided on: the oldest one (see the class comment). Read after row() committed its insert. */
    protected function canonicalId(Order $order): int
    {
        $this->row($order);

        return (int) TrackingPayload::query()->where('order_id', $order->getKey())->min('id');
    }
}
