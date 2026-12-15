<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * "Today's Snapshot" figures for the admin dashboard.
 *
 * Days are Asia/Dhaka days (12:00 AM Dhaka to 12:00 AM Dhaka), converted to the application's own timezone only to query the
 * created_at columns. Every figure comes from one aggregate query (no per-row loops). The result of a range is cached for 60 s.
 *
 * Order Value / Profit / average use non-cancelled orders (pending + delivered ...). The older "Delivered ..." cards on the
 * dashboard are untouched and keep counting delivered orders only.
 */
class DashboardSnapshotService
{
    public const TZ = 'Asia/Dhaka';
    public const CACHE_SECONDS = 60;
    /** order delivery_status values that mean "left the shop, not yet delivered" */
    public const SHIPPED = ['picked_up', 'on_the_way', 'courier_assigned', 'steadfast', 'pathao'];
    public const LOW_STOCK_DEFAULT = 5;

    public static function ranges(): array
    {
        return ['today', 'yesterday', '7days'];
    }

    public function snapshot(string $range = 'today'): array
    {
        $range = in_array($range, self::ranges(), true) ? $range : 'today';

        return Cache::remember('dashboard:snapshot:' . $range, self::CACHE_SECONDS, fn () => $this->build($range));
    }

    /** [start, end) of the chosen range and of the period it is compared with, as Carbon in Dhaka. */
    public function periods(string $range, ?Carbon $now = null): array
    {
        $today = ($now ? $now->copy()->setTimezone(self::TZ) : Carbon::now(self::TZ))->startOfDay();

        if ($range === 'yesterday') {
            $start = $today->copy()->subDay();
            $end = $today->copy();
            $days = 1;
        } elseif ($range === '7days') {
            $start = $today->copy()->subDays(6);
            $end = $today->copy()->addDay();
            $days = 7;
        } else {
            $start = $today->copy();
            $end = $today->copy()->addDay();
            $days = 1;
        }

        return [
            'current' => [$start, $end],
            'previous' => [$start->copy()->subDays($days), $start->copy()],
        ];
    }

    private function build(string $range): array
    {
        $p = $this->periods($range);
        $cur = $this->window(...$p['current']);
        $prev = $this->window(...$p['previous']);

        $avg = fn (array $w) => $w['orders'] > 0 ? round($w['value'] / $w['orders'], 2) : 0.0;
        $cur['average'] = $avg($cur);
        $prev['average'] = $avg($prev);

        $backlog = $this->backlog();

        return [
            'range' => $range,
            'timezone' => self::TZ,
            'from' => $p['current'][0]->toIso8601String(),
            'to' => $p['current'][1]->toIso8601String(),
            'generated_at' => Carbon::now(self::TZ)->format('h:i A'),
            'current' => $cur,
            'previous' => $prev,
            'change' => [
                'orders' => $this->change($cur['orders'], $prev['orders']),
                'value' => $this->change($cur['value'], $prev['value']),
                'average' => $this->change($cur['average'], $prev['average']),
                'profit' => $this->change($cur['profit'], $prev['profit']),
                'new_customers' => $this->change($cur['new_customers'], $prev['new_customers']),
                'delivered' => $this->change($cur['delivered'], $prev['delivered']),
            ],
            'orders_total' => $backlog['orders_total'],
            'pending_to_confirm' => $backlog['pending_count'],
            'pending_value' => $backlog['pending_value'],
            'cod_in_transit' => ['amount' => $backlog['cod_amount'], 'orders' => $backlog['cod_orders']],
            'alerts' => [
                'low_stock' => $backlog['low_stock'],
                'pending_over_24h' => $backlog['pending_over_24h'],
            ],
        ];
    }

    /** Percent change, 0 when there is nothing to compare with (never NaN, never a division by zero). */
    public function change(float|int $now, float|int $before): float
    {
        if ((float) $before == 0.0) {
            return (float) $now > 0 ? 100.0 : 0.0;
        }

        return round((($now - $before) / abs($before)) * 100, 1);
    }

    private function db(Carbon $t): string
    {
        return $t->copy()->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
    }

    /** Figures of the orders created in [from, to). */
    private function window(Carbon $from, Carbon $to): array
    {
        $a = $this->db($from);
        $b = $this->db($to);

        $o = DB::table('orders')
            ->where('created_at', '>=', $a)->where('created_at', '<', $b)
            ->selectRaw("
                COALESCE(SUM(CASE WHEN delivery_status <> 'cancelled' THEN 1 ELSE 0 END), 0) AS orders,
                COALESCE(SUM(CASE WHEN delivery_status <> 'cancelled' THEN grand_total ELSE 0 END), 0) AS value,
                COALESCE(SUM(CASE WHEN delivery_status = 'delivered' THEN 1 ELSE 0 END), 0) AS delivered,
                COALESCE(SUM(CASE WHEN delivery_status = 'cancelled' THEN 1 ELSE 0 END), 0) AS cancelled
            ")->first();

        // (selling price - product cost) x quantity. The cost is the cost recorded on the line when stock was assigned,
        // else the estimated cost, else the product's purchase price; a product with no cost at all counts as cost 0.
        $profit = DB::table('order_details as od')
            ->join('orders as o', 'o.id', '=', 'od.order_id')
            ->leftJoin('products as p', 'p.id', '=', 'od.product_id')
            ->where('o.created_at', '>=', $a)->where('o.created_at', '<', $b)
            ->where('o.delivery_status', '<>', 'cancelled')
            ->selectRaw('COALESCE(SUM(od.price - COALESCE(NULLIF(od.buying_price, 0), NULLIF(od.estimated_unit_cost, 0), p.purchase_price, 0) * od.quantity), 0) AS profit')
            ->value('profit');

        // customers who registered in the window, plus customers whose very first order was placed in it
        $customers = DB::selectOne("
            SELECT COUNT(*) AS c FROM (
                SELECT id AS uid FROM users WHERE user_type = 'customer' AND created_at >= ? AND created_at < ?
                UNION
                SELECT o.user_id AS uid FROM orders o
                WHERE o.user_id IS NOT NULL AND o.created_at >= ? AND o.created_at < ? AND o.delivery_status <> 'cancelled'
                  AND NOT EXISTS (SELECT 1 FROM orders o2 WHERE o2.user_id = o.user_id AND o2.created_at < ?)
            ) t", [$a, $b, $a, $b, $a])->c;

        return [
            'orders' => (int) $o->orders,
            'value' => round((float) $o->value, 2),
            'delivered' => (int) $o->delivered,
            'cancelled' => (int) $o->cancelled,
            'profit' => round((float) $profit, 2),
            'new_customers' => (int) $customers,
        ];
    }

    /** Figures that are "right now", not "in a period". */
    private function backlog(): array
    {
        $now = Carbon::now(self::TZ);
        $day = $this->db($now->copy()->subHours(24));

        $o = DB::table('orders')->selectRaw("
            COUNT(*) AS orders_total,
            COALESCE(SUM(CASE WHEN delivery_status = 'pending' THEN 1 ELSE 0 END), 0) AS pending_count,
            COALESCE(SUM(CASE WHEN delivery_status = 'pending' THEN grand_total ELSE 0 END), 0) AS pending_value,
            COALESCE(SUM(CASE WHEN delivery_status = 'pending' AND created_at < ? THEN 1 ELSE 0 END), 0) AS pending_over_24h
        ", [$day])->first();

        $cod = DB::table('orders')
            ->where('payment_type', 'cash_on_delivery')
            ->where('payment_status', '<>', 'paid')
            ->whereIn('delivery_status', self::SHIPPED)
            ->where(function ($q) {
                $q->whereNull('settlement_status')->orWhere('settlement_status', '<>', 'true');
            })
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(GREATEST(grand_total - COALESCE(partial_paid_amount, 0), 0)), 0) AS amount')
            ->first();

        // products (all variations together) at or under their own low-stock level (default 5) that still have some stock
        $low = DB::selectOne('
            SELECT COUNT(*) AS c FROM (
                SELECT p.id FROM products p
                JOIN product_stocks s ON s.product_id = p.id
                WHERE p.published = 1 AND p.digital = 0
                GROUP BY p.id, p.low_stock_quantity
                HAVING SUM(s.qty) > 0 AND SUM(s.qty) <= COALESCE(NULLIF(p.low_stock_quantity, 0), ?)
            ) t', [self::LOW_STOCK_DEFAULT])->c;

        return [
            'orders_total' => (int) $o->orders_total,
            'pending_count' => (int) $o->pending_count,
            'pending_value' => round((float) $o->pending_value, 2),
            'pending_over_24h' => (int) $o->pending_over_24h,
            'cod_orders' => (int) $cod->n,
            'cod_amount' => round((float) $cod->amount, 2),
            'low_stock' => (int) $low,
        ];
    }
}
