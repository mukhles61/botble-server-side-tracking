<?php

namespace BotbleServerSideTracking\Plugin\Http\Controllers;

use Botble\Base\Http\Controllers\BaseController;
use Botble\Ecommerce\Models\Order;
use BotbleServerSideTracking\Plugin\Services\BrowserEventService;
use BotbleServerSideTracking\Plugin\Services\LicenseService;
use BotbleServerSideTracking\Plugin\Services\PayloadBuilder;
use BotbleServerSideTracking\Plugin\Services\PurchaseSender;
use BotbleServerSideTracking\Plugin\Services\MetaCapiClient;
use BotbleServerSideTracking\Plugin\Support\TrackingSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SettingsController extends BaseController
{
    public function edit(TrackingSettings $settings)
    {
        page_title()->setTitle('Server Side Tracking Settings');

        return view('plugins/botble-server-side-tracking::settings.index', [
            'settings' => $settings->all(),
            'duplicateRisk' => (bool) setting('facebook_pixel_id') || (bool) setting('facebook_pixel_enabled'),
            'licenseWarning' => $this->licenseWarning(),
        ]);
    }

    protected function licenseWarning(): ?string
    {
        try {
            $license = app(LicenseService::class);
            $license->checkRemoteIfDue();

            return $license->warning();
        } catch (\Throwable) {
            return null;
        }
    }

    public function update(Request $request, TrackingSettings $settings)
    {
        $settings->save($request->all());

        return back()->with('success_msg', 'Settings saved.');
    }

    public function test(Request $request, PayloadBuilder $builder, MetaCapiClient $meta, PurchaseSender $sender)
    {
        $event = (string) $request->input('event_name', 'PageView');

        if ($event === 'Purchase') {
            $order = Order::query()->where('code', $request->input('order_code'))->orWhere('id', $request->input('order_code'))->first();

            if (! $order) {
                return back()->with('error_msg', 'Order was not found for test purchase.');
            }

            return back()->with('success_msg', json_encode($sender->send($order, 'manual')));
        }

        if (! in_array($event, BrowserEventService::ALLOWED_EVENTS, true)) {
            return back()->with('error_msg', 'Unsupported test event.');
        }

        $currency = get_application_currency();

        $payload = [
            'event_name' => $event,
            'event_time' => time(),
            'event_id' => 'test_' . Str::uuid(),
            'action_source' => 'website',
            'event_source_url' => url('/'),
            'user_data' => [
                'client_ip_address' => $request->ip(),
                'client_user_agent' => (string) $request->userAgent(),
            ],
            'custom_data' => [
                'content_type' => 'product',
                'content_ids' => ['test-product'],
                'contents' => [['id' => 'test-product', 'quantity' => 1]],
                'currency' => $currency?->title ?: 'BDT',
                'value' => 1,
            ],
        ];

        $response = $meta->send($payload);

        return back()->with('success_msg', 'Meta response: ' . json_encode([
            'event_id' => $payload['event_id'],
            'status' => $response['status'] ?? null,
            'body' => $response['body'] ?? null,
        ]));
    }
}
