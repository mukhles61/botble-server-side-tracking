<?php

namespace BotbleServerSideTracking\Plugin\Listeners;

use BotbleServerSideTracking\Plugin\Services\PayloadBuilder;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\JsonResponse;

/**
 * PublicCartController::store() builds data.extra_data (the product payload every
 * client-side GTM add_to_cart push is built from) with the cart LINE's running
 * quantity, not the quantity that was just added -- adding 3 of a product already in
 * the cart once reports quantity 4, and the pushed value is inflated to match.
 *
 * The add-to-cart request is the one place the added quantity is authoritative (the
 * controller adds exactly $request->input('qty', 1), and forces it to 1 for up-sale
 * bundle items via $request->merge()), so it is corrected here, for every UI path that
 * posts to the route (product cards, product page, sticky button, quick shop, ...),
 * instead of being guessed from the DOM in each path's own JavaScript.
 *
 * The same response also carries the added line's Meta CATALOG id (extra_data.sst_catalog_id): the posted `id` is the
 * variation's own product id when a variation is added, while ViewContent, InitiateCheckout and Purchase use the catalog id
 * (a variation maps to its parent, see PayloadBuilder::catalogIds). The storefront script reads it for the AddToCart
 * content_ids of BOTH halves (browser + server) and removes it before anything reaches items[], so GA4 is unaffected.
 */
class CorrectAddToCartTrackingQuantity
{
    public const CATALOG_ID_KEY = 'sst_catalog_id';

    public function __construct(protected PayloadBuilder $builder)
    {
    }

    public function handle(RequestHandled $event): void
    {
        if ($event->request->route()?->getName() !== 'public.cart.add-to-cart') {
            return;
        }

        $response = $event->response;

        if (! $response instanceof JsonResponse) {
            return;
        }

        $payload = $response->getData(true);

        if (! is_array($payload) || ! empty($payload['error']) || ! is_array($payload['data']['extra_data'] ?? null)) {
            return;
        }

        $payload['data']['extra_data']['quantity'] = max(1, $event->request->integer('qty', 1));

        $productId = (string) $event->request->input('id', '');

        // tracking must never break the customer's add: on any failure the key is simply absent and the script uses the posted id
        if ($productId !== '' && ctype_digit($productId)) {
            try {
                $payload['data']['extra_data'][self::CATALOG_ID_KEY] = $this->builder->catalogIds([$productId])[$productId] ?? $productId;
            } catch (\Throwable) {
            }
        }

        $response->setData($payload);
    }
}
