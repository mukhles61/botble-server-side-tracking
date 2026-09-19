<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Durable, database-backed Purchase claims (a cache lock is lost by any cache clear).
 *
 * browser_purchase_at            the one browser Purchase this order may ever hand to a page (atomic "claim if empty")
 * browser_purchase_armed_at      an admin's explicit approval of a browser Purchase while "Manual browser Purchase only" is on
 * meta_purchase_claimed_at       a server send to Meta is in progress / done (cleared again when the send fails)
 * ga4_purchase_claimed_at        the same for GA4
 *
 * Purely additive: no existing column or row is touched, so the migration is backward compatible.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('botble_sst_payloads', function (Blueprint $table): void {
            $table->timestamp('browser_purchase_at')->nullable();
            $table->timestamp('browser_purchase_armed_at')->nullable();
            $table->timestamp('meta_purchase_claimed_at')->nullable();
            $table->timestamp('ga4_purchase_claimed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('botble_sst_payloads', function (Blueprint $table): void {
            $table->dropColumn(['browser_purchase_at', 'browser_purchase_armed_at', 'meta_purchase_claimed_at', 'ga4_purchase_claimed_at']);
        });
    }
};
