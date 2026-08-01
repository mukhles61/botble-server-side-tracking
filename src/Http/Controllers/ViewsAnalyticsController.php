<?php

namespace BotbleServerSideTracking\Plugin\Http\Controllers;

use Botble\Base\Http\Controllers\BaseController;
use BotbleServerSideTracking\Plugin\Services\ViewsAnalyticsService;
use Illuminate\Http\Request;

class ViewsAnalyticsController extends BaseController
{
    public function index(Request $request, ViewsAnalyticsService $analytics)
    {
        page_title()->setTitle('Views Analytics');

        $range = in_array($request->input('range'), ViewsAnalyticsService::RANGES, true)
            ? $request->input('range')
            : 'last_30_days';

        $sort = in_array($request->input('sort'), ViewsAnalyticsService::SORTS, true)
            ? $request->input('sort')
            : 'most_viewed';

        [$from, $to] = $analytics->resolveRange($range, $request->input('date_from'), $request->input('date_to'));

        return view('plugins/botble-server-side-tracking::views-analytics.index', [
            'cards' => $analytics->summaryCards($from, $to),
            'rows' => $analytics->productPerformance($from, $to, $sort),
            'range' => $range,
            'sort' => $sort,
            'from' => $from,
            'to' => $to,
            'rangeLabel' => $analytics->rangeLabel($range, $from, $to),
        ]);
    }
}
