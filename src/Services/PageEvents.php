<?php

namespace BotbleServerSideTracking\Plugin\Services;

use Botble\Ecommerce\Facades\Cart;
use Botble\Ecommerce\Models\Order;
use Botble\Ecommerce\Models\Product;
use BotbleServerSideTracking\Plugin\Support\TrackingSettings;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * The canonical Meta events of one page render that the SERVER knows about: ViewContent (a product detail
 * page), InitiateCheckout (the checkout page) and Purchase (the order-success page).
 *
 * Each gets ONE event_id, minted here, and that id is then used by both halves of the pair:
 *   browser -- the id is added to the dataLayer event Botble core already renders (view_item,
 *              begin_checkout, purchase), where the GTM Meta tag reads it as fbq's eventID;
 *   server  -- the storefront script posts the descriptor to the browser-event endpoint (ViewContent,
 *              InitiateCheckout) or the order observers send it (Purchase, event_id = order code).
 * PageView and AddToCart have no server-rendered counterpart, so the storefront script mints those ids.
 *
 * Detection uses what Botble itself tells us -- the product-page render action, the checkout route names
 * and the order token -- never the DOM, so home / listing / category / search / cart pages can never
 * produce a ViewContent and the thank-you page can never produce an InitiateCheckout.
 *
 * State lives on the current request so nothing leaks between requests in a long-lived worker.
 */
class PageEvents
{
    protected const ATTRIBUTE = 'botble_sst_page_events';

    /**
     * The dataLayer keys the GTM Meta tags read. GTM keeps a key until something overwrites it, so a push that carries
     * no event_id (a repeat visit, a reloaded thank-you page) would otherwise be read with whatever an earlier push left
     * behind. Such pushes blank these keys explicitly instead.
     */
    protected const META_KEYS = ['event_id', 'content_ids', 'contents', 'content_type', 'content_name', 'num_items', 'meta_value', 'order_id'];

    public function __construct(
        protected TrackingSettings $settings,
        protected PayloadBuilder $builder,
        protected PurchaseEligibility $eligibility,
        protected PurchaseClaims $claims
    ) {
    }

    public function enabled(): bool
    {
        return $this->settings->bool('enabled')
            && $this->settings->bool('browser_inject_events')
            && $this->settings->bool('browser_add_event_id');
    }

    /**
     * BASE_ACTION_PUBLIC_RENDER_SINGLE with a Product: Botble's own "this is a product detail page".
     */
    public function viewContent(Product $product): void
    {
        if (! $this->enabled() || $this->has('ViewContent')) {
            return;
        }

        $price = $this->money($product->front_sale_price ?: $product->price);

        $this->remember('ViewContent', $this->mint('ViewContent'), [
            'content_ids' => [(string) $product->getKey()],
            'content_name' => (string) $product->name,
            'content_type' => 'product',
            'contents' => [['id' => (string) $product->getKey(), 'quantity' => 1, 'item_price' => $price]],
            'currency' => $this->currency(),
            'value' => $price,
        ], true);
    }

    /**
     * Checkout page only (route public.checkout.information). One event per checkout initiation: the same
     * cart on the same checkout token never produces a second one, however often the page is opened.
     */
    public function initiateCheckout(): void
    {
        if (! $this->enabled() || $this->has('InitiateCheckout')) {
            return;
        }

        $cart = Cart::instance('cart');
        $lines = $cart->content();

        if ($lines->isEmpty()) {
            return;
        }

        $catalogIds = $this->builder->catalogIds($lines->pluck('id')->all());

        $contents = $lines->map(fn ($line) => [
            'id' => $catalogIds[(string) $line->id],
            'quantity' => (int) $line->qty,
            'item_price' => $this->money($line->price),
        ])->values()->all();

        $customData = [
            'content_ids' => array_values(array_unique(array_column($contents, 'id'))),
            'content_type' => 'product',
            'contents' => $contents,
            'currency' => $this->currency(),
            'num_items' => array_sum(array_column($contents, 'quantity')),
            'value' => $this->money($cart->rawSubTotal()),
        ];

        $signature = md5(json_encode([$contents, $customData['value']]));
        $sessionKey = 'botble_sst_initiate_checkout_' . md5((string) $this->routeParameter('token'));

        if (session($sessionKey) === $signature) {
            $this->remember('InitiateCheckout', null, [], false);

            return;
        }

        session([$sessionKey => $signature]);

        $this->remember('InitiateCheckout', $this->mint('InitiateCheckout'), $customData, true);
    }

    /**
     * Order-success page. event_id is the order code, the id the server Purchase already uses, so the pair matches by construction.
     * The server copy is sent by the order observers, never through the browser endpoint.
     *
     * The browser copy is subject to the SAME Purchase Protection as the server copy (PurchaseEligibility): while the payment is not
     * confirmed, on a denied order, with the browser switch off, and so on, this page gets a blank Purchase -- the Meta keys are blanked
     * rather than omitted, so GTM can never reuse an id an earlier push (the PageView) left behind. Only an approved render takes the
     * durable once-per-order claim, so a pending / ineligible render never uses it up: the customer revisiting after the payment was
     * confirmed still gets their one browser Purchase, and a reload, back/forward or a cache clear never gets a second one.
     */
    public function purchase(Order $order): void
    {
        if (! $this->enabled() || $this->has('Purchase')) {
            return;
        }

        $code = (string) $order->code;

        if ($code === '' || ! $this->eligibility->decide($order, PurchaseEligibility::CHANNEL_BROWSER)->allowed || ! $this->claims->claimBrowser($order)) {
            $this->remember('Purchase', null, [], false);

            return;
        }

        $this->remember('Purchase', $code, $this->builder->purchaseCustomData($order), false, ['datalayer' => true]);
    }

    /**
     * Filter `ecommerce.google_tag_manager.push_event`: add the canonical id and the Meta payload to the
     * dataLayer event core is about to render. Only ADDS keys -- items[], value and every other key that GA4
     * reads are left exactly as core built them.
     */
    public function enrichDataLayer(array $data, string $event): array
    {
        $name = ['view_item' => 'ViewContent', 'begin_checkout' => 'InitiateCheckout', 'purchase' => 'Purchase'][$event] ?? null;

        if (! $name || ! $this->enabled()) {
            return $data;
        }

        if ($name === 'InitiateCheckout') {
            $this->initiateCheckout();
        } elseif ($name === 'Purchase' && ! $this->has('Purchase')) {
            $order = Order::query()->where('code', $data['transaction_id'] ?? '')->first();

            if ($order) {
                $this->purchase($order);
            }
        }

        $descriptor = $this->events()[$name] ?? null;

        if (! $descriptor || ! $descriptor['event_id']) {
            return $data + array_fill_keys(self::META_KEYS, '');
        }

        $data['event_id'] = $descriptor['event_id'];
        $data['meta_value'] = $descriptor['custom_data']['value'] ?? null;

        foreach (['content_ids', 'contents', 'content_type', 'content_name', 'num_items', 'order_id'] as $key) {
            if (array_key_exists($key, $descriptor['custom_data'])) {
                $data[$key] = $descriptor['custom_data'][$key];
            }
        }

        if ($name === 'Purchase') {
            // core's own push now carries the id: the storefront script must not push a second id-bearing purchase (the GTM Purchase tag
            // would fire twice). Without a core push (a customer revisiting in a new session has none) the script pushes it itself.
            $this->remember('Purchase', $descriptor['event_id'], $descriptor['custom_data'], $descriptor['server_copy'], ['datalayer' => false]);
        }

        return $data;
    }

    /**
     * What the storefront script must emit on this page, for GTM-less installs too: the checkout and
     * order-success events are resolved from the route here, so they do not depend on core's GTM push.
     *
     * @return array<int, array{event_name: string, event_id: string, custom_data: array, server_copy: bool}>
     */
    public function forScript(): array
    {
        if (! $this->enabled()) {
            return [];
        }

        $route = Route::currentRouteName();

        if ($route === 'public.checkout.information') {
            $this->initiateCheckout();
        } elseif ($route === 'public.checkout.success' && ! $this->has('Purchase')) {
            $order = Order::query()->where('token', (string) $this->routeParameter('token'))->latest('id')->first();

            if ($order) {
                $this->purchase($order);
            }
        }

        return collect($this->events())
            ->filter(fn (array $descriptor) => (bool) $descriptor['event_id'])
            ->map(fn (array $descriptor, string $name) => ['event_name' => $name] + collect($descriptor)->except('datalayer')->all() + ($name === 'Purchase' ? ['push_datalayer' => (bool) ($descriptor['datalayer'] ?? true)] : []))
            ->values()
            ->all();
    }

    protected function remember(string $name, ?string $eventId, array $customData, bool $serverCopy, array $extra = []): void
    {
        $events = $this->events();
        $events[$name] = ['event_id' => $eventId, 'custom_data' => $customData, 'server_copy' => $serverCopy] + $extra;

        request()->attributes->set(self::ATTRIBUTE, $events);
    }

    protected function has(string $name): bool
    {
        return array_key_exists($name, $this->events());
    }

    protected function events(): array
    {
        return (array) request()->attributes->get(self::ATTRIBUTE, []);
    }

    protected function mint(string $name): string
    {
        return 'sst_' . $name . '_' . (int) (microtime(true) * 1000) . '_' . Str::lower(Str::random(8));
    }

    protected function routeParameter(string $name): mixed
    {
        return request()->route()?->parameter($name);
    }

    protected function currency(): string
    {
        return (string) (get_application_currency()?->title ?? '');
    }

    protected function money(mixed $value): float
    {
        return round((float) $value, 2);
    }
}
