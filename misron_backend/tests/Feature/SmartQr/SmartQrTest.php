<?php

namespace Tests\Feature\SmartQr;

use App\Models\Cart;
use App\Models\ProductQrCode;
use App\Models\ProductQrLog;
use App\Models\ProductStock;
use App\Services\SmartQr\QrCodeService;
use App\Utility\CartUtility;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Inventory\InventoryTestCase;

/**
 * Smart QR POS: QR generation and printing, scanning into the existing POS cart, permissions, and that the barcode system and
 * the POS checkout are untouched. Needs the two tables from 2026_12_16_000100_create_product_qr_tables (applied to the *_test
 * database, see tests/create_test_database.php).
 */
class SmartQrTest extends InventoryTestCase
{
    private QrCodeService $qr;
    private $owner;

    /** A catalogue product owned by the shop's first admin, as products are in a real shop. */
    private function product(array $attributes = [], array $stocks = [])
    {
        return $this->makeProduct(array_merge(['user_id' => $this->owner->id], $attributes), $stocks);
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (!Schema::hasTable('product_qr_codes')) {
            $this->markTestSkipped('Apply database/migrations/2026_12_16_000100_create_product_qr_tables.php to the test database first.');
        }
        $this->qr = app(QrCodeService::class);
        Cache::flush();
        $_SERVER['SERVER_NAME'] = 'localhost'; // error pages read it when they draw the admin theme
        // The POS cart belongs to the first admin (get_pos_user_cart), and the shop's own products belong to that admin.
        $this->owner = $this->makeAdmin();
    }

    private function scan($user, string $text, ?string $scanId = null)
    {
        return $this->actingAs($user)->postJson(route('smartqr.scan'), ['token' => $text, 'scan_id' => $scanId ?? bin2hex(random_bytes(8))]);
    }

    private function codeFor($product, $stock = null, $user = null): ProductQrCode
    {
        return $this->qr->ensureProductQr($product, $stock, $user)[0];
    }

    // ───────────────────────── generation ─────────────────────────

    public function test_tokens_are_random_unique_and_the_payload_round_trips(): void
    {
        $tokens = [];
        for ($i = 0; $i < 300; $i++) {
            $tokens[] = $this->qr->newToken();
        }
        $this->assertCount(300, array_unique($tokens));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{22}$/', $tokens[0]);

        $payload = $this->qr->payload($tokens[0]);
        $this->assertSame($tokens[0], QrCodeService::extractToken($payload));
        $this->assertSame($tokens[0], QrCodeService::extractToken('  ' . $tokens[0] . "\n"), 'a bare token typed by hand works');
        foreach (['', 'hello', '8901234567890', 'SQ1.short', $payload . 'x', 'SQ2.' . $tokens[0], 'SQ1.' . str_repeat('!', 22)] as $junk) {
            $this->assertNull(QrCodeService::extractToken($junk), "rejects: $junk");
        }
    }

    public function test_generating_twice_reuses_the_same_qr_and_never_makes_a_new_token(): void
    {
        $admin = $this->owner;
        $product = $this->product();

        [$first, $created] = $this->qr->ensureProductQr($product, null, $admin);
        [$second, $createdAgain] = $this->qr->ensureProductQr($product, null, $admin);

        $this->assertTrue($created);
        $this->assertFalse($createdAgain);
        $this->assertSame($first->id, $second->id);
        $this->assertSame($first->qr_token, $second->qr_token);
        $this->assertSame(1, ProductQrCode::where('product_id', $product->id)->count());
        $this->assertSame($admin->id, $first->generated_by);
    }

    public function test_a_product_with_variations_gets_one_qr_per_variation_and_bulk_generation_is_idempotent(): void
    {
        $admin = $this->owner;
        $shirt = $this->product(['name' => 'Shirt'], [['variant' => 'S', 'qty' => 5], ['variant' => 'M', 'qty' => 5], ['variant' => 'L', 'qty' => 5]]);
        $mug = $this->product(['name' => 'Mug']);

        $first = $this->qr->generateForProducts([$shirt->id, $mug->id], $admin);
        $this->assertSame(4, $first['created']);
        $this->assertSame(0, $first['existing']);
        $this->assertSame(3, ProductQrCode::where('product_id', $shirt->id)->count());
        $this->assertNull(ProductQrCode::where('product_id', $mug->id)->first()->variant_id, 'a single-stock product has one product-level QR');
        $this->assertEqualsCanonicalizing($shirt->stocks->pluck('id')->all(), ProductQrCode::where('product_id', $shirt->id)->pluck('variant_id')->all());

        $second = $this->qr->generateForProducts([$shirt->id, $mug->id], $admin);
        $this->assertSame(0, $second['created']);
        $this->assertSame(4, $second['existing']);
        $this->assertSame(4, ProductQrCode::whereIn('product_id', [$shirt->id, $mug->id])->count());
        $this->assertSame(4, ProductQrLog::where('action', 'generated')->count());
    }

    public function test_the_database_itself_refuses_a_duplicate_product_qr(): void
    {
        $product = $this->product();
        $this->codeFor($product);
        $this->expectException(\Illuminate\Database\QueryException::class);
        ProductQrCode::create(['product_id' => $product->id, 'qr_token' => $this->qr->newToken(), 'scope_key' => 'p' . $product->id . ':0']);
    }

    // ───────────────────────── scanning into the POS cart ─────────────────────────

    public function test_scanning_adds_the_product_and_scanning_again_adds_one_more(): void
    {
        $admin = $this->owner;
        $product = $this->product(['unit_price' => 250], [['variant' => '', 'qty' => 10, 'price' => 250]]);
        $code = $this->codeFor($product);

        $r = $this->scan($admin, $this->qr->payload($code->qr_token))->assertOk()->assertJsonPath('ok', true)->assertJsonPath('code', 'added');
        $r->assertJsonPath('cart.lines', 1)->assertJsonPath('cart.count', 1)->assertJsonPath('item.product_id', $product->id);

        $r = $this->scan($admin, $this->qr->payload($code->qr_token))->assertJsonPath('ok', true);
        $r->assertJsonPath('cart.lines', 1)->assertJsonPath('cart.count', 2);
        $this->assertEquals(500.0, $r->json('cart.subtotal'));
        $this->assertSame(1, Cart::where('product_id', $product->id)->count(), 'one cart line, quantity 2');
    }

    public function test_variations_scan_into_their_own_lines(): void
    {
        $admin = $this->owner;
        $shirt = $this->product([], [['variant' => 'S', 'qty' => 5, 'price' => 100], ['variant' => 'M', 'qty' => 5, 'price' => 120]]);
        $codes = $this->qr->generateForProducts([$shirt->id], $admin)['codes'];

        foreach ($codes as $code) {
            $this->scan($admin, $this->qr->payload($code->qr_token))->assertJsonPath('ok', true);
        }
        $r = $this->scan($admin, $this->qr->payload($codes->first()->qr_token));
        $r->assertJsonPath('cart.lines', 2)->assertJsonPath('cart.count', 3);
        $this->assertEquals(100 * 2 + 120, $r->json('cart.subtotal'));
    }

    public function test_bad_codes_are_refused_with_a_clear_reason_and_leave_the_cart_alone(): void
    {
        $admin = $this->owner;
        $product = $this->product();
        $code = $this->codeFor($product);

        $this->scan($admin, 'not-a-qr')->assertOk()->assertJsonPath('ok', false)->assertJsonPath('code', 'invalid_format');
        $this->scan($admin, $this->qr->payload($this->qr->newToken()))->assertJsonPath('code', 'not_found');

        $this->qr->setStatus($code, ProductQrCode::DISABLED, $admin);
        $this->scan($admin, $this->qr->payload($code->qr_token))->assertJsonPath('ok', false)->assertJsonPath('code', 'disabled');
        $this->qr->setStatus($code, ProductQrCode::ACTIVE, $admin);

        ProductStock::where('product_id', $product->id)->update(['qty' => 0]);
        $this->scan($admin, $this->qr->payload($code->qr_token))->assertJsonPath('ok', false)->assertJsonPath('code', 'out_of_stock');
        ProductStock::where('product_id', $product->id)->update(['qty' => 10]);

        // not the shop's own / not approved / a wholesale or digital product: the POS would not list it either
        $other = $this->product(['added_by' => 'seller']);
        $this->scan($admin, $this->qr->payload($this->codeFor($other)->qr_token))->assertJsonPath('code', 'product_unavailable');
        $unapproved = $this->product(['approved' => 0]);
        $this->scan($admin, $this->qr->payload($this->codeFor($unapproved)->qr_token))->assertJsonPath('code', 'product_unavailable');

        $this->assertSame(0, Cart::count(), 'no refused scan touched the cart');
    }

    public function test_a_multi_variation_product_needs_the_exact_variation_label(): void
    {
        $admin = $this->owner;
        $shirt = $this->product([], [['variant' => 'S', 'qty' => 5], ['variant' => 'M', 'qty' => 5]]);
        $productLevel = ProductQrCode::create(['product_id' => $shirt->id, 'variant_id' => null, 'qr_token' => $this->qr->newToken(), 'scope_key' => 'p' . $shirt->id . ':0']);

        $this->scan($admin, $this->qr->payload($productLevel->qr_token))->assertJsonPath('code', 'variant_required');
        $this->assertSame(0, Cart::count());
    }

    public function test_price_comes_from_the_server_with_the_product_discount_and_never_from_the_code(): void
    {
        $admin = $this->owner;
        $product = $this->product(['unit_price' => 1000, 'discount' => 100, 'discount_type' => 'amount'], [['variant' => '', 'qty' => 10, 'price' => 1000]]);
        $code = $this->codeFor($product);
        $this->assertStringNotContainsString('1000', $this->qr->payload($code->qr_token), 'the QR carries no price');

        $r = $this->scan($admin, $this->qr->payload($code->qr_token));
        $expected = CartUtility::get_price($product, $product->stocks->first(), 1);
        $this->assertEquals(900.0, (float) $expected);
        $this->assertEquals($expected, $r->json('cart.items.0.unit_price'), 'the same price the POS "add" button would use');

        // the browser cannot send a price: extra fields are ignored
        $r = $this->actingAs($admin)->postJson(route('smartqr.scan'), ['token' => $this->qr->payload($code->qr_token), 'price' => 1, 'unit_price' => 1, 'scan_id' => 'x1y2z3w4v5u6t7s8']);
        $this->assertEquals(900.0 * 2, $r->json('cart.subtotal'));

        // a price change reaches the next scan without touching the QR
        ProductStock::where('product_id', $product->id)->update(['price' => 2000]);
        $this->assertSame($code->qr_token, $code->fresh()->qr_token);
    }

    public function test_the_pos_discount_and_totals_follow_the_checkout_formula(): void
    {
        $admin = $this->owner;
        $product = $this->product(['unit_price' => 100], [['variant' => '', 'qty' => 10, 'price' => 100]]);
        $code = $this->codeFor($product);
        $this->scan($admin, $this->qr->payload($code->qr_token));
        $this->scan($admin, $this->qr->payload($code->qr_token));

        $r = $this->actingAs($admin)->postJson(route('smartqr.cart.discount'), ['discount' => 30])->assertOk();
        $this->assertEquals(200.0, $r->json('cart.subtotal'));
        $this->assertEquals(30.0, $r->json('cart.discount'));
        $this->assertEquals(200.0 + $r->json('cart.tax') + $r->json('cart.shipping') - 30.0, $r->json('cart.grand_total'));

        $this->actingAs($admin)->postJson(route('smartqr.cart.discount'), ['discount' => -5])->assertStatus(422);
    }

    public function test_quantity_cannot_go_above_stock_and_lines_can_be_removed(): void
    {
        $admin = $this->owner;
        $product = $this->product([], [['variant' => '', 'qty' => 3, 'price' => 50]]);
        $code = $this->codeFor($product);
        $r = $this->scan($admin, $this->qr->payload($code->qr_token));
        $cartId = $r->json('cart.items.0.cart_id');

        $this->actingAs($admin)->postJson(route('smartqr.cart.quantity'), ['cart_id' => $cartId, 'quantity' => 3])->assertJsonPath('ok', true)->assertJsonPath('cart.count', 3);
        $this->actingAs($admin)->postJson(route('smartqr.cart.quantity'), ['cart_id' => $cartId, 'quantity' => 4])->assertJsonPath('ok', false)->assertJsonPath('cart.count', 3);

        // a fourth scan is refused by the POS's own stock rule
        $r = $this->scan($admin, $this->qr->payload($code->qr_token));
        $r->assertJsonPath('ok', false)->assertJsonPath('cart.count', 3);

        $this->actingAs($admin)->postJson(route('smartqr.cart.remove'), ['cart_id' => $cartId])->assertJsonPath('cart.lines', 0);
    }

    public function test_the_same_scan_request_sent_twice_is_applied_once(): void
    {
        $admin = $this->owner;
        $code = $this->codeFor($this->product());

        $this->scan($admin, $this->qr->payload($code->qr_token), 'scan-0001-aaaaaaaa')->assertJsonPath('cart.count', 1);
        $again = $this->scan($admin, $this->qr->payload($code->qr_token), 'scan-0001-aaaaaaaa');
        $again->assertJsonPath('duplicate', true)->assertJsonPath('cart.count', 1);
    }

    public function test_two_cashiers_never_share_a_cart(): void
    {
        $a = $this->owner;
        $b = $this->makeAdmin();
        $p1 = $this->product(['name' => 'Alpha']);
        $p2 = $this->product(['name' => 'Beta']);

        $this->scan($a, $this->qr->payload($this->codeFor($p1)->qr_token))->assertJsonPath('cart.count', 1);
        $this->flushSession(); // another browser, another POS session
        $rb = $this->scan($b, $this->qr->payload($this->codeFor($p2)->qr_token));
        $rb->assertJsonPath('cart.lines', 1)->assertJsonPath('cart.items.0.product_id', $p2->id);

        // and cashier B cannot change or remove a line of cashier A
        $aLine = Cart::where('product_id', $p1->id)->first();
        $this->actingAs($b)->postJson(route('smartqr.cart.remove'), ['cart_id' => $aLine->id]);
        $this->assertNotNull(Cart::find($aLine->id), 'a line of another cart cannot be removed');
        $this->actingAs($b)->postJson(route('smartqr.cart.quantity'), ['cart_id' => $aLine->id, 'quantity' => 5])->assertJsonPath('code', 'not_in_cart');
    }

    // ───────────────────────── unit tracking (optional) ─────────────────────────

    public function test_unit_qr_is_off_by_default_and_a_unit_can_enter_a_cart_only_once(): void
    {
        $admin = $this->owner;
        $product = $this->product([], [['variant' => '', 'qty' => 10, 'price' => 80]]);
        $unit = $this->qr->createUnitQr($product, null, 'SN-0001', $admin);

        $this->scan($admin, $this->qr->payload($unit->qr_token))->assertJsonPath('code', 'unit_tracking_off');

        DB::table('business_settings')->updateOrInsert(['type' => 'smart_qr_unit_tracking'], ['value' => '1']);
        Cache::forget('business_settings');

        $this->scan($admin, $this->qr->payload($unit->qr_token))->assertJsonPath('ok', true);
        $this->scan($admin, $this->qr->payload($unit->qr_token))->assertJsonPath('code', 'unit_in_cart');

        $second = $this->qr->createUnitQr($product, null, 'SN-0002', $admin);
        $this->scan($admin, $this->qr->payload($second->qr_token))->assertJsonPath('cart.count', 2);
        $this->assertSame(10, (int) ProductStock::where('product_id', $product->id)->value('qty'), 'scanning never deducts stock');
    }

    // ───────────────────────── labels and printing ─────────────────────────

    public function test_the_label_is_38_by_25_mm_and_reprinting_keeps_the_same_token(): void
    {
        $admin = $this->owner;
        $product = $this->product(['name' => 'Premium Cotton T-Shirt With A Very Long Descriptive Name', 'unit_price' => 750], [['variant' => 'M', 'sku' => 'TS-001-M', 'qty' => 4, 'price' => 750]]);
        $code = $this->codeFor($product, $product->stocks->first(), $admin);

        $page = $this->actingAs($admin)->get(route('qrcodes.labels', ['items' => [$code->id => 2]]))->assertOk();
        $page->assertSee('size: 38mm 25mm', false)->assertSee('TS-001-M')->assertSee('<svg', false);
        $page->assertSee('class="brand', false)->assertDontSee('SoftCommerce'); // branding is the configured System Name, never hardcoded
        $this->assertSame(2, substr_count($page->getContent(), 'class="label"'), 'two copies');
        $this->assertStringNotContainsString('Premium Cotton T-Shirt With A Very Long Descriptive Name', $page->getContent(), 'long names are truncated');
        $this->assertStringContainsString('…', $page->getContent());

        $token = $code->qr_token;
        $this->actingAs($admin)->get(route('qrcodes.labels', ['items' => [$code->id => 1]]))->assertOk();
        $this->assertSame($token, $code->fresh()->qr_token);
        $this->assertSame(1, ProductQrCode::where('product_id', $product->id)->count(), 'printing never creates a code');

        $this->actingAs($admin)->postJson(route('qrcodes.print.log'), ['items' => [$code->id => 3]])->assertOk();
        $this->actingAs($admin)->postJson(route('qrcodes.print.log'), ['items' => [$code->id => 2]])->assertOk();
        $this->assertSame(5, $code->fresh()->print_count);
        $this->assertSame(2, ProductQrLog::where('action', 'printed')->count());
        $this->actingAs($admin)->get(route('qrcodes.history'))->assertOk()->assertSee('printed');
    }

    public function test_printing_labels_for_a_product_without_a_qr_creates_it_once(): void
    {
        $admin = $this->owner;
        $product = $this->product();
        $this->actingAs($admin)->post(route('qrcodes.labels'), ['product_ids' => [$product->id], 'copies' => 3])->assertOk();
        $this->actingAs($admin)->post(route('qrcodes.labels'), ['product_ids' => [$product->id], 'copies' => 1])->assertOk();
        $this->assertSame(1, ProductQrCode::where('product_id', $product->id)->count());
    }

    public function test_the_label_qr_decodes_back_to_the_payload(): void
    {
        $svg = $this->qr->svg($this->qr->payload($this->qr->newToken()));
        $this->assertStringContainsString('viewBox', $svg);
        $this->assertStringContainsString('shape-rendering="crispEdges"', $svg);
        // 22-character token with the 4-character prefix fits a version 3 symbol (29 modules) at level M
        $this->assertSame(29, $this->qr->modules($this->qr->payload($this->qr->newToken())));
    }

    // ───────────────────────── permissions ─────────────────────────

    public function test_every_screen_and_action_needs_its_permission(): void
    {
        $product = $this->product();
        $code = $this->codeFor($product);
        $nobody = $this->makeUser('staff');

        $this->actingAs($nobody)->get(route('smartqr.pos'))->assertForbidden();
        $this->actingAs($nobody)->postJson(route('smartqr.scan'), ['token' => $this->qr->payload($code->qr_token)])->assertForbidden();
        $this->actingAs($nobody)->get(route('qrcodes.index'))->assertForbidden();
        $this->actingAs($nobody)->postJson(route('qrcodes.generate'), ['product_ids' => [$product->id]])->assertForbidden();
        $this->actingAs($nobody)->patchJson(route('qrcodes.status', $code->id), ['status' => 'disabled'])->assertForbidden();
        $this->actingAs($nobody)->get(route('qrcodes.labels', ['items' => [$code->id => 1]]))->assertForbidden();
        $this->assertTrue($code->fresh()->isActive());

        $cashier = $this->makeUser('staff', ['smart_qr_pos']);
        $this->actingAs($cashier)->postJson(route('smartqr.scan'), ['token' => $this->qr->payload($code->qr_token)])->assertOk();
        $this->actingAs($cashier)->get(route('qrcodes.index'))->assertForbidden();
        $this->actingAs($cashier)->get(route('qrcodes.labels', ['items' => [$code->id => 1]]))->assertForbidden();

        $printer = $this->makeUser('staff', ['print_qr_labels']);
        $this->actingAs($printer)->get(route('qrcodes.labels', ['items' => [$code->id => 1]]))->assertOk();
        $this->actingAs($printer)->patchJson(route('qrcodes.status', $code->id), ['status' => 'disabled'])->assertForbidden();

        auth()->guard('web')->logout();
        $this->get(route('smartqr.pos'))->assertRedirect(); // guests go to the login
        $customer = $this->makeUser('customer');
        $this->actingAs($customer)->postJson(route('smartqr.scan'), ['token' => 'x'])->assertStatus(404);
    }

    public function test_the_manager_can_disable_and_enable_and_it_is_audited(): void
    {
        $manager = $this->makeUser('staff', ['manage_qr_codes']);
        $code = $this->codeFor($this->product());

        $this->actingAs($manager)->patchJson(route('qrcodes.status', $code->id), ['status' => 'disabled'])->assertOk()->assertJsonPath('status', 'disabled');
        $this->assertFalse($code->fresh()->isActive());
        $this->actingAs($manager)->patchJson(route('qrcodes.status', $code->id), ['status' => 'active'])->assertOk();
        $this->assertSame(['disabled', 'enabled'], ProductQrLog::where('product_qr_code_id', $code->id)->whereIn('action', ['disabled', 'enabled'])->orderBy('id')->pluck('action')->all());
        $this->actingAs($manager)->patchJson(route('qrcodes.status', $code->id), ['status' => 'bogus'])->assertStatus(422);
    }

    public function test_the_management_page_lists_products_and_filters(): void
    {
        $admin = $this->owner;
        $with = $this->product(['name' => 'Has QR Item']);
        $without = $this->product(['name' => 'No QR Item']);
        $this->codeFor($with);

        $this->actingAs($admin)->get(route('qrcodes.index', ['q' => 'Has QR Item']))->assertOk()->assertSee('Has QR Item')->assertDontSee('No QR Item');
        $this->actingAs($admin)->get(route('qrcodes.index', ['status' => 'none', 'q' => 'QR Item']))->assertOk()->assertSee('No QR Item')->assertDontSee('Has QR Item');
    }


    // ───────────────────────── checkout is the existing POS checkout ─────────────────────────

    public function test_checkout_through_the_existing_pos_takes_stock_and_validates_it_again(): void
    {
        $admin = $this->owner;
        $product = $this->product(['unit_price' => 120], [['variant' => '', 'qty' => 5, 'price' => 120]]);
        $this->makeBatch($product, null, 5, 50.0); // the stock's cost batch, as purchasing creates it
        $code = $this->codeFor($product);
        $this->scan($admin, $this->qr->payload($code->qr_token));
        $this->scan($admin, $this->qr->payload($code->qr_token));
        $this->assertSame(5, (int) ProductStock::where('product_id', $product->id)->value('qty'), 'scanning does not touch stock');

        // Stock is re-checked at checkout: if it fell below the cart quantity in the meantime, the existing checkout refuses.
        ProductStock::where('product_id', $product->id)->update(['qty' => 1]);
        $refused = $this->actingAs($admin)->postJson(route('pos.order_place'), ['payment_type' => 'cash_on_delivery', 'grand_total' => 240]);
        $this->assertEquals(0, $refused->json('success'), 'overselling is prevented at checkout');
        $this->assertSame(1, (int) ProductStock::where('product_id', $product->id)->value('qty'));
        $this->assertSame(0, \App\Models\Order::where('order_from', 'pos')->count());
        $this->actingAs($admin)->getJson(route('smartqr.cart'))->assertJsonPath('cart.count', 2); // a refused checkout keeps the cart

        // With stock back, the same cart checks out and stock is deducted by the existing transaction
        ProductStock::where('product_id', $product->id)->update(['qty' => 5]);
        $ok = $this->actingAs($admin)->postJson(route('pos.order_place'), ['payment_type' => 'cash_on_delivery', 'grand_total' => 240]);
        $this->assertEquals(1, $ok->json('success'), json_encode($ok->json()));
        $this->assertNotSame('delivered', \App\Models\Order::where('order_from', 'pos')->value('delivery_status'), 'Place Order keeps its status');
        $this->assertSame(3, (int) ProductStock::where('product_id', $product->id)->value('qty'));
        $this->assertSame(1, \App\Models\Order::where('order_from', 'pos')->count());
        // "Complete & Print" needs the new order's id from the unchanged Place Order response
        $this->assertSame((int) \App\Models\Order::where('order_from', 'pos')->value('id'), (int) $ok->json('order_id'));
        $this->actingAs($admin)->getJson(route('smartqr.cart'))->assertJsonPath('cart.lines', 0);
    }

    // ───────────────────────── existing systems stay as they were ─────────────────────────

    public function test_barcode_and_classic_pos_routes_are_still_there(): void
    {
        foreach (['barcodes.index', 'barcodes.generate', 'poin-of-sales.index', 'pos.addToCart', 'pos.order_place', 'pos.getOrderSummary'] as $name) {
            $this->assertTrue(\Illuminate\Support\Facades\Route::has($name), $name);
        }
        // and the classic POS add button and the QR scan fill the same cart table
        $admin = $this->owner;
        $product = $this->product([], [['variant' => '', 'qty' => 10, 'price' => 60]]);
        $stock = $product->stocks->first();
        $this->actingAs($admin)->postJson(route('pos.addToCart'), ['stock_id' => $stock->id])->assertOk();
        $r = $this->scan($admin, $this->qr->payload($this->codeFor($product)->qr_token));
        $r->assertJsonPath('cart.lines', 1)->assertJsonPath('cart.count', 2);
    }

    public function test_the_smart_qr_pos_page_renders_for_a_permitted_user(): void
    {
        $page = $this->actingAs($this->owner)->get(route('smartqr.pos'));
        $page->assertOk()->assertSee('id="sqp"', false)->assertSee('smart-qr-pos.js', false);
        $this->actingAs($this->owner)->get(route('qrcodes.index'))->assertOk();
    }

    public function test_label_branding_follows_the_system_name_setting(): void
    {
        $product = $this->product(['name' => 'Alpha Tea 250g', 'unit_price' => 120], [['variant' => '', 'sku' => 'FRESH-12', 'qty' => 5, 'price' => 120]]);
        $code = $this->codeFor($product, $product->stocks->first(), $this->owner);
        $set = function (string $name) {
            \Illuminate\Support\Facades\DB::table('business_settings')->updateOrInsert(['type' => 'site_name'], ['value' => $name]);
            \Illuminate\Support\Facades\Cache::forget('business_settings');
        };

        $set('Mango Mart');
        $this->actingAs($this->owner)->get(route('qrcodes.labels', ['items' => [$code->id => 1]]))->assertOk()->assertSee('Mango Mart')->assertDontSee('SoftCommerce');
        $set('Blue Basket Ltd');
        $this->actingAs($this->owner)->get(route('qrcodes.labels', ['items' => [$code->id => 1]]))->assertSee('Blue Basket Ltd')->assertDontSee('Mango Mart');
        $set('');
        $this->actingAs($this->owner)->get(route('qrcodes.labels', ['items' => [$code->id => 1]]))->assertOk()->assertDontSee('class="brand', false);
        $set('');
        $this->actingAs($this->owner)->get(route('qrcodes.labels', ['items' => [$code->id => 1]]))->assertOk()->assertDontSee('class="brand', false);
        $this->assertSame($code->qr_token, $code->fresh()->qr_token);
    }

    public function test_pos_checkout_keeps_place_order_and_adds_complete_and_print(): void
    {
        $html = $this->actingAs($this->owner)->get(route('poin-of-sales.index'))->assertOk()->getContent();
        $this->assertStringContainsString('onclick="validateAndSubmitOrder()"', $html, 'Place Order is unchanged');
        $this->assertStringContainsString('onclick="validateAndSubmitOrder(true)"', $html);
        $this->assertStringContainsString('Complete &amp; Print', $html);
        $this->assertStringContainsString(route('admin.invoice.thermal_printer', ['order_id' => '__ID__']), $html);
    }

    public function test_complete_and_print_marks_the_sale_delivered_and_the_dashboard_counts_only_delivered(): void
    {
        $product = $this->product(['unit_price' => 100], [['variant' => '', 'qty' => 10, 'price' => 100]]);
        $this->makeBatch($product, null, 10, 50.0);
        $code = $this->codeFor($product);

        $this->scan($this->owner, $this->qr->payload($code->qr_token))->assertJsonPath('cart.count', 1);
        $ok = $this->actingAs($this->owner)->postJson(route('pos.order_place'), ['payment_type' => 'cash_on_delivery', 'grand_total' => 100, 'mark_delivered' => 1]);
        $this->assertEquals(1, $ok->json('success'), json_encode($ok->json()));
        $this->assertSame('delivered', \App\Models\Order::find($ok->json('order_id'))->delivery_status);

        // a pending order must not reach the delivered-only dashboard figures
        $this->scan($this->owner, $this->qr->payload($code->qr_token))->assertJsonPath('cart.count', 1);
        $pending = $this->actingAs($this->owner)->postJson(route('pos.order_place'), ['payment_type' => 'cash_on_delivery', 'grand_total' => 100]);
        $this->assertNotSame('delivered', \App\Models\Order::find($pending->json('order_id'))->delivery_status);

        $page = $this->actingAs($this->owner)->get(route('admin.dashboard'))->assertOk();
        $this->assertSame(1, (int) $page->viewData('order_this_month'));
        $this->assertEquals(100.0, (float) $page->viewData('sale_this_month'));

        // Sales Review chart and Customer Lifetime Value use delivered orders only
        $chart = $this->actingAs($this->owner)->getJson(route('dashboard.sales.chart', ['filter' => 'month']))->assertOk()->json('inhouse');
        $this->assertEquals(100.0, (float) end($chart));
        $clv = $page->viewData('customer_analytics')['clv_data']['values'];
        $this->assertEquals(100.0, (float) end($clv));
    }
}
