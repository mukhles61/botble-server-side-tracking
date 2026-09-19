<?php

namespace BotbleServerSideTracking\Plugin\Http\Controllers;

use Botble\Base\Http\Controllers\BaseController;
use BotbleServerSideTracking\Plugin\Models\EventLog;
use BotbleServerSideTracking\Plugin\Services\BrowserEventService;
use BotbleServerSideTracking\Plugin\Services\PurchaseSender;
use Illuminate\Http\Request;

class LogsController extends BaseController
{
    public function index(Request $request)
    {
        page_title()->setTitle('Server Side Tracking Logs');

        $request->validate([
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
        ]);

        $logs = EventLog::query()
            ->when($request->input('event_name'), fn ($query, $value) => $query->where('event_name', $value))
            ->when($request->input('platform'), fn ($query, $value) => $query->where('platform', $value))
            ->when($request->input('success') !== null && $request->input('success') !== '', fn ($query) => $query->where('success', (bool) $request->boolean('success')))
            ->when($request->input('duplicate') !== null && $request->input('duplicate') !== '', fn ($query) => $query->where('duplicate_skipped', (bool) $request->boolean('duplicate')))
            ->when($request->input('order_code'), fn ($query, $value) => $query->where('order_code', 'LIKE', '%' . $value . '%'))
            ->when($request->input('date_from'), fn ($query, $value) => $query->whereDate('created_at', '>=', $value))
            ->when($request->input('date_to'), fn ($query, $value) => $query->whereDate('created_at', '<=', $value))
            ->latest()
            ->paginate(20)
            ->withQueryString();

        $eventNames = [...BrowserEventService::ALLOWED_EVENTS, 'Purchase'];

        return view('plugins/botble-server-side-tracking::logs.index', compact('logs', 'eventNames'));
    }

    public function show(EventLog $log)
    {
        page_title()->setTitle('Tracking Log #' . $log->id);

        return view('plugins/botble-server-side-tracking::logs.show', compact('log'));
    }

    public function ignore(EventLog $log)
    {
        $log->update(['success' => true, 'duplicate_skipped' => true, 'error_message' => 'Marked ignored by admin.']);

        return back()->with('success_msg', 'Log marked ignored.');
    }

    public function destroy(EventLog $log)
    {
        $log->delete();

        return back()->with('success_msg', 'Log deleted.');
    }

    public function retry(EventLog $log, PurchaseSender $sender)
    {
        if (! $log->order_id || ! in_array($log->event_name, ['Purchase', 'purchase'], true)) {
            return back()->with('error_msg', 'Only failed purchase logs with an order can be retried.');
        }

        $orderClass = 'Botble\\Ecommerce\\Models\\Order';
        $order = $orderClass::query()->find($log->order_id);

        if (! $order) {
            return back()->with('error_msg', 'Order was not found.');
        }

        if ($log->success) {
            return back()->with('error_msg', 'Only failed Purchase logs can be retried.');
        }

        $result = $sender->send($order, PurchaseSender::TRIGGER_RETRY);

        if (! empty($result['decision'])) {
            return back()->with('error_msg', 'Not retried: ' . $result['reason']);
        }

        return back()->with($result['sent'] ? 'success_msg' : 'error_msg', $result['sent'] ? 'Purchase retried.' : 'The retry was not accepted; see the new log entry.');
    }

    public function deleteOld(Request $request)
    {
        $days = max(1, (int) $request->input('days', 30));

        EventLog::query()->where('created_at', '<', now()->subDays($days))->delete();

        return back()->with('success_msg', 'Old logs deleted.');
    }
}
