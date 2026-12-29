<?php

namespace Modules\Purchase\Tests\Feature;

use App\Livewire\Purchase\CreateForm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Modules\People\Entities\Supplier;
use Modules\Product\Entities\Product;
use Modules\Product\Entities\ProductUnitConversion;
use Modules\Purchase\Entities\PaymentTerm;
use Modules\Purchase\Entities\Purchase;
use Modules\Purchase\Entities\PurchaseDetail;
use Modules\Purchase\Services\PurchaseLinePricingCalculator;
use Modules\Setting\Entities\Setting;
use Modules\Setting\Entities\Tax;
use Modules\Setting\Entities\Unit;
use Tests\TestCase;

class PurchaseControllerClientCartIntentTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Setting $setting;
    private Setting $pkpSetting;
    private Supplier $supplier;
    private PaymentTerm $paymentTerm;
    private Unit $pcsUnit;
    private Unit $boxUnit;
    private Product $product;
    private ProductUnitConversion $boxConversion;
    private Tax $tax11;

    protected function setUp(): void
    {
        parent::setUp();

        Gate::before(fn () => true);

        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $this->setting = Setting::factory()->create(['is_pkp' => false]);
        $this->pkpSetting = Setting::factory()->create(['is_pkp' => true]);
        session(['setting_id' => $this->setting->id]);

        $this->pcsUnit = Unit::create(['name' => 'PCS', 'short_name' => 'PCS', 'is_active' => true]);
        $this->boxUnit = Unit::create(['name' => 'BOX', 'short_name' => 'BOX', 'is_active' => true]);

        $this->paymentTerm = PaymentTerm::create([
            'name' => 'COD',
            'longevity' => 0,
            'is_active' => true,
        ]);

        $this->supplier = Supplier::create([
            'setting_id' => $this->setting->id,
            'supplier_name' => 'PT Pemasok Alpine',
            'supplier_email' => 'alpine@supplier.test',
            'supplier_phone' => '08123456',
            'address' => 'Jl. Merdeka',
            'city' => 'Jakarta',
            'country' => 'Indonesia',
            'payment_term_id' => $this->paymentTerm->id,
            'is_active' => true,
        ]);

        $this->product = Product::create([
            'setting_id' => $this->setting->id,
            'product_name' => 'Kabel NYY',
            'product_code' => 'KBL-01',
            'unit_id' => $this->pcsUnit->id,
            'base_unit_id' => $this->pcsUnit->id,
            'product_quantity' => 100,
            'product_price' => 250000,
            'product_cost' => 200000,
            'product_unit' => 'PCS',
            'is_sold' => true,
            'is_purchased' => true,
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
            'is_active' => true,
        ]);
    }

    private function basePayload(array $cart, array $overrides = []): array
    {
        return array_merge([
            'supplier_id' => $this->supplier->id,
            'reference' => 'PR-ALP-' . fake()->unique()->numerify('####'),
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'payment_term' => $this->paymentTerm->id,
            'discount_percentage' => 0,
            'discount_amount' => 0,
            'shipping_amount' => 0,
            'total_amount' => 100000,
            'is_tax_included' => false,
            'cart' => $cart,
        ], $overrides);
    }

    public function test_alternate_create_preserves_non_divisible_manual_total_and_fractional_quantity(): void
    {
        $payload = $this->basePayload([
            [
                'product_id' => $this->product->id,
                'purchase_unit_id' => $this->pcsUnit->id,
                'quantity' => 3,
                'unit_price' => 33333.33,
                'discount_type' => 'fixed',
                'discount' => 0,
                'pricing_intent' => PurchaseLinePricingCalculator::INTENT_MANUAL_LINE_TOTAL,
                'manual_line_total' => 100000,
            ],
            [
                'product_id' => $this->product->id,
                'purchase_unit_id' => $this->pcsUnit->id,
                'quantity' => 0.500,
                'unit_price' => 0,
                'discount_type' => 'fixed',
                'discount' => 0,
                'pricing_intent' => PurchaseLinePricingCalculator::INTENT_MANUAL_LINE_TOTAL,
                'manual_line_total' => 100000,
            ],
        ], ['reference' => 'PR-ALP-ND-1']);

        $response = $this->post(route('purchases.store'), $payload);
        $response->assertSessionHasNoErrors();
        $response->assertRedirect();

        $purchase = Purchase::withoutGlobalScopes()->where('reference', 'PR-ALP-ND-1')->firstOrFail();
        $details = PurchaseDetail::where('purchase_id', $purchase->id)->orderBy('id')->get();
        $this->assertCount(2, $details);

        // Non-divisible total 100000 / 3 -> entered price 33333.33, exact subtotal 100000.00
        $this->assertSame(33333.33, (float) $details[0]->entered_unit_price);
        $this->assertSame(100000.0, (float) $details[0]->sub_total);
        $this->assertSame(PurchaseLinePricingCalculator::INTENT_MANUAL_LINE_TOTAL, $details[0]->pricing_source);

        // Fractional quantity 0.500 with total 100000 -> entered price 200000.00
        $this->assertSame(0.5, (float) $details[1]->entered_quantity);
        $this->assertSame(200000.0, (float) $details[1]->entered_unit_price);
        $this->assertSame(100000.0, (float) $details[1]->sub_total);
    }

    public function test_manual_unit_price_intent_ignores_forged_subtotal_and_forged_conversion_factor(): void
    {
        $payload = $this->basePayload([
            [
                'product_id' => $this->product->id,
                'purchase_unit_id' => $this->boxUnit->id,
                'product_unit_conversion_id' => $this->boxConversion->id,
                'conversion_factor' => 2.0, // Forged factor; authoritative is 10
                'quantity' => 2,
                'unit_price' => 100000,
                'sub_total' => 500, // Forged subtotal
                'discount_type' => 'fixed',
                'discount' => 0,
                'pricing_intent' => PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE,
            ],
        ], ['reference' => 'PR-ALP-FORGE-1']);

        $response = $this->post(route('purchases.store'), $payload);
        $response->assertSessionHasNoErrors();

        $purchase = Purchase::withoutGlobalScopes()->where('reference', 'PR-ALP-FORGE-1')->firstOrFail();
        $detail = PurchaseDetail::where('purchase_id', $purchase->id)->firstOrFail();

        $this->assertSame(10.0, (float) $detail->conversion_factor);
        $this->assertSame(20.0, (float) $detail->quantity);
        $this->assertSame(10000.0, (float) $detail->unit_price);
        $this->assertSame(100000.0, (float) $detail->entered_unit_price);
        $this->assertSame(200000.0, (float) $detail->sub_total);
        $this->assertSame(PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE, $detail->pricing_source);
    }

    public function test_invalid_intent_and_invalid_amounts_are_rejected(): void
    {
        $badIntent = $this->post(route('purchases.store'), $this->basePayload([[
            'product_id' => $this->product->id,
            'quantity' => 1,
            'unit_price' => 1000,
            'pricing_intent' => 'forged_mode',
        ]]));
        $badIntent->assertSessionHasErrors('cart.0.pricing_intent');

        $negativeTotal = $this->post(route('purchases.store'), $this->basePayload([[
            'product_id' => $this->product->id,
            'quantity' => 1,
            'unit_price' => 1000,
            'pricing_intent' => PurchaseLinePricingCalculator::INTENT_MANUAL_LINE_TOTAL,
            'manual_line_total' => -500,
        ]]));
        $negativeTotal->assertSessionHasErrors('cart');

        $fullDiscountPositiveTotal = $this->post(route('purchases.store'), $this->basePayload([[
            'product_id' => $this->product->id,
            'quantity' => 1,
            'unit_price' => 1000,
            'discount_type' => 'percentage',
            'discount' => 100,
            'pricing_intent' => PurchaseLinePricingCalculator::INTENT_MANUAL_LINE_TOTAL,
            'manual_line_total' => 500,
        ]]));
        $fullDiscountPositiveTotal->assertSessionHasErrors('cart');
    }

    public function test_duplicating_historical_mismatch_does_not_repair_source_document(): void
    {
        $source = Purchase::create([
            'date' => now()->toDateString(),
            'due_date' => now()->toDateString(),
            'reference' => 'PR-SRC-HIST-1',
            'supplier_id' => $this->supplier->id,
            'supplier_name' => $this->supplier->supplier_name,
            'payment_term_id' => $this->paymentTerm->id,
            'setting_id' => $this->setting->id,
            'status' => Purchase::STATUS_DRAFTED,
            'payment_status' => 'Unpaid',
            'payment_method' => 'Cash',
            'total_amount' => 6555000,
            'due_amount' => 6555000,
            'paid_amount' => 0,
            'is_tax_included' => false,
        ]);

        $sourceDetail = PurchaseDetail::create([
            'purchase_id' => $source->id,
            'product_id' => $this->product->id,
            'product_name' => $this->product->product_name,
            'product_code' => $this->product->product_code,
            'quantity' => 3,
            'entered_quantity' => 3,
            'entered_unit_price' => 2435000,
            'unit_price' => 2185000,
            'price' => 2185000,
            'sub_total' => 6555000,
            'product_discount_type' => 'fixed',
            'product_discount_amount' => 0,
            'entered_product_discount_amount' => 0,
            'product_tax_amount' => 0,
            'pricing_source' => 'manual',
            'purchase_unit_id' => $this->pcsUnit->id,
            'conversion_factor' => 1.0,
            'unit_name' => 'PCS',
            'base_unit_name' => 'PCS',
        ]);

        // Open duplicate form (read / prefill)
        Livewire::test(CreateForm::class, [
            'idempotencyToken' => 'dup-tok-1',
            'duplicateId' => $source->id,
        ]);

        // Source document and its historical detail must remain completely untouched
        $sourceDetail->refresh();
        $this->assertSame(2435000.0, (float) $sourceDetail->entered_unit_price);
        $this->assertSame(2185000.0, (float) $sourceDetail->unit_price);
        $this->assertSame(6555000.0, (float) $sourceDetail->sub_total);
    }
}
