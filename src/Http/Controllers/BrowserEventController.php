<?php

namespace BotbleServerSideTracking\Plugin\Http\Controllers;

use Botble\Base\Http\Controllers\BaseController;
use BotbleServerSideTracking\Plugin\Services\BrowserEventService;
use BotbleServerSideTracking\Plugin\Support\TrackingSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BrowserEventController extends BaseController
{
    public function store(Request $request, BrowserEventService $service, TrackingSettings $settings): JsonResponse
    {
        if ($settings->bool('require_json_post') && ! $request->isJson()) {
            return response()->json(['message' => 'JSON POST is required.'], 415);
        }

        $eventName = (string) $request->input('event_name');

        if ($eventName === 'Purchase') {
            return response()->json(['message' => 'Purchase is blocked on public endpoints.'], 403);
        }

        $request->validate([
            'event_name' => ['required', 'string', 'in:PageView,ViewContent,AddToCart,InitiateCheckout'],
            'event_id' => ['required', 'string', 'max:120'],
            'source_url' => ['nullable', 'string', 'max:500'],
            'custom_data' => ['nullable', 'array'],
            'fbp' => ['nullable', 'string', 'max:120'],
            'fbc' => ['nullable', 'string', 'max:255'],
        ]);

        $result = $service->handle($request);

        $status = $result['accepted'] ? 202 : 422;

        return response()->json($result, $status);
    }
}
