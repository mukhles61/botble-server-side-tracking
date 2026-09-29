<?php

namespace BotbleServerSideTracking\Plugin\Models;

use Botble\Base\Models\BaseModel;

class TrackingPayload extends BaseModel
{
    protected $table = 'botble_sst_payloads';

    protected $fillable = [
        'order_id',
        'order_code',
        'payload',
        'source_url',
        'fbp',
        'fbc',
        'ga',
        'ip',
        'user_agent',
        'status',
        'sent_at',
        'browser_purchase_at',
        'browser_purchase_armed_at',
        'meta_purchase_claimed_at',
        'ga4_purchase_claimed_at',
        'meta_purchase_sent_at',
        'ga4_purchase_sent_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'sent_at' => 'datetime',
        'browser_purchase_at' => 'datetime',
        'browser_purchase_armed_at' => 'datetime',
        'meta_purchase_claimed_at' => 'datetime',
        'ga4_purchase_claimed_at' => 'datetime',
        'meta_purchase_sent_at' => 'datetime',
        'ga4_purchase_sent_at' => 'datetime',
    ];
}
