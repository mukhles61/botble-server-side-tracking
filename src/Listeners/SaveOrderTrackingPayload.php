<?php

namespace BotbleServerSideTracking\Plugin\Listeners;

use Botble\Ecommerce\Events\OrderPlacedEvent;
use BotbleServerSideTracking\Plugin\Models\TrackingPayload;
use BotbleServerSideTracking\Plugin\Services\PayloadBuilder;
use BotbleServerSideTracking\Plugin\Support\TrackingSettings;
use Illuminate\Http\Request;

class SaveOrderTrackingPayload
{
    public function __construct(protected TrackingSettings $settings, protected PayloadBuilder $builder, protected Request $request)
    {
    }

    public function handle(OrderPlacedEvent $event): void
    {
        if (! $this->settings->bool('enabled')) {
            return;
        }

        $snapshot = $this->builder->orderSnapshot($event->order, $this->request);

        $sourceUrl = mb_substr((string) $snapshot['source_url'], 0, 2048);

        TrackingPayload::query()->updateOrCreate(
            ['order_id' => $event->order->id],
            [
                'order_code' => $event->order->code,
                'payload' => $snapshot,
                'source_url' => $sourceUrl,
                'fbp' => $snapshot['fbp'],
                'fbc' => $snapshot['fbc'],
                'ga' => $snapshot['ga'],
                'ip' => $snapshot['ip'],
                'user_agent' => $snapshot['user_agent'],
                'status' => 'pending',
            ]
        );
    }
}
