<?php

namespace BotbleServerSideTracking\Plugin\Listeners;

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
 */
class CorrectAddToCartTrackingQuantity
{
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

        $response->setData($payload);
    }
}
