<?php

namespace Modules\Purchase\Tests\Feature;

use App\Livewire\Purchase\EditForm;
use App\Livewire\Purchase\ProductCart;
use App\Models\User;
use App\Services\MonetaryEdit\MonetaryEditException;
use Gloudemans\Shoppingcart\Facades\Cart;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\People\Entities\Supplier;
use Modules\Product\Entities\Category;
use Modules\Product\Entities\Product;
use Modules\Product\Entities\ProductUnitConversion;
use Modules\Purchase\Entities\Purchase;
use Modules\Purchase\Entities\PurchaseDetail;
use Modules\Purchase\Entities\PurchasePayment;
use Modules\Purchase\Services\PurchaseLinePricingCalculator;
use Modules\Purchase\Services\PurchaseMonetaryEditService;
use Modules\Purchase\Services\PurchasePrintDocumentService;
use Modules\Setting\Entities\Setting;
use Modules\Setting\Entities\Tax;
use Modules\Setting\Entities\Unit;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PurchaseMonetaryEditSnapshotConsistencyTest extends TestCase
{
    use RefreshDatabase;

    private Setting $nonPkpSetting;
    private Setting $pkpSetting;
    private User $user;
    private Supplier $supplier;
    private Unit $pcsUnit;
    private Unit $boxUnit;
    private Product $product;
    private ProductUnitConversion $boxConversion;
    private Tax $tax11;

    protected function setUp(): void
    {
        parent::setUp();

        $this->nonPkpSetting = Setting::factory()->create(['is_pkp' => false]);
        $this->pkpSetting = Setting::factory()->create(['is_pkp' => true]);

        foreach (['purchases.update', 'purchases.view', 'purchases.approved.edit', 'purchases.received.monetary.edit', 'purchasePayments.global.access'] as $ability) {
            Permission::findOrCreate($ability, 'web');
        }

        $this->user = User::factory()->create();
        $this->user->givePermissionTo(['purchases.update', 'purchases.view', 'purchases.received.monetary.edit', 'purchasePayments.global.access']);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($this->user);
        session(['setting_id' => $this->nonPkpSetting->id]);

        $this->pcsUnit = Unit::create(['name' => 'PCS', 'short_name' => 'PCS', 'is_active' => true]);
        $this->boxUnit = Unit::create(['name' => 'BOX', 'short_name' => 'BOX', 'is_active' => true]);

        $this->supplier = Supplier::create([
            'supplier_name' => 'PT Pemasok',
            'supplier_phone' => '08123456',
            'supplier_email' => 'sup@pemasok.test',
            'city' => 'Jakarta',
            'country' => 'Indonesia',
            'address' => 'Jl. Raya',
            'setting_id' => $this->nonPkpSetting->id,
        ]);

        $category = Category::create([
            'category_code' => 'CAT-M1',
            'category_name' => 'Kategori',
            'created_by' => $this->user->id,
            'setting_id' => $this->nonPkpSetting->id,
        ]);

        $this->product = Product::create([
            'product_name' => 'Panel Listrik',
            'product_code' => 'PNL-M1',
            'product_quantity' => 50,
            'product_price' => 2500000,
            'product_cost' => 2435000,
            'product_unit' => 'PCS',
            'unit_id' => $this->pcsUnit->id,
            'base_unit_id' => $this->pcsUnit->id,
            'product_stock_alert' => 5,
            'category_id' => $category->id,
            'product_barcode_symbology' => 'CODE128',
            'setting_id' => $this->nonPkpSetting->id,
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

    private function makeReceivedPurchase(array $detailOverrides = [], array $headerOverrides = []): Purchase
    {
        $settingId = $headerOverrides['setting_id'] ?? $this->nonPkpSetting->id;
        $purchase = Purchase::create(array_merge([
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(14)->toDateString(),
            'reference' => 'PO-MON-' . fake()->unique()->numerify('####'),
            'status' => Purchase::STATUS_RECEIVED,
            'supplier_id' => $this->supplier->id,
            'supplier_name' => $this->supplier->supplier_name,
            'setting_id' => $settingId,
            'total_amount' => 7305000,
            'due_amount' => 7305000,
            'tax_percentage' => 0,
            'tax_amount' => 0,
            'discount_percentage' => 0,
            'discount_amount' => 0,
            'shipping_amount' => 0,
            'paid_amount' => 0,
            'payment_status' => Purchase::PAYMENT_STATUS_UNPAID,
            'payment_method' => 'Cash',
            'is_tax_included' => false,
        ], $headerOverrides));

        $rnId = DB::table('received_notes')->insertGetId([
            'po_id' => $purchase->id,
            'external_delivery_number' => 'DN-MON-' . fake()->unique()->numerify('####'),
            'date' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $detail = $purchase->purchaseDetails()->create(array_merge([
            'product_id' => $this->product->id,
            'product_name' => $this->product->product_name,
            'product_code' => $this->product->product_code,
            'quantity' => 3,
            'entered_quantity' => 3,
            'price' => 2435000,
            'unit_price' => 2435000,
            'entered_unit_price' => 2435000,
            'sub_total' => 7305000,
            'product_discount_amount' => 0,
            'entered_product_discount_amount' => 0,
            'product_discount_type' => 'fixed',
            'product_tax_amount' => 0,
            'pricing_source' => 'manual',
            'purchase_unit_id' => $this->pcsUnit->id,
            'conversion_factor' => 1.0,
            'unit_name' => 'PCS',
            'base_unit_name' => 'PCS',
        ], $detailOverrides));

        DB::table('received_note_details')->insert([
            'received_note_id' => $rnId,
            'po_detail_id' => $detail->id,
            'quantity_received' => $detail->quantity,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $purchase->fresh('purchaseDetails');
    }

    public function test_received_unit_price_and_row_total_edits_persist_complete_snapshots_and_hydrate_cleanly(): void
    {
        $purchase = $this->makeReceivedPurchase();
        $detailId = $purchase->purchaseDetails->first()->id;
        $receiptIds = DB::table('received_note_details')->pluck('id')->all();

        // 1. Unit price edit via real UI components: 2435000 -> 2185000
        $edit = Livewire::test(EditForm::class, ['purchaseId' => $purchase->id]);
        $cart = Livewire::test(ProductCart::class, [
            'cartInstance' => 'purchase',
            'data' => $purchase,
            'selectedSettingId' => $this->nonPkpSetting->id,
        ]);

        $rowId = Cart::instance('purchase')->content()->first()->rowId;
        $cart->set("unit_price.$rowId", '2.185.000')
            ->call('updatePrice', $rowId, $this->product->id);

        $edit->call('submit', null, null, (int) $cart->get('cartRevision'))
            ->assertHasNoErrors();

        $detail = PurchaseDetail::findOrFail($detailId);
        $this->assertSame(2185000.0, (float) $detail->entered_unit_price);
        $this->assertSame(2185000.0, (float) $detail->unit_price);
        $this->assertSame(2185000.0, (float) $detail->price);
        $this->assertSame(6555000.0, (float) $detail->sub_total);
        $this->assertSame(PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE, $detail->pricing_source);
        $this->assertSame(3.0, (float) $detail->quantity);
        $this->assertSame($receiptIds, DB::table('received_note_details')->pluck('id')->all());
        $this->assertSame(50, (int) $this->product->fresh()->product_quantity);
        $this->assertSame(2435000.0, (float) $this->product->fresh()->product_cost);

        // Print document reflects corrected entered price
        $printData = app(PurchasePrintDocumentService::class)->buildPresentationPayload(
            $purchase->fresh(['purchaseDetails', 'tenantSetting', 'supplier']),
            PurchasePrintDocumentService::VARIANT_PURCHASE
        );
        $this->assertSame(2185000.0, (float) $printData['details'][0]['entered_unit_price']);
        $this->assertSame(6555000.0, (float) $printData['details'][0]['sub_total']);

        // 2. Row total edit via real UI components: 6555000 -> 6000000 (price 2000000)
        $edit2 = Livewire::test(EditForm::class, ['purchaseId' => $purchase->id]);
        $cart2 = Livewire::test(ProductCart::class, [
            'cartInstance' => 'purchase',
            'data' => $purchase->fresh('purchaseDetails'),
            'selectedSettingId' => $this->nonPkpSetting->id,
        ]);
        $rowId2 = Cart::instance('purchase')->content()->first()->rowId;
        $this->assertSame(2185000.0, (float) Cart::instance('purchase')->content()->first()->price);

        $cart2->set("line_total.$rowId2", '6.000.000')
            ->call('updateLineTotal', $rowId2, $this->product->id);
        $edit2->call('submit', null, null, (int) $cart2->get('cartRevision'))
            ->assertHasNoErrors();

        $detail->refresh();
        $this->assertSame(2000000.0, (float) $detail->entered_unit_price);
        $this->assertSame(2000000.0, (float) $detail->unit_price);
        $this->assertSame(6000000.0, (float) $detail->sub_total);
        $this->assertSame(PurchaseLinePricingCalculator::INTENT_MANUAL_LINE_TOTAL, $detail->pricing_source);
    }

    public function test_discount_snapshot_follows_explicit_correction_including_to_zero(): void
    {
        $purchase = $this->makeReceivedPurchase([
            'quantity' => 2,
            'entered_quantity' => 2,
            'price' => 10000,
            'unit_price' => 10000,
            'entered_unit_price' => 10000,
            'product_discount_type' => 'fixed',
            'product_discount_amount' => 1000,
            'entered_product_discount_amount' => 1000,
            'sub_total' => 18000,
        ], ['total_amount' => 18000, 'due_amount' => 18000]);

        $detailId = $purchase->purchaseDetails->first()->id;

        $edit = Livewire::test(EditForm::class, ['purchaseId' => $purchase->id]);
        $cart = Livewire::test(ProductCart::class, [
            'cartInstance' => 'purchase',
            'data' => $purchase,
            'selectedSettingId' => $this->nonPkpSetting->id,
        ]);

        $rowId = Cart::instance('purchase')->content()->first()->rowId;
        $cart->set("item_discount.$rowId", 0)
            ->call('setProductDiscount', $rowId, $this->product->id);
        $edit->call('submit', null, null, (int) $cart->get('cartRevision'))
            ->assertHasNoErrors();

        $detail = PurchaseDetail::findOrFail($detailId);
        $this->assertSame(0.0, (float) $detail->entered_product_discount_amount);
        $this->assertSame(0.0, (float) $detail->product_discount_amount);
        $this->assertSame(20000.0, (float) $detail->sub_total);
    }

    public function test_received_pkp_inclusive_and_exclusive_tax_modes_use_persisted_tax_interpretation(): void
    {
        session(['setting_id' => $this->pkpSetting->id]);

        // 1. Tax-inclusive PKP: price 111, qty 1, 11% tax -> total 111, dpp 100, tax 11 (NOT double-taxed!)
        $inclusive = $this->makeReceivedPurchase([
            'quantity' => 1,
            'entered_quantity' => 1,
            'price' => 222,
            'unit_price' => 222,
            'entered_unit_price' => 222,
            'sub_total' => 222,
            'product_tax_amount' => 22,
            'tax_id' => $this->tax11->id,
        ], [
            'setting_id' => $this->pkpSetting->id,
            'is_tax_included' => true,
            'total_amount' => 222,
            'due_amount' => 222,
            'tax_amount' => 22,
        ]);

        $editInc = Livewire::test(EditForm::class, ['purchaseId' => $inclusive->id]);
        $cartInc = Livewire::test(ProductCart::class, [
            'cartInstance' => 'purchase',
            'data' => $inclusive,
            'selectedSettingId' => $this->pkpSetting->id,
        ]);
        $rowInc = Cart::instance('purchase')->content()->first()->rowId;
        $cartInc->set("unit_price.$rowInc", 111)
            ->call('updatePrice', $rowInc, $this->product->id);
        $editInc->call('submit', null, null, (int) $cartInc->get('cartRevision'))
            ->assertHasNoErrors();

        $incDetail = $inclusive->fresh('purchaseDetails')->purchaseDetails->first();
        $this->assertTrue((bool) $inclusive->fresh()->is_tax_included);
        $this->assertSame(111.0, (float) $incDetail->entered_unit_price);
        $this->assertSame(111.0, (float) $incDetail->sub_total);
        $this->assertSame(11.0, (float) $incDetail->product_tax_amount);

        // 2. Tax-exclusive PKP: price 100, qty 1, 11% tax -> total 111, tax 11
        $exclusive = $this->makeReceivedPurchase([
            'quantity' => 1,
            'entered_quantity' => 1,
            'price' => 200,
            'unit_price' => 200,
            'entered_unit_price' => 200,
            'sub_total' => 222,
            'product_tax_amount' => 22,
            'tax_id' => $this->tax11->id,
        ], [
            'setting_id' => $this->pkpSetting->id,
            'is_tax_included' => false,
            'total_amount' => 222,
            'due_amount' => 222,
            'tax_amount' => 22,
        ]);

        $editExc = Livewire::test(EditForm::class, ['purchaseId' => $exclusive->id]);
        $cartExc = Livewire::test(ProductCart::class, [
            'cartInstance' => 'purchase',
            'data' => $exclusive,
            'selectedSettingId' => $this->pkpSetting->id,
        ]);
        $rowExc = Cart::instance('purchase')->content()->first()->rowId;
        $cartExc->set("unit_price.$rowExc", 100)
            ->call('updatePrice', $rowExc, $this->product->id);
        $editExc->call('submit', null, null, (int) $cartExc->get('cartRevision'))
            ->assertHasNoErrors();

        $excDetail = $exclusive->fresh('purchaseDetails')->purchaseDetails->first();
        $this->assertFalse((bool) $exclusive->fresh()->is_tax_included);
        $this->assertSame(100.0, (float) $excDetail->entered_unit_price);
        $this->assertSame(111.0, (float) $excDetail->sub_total);
        $this->assertSame(11.0, (float) $excDetail->product_tax_amount);
    }

    public function test_payment_floor_rolls_back_all_monetary_fields_including_entered_snapshots_and_consignment_guard_allows_snapshot_sync(): void
    {
        $purchase = $this->makeReceivedPurchase([], [
            'source_type' => Purchase::SOURCE_CONSIGNMENT_BILLING,
            'paid_amount' => 7000000,
            'due_amount' => 305000,
            'payment_status' => Purchase::PAYMENT_STATUS_PARTIAL,
        ]);
        PurchasePayment::create([
            'purchase_id' => $purchase->id,
            'amount' => 7000000,
            'date' => now()->toDateString(),
            'reference' => 'PAY-FLOOR-1',
            'payment_method' => 'Cash',
        ]);

        $detail = $purchase->purchaseDetails->first();
        $service = app(PurchaseMonetaryEditService::class);

        // 1. Total 6555000 < paid 7000000 -> rejected atomically, nothing updated
        $cartLow = collect([
            (object) [
                'id' => $this->product->id,
                'name' => $this->product->product_name,
                'qty' => 3,
                'price' => 2185000,
                'options' => collect([
                    PurchaseMonetaryEditService::DETAIL_ID_OPTION => $detail->id,
                    'product_id' => $this->product->id,
                    'purchase_unit_id' => $this->pcsUnit->id,
                    'entered_unit_price' => 2185000,
                    'sub_total' => 6555000,
                    'pricing_source' => PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE,
                    'pricing_explicitly_edited' => true,
                ]),
            ],
        ]);

        try {
            $service->apply($purchase, $cartLow, ['global_discount' => 0, 'global_discount_type' => 'fixed', 'shipping' => 0]);
            $this->fail('Expected MonetaryEditException when total is below active payments.');
        } catch (MonetaryEditException $e) {
            $this->assertStringContainsString('pembayaran', $e->getMessage());
        }

        $detail->refresh();
        $this->assertSame(2435000.0, (float) $detail->entered_unit_price);
        $this->assertSame(2435000.0, (float) $detail->unit_price);
        $this->assertSame(7305000.0, (float) $detail->sub_total);
        $this->assertSame('manual', $detail->pricing_source);

        // 2. Valid consignment monetary edit above payment floor (2500000 * 3 = 7500000) succeeds
        $cartValid = collect([
            (object) [
                'id' => $this->product->id,
                'name' => $this->product->product_name,
                'qty' => 3,
                'price' => 2500000,
                'options' => collect([
                    PurchaseMonetaryEditService::DETAIL_ID_OPTION => $detail->id,
                    'product_id' => $this->product->id,
                    'purchase_unit_id' => $this->pcsUnit->id,
                    'entered_unit_price' => 2500000,
                    'sub_total' => 7500000,
                    'pricing_source' => PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE,
                    'pricing_explicitly_edited' => true,
                ]),
            ],
        ]);

        $service->apply($purchase, $cartValid, ['global_discount' => 0, 'global_discount_type' => 'fixed', 'shipping' => 0]);

        $detail->refresh();
        $this->assertSame(2500000.0, (float) $detail->entered_unit_price);
        $this->assertSame(2500000.0, (float) $detail->unit_price);
        $this->assertSame(7500000.0, (float) $detail->sub_total);
        $this->assertSame(PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE, $detail->pricing_source);
    }

    public function test_unchanged_historical_row_with_null_entered_snapshots_and_legacy_tax_is_not_rewritten_during_monetary_edit(): void
    {
        $purchase = $this->makeReceivedPurchase([
            'quantity' => 2,
            'entered_quantity' => 2,
            'price' => 10000,
            'unit_price' => 10000,
            'entered_unit_price' => null,
            'product_discount_amount' => 500,
            'entered_product_discount_amount' => null,
            'product_discount_type' => 'fixed',
            'product_tax_amount' => 1900,
            'tax_id' => $this->tax11->id,
            'sub_total' => 20900,
            'pricing_source' => 'manual',
        ], [
            'setting_id' => $this->nonPkpSetting->id,
            'is_tax_included' => false,
            'total_amount' => 20900,
            'due_amount' => 20900,
            'tax_amount' => 1900,
        ]);

        $detail = $purchase->purchaseDetails->first();

        // Mount actual EditForm + ProductCart UI components, change ONLY shipping, and save
        $edit = Livewire::test(EditForm::class, ['purchaseId' => $purchase->id]);
        $cart = Livewire::test(ProductCart::class, [
            'cartInstance' => 'purchase',
            'data' => $purchase,
            'selectedSettingId' => $this->nonPkpSetting->id,
        ]);

        // Hydrated non-PKP historical row must NOT be flagged for recalculation or stripped on mount
        $hydratedItem = Cart::instance('purchase')->content()->first();
        $this->assertFalse((bool) $hydratedItem->options->get(\App\Support\RowTotalRoundingCalculator::RECALC_FLAG));
        $this->assertSame(20900.0, (float) $hydratedItem->options->sub_total);
        $this->assertSame(1900.0, (float) $hydratedItem->options->product_tax_amount);

        $edit->set('shipping', 1000)
            ->call('submit', null, null, (int) $cart->get('cartRevision'))
            ->assertHasNoErrors();

        $detail->refresh();
        $purchase->refresh();
        // Null historical snapshots and stored detail total/tax must NOT be rewritten
        $this->assertNull($detail->entered_unit_price);
        $this->assertNull($detail->entered_product_discount_amount);
        $this->assertSame(20900.0, (float) $detail->sub_total);
        $this->assertSame(1900.0, (float) $detail->product_tax_amount);
        $this->assertSame($this->tax11->id, (int) $detail->tax_id);
        // Header tax_amount and total_amount remain consistent with the preserved detail
        $this->assertSame(1900.0, (float) $purchase->tax_amount);
        $this->assertSame(21900.0, (float) $purchase->total_amount);
    }
}
