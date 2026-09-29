<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A durable "this order's server Purchase reached the destination" marker, one per destination.
 *
 * Before: after a successful send, the only thing stopping a second Purchase for the same order was a successful row in
 * botble_sst_event_logs, because the claim (meta_purchase_claimed_at / ga4_purchase_claimed_at) is taken over once it is older than
 * PurchaseClaims::STALE_SECONDS. Logs can be deleted (Logs > Delete, Delete old logs), so a later Payment -> completed, an order status
 * trigger or a Retry could send the order's Purchase a second time.
 *
 * Purely additive. The backfill marks every order that already has a successful, non-duplicate Purchase log as sent, so orders tracked
 * before this migration are protected at once. No existing column or row value is changed.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('botble_sst_payloads', function (Blueprint $table): void {
            if (! Schema::hasColumn('botble_sst_payloads', 'meta_purchase_sent_at')) {
                $table->timestamp('meta_purchase_sent_at')->nullable();
            }

            if (! Schema::hasColumn('botble_sst_payloads', 'ga4_purchase_sent_at')) {
                $table->timestamp('ga4_purchase_sent_at')->nullable();
            }
        });

        if (! Schema::hasTable('botble_sst_event_logs')) {
            return;
        }

        foreach (['meta' => ['meta_purchase_sent_at', 'Purchase'], 'ga4' => ['ga4_purchase_sent_at', 'purchase']] as $platform => [$column, $eventName]) {
            $sent = DB::table('botble_sst_event_logs')
                ->where('platform', $platform)
                ->where('event_name', $eventName)
                ->where('success', true)
                ->where('duplicate_skipped', false)
                ->whereNotNull('order_code')
                ->groupBy('order_code')
                ->selectRaw('order_code, MIN(created_at) as sent_at')
                ->get();

            foreach ($sent as $row) {
                DB::table('botble_sst_payloads')
                    ->where('order_code', $row->order_code)
                    ->whereNull($column)
                    ->update([$column => $row->sent_at ?: now()]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('botble_sst_payloads', function (Blueprint $table): void {
            $table->dropColumn(['meta_purchase_sent_at', 'ga4_purchase_sent_at']);
        });
    }
};
