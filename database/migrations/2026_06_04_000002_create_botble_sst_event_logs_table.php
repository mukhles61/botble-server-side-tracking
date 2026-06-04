<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('botble_sst_event_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('event_name')->index();
            $table->string('event_id')->nullable()->index();
            $table->string('platform', 16)->index();
            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->string('order_code')->nullable()->index();
            $table->json('request_payload')->nullable();
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->longText('response_body')->nullable();
            $table->boolean('success')->default(false)->index();
            $table->boolean('duplicate_skipped')->default(false)->index();
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->index(['platform', 'event_name', 'event_id', 'success'], 'sst_event_unique_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('botble_sst_event_logs');
    }
};
