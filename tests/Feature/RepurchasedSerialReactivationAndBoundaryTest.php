<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\SalesReturn\SerialRegistration\RegisteredOccurrences;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Currency\Entities\Currency;
use Modules\Pos\Entities\PosReturn;
use Modules\Pos\Entities\PosReturnLine;
use Modules\Pos\Services\PosReturnSerialReplacementChainResolver;
use Modules\Product\Entities\Category;
use Modules\Product\Entities\Product;
use Modules\Product\Entities\ProductSerialNumber;
use Modules\Product\Entities\SerialNumberHistory;
use Modules\Product\Exceptions\SerialReactivationBlockedException;
use Modules\Product\Services\SerialAcquisitionBoundaryService;
use Modules\Product\Services\SerialReactivationService;
use Modules\Purchase\Entities\Purchase;
use Modules\Purchase\Entities\PurchaseDetail;
use Modules\Purchase\Entities\ReceivedNote;
use Modules\Purchase\Entities\ReceivedNoteDetail;
use Modules\Sale\Entities\DispatchDetail;
use Modules\SalesReturn\Entities\ReturnSerialRegistration;
use Modules\SalesReturn\Entities\SaleReturn;
use Modules\SalesReturn\Entities\SaleReturnDetail;
use Modules\Setting\Entities\Location;
use Modules\Setting\Entities\Setting;
use Modules\Setting\Entities\Unit;
use Tests\TestCase;

class RepurchasedSerialReactivationAndBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private Setting $setting;
    private Location $location;
    private Product $product;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('PRAGMA foreign_keys = OFF');

        Currency::create([
            'id' => 1,
            'currency_name' => 'Rupiah',
            'code' => 'IDR',
            'symbol' => 'Rp',
            'thousand_separator' => '.',
            'decimal_separator' => ',',
            'exchange_rate' => 1,
        ]);

        $this->setting = Setting::create([
            'id' => 1,
            'company_name' => 'Test Biz',
            'company_email' => 'biz@test.com',
            'company_phone' => '08123',
            'notification_email' => 'notify@test.com',
            'default_currency_id' => 1,
            'default_currency_position' => 'prefix',
            'footer_text' => 'Footer',
            'company_address' => 'Address',
        ]);

        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        Category::create([
            'id' => 1,
            'category_code' => 'CAT1',
            'category_name' => 'Cat 1',
            'setting_id' => $this->setting->id,
            'created_by' => $this->user->id,
        ]);

        Unit::create([
            'id' => 1,
            'operator' => '*',
            'operation_value' => 1,
            'short_name' => 'pc',
            'name' => 'Piece',
            'setting_id' => $this->setting->id,
        ]);

        $this->location = Location::create([
            'id' => 1,
            'name' => 'Main Warehouse',
            'setting_id' => $this->setting->id,
        ]);

        \Modules\People\Entities\Supplier::create([
            'id' => 1,
            'setting_id' => $this->setting->id,
            'supplier_name' => 'Supplier A',
            'supplier_email' => 'sup@example.com',
            'supplier_phone' => '08123',
            'city' => 'Jakarta',
            'country' => 'Indonesia',
            'address' => 'Address',
        ]);

        \Modules\People\Entities\Customer::create([
            'id' => 1,
            'setting_id' => $this->setting->id,
            'customer_name' => 'Cust',
            'customer_email' => 'cust@example.com',
            'customer_phone' => '08123',
            'city' => 'Jakarta',
            'country' => 'Indonesia',
            'address' => 'Address',
        ]);

        \Modules\Sale\Entities\Sale::create([
            'id' => 1,
            'date' => now(),
            'reference' => 'SL-001',
            'customer_id' => 1,
            'customer_name' => 'Cust',
            'setting_id' => $this->setting->id,
            'tax_percentage' => 0,
            'tax_amount' => 0,
            'discount_percentage' => 0,
            'discount_amount' => 0,
            'shipping_amount' => 0,
            'total_amount' => 1000,
            'paid_amount' => 0,
            'due_amount' => 1000,
            'status' => 'Completed',
            'payment_status' => 'Unpaid',
            'payment_method' => 'Cash',
        ]);

        $this->product = Product::create([
            'product_name' => 'Tracked Item',
            'product_code' => 'TRK-001',
            'product_unit' => 'pc',
            'product_cost' => 1000,
            'product_price' => 2000,
            'product_quantity' => 1,
            'setting_id' => $this->setting->id,
            'category_id' => 1,
            'unit_id' => 1,
            'stock_managed' => 1,
            'serial_number_required' => 1,
        ]);
    }

    public function test_reactivation_clears_obsolete_dispatch_link(): void
    {
        $serial = ProductSerialNumber::create([
            'product_id' => $this->product->id,
            'location_id' => $this->location->id,
            'serial_number' => 'SN-CLEAR-001',
            'status' => ProductSerialNumber::STATUS_SOLD,
            'dispatch_detail_id' => 999,
        ]);

        DB::transaction(function () use ($serial) {
            $locked = ProductSerialNumber::whereKey($serial->id)->lockForUpdate()->firstOrFail();
            app(SerialReactivationService::class)->reactivate($locked, [
                'location_id' => $this->location->id,
                'tax_id' => null,
            ]);
        });

        $serial->refresh();
        $this->assertEquals(ProductSerialNumber::STATUS_ACTIVE, $serial->status);
        $this->assertNull($serial->dispatch_detail_id);
        $this->assertFalse($serial->is_in_return_process);
    }

    public function test_reactivation_rejects_unresolved_standard_and_pos_claims_and_custody(): void
    {
        $serial = ProductSerialNumber::create([
            'product_id' => $this->product->id,
            'location_id' => $this->location->id,
            'serial_number' => 'SN-BLOCKED-001',
            'status' => ProductSerialNumber::STATUS_SOLD,
            'dispatch_detail_id' => 500,
        ]);

        // Unresolved Standard Sales Return claim
        $saleReturn = SaleReturn::create([
            'date' => now(),
            'reference' => 'SR-UNRESOLVED-001',
            'sale_id' => 1,
            'customer_id' => 1,
            'customer_name' => 'Cust',
            'setting_id' => $this->setting->id,
            'location_id' => $this->location->id,
            'total_amount' => 1000,
            'paid_amount' => 0,
            'due_amount' => 1000,
            'status' => SaleReturn::STATUS_AWAITING_RECEIVING,
            'approval_status' => 'approved',
            'payment_status' => 'Unpaid',
            'payment_method' => 'Cash',
        ]);

        SaleReturnDetail::create([
            'sale_return_id' => $saleReturn->id,
            'product_id' => $this->product->id,
            'product_name' => $this->product->product_name,
            'product_code' => $this->product->product_code,
            'quantity' => 1,
            'price' => 1000,
            'unit_price' => 1000,
            'sub_total' => 1000,
            'product_discount_amount' => 0,
            'product_tax_amount' => 0,
            'serial_number_ids' => [$serial->id],
        ]);

        try {
            DB::transaction(function () use ($serial) {
                $locked = ProductSerialNumber::whereKey($serial->id)->lockForUpdate()->firstOrFail();
                app(SerialReactivationService::class)->reactivate($locked, ['location_id' => $this->location->id]);
            });
            $this->fail('Expected SerialReactivationBlockedException for unresolved standard return.');
        } catch (SerialReactivationBlockedException $e) {
            $this->assertSame('standard_sale_return_claim', $e->blockerType);
            $this->assertSame('SR-UNRESOLVED-001', $e->documentReference);
            $this->assertStringContainsString('SR-UNRESOLVED-001', $e->getMessage());
        }

        // State preserved on failure
        $serial->refresh();
        $this->assertEquals(ProductSerialNumber::STATUS_SOLD, $serial->status);
        $this->assertEquals(500, $serial->dispatch_detail_id);

        // Mark standard return completed -> no longer blocks
        $saleReturn->update(['status' => SaleReturn::STATUS_COMPLETED]);

        // Add unresolved POS return claim
        $posReturn = PosReturn::create([
            'reference' => 'POSR-UNRESOLVED-001',
            'setting_id' => $this->setting->id,
            'pos_transaction_id' => 1,
            'pos_checkout_id' => 1,
            'transaction_code' => 'TRX-1',
            'receipt_number' => 'RCP-1',
            'return_option' => PosReturn::OPTION_CASH_RETURN,
            'status' => PosReturn::STATUS_AWAITING_RECEIVING,
            'approval_status' => PosReturn::APPROVAL_STATUS_APPROVED,
            'is_reversed' => false,
            'source_snapshot' => [],
            'source_snapshot_hash' => 'hash-1',
            'total_amount' => 1000,
        ]);

        PosReturnLine::create([
            'pos_return_id' => $posReturn->id,
            'pos_checkout_sale_id' => 1,
            'sale_id' => 1,
            'sale_detail_id' => 1,
            'source_setting_id' => $this->setting->id,
            'source_location_id' => $this->location->id,
            'product_id' => $this->product->id,
            'product_name' => $this->product->product_name,
            'product_code' => $this->product->product_code,
            'quantity' => 1,
            'unit_price' => 1000,
            'line_total' => 1000,
            'stock_behavior' => PosReturnLine::STOCK_BEHAVIOR_MANAGED,
            'resolution' => PosReturnLine::RESOLUTION_CASH_RETURN,
            'returned_serial_id' => $serial->id,
            'serial_number_ids' => [$serial->id],
        ]);

        try {
            DB::transaction(function () use ($serial) {
                $locked = ProductSerialNumber::whereKey($serial->id)->lockForUpdate()->firstOrFail();
                app(SerialReactivationService::class)->reactivate($locked, ['location_id' => $this->location->id]);
            });
            $this->fail('Expected SerialReactivationBlockedException for unresolved POS return.');
        } catch (SerialReactivationBlockedException $e) {
            $this->assertSame('pos_return_claim', $e->blockerType);
            $this->assertSame('POSR-UNRESOLVED-001', $e->documentReference);
        }
    }

    public function test_acquisition_boundary_blocks_old_sale_after_repurchase_but_allows_new_sale(): void
    {
        $serial = ProductSerialNumber::create([
            'product_id' => $this->product->id,
            'location_id' => $this->location->id,
            'serial_number' => 'SN-BOUNDARY-001',
            'status' => ProductSerialNumber::STATUS_SOLD,
            'dispatch_detail_id' => 101,
        ]);

        // Old sale dispatch #101
        SerialNumberHistory::create([
            'product_serial_number_id' => $serial->id,
            'event_type' => SerialNumberHistory::EVENT_SOLD,
            'location_id' => $this->location->id,
            'reference_type' => DispatchDetail::class,
            'reference_id' => 101,
            'user_id' => $this->user->id,
        ]);

        // Later approved purchase receiving
        $purchase = Purchase::create([
            'date' => now(),
            'due_date' => now()->addDays(7),
            'reference' => 'PO-BND-001',
            'supplier_id' => 1,
            'supplier_name' => 'Sup',
            'status' => Purchase::STATUS_APPROVED,
            'payment_status' => 'Unpaid',
            'payment_method' => 'Cash',
            'total_amount' => 1000,
            'paid_amount' => 0,
            'due_amount' => 1000,
            'setting_id' => $this->setting->id,
        ]);

        $poDetail = PurchaseDetail::create([
            'purchase_id' => $purchase->id,
            'product_id' => $this->product->id,
            'product_name' => $this->product->product_name,
            'product_code' => $this->product->product_code,
            'quantity' => 1,
            'price' => 1000,
            'unit_price' => 1000,
            'sub_total' => 1000,
            'product_discount_amount' => 0,
            'product_tax_amount' => 0,
        ]);

        $rn = ReceivedNote::create([
            'po_id' => $purchase->id,
            'setting_id' => $this->setting->id,
            'location_id' => $this->location->id,
            'status' => ReceivedNote::STATUS_APPROVED,
            'date' => now(),
        ]);

        $rnd = ReceivedNoteDetail::create([
            'received_note_id' => $rn->id,
            'po_detail_id' => $poDetail->id,
            'product_id' => $this->product->id,
            'quantity_received' => 1,
        ]);

        SerialNumberHistory::create([
            'product_serial_number_id' => $serial->id,
            'event_type' => SerialNumberHistory::EVENT_RECEIVED,
            'location_id' => $this->location->id,
            'reference_type' => ReceivedNoteDetail::class,
            'reference_id' => $rnd->id,
            'user_id' => $this->user->id,
        ]);

        // Resold on new dispatch #202
        SerialNumberHistory::create([
            'product_serial_number_id' => $serial->id,
            'event_type' => SerialNumberHistory::EVENT_SOLD,
            'location_id' => $this->location->id,
            'reference_type' => DispatchDetail::class,
            'reference_id' => 202,
            'user_id' => $this->user->id,
        ]);

        $boundary = app(SerialAcquisitionBoundaryService::class);
        $this->assertFalse($boundary->isDispatchDetailCurrentForSerial($serial->id, 101));
        $this->assertTrue($boundary->isDispatchDetailCurrentForSerial($serial->id, 202));
    }

    public function test_newer_legacy_pivot_is_not_masked_by_older_history(): void
    {
        $serial = ProductSerialNumber::create([
            'product_id' => $this->product->id,
            'location_id' => $this->location->id,
            'serial_number' => 'SN-PIVOT-NEWER',
            'status' => ProductSerialNumber::STATUS_ACTIVE,
        ]);

        $po = Purchase::create([
            'date' => now()->subDays(10),
            'due_date' => now(),
            'reference' => 'PO-MASK-1',
            'supplier_id' => 1,
            'supplier_name' => 'Sup',
            'status' => Purchase::STATUS_APPROVED,
            'payment_status' => 'Unpaid',
            'payment_method' => 'Cash',
            'total_amount' => 1000,
            'paid_amount' => 0,
            'due_amount' => 1000,
            'setting_id' => $this->setting->id,
        ]);
        $pd = PurchaseDetail::create([
            'purchase_id' => $po->id,
            'product_id' => $this->product->id,
            'product_name' => $this->product->product_name,
            'product_code' => $this->product->product_code,
            'quantity' => 1,
            'price' => 1000,
            'unit_price' => 1000,
            'sub_total' => 1000,
            'product_discount_amount' => 0,
            'product_tax_amount' => 0,
        ]);
        $rnOld = ReceivedNote::create([
            'po_id' => $po->id,
            'setting_id' => $this->setting->id,
            'location_id' => $this->location->id,
            'status' => ReceivedNote::STATUS_APPROVED,
            'date' => now()->subDays(10),
        ]);
        $rndOld = ReceivedNoteDetail::create([
            'received_note_id' => $rnOld->id,
            'po_detail_id' => $pd->id,
            'product_id' => $this->product->id,
            'quantity_received' => 1,
        ]);

        // Older history-backed receipt (T-10d)
        DB::table('serial_number_histories')->insert([
            'product_serial_number_id' => $serial->id,
            'event_type' => SerialNumberHistory::EVENT_RECEIVED,
            'location_id' => $this->location->id,
            'reference_type' => ReceivedNoteDetail::class,
            'reference_id' => $rndOld->id,
            'user_id' => $this->user->id,
            'created_at' => now()->subDays(10),
        ]);

        // Newer legacy pivot receipt without history (T-1d)
        $rnNew = ReceivedNote::create([
            'po_id' => $po->id,
            'setting_id' => $this->setting->id,
            'location_id' => $this->location->id,
            'status' => ReceivedNote::STATUS_APPROVED,
            'date' => now()->subDay(),
        ]);
        $rndNew = ReceivedNoteDetail::create([
            'received_note_id' => $rnNew->id,
            'po_detail_id' => $pd->id,
            'product_id' => $this->product->id,
            'quantity_received' => 1,
        ]);
        DB::table('received_note_detail_serial_numbers')->insert([
            'received_note_detail_id' => $rndNew->id,
            'product_serial_number_id' => $serial->id,
            'source_history_id' => null,
            'linked_at' => now()->subDay(),
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);

        $boundary = app(SerialAcquisitionBoundaryService::class)->latestAcquisitionBoundary($serial->id);
        $this->assertNotNull($boundary);
        $this->assertSame($rndNew->id, $boundary['source_id']);
    }

    public function test_replacement_serial_acquired_after_original_sale_remains_returnable(): void
    {
        // Original sale dispatch #301 at T-10d
        $rootSerial = ProductSerialNumber::create([
            'product_id' => $this->product->id,
            'location_id' => $this->location->id,
            'serial_number' => 'SN-ROOT-001',
            'status' => ProductSerialNumber::STATUS_RETURNED,
        ]);

        $saleReturn = SaleReturn::create([
            'date' => now()->subDays(2),
            'reference' => 'SR-REPL-001',
            'sale_id' => 1,
            'customer_id' => 1,
            'customer_name' => 'Cust',
            'setting_id' => $this->setting->id,
            'location_id' => $this->location->id,
            'total_amount' => 1000,
            'paid_amount' => 0,
            'due_amount' => 1000,
            'status' => SaleReturn::STATUS_COMPLETED,
            'approval_status' => 'approved',
            'payment_status' => 'Paid',
            'payment_method' => 'Cash',
        ]);
        $srDetail = SaleReturnDetail::create([
            'sale_return_id' => $saleReturn->id,
            'dispatch_detail_id' => 301,
            'product_id' => $this->product->id,
            'product_name' => $this->product->product_name,
            'product_code' => $this->product->product_code,
            'quantity' => 1,
            'price' => 1000,
            'unit_price' => 1000,
            'sub_total' => 1000,
            'product_discount_amount' => 0,
            'product_tax_amount' => 0,
            'serial_number_ids' => [$rootSerial->id],
        ]);
        ReturnSerialRegistration::create([
            'claim_uuid' => 'uuid-root-1',
            'workflow' => 'standard',
            'sale_return_id' => $saleReturn->id,
            'sale_return_detail_id' => $srDetail->id,
            'product_id' => $this->product->id,
            'source_key' => 'dd:301',
            'source_classification' => 'legacy_unserialized',
            'source_basis' => 'legacy_unserialized',
            'source_fingerprint' => 'fp-301',
            'unit_attribution_key' => 'u-301-1',
            'proposed_serial' => 'SN-ROOT-001',
            'registered_serial_id' => $rootSerial->id,
        ]);

        // Replacement serial acquired at T-5d (AFTER original sale T-10d)
        $replacement = ProductSerialNumber::create([
            'product_id' => $this->product->id,
            'location_id' => $this->location->id,
            'serial_number' => 'SN-REPL-001',
            'status' => ProductSerialNumber::STATUS_SOLD,
        ]);

        $po = Purchase::create([
            'date' => now()->subDays(5),
            'due_date' => now(),
            'reference' => 'PO-REPL-ACQ',
            'supplier_id' => 1,
            'supplier_name' => 'Sup',
            'status' => Purchase::STATUS_APPROVED,
            'payment_status' => 'Paid',
            'payment_method' => 'Cash',
            'total_amount' => 1000,
            'paid_amount' => 1000,
            'due_amount' => 0,
            'setting_id' => $this->setting->id,
        ]);
        $pd = PurchaseDetail::create([
            'purchase_id' => $po->id,
            'product_id' => $this->product->id,
            'product_name' => $this->product->product_name,
            'product_code' => $this->product->product_code,
            'quantity' => 1,
            'price' => 1000,
            'unit_price' => 1000,
            'sub_total' => 1000,
            'product_discount_amount' => 0,
            'product_tax_amount' => 0,
        ]);
        $rn = ReceivedNote::create([
            'po_id' => $po->id,
            'setting_id' => $this->setting->id,
            'location_id' => $this->location->id,
            'status' => ReceivedNote::STATUS_APPROVED,
            'date' => now()->subDays(5),
        ]);
        $rnd = ReceivedNoteDetail::create([
            'received_note_id' => $rn->id,
            'po_detail_id' => $pd->id,
            'product_id' => $this->product->id,
            'quantity_received' => 1,
        ]);

        // Replacement acquired at T-5d
        SerialNumberHistory::create([
            'product_serial_number_id' => $replacement->id,
            'event_type' => SerialNumberHistory::EVENT_RECEIVED,
            'location_id' => $this->location->id,
            'reference_type' => ReceivedNoteDetail::class,
            'reference_id' => $rnd->id,
            'user_id' => $this->user->id,
        ]);

        // Replacement delivered to customer at T-1d (AFTER replacement acquisition)
        $settlement = \Modules\SalesReturn\Entities\SaleReturnItemSettlement::create([
            'sale_return_id' => $saleReturn->id,
            'sale_return_detail_id' => $srDetail->id,
            'product_serial_number_id' => $rootSerial->id,
            'dispatch_serial_number_id' => $replacement->id,
            'dispatch_kind' => 'REPLACEMENT',
            'status' => \Modules\SalesReturn\Entities\SaleReturnItemSettlement::STATUS_DISPATCHED,
            'method' => 'REPLACEMENT',
        ]);
        SerialNumberHistory::create([
            'product_serial_number_id' => $replacement->id,
            'event_type' => SerialNumberHistory::EVENT_SOLD,
            'location_id' => $this->location->id,
            'reference_type' => \Modules\SalesReturn\Entities\SaleReturnItemSettlement::class,
            'reference_id' => $settlement->id,
            'user_id' => $this->user->id,
        ]);

        // Must remain returnable against original source dispatch #301
        $this->assertSame(301, RegisteredOccurrences::sourceDispatchDetailId($replacement->id));

        // Now repurchase the replacement serial and resell it on an unrelated sale:
        // the unrelated later EVENT_SOLD must NOT make the old replacement handoff pass!
        SerialNumberHistory::create([
            'product_serial_number_id' => $replacement->id,
            'event_type' => SerialNumberHistory::EVENT_RECEIVED,
            'location_id' => $this->location->id,
            'reference_type' => ReceivedNoteDetail::class,
            'reference_id' => $rnd->id,
            'user_id' => $this->user->id,
        ]);
        SerialNumberHistory::create([
            'product_serial_number_id' => $replacement->id,
            'event_type' => SerialNumberHistory::EVENT_SOLD,
            'location_id' => $this->location->id,
            'reference_type' => DispatchDetail::class,
            'reference_id' => 9999,
            'user_id' => $this->user->id,
        ]);

        $this->assertNull(RegisteredOccurrences::sourceDispatchDetailId($replacement->id));
    }
}
