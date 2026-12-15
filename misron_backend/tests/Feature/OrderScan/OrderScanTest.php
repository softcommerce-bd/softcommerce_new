<?php

namespace Tests\Feature\OrderScan;

use App\Models\AccountStatementLog;
use App\Models\ChartOfAccount;
use App\Models\ExpensePayment;
use App\Models\Order;
use App\Models\OrderCourierReturn;
use App\Models\OrderScanLog;
use App\Services\CourierPaySlipService;
use Illuminate\Support\Facades\DB;
use Tests\Inventory\InventoryTestCase;

/** Order QR scan workflow, courier return stock/accounting, return cost voucher, 3 x 4 in pay slips. */
class OrderScanTest extends InventoryTestCase
{
    private $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $_SERVER['SERVER_NAME'] = 'localhost';
        $this->admin = $this->makeAdmin();
    }

    private function orderOfThree(string $phone, string $status = 'confirmed'): array
    {
        $product = $this->makeStockedProduct(['M' => 10], 1000, 400);
        $this->placeGuestOrder([[$product, 'M', 3]], [], $phone)->assertJson(['result' => true]);
        $order = Order::where('guest_id', $phone)->firstOrFail();
        $order->update(['delivery_status' => $status]);

        return [$product, $order->fresh()];
    }

    private function scan(string $code, $user = null)
    {
        return $this->actingAs($user ?? $this->admin)->postJson(route('order_scanner.scan'), ['code' => $code]);
    }

    private function cash(float $balance = 1000): ChartOfAccount
    {
        return ChartOfAccount::create(['code' => 'T-CASH-' . uniqid(), 'name' => 'Test Cash', 'type' => 'asset', 'sub_type' => 'cash', 'opening_balance' => 0, 'current_balance' => $balance, 'status' => 'active', 'is_deleted' => 0]);
    }

    private function returned(string $phone): array
    {
        [$product, $order] = $this->orderOfThree($phone);
        $this->scan($order->code)->assertOk();                 // confirmed -> picked_up
        $this->travel(25)->hours();
        $this->scan($order->code)->assertOk();                 // -> courier_return
        return [$product, $order->fresh()];
    }

    // ---------------------------------------------------------------- scan workflow

    public function test_confirmed_order_becomes_pickup_by_code_and_by_invoice_url(): void
    {
        [, $a] = $this->orderOfThree('720001');
        $this->scan($a->code)->assertOk()->assertJson(['ok' => true, 'message' => 'Pickup Confirmed Successfully!', 'old_status' => 'confirmed', 'new_status' => 'picked_up'])
            ->assertJsonPath('order.code', $a->code);
        $this->assertSame('picked_up', $a->fresh()->delivery_status);

        [, $b] = $this->orderOfThree('720002');
        $this->scan(route('invoice.download', $b->id))->assertOk()->assertJson(['ok' => true, 'new_status' => 'picked_up']);
        $this->assertSame('picked_up', $b->fresh()->delivery_status);

        $rec = OrderCourierReturn::where('order_id', $a->id)->first();
        $this->assertNotNull($rec->picked_up_at);
        $this->assertSame($this->admin->id, (int) $rec->picked_up_by);
        $this->assertSame(1, OrderScanLog::where('order_id', $a->id)->where('action', 'pickup')->count());
    }

    public function test_second_scan_inside_24_hours_is_rejected_and_the_timer_is_not_reset(): void
    {
        [, $o] = $this->orderOfThree('720003');
        $this->scan($o->code)->assertOk();
        $first = OrderCourierReturn::where('order_id', $o->id)->value('picked_up_at');

        $this->travel(5)->hours();
        $r = $this->scan($o->code)->assertStatus(422)->assertJson(['ok' => false, 'message' => 'Already Scanned! Please try again after 24 hours.']);
        $this->assertSame('19h 00m', $r->json('remaining'));
        $this->assertSame('picked_up', $o->fresh()->delivery_status);
        $this->assertEquals($first, OrderCourierReturn::where('order_id', $o->id)->value('picked_up_at'), 'timer not reset');
    }

    public function test_after_24_hours_it_becomes_courier_return_with_stock_back_once_and_never_cancelled(): void
    {
        [$product, $o] = $this->orderOfThree('720004');
        $this->assertSame(7, $this->stockQty($product, 'M'));
        $this->scan($o->code)->assertOk();
        $this->travel(24)->hours();
        $this->scan($o->code)->assertOk()->assertJson(['ok' => true, 'message' => 'Courier Return Processed Successfully!', 'old_status' => 'picked_up', 'new_status' => 'courier_return']);

        $this->assertSame('courier_return', $o->fresh()->delivery_status);
        $this->assertSame(10, $this->stockQty($product, 'M'));
        $this->assertSame(10, $this->batchRemaining($product, 'M'));
        $rec = OrderCourierReturn::where('order_id', $o->id)->first();
        $this->assertNotNull($rec->return_scanned_at);
        $this->assertSame($this->admin->id, (int) $rec->received_by);

        // scanned again, and "cancel" pressed by hand: still courier_return, stock not added twice
        $this->scan($o->code)->assertStatus(422);
        $this->actingAs($this->admin)->post('/admin/orders/update_delivery_status', ['order_id' => $o->id, 'status' => 'cancelled'])->assertStatus(422);
        $this->assertSame('courier_return', $o->fresh()->delivery_status);
        $this->assertSame(10, $this->stockQty($product, 'M'));
        $this->assertSame(1, OrderScanLog::where('order_id', $o->id)->where('action', 'courier_return')->count());
    }

    public function test_cancelled_delivered_pending_and_unknown_codes_are_rejected_without_changes(): void
    {
        foreach (['cancelled', 'delivered', 'pending', 'courier_return'] as $i => $status) {
            [$product, $o] = $this->orderOfThree('72001' . $i, $status);
            $stock = $this->stockQty($product, 'M');
            $this->scan($o->code)->assertStatus(422)->assertJson(['ok' => false]);
            $this->assertSame($status, $o->fresh()->delivery_status);
            $this->assertSame($stock, $this->stockQty($product, 'M'));
        }
        $this->scan('NO-SUCH-ORDER')->assertStatus(422)->assertJson(['ok' => false, 'result' => 'not_found']);
        $this->scan(url('/invoice/99999999'))->assertStatus(422)->assertJson(['result' => 'not_found']);
    }

    public function test_repeated_scans_of_one_order_make_exactly_one_transition(): void
    {
        [$product, $o] = $this->orderOfThree('720020');
        $results = [$this->scan($o->code)->status(), $this->scan($o->code)->status(), $this->scan($o->code)->status()];
        $this->assertSame([200, 422, 422], $results);
        $this->assertSame(1, OrderScanLog::where('order_id', $o->id)->where('action', 'pickup')->count());

        $this->travel(30)->hours();
        $results = [$this->scan($o->code)->status(), $this->scan($o->code)->status()];
        $this->assertSame([200, 422], $results);
        $this->assertSame(10, $this->stockQty($product, 'M'));
    }

    public function test_only_permitted_users_can_scan(): void
    {
        [, $o] = $this->orderOfThree('720030');
        $staff = $this->makeUser('staff');
        $this->scan($o->code, $staff)->assertStatus(403);
        $this->actingAs($staff)->get(route('order_scanner.index'))->assertStatus(403);
        $this->assertSame('confirmed', $o->fresh()->delivery_status);

        \Spatie\Permission\Models\Permission::findOrCreate('scan_orders', 'web');
        $staff->givePermissionTo('scan_orders');
        $this->scan($o->code, $staff->fresh())->assertOk();
    }

    public function test_scanner_page_loads_for_an_admin(): void
    {
        $this->actingAs($this->admin)->get(route('order_scanner.index'))->assertOk()->assertSee('osc-video', false)->assertSee('order-scanner.js', false);
    }

    // ---------------------------------------------------------------- accounting

    public function test_return_cost_creates_one_expense_and_edits_update_the_same_one(): void
    {
        [, $o] = $this->returned('720040');
        $cash = $this->cash(1000);
        $exp = app(\App\Services\CourierReturnCostService::class)->expenseAccount();
        $post = fn ($cost) => $this->actingAs($this->admin)->post(route('orders.courier_return_cost', encrypt($o->id)), ['return_cost' => $cost, 'payment_account_id' => $cash->id]);

        $post(120)->assertSessionHas('success');
        $rec = OrderCourierReturn::where('order_id', $o->id)->first();
        $this->assertNotNull($rec->expense_payment_id);
        $v = ExpensePayment::find($rec->expense_payment_id);
        $this->assertEquals(120, $v->total_amount);
        $this->assertStringContainsString('Courier return delivery cost – Order #' . $o->code, $v->note);
        $this->assertEquals(880, $cash->fresh()->current_balance);
        $this->assertEquals(120, $exp->fresh()->current_balance);

        $post(150)->assertSessionHas('success');
        $this->assertSame(1, ExpensePayment::where('note', 'like', '%Order #' . $o->code . '%')->count(), 'no duplicate voucher');
        $this->assertSame($v->id, (int) OrderCourierReturn::where('order_id', $o->id)->value('expense_payment_id'));
        $this->assertEquals(150, $v->fresh()->total_amount);
        $this->assertEquals(850, $cash->fresh()->current_balance);
        $this->assertEquals(150, $exp->fresh()->current_balance);
        $this->assertGreaterThan(0, AccountStatementLog::where('reference_no', $v->voucher_no . '-REV')->count(), 'edit is audited');

        $post(150)->assertSessionHas('success');                // same value again: still one voucher, same balances
        $this->assertSame(1, ExpensePayment::count());
        $this->assertEquals(850, $cash->fresh()->current_balance);

        $post(0)->assertSessionHas('success');                   // back to zero: expense reversed
        $this->assertEquals(1000, $cash->fresh()->current_balance);
        $this->assertEquals(0, $exp->fresh()->current_balance);
        $this->assertSame('cancelled', $v->fresh()->status);
        $this->assertSame(1, OrderScanLog::where('order_id', $o->id)->where('action', 'cost_set')->count());
        $this->assertSame(3, OrderScanLog::where('order_id', $o->id)->where('action', 'cost_changed')->count());
    }

    public function test_zero_cost_creates_no_expense_and_negative_is_refused(): void
    {
        [, $o] = $this->returned('720041');
        $cash = $this->cash(500);
        $url = route('orders.courier_return_cost', encrypt($o->id));

        $this->actingAs($this->admin)->post($url, ['return_cost' => 0, 'payment_account_id' => $cash->id])->assertSessionHas('success');
        $this->assertSame(0, ExpensePayment::count());
        $this->assertEquals(0, OrderCourierReturn::where('order_id', $o->id)->value('return_cost'));

        $this->actingAs($this->admin)->post($url, ['return_cost' => -5, 'payment_account_id' => $cash->id])->assertSessionHasErrors('return_cost');
        $this->assertSame(0, ExpensePayment::count());
        $this->assertEquals(500, $cash->fresh()->current_balance);
    }

    public function test_cost_needs_permission_a_return_order_an_account_and_enough_balance(): void
    {
        [, $o] = $this->returned('720042');
        $cash = $this->cash(50);
        $url = route('orders.courier_return_cost', encrypt($o->id));

        $this->actingAs($this->makeUser('staff'))->post($url, ['return_cost' => 10, 'payment_account_id' => $cash->id])->assertStatus(403);
        $this->actingAs($this->admin)->post($url, ['return_cost' => 10])->assertSessionHas('error');
        $this->actingAs($this->admin)->post($url, ['return_cost' => 500, 'payment_account_id' => $cash->id])->assertSessionHas('error');
        $this->assertSame(0, ExpensePayment::count());

        [, $notReturned] = $this->orderOfThree('720043', 'picked_up');
        $this->actingAs($this->admin)->post(route('orders.courier_return_cost', encrypt($notReturned->id)), ['return_cost' => 10, 'payment_account_id' => $cash->id])->assertSessionHas('error');
        $this->assertSame(0, ExpensePayment::count());
    }

    public function test_order_page_shows_the_courier_return_section(): void
    {
        [, $o] = $this->returned('720044');
        $cash = $this->cash(900);
        $this->actingAs($this->admin)->post(route('orders.courier_return_cost', encrypt($o->id)), ['return_cost' => 80, 'payment_account_id' => $cash->id]);
        $v = ExpensePayment::first();

        $this->actingAs($this->admin)->get(route('all_orders.show', encrypt($o->id)))->assertOk()
            ->assertSee('Courier Return Information')->assertSee($v->voucher_no)->assertSee('Pickup scan time');
    }

    // ---------------------------------------------------------------- pay slips

    private function pdfInfo(string $pdf): array
    {
        $f = tempnam(sys_get_temp_dir(), 'ps') . '.pdf';
        file_put_contents($f, $pdf);
        $info = shell_exec('pdfinfo -f 1 -l 99 ' . escapeshellarg($f) . ' 2>&1');
        $text = [];
        preg_match('/Pages:\s+(\d+)/', $info, $m);
        for ($p = 1; $p <= (int) $m[1]; $p++) {
            $text[$p] = trim((string) shell_exec('pdftotext -f ' . $p . ' -l ' . $p . ' ' . escapeshellarg($f) . ' - 2>/dev/null'));
        }
        unlink($f);
        preg_match_all('/Page\s+\d+ size:\s+([\d.]+) x ([\d.]+) pts/', $info, $sizes, PREG_SET_ORDER);

        return ['pages' => (int) $m[1], 'sizes' => $sizes, 'text' => $text];
    }

    public function test_pay_slips_are_one_3x4_inch_page_per_order_with_no_blank_pages(): void
    {
        $orders = [];
        foreach (['720050', '720051', '720052'] as $i => $phone) {
            [, $o] = $this->orderOfThree($phone);
            $o->update(['steadfast_id' => 'SF' . ($i + 1) . '000', 'courier_name' => 'steadfast', 'shipping_address' => json_encode(['name' => $i == 1 ? 'রহিম উদ্দিন' : 'Test Buyer', 'phone' => '01712345678', 'address' => str_repeat('বাড়ি ১২, রোড ৫, ধানমন্ডি, ঢাকা ', $i == 2 ? 12 : 1)])]);
            $orders[] = $o->id;
        }

        $pdf = app(CourierPaySlipService::class)->render($orders);
        $info = $this->pdfInfo($pdf);

        $this->assertSame(3, $info['pages'], 'one page per slip, none blank');
        foreach ($info['sizes'] as $s) {
            $this->assertEqualsWithDelta(216.0, (float) $s[1], 0.6, 'width 3 in = 216 pt');
            $this->assertEqualsWithDelta(288.0, (float) $s[2], 0.6, 'height 4 in = 288 pt');
        }
        foreach ($info['text'] as $page => $text) {
            $this->assertNotSame('', $text, "page $page is not blank");
        }
        $this->assertStringContainsString('SF1000', $info['text'][1]);
        $this->assertStringContainsString('SF2000', $info['text'][2]);
        $this->assertStringContainsString('SF3000', $info['text'][3]);
        $this->assertStringContainsString('Steadfast', $info['text'][1]);
        $this->assertStringContainsString('01712345678', $info['text'][1]);
        $this->assertStringContainsString('COD', $info['text'][1]);
    }

    public function test_pay_slip_routes_return_the_combined_pdf_inline_or_as_a_download(): void
    {
        [, $a] = $this->orderOfThree('720060');
        [, $b] = $this->orderOfThree('720061');
        $q = ['id' => [$a->id, $b->id]];

        $r = $this->actingAs($this->admin)->get(route('bulk.document.print', $q + ['type' => 'payslips']))->assertOk();
        $this->assertStringContainsString('inline', $r->headers->get('Content-Disposition'));
        $this->assertSame(2, $this->pdfInfo($r->getContent())['pages']);

        $r = $this->actingAs($this->admin)->get(route('bulk.document.export', $q + ['type' => 'payslip']))->assertOk();
        $this->assertStringContainsString('attachment', $r->headers->get('Content-Disposition'));
        $this->assertSame('application/pdf', $r->headers->get('Content-Type'));
        $this->assertSame(2, $this->pdfInfo($r->getContent())['pages']);

        $r = $this->actingAs($this->admin)->get(route('orders.payslip.single', $a->id))->assertOk();
        $this->assertSame(1, $this->pdfInfo($r->getContent())['pages']);

        $this->actingAs($this->makeUser('staff'))->get(route('orders.payslip.single', $a->id))->assertStatus(403);
    }

    public function test_orders_list_has_the_scanner_shortcut_and_return_filter(): void
    {
        $this->orderOfThree('720070');
        $this->actingAs($this->admin)->get(route('all_orders.index'))->assertOk()
            ->assertSee(route('order_scanner.index'), false)->assertSee('courier_return', false)->assertSee('Courier Pay Slips');
    }
}
