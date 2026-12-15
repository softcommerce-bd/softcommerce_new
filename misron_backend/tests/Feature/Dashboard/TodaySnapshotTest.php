<?php

namespace Tests\Feature\Dashboard;

use App\Services\DashboardSnapshotService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Inventory\InventoryTestCase;

/** "Today's Snapshot" dashboard feed: Dhaka days, non-cancelled value, backlog figures, empty data, labels. */
class TodaySnapshotTest extends InventoryTestCase
{
    private $admin;
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $_SERVER['SERVER_NAME'] = 'localhost';
        Cache::flush();
        $this->admin = $this->makeAdmin();
        // 15 Dec 2026, 10:00 in Dhaka (= 04:00 UTC): the Dhaka day started at 14 Dec 18:00 UTC
        Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00', 'Asia/Dhaka'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param string $dhaka created time as Dhaka wall-clock */
    private function order(string $dhaka, string $status = 'pending', float $total = 100, array $extra = []): int
    {
        $this->n++;
        $at = Carbon::parse($dhaka, 'Asia/Dhaka')->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');

        return DB::table('orders')->insertGetId(array_merge([
            'combined_order_id' => 0, 'user_id' => $this->admin->id, 'code' => 'T' . $this->n, 'grand_total' => $total,
            'delivery_status' => $status, 'payment_type' => 'cash_on_delivery', 'payment_status' => 'unpaid',
            'created_at' => $at, 'updated_at' => $at,
        ], $extra));
    }

    private function stats(string $range = 'today')
    {
        Cache::flush();

        return $this->actingAs($this->admin)->getJson(route('dashboard.today.stats', ['range' => $range]))->assertOk();
    }

    public function test_empty_shop_returns_zeros_and_no_nan(): void
    {
        $j = $this->stats()->json();
        foreach (['orders', 'value', 'average', 'delivered', 'cancelled', 'profit', 'new_customers'] as $k) {
            $this->assertEquals(0, $j['current'][$k], $k);
        }
        foreach ($j['change'] as $k => $v) {
            $this->assertTrue(is_numeric($v) && is_finite((float) $v) && $v == 0, "change.$k");
        }
        $this->assertSame(0, $j['pending_to_confirm']);
        $this->assertEquals(0, $j['cod_in_transit']['amount']);
    }

    public function test_the_day_starts_at_midnight_dhaka_not_utc_and_cancelled_orders_are_excluded(): void
    {
        $this->order('2026-12-15 00:05', 'pending', 1000);     // today (22:05 on 14 Dec in UTC)
        $this->order('2026-12-15 09:00', 'delivered', 500);    // today
        $this->order('2026-12-15 09:30', 'cancelled', 9999);   // today, cancelled: no value, counted as cancelled
        $this->order('2026-12-14 23:55', 'delivered', 300);    // yesterday in Dhaka although it is "today" in UTC? no: 17:55 UTC on 14 Dec

        $j = $this->stats('today')->json();
        $this->assertSame(2, $j['current']['orders']);
        $this->assertEquals(1500, $j['current']['value']);
        $this->assertEquals(750, $j['current']['average']);
        $this->assertSame(1, $j['current']['delivered']);
        $this->assertSame(1, $j['current']['cancelled']);
        // vs yesterday: 1 order, 300: orders +100 %, value +400 %
        $this->assertEquals(100.0, $j['change']['orders']);
        $this->assertEquals(400.0, $j['change']['value']);

        $y = $this->stats('yesterday')->json();
        $this->assertSame(1, $y['current']['orders']);
        $this->assertEquals(300, $y['current']['value']);

        $w = $this->stats('7days')->json();
        $this->assertSame(3, $w['current']['orders']);
    }

    public function test_pending_cod_in_transit_and_alerts(): void
    {
        $this->order('2026-12-15 08:00', 'pending', 200);
        $this->order('2026-12-12 08:00', 'pending', 800);                                   // pending for days
        $this->order('2026-12-14 09:00', 'on_the_way', 600, ['partial_paid_amount' => 100]); // COD 500 still with the courier
        $this->order('2026-12-14 09:00', 'steadfast', 400, ['payment_status' => 'paid']);    // prepaid: not COD in transit
        $this->order('2026-12-13 09:00', 'on_the_way', 700, ['settlement_status' => 'true']);  // courier already paid out

        $j = $this->stats()->json();
        $this->assertSame(2, $j['pending_to_confirm']);
        $this->assertEquals(1000, $j['pending_value']);
        $this->assertSame(1, $j['alerts']['pending_over_24h']);
        $this->assertEquals(500, $j['cod_in_transit']['amount']);
        $this->assertSame(1, $j['cod_in_transit']['orders']);
        $this->assertSame(5, $j['orders_total']);
    }

    public function test_low_stock_alert_and_profit(): void
    {
        $product = $this->makeProduct(['user_id' => $this->admin->id, 'purchase_price' => 40], [['variant' => '', 'qty' => 3, 'price' => 100]]);
        $id = $this->order('2026-12-15 09:00', 'pending', 200);
        DB::table('order_details')->insert(['order_id' => $id, 'product_id' => $product->id, 'price' => 200, 'quantity' => 2, 'buying_price' => 0]);
        $id2 = $this->order('2026-12-15 09:10', 'cancelled', 100);
        DB::table('order_details')->insert(['order_id' => $id2, 'product_id' => $product->id, 'price' => 100, 'quantity' => 1, 'buying_price' => 0]);

        $j = $this->stats()->json();
        $this->assertEquals(120.0, $j['current']['profit'], 'sell 200 - cost 40 x 2; the cancelled order is not counted');
        $this->assertSame(1, $j['alerts']['low_stock'], '3 left is at or under the default level of 5');
    }

    public function test_new_customers_count_registrations_and_first_orders_once(): void
    {
        $base = ['email' => null, 'password' => 'x', 'user_type' => 'customer'];
        $a = DB::table('users')->insertGetId($base + ['name' => 'A', 'email' => 'a@x.test', 'created_at' => Carbon::now()->format('Y-m-d H:i:s')]);
        $old = DB::table('users')->insertGetId($base + ['name' => 'B', 'email' => 'b@x.test', 'created_at' => '2026-01-01 00:00:00']);
        $this->order('2026-12-15 09:00', 'pending', 100, ['user_id' => $old]);  // first order today -> new
        $this->order('2026-12-15 09:05', 'pending', 100, ['user_id' => $a]);    // registered today and ordered: counted once
        $older = DB::table('users')->insertGetId($base + ['name' => 'C', 'email' => 'c@x.test', 'created_at' => '2026-01-01 00:00:00']);
        $this->order('2026-12-01 09:00', 'delivered', 100, ['user_id' => $older]);
        $this->order('2026-12-15 09:10', 'pending', 100, ['user_id' => $older]); // returning customer: not new

        $this->assertSame(2, $this->stats()->json('current.new_customers'));
    }

    public function test_invalid_range_guests_and_the_cache(): void
    {
        $this->actingAs($this->admin)->getJson(route('dashboard.today.stats', ['range' => 'forever']))->assertStatus(422);
        auth()->guard('web')->logout();
        $this->getJson(route('dashboard.today.stats'))->assertStatus(401);

        $this->order('2026-12-15 09:00', 'pending', 100);
        Cache::flush();
        $first = $this->actingAs($this->admin)->getJson(route('dashboard.today.stats'))->json('current.orders');
        $this->order('2026-12-15 09:01', 'pending', 100);
        $this->assertSame($first, $this->actingAs($this->admin)->getJson(route('dashboard.today.stats'))->json('current.orders'), 'cached for 60 s');
    }

    public function test_dashboard_keeps_its_cards_with_the_new_labels_and_the_snapshot(): void
    {
        $page = $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk();
        $page->assertSee('id="snapshot"', false)->assertSee('Delivered Revenue')->assertSee('Delivered Orders')->assertSee('Average Delivered Order Value')
            ->assertSee('Delivered only')->assertSee('Total Orders Placed')->assertSee('Pending Value')->assertSee('Order Status');
        $page->assertDontSee('>Total Revenue', false)->assertDontSee('>Average Orders', false);
    }

    public function test_service_change_never_divides_by_zero(): void
    {
        $s = app(DashboardSnapshotService::class);
        $this->assertSame(0.0, $s->change(0, 0));
        $this->assertSame(100.0, $s->change(5, 0));
        $this->assertSame(-50.0, $s->change(50, 100));
    }
}
