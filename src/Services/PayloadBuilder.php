<?php

namespace BotbleServerSideTracking\Plugin\Services;

use Botble\Ecommerce\Models\Order;
use BotbleServerSideTracking\Plugin\Models\TrackingPayload;
use BotbleServerSideTracking\Plugin\Support\TrackingSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class PayloadBuilder
{
    public function __construct(protected TrackingSettings $settings)
    {
    }

    public function fromOrder(Order $order, ?TrackingPayload $storedPayload = null): array
    {
        $order->loadMissing(['products', 'address', 'user', 'payment']);

        $context = $storedPayload?->payload ?: [];
        $orderCode = (string) $order->code;
        $currency = $this->currency($order);
        $items = $this->orderItems($order);
        $sourceUrl = $storedPayload?->source_url ?: url('/');

        $email = $order->address->email ?: $order->user->email;
        $phone = $order->address->phone ?: $order->user->phone;

        return [
            'meta' => [
                'event_name' => 'Purchase',
                'event_time' => time(),
                'event_id' => $orderCode,
                'action_source' => 'website',
                'event_source_url' => $sourceUrl,
                'user_data' => array_filter([
                    'em' => $this->hash($email),
                    'ph' => $this->hash($phone),
                    'client_ip_address' => $storedPayload?->ip ?: Arr::get($context, 'ip'),
                    'client_user_agent' => $storedPayload?->user_agent ?: Arr::get($context, 'user_agent'),
                    'fbp' => $storedPayload?->fbp ?: Arr::get($context, 'fbp'),
                    'fbc' => $storedPayload?->fbc ?: Arr::get($context, 'fbc'),
                ]),
                'custom_data' => [
                    'currency' => $currency,
                    'value' => $this->money($order->amount),
                    'order_id' => $orderCode,
                    'content_type' => 'product',
                    'content_ids' => collect($items)->pluck('item_id')->map(fn ($id) => (string) $id)->all(),
                    'contents' => collect($items)->map(fn ($item) => [
                        'id' => (string) $item['item_id'],
                        'quantity' => (int) $item['quantity'],
                        'item_price' => $this->money($item['price']),
                    ])->all(),
                ],
            ],
            'ga4' => [
                'client_id' => $this->gaClientId($storedPayload?->ga ?: Arr::get($context, 'ga')),
                'events' => [[
                    'name' => 'purchase',
                    'params' => array_filter([
                        'transaction_id' => $orderCode,
                        'currency' => $currency,
                        'value' => $this->money($order->amount),
                        'items' => $items,
                        'debug_mode' => $this->settings->bool('ga4_debug_mode') ? true : null,
                    ], fn ($value) => $value !== null),
                ]],
            ],
        ];
    }

    public function browserEvent(Request $request): array
    {
        $eventName = (string) $request->input('event_name');
        $customData = (array) $request->input('custom_data', []);

        return [
            'event_name' => $eventName,
            'event_time' => time(),
            'event_id' => (string) $request->input('event_id'),
            'action_source' => 'website',
            'event_source_url' => (string) $request->input('source_url', $request->headers->get('referer', url('/'))),
            'user_data' => array_filter([
                'client_ip_address' => $request->ip(),
                'client_user_agent' => (string) $request->userAgent(),
                'fbp' => $request->cookie('_fbp') ?: $request->input('fbp'),
                'fbc' => $request->cookie('_fbc') ?: $request->input('fbc'),
            ]),
            'custom_data' => $this->normalizeCustomData($eventName, $customData),
        ];
    }

    public function orderSnapshot(Order $order, Request $request): array
    {
        return [
            'source_url' => $request->headers->get('referer', url('/')),
            'fbp' => $request->cookie('_fbp'),
            'fbc' => $request->cookie('_fbc'),
            'ga' => $request->cookie('_ga'),
            'ip' => $request->ip(),
            'user_agent' => (string) $request->userAgent(),
        ];
    }

    protected function normalizeCustomData(string $eventName, array $data): array
    {
        return array_filter([
            'content_ids' => Arr::get($data, 'content_ids', []),
            'content_name' => Arr::get($data, 'content_name'),
            'content_type' => Arr::get($data, 'content_type', 'product'),
            'contents' => Arr::get($data, 'contents', []),
            'currency' => Arr::get($data, 'currency', $this->applicationCurrency()),
            'value' => Arr::get($data, 'value'),
            'num_items' => $eventName === 'InitiateCheckout' ? Arr::get($data, 'num_items') : null,
        ], fn ($value) => $value !== null && $value !== [] && $value !== '');
    }

    protected function orderItems(Order $order): array
    {
        return $order->products->map(fn ($item) => [
            'item_id' => (string) $item->product_id,
            'item_name' => (string) $item->product_name,
            'price' => $this->money($item->price),
            'quantity' => (int) $item->qty,
        ])->values()->all();
    }

    protected function gaClientId(?string $ga): string
    {
        if ($ga && preg_match('/GA\d+\.\d+\.(\d+\.\d+)/', $ga, $matches)) {
            return $matches[1];
        }

        return (string) Str::uuid();
    }

    protected function hash(?string $value): ?string
    {
        $value = trim(Str::lower((string) $value));

        return $value ? hash('sha256', $value) : null;
    }

    protected function currency(Order $order): string
    {
        return $order->getCustomerCurrency() ?: $this->applicationCurrency();
    }

    protected function money(mixed $value): float
    {
        return round((float) $value, 2);
    }

    protected function applicationCurrency(): string
    {
        $currency = get_application_currency();

        return $currency?->title ?: 'BDT';
    }
}
