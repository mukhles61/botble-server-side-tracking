<?php

namespace BotbleServerSideTracking\Plugin\Services;

use Botble\Ecommerce\Models\Product;
use Carbon\Carbon;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Route;

/**
 * Injects a date-range-filterable "Views by Date" panel onto the native
 * product view page (admin/ecommerce/products/view/{id}) via the
 * core_layout_after_content filter -- the only extension point available
 * without editing platform/plugins/ecommerce (that panel's fixed 30-day
 * window is hardcoded in ProductActionsTrait::getProductViewData(), core
 * code). Registered in the service provider with add_filter(), same
 * pattern already used there for the storefront footer script.
 */
class ProductViewsPanelRenderer
{
    public function __construct(protected ViewsAnalyticsService $analytics)
    {
    }

    public function append(?string $html): string
    {
        $html = (string) $html;

        if (Route::currentRouteName() !== 'products.view') {
            return $html;
        }

        $routeProduct = Request::route('product');
        $product = $routeProduct instanceof Product ? $routeProduct : Product::find($routeProduct);

        if (! $product) {
            return $html;
        }

        $fromInput = Request::query('sst_views_from');
        $toInput = Request::query('sst_views_to');

        $from = $fromInput ? Carbon::parse($fromInput)->startOfDay() : Carbon::now()->subDays(29)->startOfDay();
        $to = $toInput ? Carbon::parse($toInput)->startOfDay() : Carbon::now()->startOfDay();

        if ($from->greaterThan($to)) {
            [$from, $to] = [$to->copy(), $from->copy()];
        }

        $rows = $this->analytics->productViewsByDate($product, $from, $to);

        return $html . view('plugins/botble-server-side-tracking::products.views-by-date-panel', [
            'product' => $product,
            'rows' => $rows,
            'from' => $from,
            'to' => $to,
            'hasCustomRange' => (bool) ($fromInput || $toInput),
        ])->render();
    }
}
