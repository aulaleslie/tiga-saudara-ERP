<?php

namespace Modules\Purchase\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\People\Entities\Supplier;
use Modules\Product\Entities\Product;
use Modules\Product\Entities\ProductUnitConversion;
use Modules\Purchase\Entities\Purchase;
use Modules\Purchase\Entities\PurchaseDetail;
use Modules\Purchase\Services\PurchaseLinePricingCalculator;
use Modules\Purchase\Services\PurchaseMonetaryEditService;
use Modules\Purchase\Services\PurchaseNormalizer;
use Modules\Setting\Entities\Setting;
use Modules\Setting\Entities\Tax;
use Modules\Setting\Entities\Unit;
use Tests\TestCase;

class PurchaseNormalizerPricingAuthorityTest extends TestCase
{
    use RefreshDatabase;

    private Setting $setting;
    private Unit $pcsUnit;
    private Unit $boxUnit;
    private Product $product;
    private Supplier $supplier;
    private Tax $tax11;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setting = Setting::factory()->create(['is_pkp' => true]);
        session(['setting_id' => $this->setting->id]);

        $this->pcsUnit = Unit::create(['name' => 'PCS', 'short_name' => 'PCS', 'is_active' => true]);
        $this->boxUnit = Unit::create(['name' => 'BOX', 'short_name' => 'BOX', 'is_active' => true]);

        $this->product = Product::create([
            'setting_id' => $this->setting->id,
            'product_name' => 'Panel Listrik',
            'product_code' => 'PNL-001',
            'unit_id' => $this->pcsUnit->id,
            'base_unit_id' => $this->pcsUnit->id,
            'product_quantity' => 50,
            'product_price' => 2500000,
            'product_cost' => 2185000,
            'product_unit' => 'PCS',
            'is_sold' => true,
            'is_purchased' => true,
        ]);

        $this->supplier = Supplier::create([
            'setting_id' => $this->setting->id,
            'supplier_name' => 'Supplier Listrik',
            'supplier_email' => 'sup@listrik.test',
            'supplier_phone' => '08123456',
            'address' => 'Jl. Industri',
            'city' => 'Jakarta',
            'country' => 'Indonesia',
            'is_active' => true,
        ]);

        $this->tax11 = Tax::create([
            'name' => 'PPN 11%',
            'value' => 11,
            'is_default' => true,
        ]);
    }

    public function test_conflicting_unit_price_payload_cannot_save_contradictory_subtotal(): void
    {
        $normalizer = app(PurchaseNormalizer::class);

        $result = $normalizer->normalize(
            header: ['is_tax_included' => false],
            detailInputs: [[
                'id' => $this->product->id,
                'name' => $this->product->product_name,
                'qty' => 3,
                'price' => 2435000.00,
                'options' => [
                    'code' => $this->product->product_code,
                    'entered_unit_price' => 2435000.00,
                    'sub_total' => 6555000.00, // Contradictory supplied subtotal
                    'pricing_source' => PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE,
                    'product_discount' => 0,
                    'product_discount_type' => 'fixed',
                    'product_tax' => null,
                ],
            ]],
            isPkp: false,
            settingId: $this->setting->id,
        );

        $detail = $result['details'][0];
        $this->assertSame(2435000.0, (float) $detail['entered_unit_price']);
        $this->assertSame(2435000.0, (float) $detail['unit_price']);
        $this->assertSame(7305000.0, (float) $detail['sub_total']);
        $this->assertSame(PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE, $detail['pricing_source']);
    }

    public function test_forged_conversion_factor_and_tax_hints_cannot_steer_normalization(): void
    {
        $boxConversion = ProductUnitConversion::create([
            'product_id' => $this->product->id,
            'unit_id' => $this->boxUnit->id,
            'base_unit_id' => $this->pcsUnit->id,
            'conversion_factor' => 10.0,
        ]);

        $normalizer = app(PurchaseNormalizer::class);

        // Non-PKP business with forged factor=2 and forged tax_amount=5000
        $result = $normalizer->normalize(
            header: ['is_tax_included' => true],
            detailInputs: [[
                'id' => $this->product->id,
                'name' => $this->product->product_name,
                'qty' => 2,
                'price' => 100000.00,
                'purchase_unit_id' => $this->boxUnit->id,
                'product_unit_conversion_id' => $boxConversion->id,
                'conversion_factor' => 2.0, // Forged factor; authoritative is 10.0
                'options' => [
                    'code' => $this->product->product_code,
                    'entered_unit_price' => 100000.00,
                    'sub_total' => 205000.00,
                    'product_tax' => $this->tax11->id,
                    'product_tax_amount' => 5000.00, // Forged tax on non-PKP
                    'pricing_source' => PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE,
                ],
            ]],
            isPkp: false,
            settingId: $this->setting->id,
        );

        $detail = $result['details'][0];
        $this->assertSame(10.0, (float) $detail['conversion_factor']);
        $this->assertSame(20.0, (float) $detail['quantity']);
        $this->assertSame(10000.0, (float) $detail['unit_price']);
        $this->assertSame(100000.0, (float) $detail['entered_unit_price']);
        $this->assertSame(200000.0, (float) $detail['sub_total']);
        $this->assertSame(0.0, (float) $detail['product_tax_amount']);
        $this->assertNull($detail['tax_id']);
    }

    public function test_non_divisible_manual_total_and_fractional_quantity_preserve_exact_authority(): void
    {
        $normalizer = app(PurchaseNormalizer::class);

        $result = $normalizer->normalize(
            header: ['is_tax_included' => false],
            detailInputs: [
                [
                    'id' => $this->product->id,
                    'name' => $this->product->product_name,
                    'qty' => 3,
                    'price' => 33333.33,
                    'options' => [
                        'code' => $this->product->product_code,
                        'manual_line_total' => 100000.00,
                        'sub_total' => 100000.00,
                        'pricing_source' => PurchaseLinePricingCalculator::INTENT_MANUAL_LINE_TOTAL,
                    ],
                ],
                [
                    'id' => $this->product->id,
                    'name' => $this->product->product_name,
                    'qty' => 0.500,
                    'price' => 0,
                    'options' => [
                        'code' => $this->product->product_code,
                        'manual_line_total' => 100000.00,
                        'sub_total' => 100000.00,
                        'pricing_source' => PurchaseLinePricingCalculator::INTENT_MANUAL_LINE_TOTAL,
                    ],
                ],
            ],
            isPkp: false,
            settingId: $this->setting->id,
        );

        $first = $result['details'][0];
        $this->assertSame(33333.33, (float) $first['entered_unit_price']);
        $this->assertSame(33333.33, (float) $first['unit_price']);
        $this->assertSame(100000.0, (float) $first['sub_total']);
        $this->assertSame(PurchaseLinePricingCalculator::INTENT_MANUAL_LINE_TOTAL, $first['pricing_source']);

        $second = $result['details'][1];
        $this->assertSame(0.5, (float) $second['entered_quantity']);
        $this->assertSame(200000.0, (float) $second['entered_unit_price']);
        $this->assertSame(100000.0, (float) $second['sub_total']);
    }

    public function test_unchanged_historical_mismatch_and_high_precision_snapshot_are_preserved_while_explicit_edit_replaces_only_edited_line(): void
    {
        $purchase = Purchase::create([
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'reference' => 'PR-HIST-001',
            'supplier_id' => $this->supplier->id,
            'supplier_name' => $this->supplier->supplier_name,
            'setting_id' => $this->setting->id,
            'status' => Purchase::STATUS_DRAFTED,
            'payment_status' => 'Unpaid',
            'payment_method' => 'Cash',
            'total_amount' => 6655000,
            'due_amount' => 6655000,
            'paid_amount' => 0,
            'is_tax_included' => false,
        ]);

        // Historical line 1: pre-existing contradictory entered vs canonical price
        $historicalMismatch = PurchaseDetail::create([
            'purchase_id' => $purchase->id,
            'product_id' => $this->product->id,
            'product_name' => $this->product->product_name,
            'product_code' => $this->product->product_code,
            'quantity' => 3,
            'entered_quantity' => 3,
            'entered_unit_price' => 2435000.00,
            'unit_price' => 2185000.000000,
            'price' => 2185000.000000,
            'sub_total' => 6555000.00,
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

        // Historical line 2: valid high-precision canonical snapshot (100000 / 3)
        $highPrecision = PurchaseDetail::create([
            'purchase_id' => $purchase->id,
            'product_id' => $this->product->id,
            'product_name' => $this->product->product_name,
            'product_code' => $this->product->product_code,
            'quantity' => 3,
            'entered_quantity' => 3,
            'entered_unit_price' => 33333.33,
            'unit_price' => 33333.333333,
            'price' => 33333.333333,
            'sub_total' => 100000.00,
            'product_discount_type' => 'fixed',
            'product_discount_amount' => 0,
            'entered_product_discount_amount' => 0,
            'product_tax_amount' => 0,
            'pricing_source' => 'manual_line_total',
            'purchase_unit_id' => $this->pcsUnit->id,
            'conversion_factor' => 1.0,
            'unit_name' => 'PCS',
            'base_unit_name' => 'PCS',
        ]);

        $normalizer = app(PurchaseNormalizer::class);

        // 1. Unchanged save: both lines must retain their exact historical representation.
        $unchanged = $normalizer->normalize(
            header: ['is_tax_included' => false],
            detailInputs: [
                [
                    'id' => $this->product->id,
                    'name' => $this->product->product_name,
                    'qty' => 3,
                    'price' => 2435000.00,
                    'options' => [
                        PurchaseMonetaryEditService::DETAIL_ID_OPTION => $historicalMismatch->id,
                        'purchase_unit_id' => $this->pcsUnit->id,
                        'entered_unit_price' => 2435000.00,
                        'sub_total' => 6555000.00,
                        'pricing_source' => 'manual',
                        'product_discount_type' => 'fixed',
                        'entered_product_discount_amount' => 0,
                    ],
                ],
                [
                    'id' => $this->product->id,
                    'name' => $this->product->product_name,
                    'qty' => 3,
                    'price' => 33333.33,
                    'options' => [
                        PurchaseMonetaryEditService::DETAIL_ID_OPTION => $highPrecision->id,
                        'purchase_unit_id' => $this->pcsUnit->id,
                        'entered_unit_price' => 33333.33,
                        'sub_total' => 100000.00,
                        'pricing_source' => 'manual_line_total',
                        'product_discount_type' => 'fixed',
                        'entered_product_discount_amount' => 0,
                    ],
                ],
            ],
            isPkp: false,
            settingId: $this->setting->id,
            existingPurchaseOrDetails: $purchase,
        );

        $this->assertSame('2435000.00', $unchanged['details'][0]['entered_unit_price']);
        $this->assertSame('2185000.000000', $unchanged['details'][0]['unit_price']);
        $this->assertSame(6555000.0, (float) $unchanged['details'][0]['sub_total']);
        $this->assertSame('manual', $unchanged['details'][0]['pricing_source']);

        $this->assertSame('33333.33', $unchanged['details'][1]['entered_unit_price']);
        $this->assertSame('33333.333333', $unchanged['details'][1]['unit_price']);
        $this->assertSame(100000.0, (float) $unchanged['details'][1]['sub_total']);

        // 2. Explicitly edit line 1 to unit price 2435000 (even though entered_unit_price was
        //    already 2435000, explicit edit bypasses stale-price preservation and synchronizes
        //    unit_price and sub_total); line 2 remains untouched.
        $edited = $normalizer->normalize(
            header: ['is_tax_included' => false],
            detailInputs: [
                [
                    'id' => $this->product->id,
                    'name' => $this->product->product_name,
                    'qty' => 3,
                    'price' => 2435000.00,
                    'options' => [
                        PurchaseMonetaryEditService::DETAIL_ID_OPTION => $historicalMismatch->id,
                        'purchase_unit_id' => $this->pcsUnit->id,
                        'entered_unit_price' => 2435000.00,
                        'sub_total' => 6555000.00,
                        'pricing_source' => PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE,
                        PurchaseNormalizer::EXPLICIT_EDIT_FLAG => true,
                        'product_discount_type' => 'fixed',
                        'entered_product_discount_amount' => 0,
                    ],
                ],
                [
                    'id' => $this->product->id,
                    'name' => $this->product->product_name,
                    'qty' => 3,
                    'price' => 33333.33,
                    'options' => [
                        PurchaseMonetaryEditService::DETAIL_ID_OPTION => $highPrecision->id,
                        'purchase_unit_id' => $this->pcsUnit->id,
                        'entered_unit_price' => 33333.33,
                        'sub_total' => 100000.00,
                        'pricing_source' => 'manual_line_total',
                        'product_discount_type' => 'fixed',
                        'entered_product_discount_amount' => 0,
                    ],
                ],
            ],
            isPkp: false,
            settingId: $this->setting->id,
            existingPurchaseOrDetails: $purchase,
        );

        $this->assertSame('2435000.00', $edited['details'][0]['entered_unit_price']);
        $this->assertSame('2435000.000000', $edited['details'][0]['unit_price']);
        $this->assertSame(7305000.0, (float) $edited['details'][0]['sub_total']);
        $this->assertSame(PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE, $edited['details'][0]['pricing_source']);

        // Sibling line 2 untouched
        $this->assertSame('33333.333333', $edited['details'][1]['unit_price']);
        $this->assertSame(100000.0, (float) $edited['details'][1]['sub_total']);
    }
}
