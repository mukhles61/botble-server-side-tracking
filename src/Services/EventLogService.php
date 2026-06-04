<?php

namespace BotbleServerSideTracking\Plugin\Services;

use BotbleServerSideTracking\Plugin\Models\EventLog;
use BotbleServerSideTracking\Plugin\Support\TrackingSettings;

class EventLogService
{
    public function __construct(protected TrackingSettings $settings)
    {
    }

    public function hasSuccessful(string $platform, string $eventName, ?string $eventId, ?string $orderCode = null): bool
    {
        return EventLog::query()
            ->where('platform', $platform)
            ->where('event_name', $eventName)
            ->where('success', true)
            ->when($eventId, fn ($query) => $query->where('event_id', $eventId))
            ->when(! $eventId && $orderCode, fn ($query) => $query->where('order_code', $orderCode))
            ->exists();
    }

    public function duplicate(string $platform, string $eventName, ?string $eventId, ?int $orderId = null, ?string $orderCode = null): EventLog
    {
        return EventLog::query()->create([
            'event_name' => $eventName,
            'event_id' => $eventId,
            'platform' => $platform,
            'order_id' => $orderId,
            'order_code' => $orderCode,
            'success' => true,
            'duplicate_skipped' => true,
            'error_message' => 'Duplicate event skipped because a successful event already exists.',
        ]);
    }

    public function skipped(string $platform, string $eventName, string $reason, ?string $eventId = null, ?int $orderId = null, ?string $orderCode = null): EventLog
    {
        return EventLog::query()->create([
            'event_name' => $eventName,
            'event_id' => $eventId,
            'platform' => $platform,
            'order_id' => $orderId,
            'order_code' => $orderCode,
            'success' => false,
            'error_message' => $reason,
        ]);
    }

    public function record(
        string $platform,
        string $eventName,
        ?string $eventId,
        ?int $orderId,
        ?string $orderCode,
        array $requestPayload,
        ?int $status,
        ?string $body,
        bool $success,
        ?string $error = null
    ): EventLog {
        return EventLog::query()->create([
            'event_name' => $eventName,
            'event_id' => $eventId,
            'platform' => $platform,
            'order_id' => $orderId,
            'order_code' => $orderCode,
            'request_payload' => $this->redact($requestPayload),
            'response_status' => $status,
            'response_body' => $body,
            'success' => $success,
            'error_message' => $error,
        ]);
    }

    protected function redact(array $payload): array
    {
        foreach (['access_token', 'api_secret'] as $key) {
            if (array_key_exists($key, $payload)) {
                $payload[$key] = '***redacted***';
            }
        }

        return $payload;
    }
}
