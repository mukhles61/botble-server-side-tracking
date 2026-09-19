<?php

namespace BotbleServerSideTracking\Plugin\Listeners;

use Botble\Ecommerce\Events\OrderPlacedEvent;
use BotbleServerSideTracking\Plugin\Services\PurchaseSender;

class SendPurchaseForFreeOrder
{
    public function __construct(protected PurchaseSender $sender)
    {
    }

    /**
     * A 0-amount order (100%-off coupon, free digital product, etc.) never
     * gets a Payment row moved to COMPLETED -- some checkout paths create no
     * Payment row at all, others (SPC) create one but it never needs
     * confirming since there's no COD cash to collect. Either way, neither
     * PaymentObserver nor SendPurchaseOnInstantPayment has anything to
     * observe. Off by default -- this is a deliberate opt-in, not a
     * "payment completed" trigger, since a $0 order was never actually paid.
     * The server's "track free orders" switch is read by PurchaseEligibility,
     * the one place every Purchase is decided, not here.
     *
     * Registered after SaveOrderTrackingPayload on the same event, same
     * reasoning as SendPurchaseOnInstantPayment: the TrackingPayload row
     * must already exist so the Purchase payload keeps fbp/fbc/ga/ip.
     */
    public function handle(OrderPlacedEvent $event): void
    {
        $order = $event->order;

        if ((float) $order->amount != 0.0) {
            return;
        }

        $this->sender->send($order, 'free_order');
    }
}
