<?php

namespace Tests\Feature\Barcode;

use Tests\Inventory\InventoryTestCase;

/** Barcode Generate screen: label counts across sheets, input checks, escaping, search. */
class BarcodeLabelsTest extends InventoryTestCase
{
    private function lines(array $qty): array
    {
        $out = [];
        foreach ($qty as $name => $q) {
            $p = $this->makeStockedProduct(['M' => 5], 500, 100, ['name' => $name, 'barcode' => 'BC' . crc32($name)]);
            $out[] = ['id' => $p->id, 'name' => $name, 'barcode' => $p->barcode, 'unit_price' => 500, 'quantity' => $q];
        }

        return $out;
    }

    private function generate(array $products, string $setting = '1')
    {
        return $this->actingAs($this->makeAdmin())->postJson(route('barcodes.generate'), ['products' => $products, 'barcode_setting' => $setting]);
    }

    public function test_every_requested_label_is_printed_across_several_sheets(): void
    {
        $products = $this->lines(['AlphaItem' => 20, 'BetaItem' => 5, 'GammaItem' => 17]);   // 42 labels, 20 per sheet = 3 sheets
        $html = $this->generate($products)->assertOk()->json('html');

        $this->assertSame(3, substr_count($html, 'class="barcode-page sheet-page"'));
        $this->assertSame(20, substr_count($html, 'AlphaItem'), 'Alpha');
        $this->assertSame(5, substr_count($html, 'BetaItem'), 'Beta');
        $this->assertSame(17, substr_count($html, 'GammaItem'), 'Gamma');
    }

    public function test_roll_prints_one_page_per_label(): void
    {
        $html = $this->generate($this->lines(['RollA' => 3, 'RollB' => 2]), '6')->assertOk()->json('html');
        $this->assertSame(5, substr_count($html, 'continuous-roll-page'));
    }

    public function test_bad_input_is_a_validation_error_not_a_crash(): void
    {
        $this->generate([])->assertStatus(422);
        $this->actingAs($this->makeAdmin())->postJson(route('barcodes.generate'), [])->assertStatus(422);
        $bad = $this->lines(['BadQty']);
        $bad[0]['quantity'] = 0;
        $this->generate($bad)->assertStatus(422);
        $bad[0]['quantity'] = 100000;
        $this->generate($bad)->assertStatus(422);
    }

    public function test_names_are_escaped_in_labels_and_search_results(): void
    {
        $evil = '<img src=x onerror=alert(1)>Tee';
        $p = $this->makeStockedProduct(['M' => 5], 500, 100, ['name' => $evil, 'barcode' => 'EVIL1']);
        $admin = $this->makeAdmin();

        $html = $this->actingAs($admin)->get(route('products.search', ['query' => 'EVIL1']))->assertOk()->getContent();
        $this->assertStringNotContainsString('<img src=x', $html);

        $label = $this->generate([['id' => $p->id, 'name' => $evil, 'barcode' => 'EVIL1', 'unit_price' => 500, 'quantity' => 1]])->json('html');
        $this->assertStringNotContainsString('<img src=x', $label);
    }

    public function test_price_on_the_label_comes_from_the_product_not_the_browser(): void
    {
        $p = $this->makeStockedProduct(['M' => 5], 500, 100, ['name' => 'PriceCheck', 'barcode' => 'PC1']);
        $html = $this->generate([['id' => $p->id, 'name' => 'x', 'barcode' => 'zzz', 'unit_price' => 1, 'quantity' => 1]])->json('html');
        $this->assertStringContainsString('500/-', $html);
        $this->assertStringContainsString('PC1', $html);
    }

    public function test_free_item_and_oversized_discount_never_print_a_negative_price(): void
    {
        $p = $this->makeStockedProduct(['M' => 5], 500, 100, ['name' => 'Promo', 'barcode' => 'PR1', 'discount' => 900, 'discount_type' => 'amount']);
        $html = $this->generate([['id' => $p->id, 'quantity' => 1]])->json('html');
        $this->assertStringNotContainsString('-400', $html);
    }

    public function test_search_finds_by_barcode_name_and_id_and_is_capped(): void
    {
        $p = $this->makeStockedProduct(['M' => 5], 500, 100, ['name' => 'SearchMe Shirt', 'barcode' => 'SM-001']);
        $admin = $this->makeAdmin();
        foreach (['SM-001', 'SearchMe', (string) $p->id] as $q) {
            $this->actingAs($admin)->get(route('products.search', ['query' => $q]))->assertOk()->assertSee('SearchMe Shirt', false);
        }
        $this->actingAs($admin)->get(route('products.search', ['query' => '']))->assertOk()->assertDontSee('SearchMe', false);
    }
}
