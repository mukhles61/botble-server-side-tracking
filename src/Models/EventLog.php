<?php

namespace BotbleServerSideTracking\Plugin\Models;

use Botble\Base\Models\BaseModel;

class EventLog extends BaseModel
{
    protected $table = 'botble_sst_event_logs';

    protected $fillable = [
        'event_name',
        'event_id',
        'platform',
        'order_id',
        'order_code',
        'request_payload',
        'response_status',
        'response_body',
        'success',
        'duplicate_skipped',
        'error_message',
    ];

    protected $casts = [
        'request_payload' => 'array',
        'success' => 'bool',
        'duplicate_skipped' => 'bool',
    ];
}
