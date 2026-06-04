<?php

namespace BotbleServerSideTracking\Plugin\Observers;

use Botble\Ecommerce\Enums\OrderStatusEnum;
use Botble\Ecommerce\Models\Order;
use BotbleServerSideTracking\Plugin\Services\PurchaseSender;
use BotbleServerSideTracking\Plugin\Support\TrackingSettings;

class OrderObserver
{
    public function __construct(protected TrackingSettings $settings, protected PurchaseSender $sender)
    {
    }

    public function updated(Order $order): void
    {
        if (! $order->wasChanged('status')) {
            return;
        }

        if ($order->status == OrderStatusEnum::PROCESSING && $this->settings->bool('purchase_on_order_processing')) {
            $this->sender->send($order, 'order_processing');
        }

        if ($order->status == OrderStatusEnum::COMPLETED && $this->settings->bool('purchase_on_order_completed')) {
            $this->sender->send($order, 'order_completed');
        }
    }
}
