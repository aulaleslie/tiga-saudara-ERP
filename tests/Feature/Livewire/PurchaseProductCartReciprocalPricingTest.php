<?php

namespace Tests\Feature\Livewire;

use App\Livewire\Purchase\ProductCart;
use App\Models\User;
use Gloudemans\Shoppingcart\Facades\Cart;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Currency\Entities\Currency;
use Modules\Product\Entities\Product;
use Modules\Product\Entities\ProductUnitConversion;
use Modules\Purchase\Services\PurchaseLinePricingCalculator;
use Modules\Setting\Entities\Setting;
use Modules\Setting\Entities\Tax;
use Modules\Setting\Entities\Unit;
use Tests\TestCase;

class PurchaseProductCartReciprocalPricingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Setting $setting;
    private Setting $pkpSetting;
    private Unit $pcsUnit;
    private Unit $boxUnit;
    private Product $product;
    private ProductUnitConversion $boxConversion;
    private Tax $tax11;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $currency = Currency::create([
            'currency_name' => 'Rupiah',
            'code' => 'IDR',
            'symbol' => 'Rp',
            'thousand_separator' => '.',
            'decimal_separator' => ',',
            'exchange_rate' => 1,
        ]);

        $this->setting = Setting::create([
            'company_name' => 'Non PKP',
            'company_email' => 'nonpkp@test.local',
            'company_phone' => '123',
            'default_currency_id' => $currency->id,
            'default_currency_position' => 'prefix',
            'notification_email' => 'notify@test.local',
            'footer_text' => 'Footer',
            'company_address' => 'Address',
            'is_pkp' => false,
        ]);

        $this->pkpSetting = Setting::create([
            'company_name' => 'PKP',
            'company_email' => 'pkp@test.local',
            'company_phone' => '123',
            'default_currency_id' => $currency->id,
            'default_currency_position' => 'prefix',
            'notification_email' => 'notify@test.local',
            'footer_text' => 'Footer',
            'company_address' => 'Address',
            'is_pkp' => true,
        ]);

        session(['setting_id' => $this->setting->id]);

        $this->pcsUnit = Unit::create(['name' => 'PCS', 'short_name' => 'PCS', 'is_active' => true]);
        $this->boxUnit = Unit::create(['name' => 'BOX', 'short_name' => 'BOX', 'is_active' => true]);

        $this->product = Product::create([
            'product_name' => 'Panel Utama',
            'product_code' => 'PNL-U1',
            'product_quantity' => 100,
            'setting_id' => $this->setting->id,
            'product_cost' => 2435000,
            'product_price' => 2500000,
            'product_unit' => 'PCS',
            'unit_id' => $this->pcsUnit->id,
            'base_unit_id' => $this->pcsUnit->id,
        ]);

        $this->boxConversion = ProductUnitConversion::create([
            'product_id' => $this->product->id,
            'unit_id' => $this->boxUnit->id,
            'base_unit_id' => $this->pcsUnit->id,
            'conversion_factor' => 10,
        ]);

        $this->tax11 = Tax::create([
            'name' => 'PPN 11%',
            'value' => 11,
            'is_default' => true,
        ]);

        Cart::instance('purchase')->destroy();
    }

    protected function tearDown(): void
    {
        Cart::instance('purchase')->destroy();
        parent::tearDown();
    }

    public function test_stale_event_cannot_mutate_sibling_unit_line_for_same_product(): void
    {
        // Seed BOX line and PCS line for the same product
        Cart::instance('purchase')->add([
            'id' => $this->product->id,
            'name' => $this->product->product_name,
            'qty' => 2,
            'price' => 24350000,
            'weight' => 1,
            'options' => [
                'code' => $this->product->product_code,
                'purchase_unit_id' => $this->boxUnit->id,
                'product_unit_conversion_id' => $this->boxConversion->id,
                'conversion_factor' => 10,
                'unit_name' => 'BOX',
                'base_unit_name' => 'PCS',
                'entered_unit_price' => 24350000,
                'canonical_unit_price' => 2435000,
                'sub_total' => 48700000,
                'sub_total_before_tax' => 48700000,
                'product_tax_amount' => 0,
                'pricing_source' => 'automatic',
            ],
        ]);

        Cart::instance('purchase')->add([
            'id' => $this->product->id,
            'name' => $this->product->product_name,
            'qty' => 3,
            'price' => 2435000,
            'weight' => 1,
            'options' => [
                'code' => $this->product->product_code,
                'purchase_unit_id' => $this->pcsUnit->id,
                'product_unit_conversion_id' => null,
                'conversion_factor' => 1,
                'unit_name' => 'PCS',
                'base_unit_name' => 'PCS',
                'entered_unit_price' => 2435000,
                'canonical_unit_price' => 2435000,
                'sub_total' => 7305000,
                'sub_total_before_tax' => 7305000,
                'product_tax_amount' => 0,
                'pricing_source' => 'automatic',
            ],
        ]);

        $lw = Livewire::test(ProductCart::class, [
            'cartInstance' => 'purchase',
            'selectedSettingId' => $this->setting->id,
        ]);

        // Send a stale/obsolete rowId referencing the same product_id
        $lw->call('updatePrice', 'obsolete-pcs-row-hash', $this->product->id, 1000);
        $lw->call('updateLineTotal', 'obsolete-pcs-row-hash', $this->product->id, 5000);

        $items = Cart::instance('purchase')->content();
        $boxItem = $items->first(fn ($i) => $i->options->unit_name === 'BOX');
        $pcsItem = $items->first(fn ($i) => $i->options->unit_name === 'PCS');

        // Neither row may be mutated by the stale hash!
        $this->assertSame(24350000.0, (float) $boxItem->price);
        $this->assertSame(48700000.0, (float) $boxItem->options->sub_total);
        $this->assertSame(2435000.0, (float) $pcsItem->price);
        $this->assertSame(7305000.0, (float) $pcsItem->options->sub_total);
    }

    public function test_line_total_override_synchronizes_canonical_cache_and_survives_unit_round_trip(): void
    {
        $lw = Livewire::test(ProductCart::class, [
            'cartInstance' => 'purchase',
            'selectedSettingId' => $this->setting->id,
        ])->call('productSelected', [
            'id' => $this->product->id,
            'product_name' => $this->product->product_name,
            'product_code' => $this->product->product_code,
            'product_quantity' => 100,
            'product_unit' => 'PCS',
            'last_purchase_price' => 2435000,
            'average_purchase_price' => 2435000,
        ]);

        $rowId = Cart::instance('purchase')->content()->first()->rowId;
        $lw->set("quantity.$rowId", 3)->call('updateQuantity', $rowId, $this->product->id);

        $rowId = Cart::instance('purchase')->content()->first()->rowId;
        // Commit total 6555000 for qty 3 -> derived price 2185000
        $lw->set("line_total.$rowId", '6.555.000')->call('updateLineTotal', $rowId, $this->product->id);

        $afterTotal = Cart::instance('purchase')->content()->first();
        $this->assertSame(2185000.0, (float) $afterTotal->price);
        $this->assertSame(2185000.0, (float) $afterTotal->options->entered_unit_price);
        $this->assertSame(2185000.0, (float) $afterTotal->options->canonical_unit_price);
        $this->assertSame(6555000.0, (float) $afterTotal->options->sub_total);
        $this->assertSame(PurchaseLinePricingCalculator::INTENT_MANUAL_LINE_TOTAL, $afterTotal->options->pricing_source);

        // Switch to BOX (factor 10) and back to PCS (factor 1)
        $lw->call('updateUnit', $afterTotal->rowId, 'conv_' . $this->boxConversion->id);
        $inBox = Cart::instance('purchase')->content()->first();
        $this->assertSame(21850000.0, (float) $inBox->price);
        $this->assertSame(2185000.0, (float) $inBox->options->canonical_unit_price);
        $this->assertSame(65550000.0, (float) $inBox->options->sub_total);

        $lw->call('updateUnit', $inBox->rowId, 'base_' . $this->pcsUnit->id);
        $backToPcs = Cart::instance('purchase')->content()->first();
        $this->assertSame(2185000.0, (float) $backToPcs->price);
        $this->assertSame(2185000.0, (float) $backToPcs->options->entered_unit_price);
        $this->assertSame(2185000.0, (float) $backToPcs->options->canonical_unit_price);
        $this->assertSame(6555000.0, (float) $backToPcs->options->sub_total);
    }

    public function test_invalid_unit_price_and_line_total_retain_prior_cart_values_and_keep_error_visible(): void
    {
        $lw = Livewire::test(ProductCart::class, [
            'cartInstance' => 'purchase',
            'selectedSettingId' => $this->setting->id,
        ])->call('productSelected', [
            'id' => $this->product->id,
            'product_name' => $this->product->product_name,
            'product_code' => $this->product->product_code,
            'product_quantity' => 100,
            'product_unit' => 'PCS',
            'last_purchase_price' => 2435000,
            'average_purchase_price' => 2435000,
        ]);

        $rowId = Cart::instance('purchase')->content()->first()->rowId;

        foreach (['', 'abc', '-500', '999999999999999'] as $badInput) {
            $lw->set("unit_price.$rowId", $badInput)
                ->call('updatePrice', $rowId, $this->product->id)
                ->assertHasErrors("unit_price.$rowId")
                ->assertSet("unit_price.$rowId", $badInput);

            $item = Cart::instance('purchase')->content()->first();
            $this->assertSame(2435000.0, (float) $item->price);
            $this->assertSame(2435000.0, (float) $item->options->sub_total);
        }

        // Valid recovery clears error and updates all monetary fields
        $lw->set("unit_price.$rowId", '2.185.000')
            ->call('updatePrice', $rowId, $this->product->id)
            ->assertHasNoErrors();

        $recovered = Cart::instance('purchase')->content()->first();
        $this->assertSame(2185000.0, (float) $recovered->price);
        $this->assertSame(2185000.0, (float) $recovered->options->canonical_unit_price);
        $this->assertSame(2185000.0, (float) $recovered->options->sub_total);
        $this->assertSame(PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE, $recovered->options->pricing_source);
        $this->assertEmpty($lw->get('invalidFields'));
    }

    public function test_same_value_quantity_confirmation_preserves_non_divisible_manual_total_while_actual_change_recalculates(): void
    {
        $lw = Livewire::test(ProductCart::class, [
            'cartInstance' => 'purchase',
            'selectedSettingId' => $this->setting->id,
        ])->call('productSelected', [
            'id' => $this->product->id,
            'product_name' => $this->product->product_name,
            'product_code' => $this->product->product_code,
            'product_quantity' => 100,
            'product_unit' => 'PCS',
            'last_purchase_price' => 50000,
            'average_purchase_price' => 50000,
        ]);

        $rowId = Cart::instance('purchase')->content()->first()->rowId;
        $lw->set("quantity.$rowId", 3)->call('updateQuantity', $rowId, $this->product->id);

        $rowId = Cart::instance('purchase')->content()->first()->rowId;
        $lw->set("line_total.$rowId", 100000)->call('updateLineTotal', $rowId, $this->product->id);

        $afterManual = Cart::instance('purchase')->content()->first();
        $this->assertSame(33333.33, (float) $afterManual->price);
        $this->assertSame(100000.0, (float) $afterManual->options->sub_total);

        // Confirm same quantity 3: must NOT reconstruct 99999.99
        $lw->set("quantity.{$afterManual->rowId}", 3)
            ->call('updateQuantity', $afterManual->rowId, $this->product->id);

        $afterConfirm = Cart::instance('purchase')->content()->first();
        $this->assertSame(100000.0, (float) $afterConfirm->options->sub_total);
        $this->assertSame(PurchaseLinePricingCalculator::INTENT_MANUAL_LINE_TOTAL, $afterConfirm->options->pricing_source);

        // Now test actual quantity change: total 25000 for qty 2 -> price 12500, then qty 3 -> 37500
        $lw->set("quantity.{$afterConfirm->rowId}", 2)
            ->call('updateQuantity', $afterConfirm->rowId, $this->product->id);
        $rowId = Cart::instance('purchase')->content()->first()->rowId;
        $lw->set("line_total.$rowId", 25000)->call('updateLineTotal', $rowId, $this->product->id);

        $rowId = Cart::instance('purchase')->content()->first()->rowId;
        $lw->set("quantity.$rowId", 3)->call('updateQuantity', $rowId, $this->product->id);

        $afterChange = Cart::instance('purchase')->content()->first();
        $this->assertSame(12500.0, (float) $afterChange->price);
        $this->assertSame(12500.0, (float) $afterChange->options->entered_unit_price);
        $this->assertSame(37500.0, (float) $afterChange->options->sub_total);
    }
}
