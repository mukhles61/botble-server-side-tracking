<?php

namespace BotbleServerSideTracking\Plugin\Observers;

use Botble\Ecommerce\Models\Order;
use Botble\Payment\Enums\PaymentStatusEnum;
use Botble\Payment\Models\Payment;
use BotbleServerSideTracking\Plugin\Services\PurchaseSender;

class PaymentObserver
{
    public function __construct(protected PurchaseSender $sender)
    {
    }

    /**
     * A payment turning COMPLETED is the ONLY transition that can make an unpaid order purchasable, so it is the universal moment to
     * re-evaluate -- whichever triggers are enabled. PurchaseEligibility decides: with only "order status processing" enabled, a
     * COD order the admin already moved to processing while payment was pending is sent now, when its payment is confirmed (an
     * observer that pre-filtered on "payment completed" here would leave such an order unsent forever).
     */
    public function updated(Payment $payment): void
    {
        if (! $payment->wasChanged('status')) {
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
