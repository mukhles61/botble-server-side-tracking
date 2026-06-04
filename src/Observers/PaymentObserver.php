<?php

namespace BotbleServerSideTracking\Plugin\Observers;

use Botble\Ecommerce\Models\Order;
use Botble\Payment\Enums\PaymentStatusEnum;
use Botble\Payment\Models\Payment;
use BotbleServerSideTracking\Plugin\Services\PurchaseSender;
use BotbleServerSideTracking\Plugin\Support\TrackingSettings;

class PaymentObserver
{
    public function __construct(protected TrackingSettings $settings, protected PurchaseSender $sender)
    {
    }

    public function updated(Payment $payment): void
    {
        if (! $this->settings->bool('purchase_on_payment_completed') || ! $payment->wasChanged('status')) {
            return;
        }

        if ($payment->status != PaymentStatusEnum::COMPLETED) {
            return;
        }

        $order = Order::query()->where('payment_id', $payment->id)->first();

        if ($order) {
            $this->sender->send($order, 'payment_completed');
        }
    }
}
