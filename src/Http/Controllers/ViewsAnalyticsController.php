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

        $sort = in_array($request->input('sort'), ['most_viewed', 'best_conversion', 'most_fb_clicks'], true)
            ? $request->input('sort')
            : 'most_viewed';

        return view('plugins/botble-server-side-tracking::views-analytics.index', [
            'cards' => $analytics->summaryCards(),
            'rows' => $analytics->productPerformance($range, $sort),
            'range' => $range,
            'sort' => $sort,
        ]);
    }
}
