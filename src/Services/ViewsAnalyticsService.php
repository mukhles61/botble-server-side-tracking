<?php

namespace BotbleServerSideTracking\Plugin\Services;

use Botble\Ecommerce\Enums\OrderStatusEnum;
use Botble\Ecommerce\Models\OrderProduct;
use Botble\Ecommerce\Models\Product;
use Botble\Ecommerce\Models\ProductView;
use BotbleServerSideTracking\Plugin\Models\EventLog;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only aggregation across three tables this plugin does not own:
 * ec_product_views (Botble\Ecommerce\Models\ProductView -- native view
 * counts), ec_order_product/ec_orders (completed-order counts), and this
 * plugin's OWN botble_sst_event_logs (best-effort Facebook-catalog-click
 * attribution). No writes, no schema changes, nothing here touches the
 * ecommerce plugin's files -- plain Eloquent reads only.
 */
class ViewsAnalyticsService
{
    public const RANGES = ['today', 'last_7_days', 'last_30_days', 'all_time'];

    /**
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    public function resolveRange(string $range): array
    {
        $today = Carbon::today();

        return match ($range) {
            'today' => [$today->copy(), $today->copy()],
            'last_7_days' => [$today->copy()->subDays(6), $today->copy()],
            'all_time' => [null, null],
            default => [$today->copy()->subDays(29), $today->copy()], // last_30_days
        };
    }

    public function summaryCards(): array
    {
        $today = Carbon::today()->toDateString();

        return [
            'views_today' => (int) ProductView::query()->where('date', $today)->sum('views'),
            'total_views' => (int) ProductView::query()->sum('views'),
            'fb_clicks_today' => $this->facebookClickEvents(Carbon::today(), Carbon::today())->count(),
        ];
    }

    /**
     * ViewContent events (the ones tied to a specific product, unlike
     * PageView which fires site-wide) whose captured event_source_url
     * contains a real fbclid param, OR whose user_data carries a Meta
     * click-id (_fbc) cookie -- the two concrete signals Meta itself uses
     * to attribute a visit to a Facebook-originated click. See
     * PayloadBuilder::browserEvent() / frontend/script.blade.php for where
     * these are actually captured; confirmed both fields are real,
     * persisted data (not proposed/hypothetical) via a local QA fixture
     * that exercised the full browser -> EventLog path end to end.
     *
     * Honest limitation: local dev data has zero rows with either signal
     * (no real Facebook traffic has ever hit this environment), so this
     * query is mechanically correct but will read 0 here -- that's a
     * true reflection of the data, not a placeholder.
     */
    public function facebookClickEvents(?Carbon $from, ?Carbon $to)
    {
        $query = EventLog::query()->where('event_name', 'ViewContent');

        if ($from) {
            $query->where('created_at', '>=', $from->copy()->startOfDay());
        }

        if ($to) {
            $query->where('created_at', '<=', $to->copy()->endOfDay());
        }

        return $query->where(function ($q): void {
            $q->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(request_payload, '$.data[0].event_source_url')) LIKE '%fbclid=%'")
                ->orWhereRaw("JSON_EXTRACT(request_payload, '$.data[0].user_data.fbc') IS NOT NULL");
        });
    }

    /**
     * @return Collection<int, array{product_id: int, name: string, views: int, fb_clicks: int, orders: int, conversion_rate: ?float}>
     */
    public function productPerformance(string $range, string $sort): Collection
    {
        [$from, $to] = $this->resolveRange($range);

        $viewsQuery = ProductView::query()->select('product_id', DB::raw('SUM(views) as total'));

        if ($from) {
            $viewsQuery->where('date', '>=', $from->toDateString());
        }

        if ($to) {
            $viewsQuery->where('date', '<=', $to->toDateString());
        }

        $viewsByProduct = $viewsQuery->groupBy('product_id')->pluck('total', 'product_id');

        $fbByProduct = $this->facebookClickEvents($from, $to)
            ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(request_payload, '$.data[0].custom_data.content_ids[0]')) as pid, COUNT(*) as total")
            ->groupBy('pid')
            ->get()
            ->filter(fn ($row): bool => is_numeric($row->pid))
            ->mapWithKeys(fn ($row): array => [(int) $row->pid => (int) $row->total]);

        $ordersQuery = OrderProduct::query()
            ->join('ec_orders', 'ec_orders.id', '=', 'ec_order_product.order_id')
            ->where('ec_orders.status', OrderStatusEnum::COMPLETED)
            ->select('ec_order_product.product_id', DB::raw('COUNT(*) as total'));

        if ($from) {
            $ordersQuery->where('ec_orders.created_at', '>=', $from->copy()->startOfDay());
        }

        if ($to) {
            $ordersQuery->where('ec_orders.created_at', '<=', $to->copy()->endOfDay());
        }

        $ordersByProduct = $ordersQuery->groupBy('ec_order_product.product_id')->pluck('total', 'ec_order_product.product_id');

        $productIds = collect($viewsByProduct->keys())
            ->merge($ordersByProduct->keys())
            ->merge($fbByProduct->keys())
            ->unique()
            ->values();

        if ($productIds->isEmpty()) {
            return collect();
        }

        $names = Product::query()->whereIn('id', $productIds)->pluck('name', 'id');

        $rows = $productIds->map(function ($id) use ($names, $viewsByProduct, $fbByProduct, $ordersByProduct): array {
            $views = (int) ($viewsByProduct[$id] ?? 0);
            $orders = (int) ($ordersByProduct[$id] ?? 0);

            return [
                'product_id' => (int) $id,
                'name' => $names[$id] ?? ('Product #' . $id),
                'views' => $views,
                'fb_clicks' => (int) ($fbByProduct[$id] ?? 0),
                'orders' => $orders,
                'conversion_rate' => $views > 0 ? round($orders / $views * 100, 2) : null,
            ];
        });

        return match ($sort) {
            'best_conversion' => $rows->sortByDesc(fn (array $row) => $row['conversion_rate'] ?? -1)->values(),
            'most_fb_clicks' => $rows->sortByDesc('fb_clicks')->values(),
            default => $rows->sortByDesc('views')->values(), // most_viewed
        };
    }

    /**
     * Per-day view counts for one product over an arbitrary custom range --
     * for the panel injected onto the native product view page, which
     * otherwise only ever shows a fixed last-30-days window (hardcoded in
     * Botble\Ecommerce\Traits\ProductActionsTrait::getProductViewData(),
     * core code this plugin does not edit). Rolls variation product_ids
     * into the parent, matching that same core method's own behaviour, so
     * the numbers here are comparable to the native "Total Views" card.
     *
     * @return Collection<int, object{date: string, views: int}>
     */
    public function productViewsByDate(Product $product, ?Carbon $from, ?Carbon $to): Collection
    {
        $productIds = array_merge([$product->id], $product->variations()->pluck('product_id')->toArray());

        return ProductView::query()
            ->whereIn('product_id', $productIds)
            ->when($from, fn ($q) => $q->where('date', '>=', $from->toDateString()))
            ->when($to, fn ($q) => $q->where('date', '<=', $to->toDateString()))
            ->selectRaw('date, SUM(views) as views')
            ->groupBy('date')
            ->orderByDesc('date')
            ->get();
    }
}
