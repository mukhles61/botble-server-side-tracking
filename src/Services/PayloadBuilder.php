<?php

namespace BotbleServerSideTracking\Plugin\Services;

use Botble\Ecommerce\Models\Order;
use Botble\Ecommerce\Models\Product;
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
                'custom_data' => $this->purchaseCustomData($order),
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

    /**
     * The Meta Purchase custom_data. The single source for BOTH the server Purchase (fromOrder) and the
     * browser Purchase the storefront hands to GTM (PageEvents), so the two can never disagree.
     *
     * value is the order's final amount (what the customer is charged: items + shipping + tax - discounts),
     * the semantics this plugin's server Purchase has always used. Botble core's own GA4-facing dataLayer
     * `purchase` carries sub_total instead; that key is left untouched for GA4 and the Meta tag reads the
     * dedicated meta_value key.
     */
    public function purchaseCustomData(Order $order): array
    {
        $order->loadMissing(['products']);

        $items = $this->orderItems($order);
        $catalogIds = $this->catalogIds(collect($items)->pluck('item_id')->all());
        $contents = collect($items)->map(fn ($item) => [
            'id' => $catalogIds[(string) $item['item_id']],
            'quantity' => (int) $item['quantity'],
            'item_price' => $this->money($item['price']),
        ])->all();

        return [
            'currency' => $this->currency($order),
            'value' => $this->money($order->amount),
            'order_id' => (string) $order->code,
            'content_type' => 'product',
            'content_ids' => array_values(array_unique(array_column($contents, 'id'))),
            'contents' => $contents,
        ];
    }

    /**
     * The Meta catalog identifier of cart / order lines. A line for a product variation is sold under the id of
     * the variation's product, but the catalog (and the ViewContent / AddToCart ids, which come from the product
     * page) lists the parent product, so a variation maps to its parent; any other id maps to itself.
     *
     * @param  array<int, int|string>  $productIds
     * @return array<string, string> product id => catalog id
     */
    public function catalogIds(array $productIds): array
    {
        $ids = array_values(array_unique(array_map('strval', $productIds)));
        $products = Product::query()->whereIn('id', $ids)->get()->keyBy(fn (Product $product) => (string) $product->getKey());
        $catalogIds = [];

        foreach ($ids as $id) {
            $product = $products->get($id);

            $catalogIds[$id] = (string) ($product?->original_product?->getKey() ?: $id);
        }

        return $catalogIds;
    }

    public function browserEvent(Request $request): array
    {
        $eventName = (string) $request->input('event_name');
        $customData = (array) $request->input('custom_data', []);
        $sourceUrl = (string) $request->input('source_url', $request->headers->get('referer', url('/')));
        $eventTime = time();

        return [
            'event_name' => $eventName,
            'event_time' => $eventTime,
            'event_id' => (string) $request->input('event_id'),
            'action_source' => 'website',
            'event_source_url' => $sourceUrl,
            'user_data' => array_filter([
                'client_ip_address' => $request->ip(),
                'client_user_agent' => (string) $request->userAgent(),
                'fbp' => $this->attributionId($request, '_fbp', 'fbp'),
                'fbc' => $this->attributionId($request, '_fbc', 'fbc') ?: $this->fbcFromClickId($sourceUrl, $eventTime),
            ]),
            'custom_data' => $this->normalizeCustomData($eventName, $customData),
        ];
    }

    /**
     * Meta's _fbp / _fbc browser ids. The cookie is preferred; the value the storefront script read from
     * document.cookie and posted in the body is the fallback. Anything that does not look like a Meta id
     * is dropped rather than forwarded to the Conversions API.
     */
    protected function attributionId(Request $request, string $cookie, string $input): ?string
    {
        foreach ([$request->cookie($cookie), $request->input($input)] as $value) {
            if (is_string($value) && preg_match('/^fb\.\d\.\d{10,13}\.[A-Za-z0-9_.\-]{1,255}$/', $value)) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Meta's documented fbc format when the cookie is missing but the landing URL carries an fbclid:
     * fb.<subdomain index>.<time in ms>.<fbclid>. Nothing is invented: no fbclid, no fbc.
     */
    protected function fbcFromClickId(string $sourceUrl, int $eventTime): ?string
    {
        parse_str((string) parse_url($sourceUrl, PHP_URL_QUERY), $query);

        $clickId = $query['fbclid'] ?? null;

        if (! is_string($clickId) || ! preg_match('/^[A-Za-z0-9_\-]{1,255}$/', $clickId)) {
            return null;
        }

        return 'fb.1.' . ($eventTime * 1000) . '.' . $clickId;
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
