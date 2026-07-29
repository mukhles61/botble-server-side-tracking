<?php

namespace BotbleServerSideTracking\Plugin\Listeners;

use Botble\Ecommerce\Events\OrderPlacedEvent;
use Botble\Payment\Enums\PaymentStatusEnum;
use BotbleServerSideTracking\Plugin\Services\PurchaseSender;
use BotbleServerSideTracking\Plugin\Support\TrackingSettings;

class SendPurchaseOnInstantPayment
{
    public function __construct(protected TrackingSettings $settings, protected PurchaseSender $sender)
    {
    }

    /**
     * Instant-gateway orders create their Payment row already COMPLETED
     * (the gateway confirms the charge before OrderHelper::processOrder()
     * runs), so Payment::status never "changes" post-creation and
     * PaymentObserver::updated() -- which only reacts to a real
     * transition -- never fires for them. COD orders don't have this
     * gap: Payment starts PENDING and is moved to COMPLETED later via
     * OrderHelper::confirmPayment(), a genuine save() that
     * PaymentObserver does catch.
     *
     * Registered after SaveOrderTrackingPayload on the same event so the
     * TrackingPayload row (fbp/fbc/ga/ip) already exists by the time
     * this runs -- hooking Payment::created directly would fire before
     * that row exists and send a Purchase event with no browser-match
     * data (no fbp/fbc, and GA4 would get a random client_id instead of
     * the visitor's real one).
     */
    public function handle(OrderPlacedEvent $event): void
    {
        if (! $this->settings->bool('purchase_on_payment_completed')) {
            return;
        }

        $order = $event->order;
        $payment = $order->payment;

        if (! $payment || $payment->status != PaymentStatusEnum::COMPLETED) {
            return;
        }

        $this->sender->send($order, 'payment_completed');
    }
}
