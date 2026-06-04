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
    ];

    protected $casts = [
        'payload' => 'array',
        'sent_at' => 'datetime',
    ];
}
