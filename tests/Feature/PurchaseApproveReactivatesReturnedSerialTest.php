<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use Modules\Product\Entities\Product;
use Modules\Product\Entities\ProductSerialNumber;
use Modules\Purchase\Entities\Purchase;
use Modules\Purchase\Entities\PurchaseDetail;
use Modules\Purchase\Entities\ReceivedNote;
use Modules\Purchase\Entities\ReceivedNoteDetail;
use Modules\Product\Entities\SerialNumberHistory;
use Modules\Setting\Entities\Setting;
use Modules\Currency\Entities\Currency;
use Modules\Product\Entities\Category;
use Modules\Setting\Entities\Unit;
use Tests\TestCase;

class PurchaseApproveReactivatesReturnedSerialTest extends TestCase
{
    use RefreshDatabase;
    use WithFaker;

    protected $setting;
    protected $unit;
    protected $category;
    protected $location;
    protected $user;

    protected function setUp(): void
    {
        parent::setUp();
        
        $this->withoutMiddleware(\App\Http\Middleware\CheckUserRoleForSetting::class);

        // Create dependencies manually
        $currency = Currency::create([
            'currency_name' => 'Rupiah',
            'code' => 'IDR',
            'symbol' => 'Rp',
            'thousand_separator' => '.',
            'decimal_separator' => ',',
            'exchange_rate' => 1,
        ]);

        $this->user = \App\Models\User::factory()->create();
        $this->actingAs($this->user);

        $this->setting = Setting::create([
            'company_name' => 'Test Company',
            'company_email' => 'company@example.com',
            'company_phone' => '0800000000',
            'site_logo' => null,
            'default_currency_id' => $currency->id,
            'default_currency_position' => 'left',
            'notification_email' => 'notify@example.com',
            'footer_text' => 'Footer',
            'company_address' => 'Street 1',
        ]);

        $this->unit = Unit::create([
            'name' => 'PCS',
            'short_name' => 'PCS',
            'operator' => '*',
            'operation_value' => 1,
        ]);

        $this->category = Category::create([
            'created_by' => $this->user->id,
            'category_code' => 'CAT-01',
            'category_name' => 'Category',
            'setting_id' => $this->setting->id,
        ]);

        $this->location = \Modules\Setting\Entities\Location::create([
            'setting_id' => $this->setting->id,
            'name' => 'Test Location',
        ]);
        
        // Set session for controller usage
        session(['setting_id' => $this->setting->id]);
        
        // Mock permissions - explicitly allow
        \Illuminate\Support\Facades\Gate::define('purchases.receive.approval', fn() => true);
    }

    private function createProduct()
    {
        return Product::create([
            'setting_id' => $this->setting->id,
            'category_id' => $this->category->id,
            'product_name' => 'Sample Product ' . uniqid(),
            'product_code' => 'PRD-' . uniqid(),
            'product_barcode_symbology' => null,
            'product_quantity' => 0,
            'product_cost' => 500,
            'product_price' => 1000,
            'product_unit' => 'PCS',
            'product_stock_alert' => 5,
            'product_order_tax' => 0,
            'product_tax_type' => 0,
            'stock_managed' => true,
            'unit_id' => $this->unit->id,
            'base_unit_id' => $this->unit->id,
            'sale_price' => 1000,
            'tier_1_price' => 1000,
            'tier_2_price' => 1000,
            'serial_number_required' => 1,
        ]);
    }

    /** @test */
    public function it_reactivates_existing_returned_serial_row_instead_of_duplicating()
    {
        // 1. Given a product with a serial number 'SN-123' that is 'RETURNED'
        $product = $this->createProduct();
        $serialNumber = 'SN-123';
        
        $returnedSerial = ProductSerialNumber::create([
            'product_id' => $product->id,
            'serial_number' => $serialNumber,
            'status' => ProductSerialNumber::STATUS_RETURNED,
            'is_in_return_process' => false,
            'location_id' => $this->location->id,
            'purchase_return_id' => 999, // Should be cleared
        ]);

        // 2. Create a new Purchase and Receiving for the same product and serial
        $purchase = Purchase::create([
            'date' => now(),
            'due_date' => now(),
            'supplier_id' => \Modules\People\Entities\Supplier::create([
                'supplier_name' => 'Sup', 
                'supplier_phone' => '000', 
                'city' => 'C', 
                'address' => 'A', 
                'supplier_email' => 'sup@test.com', // Added
                'country' => 'Indonesia', // Added
                'setting_id' => $this->setting->id
            ])->id,
            'supplier_purchase_number' => 'SUP-002',
            'tax_ref_no' => 'TAX-002',
            'total_amount' => 1000,
            'due_amount' => 1000,
            'status' => Purchase::STATUS_APPROVED,
            'payment_status' => 'Unpaid',
            'setting_id' => $this->setting->id,
            'paid_amount' => 0,
            'is_tax_included' => false,
            'payment_method' => '',
            // 'reference' => 'PO-002', // Helper might auto-generate or we can set it
        ]); // helper boot might set ref if omitted, but let's see. Purchase model usually handles it.

        $purchaseDetail = PurchaseDetail::create([
            'purchase_id' => $purchase->id,
            'product_id' => $product->id,
            'product_name' => $product->product_name,
            'product_code' => $product->product_code,
            'quantity' => 1,
            'price' => 1000,
            'unit_price' => 1000,
            'sub_total' => 1000,
            'product_discount_amount' => 0,
            'product_discount_type' => 'fixed',
            'product_tax_amount' => 0,
            'tax_id' => null
        ]);

        $receivedNote = ReceivedNote::create([
            'date' => now(),
            'status' => ReceivedNote::STATUS_PENDING,
            'po_id' => $purchase->id,
            'location_id' => $this->location->id,
        ]);

        ReceivedNoteDetail::create([
            'received_note_id' => $receivedNote->id,
            'quantity_received' => 1,
            'po_detail_id' => $purchaseDetail->id,
            'pending_serial_numbers' => [$serialNumber],
        ]);

        // 3. Approve the receiving
        // Bypass permission check by mocking? Or just assume actingAs(user) has all access?
        // Let's assume standard flow works. If permission fails, we'll see 403.
        // We need to bypass Gate::denies('purchases.receive.approval')
        // We can use partial mock or just grant permission if using Spatie permissions, but here it seems simple Gates.
        // Let's rely on standard actingAs user. If it fails, we'll strip middleware or mock gate.

        $response = $this->post(route('receivings.approve', $receivedNote->id));

        // 4. Assert Success
        if ($response->status() === 403) {
           $this->fail('Permission denied on approval. Check Gate configuration.');
        }
        
        $response->assertRedirect();
        
        // 5. Assert Database State
        // Should still be only ONE row for this serial
        $this->assertDatabaseCount('product_serial_numbers', 1);
        
        $updatedSerial = $returnedSerial->fresh();
        
        // Status should be ACTIVE
        $this->assertEquals(ProductSerialNumber::STATUS_ACTIVE, $updatedSerial->status);
        
        // Return markers should be cleared
        $this->assertNull($updatedSerial->purchase_return_id);
        $this->assertFalse($updatedSerial->is_in_return_process);
        
        // Should track new Location (if changed) - we kept it same, but logic updates strict overwrite
        $this->assertEquals($this->location->id, $updatedSerial->location_id);
    }

    /** @test */
    public function it_records_history_on_reactivation()
    {
        // 1. Setup returned serial
        $product = $this->createProduct();
        $serialNumber = 'SN-HIST-1';
        $returnedSerial = ProductSerialNumber::create([
            'product_id' => $product->id,
            'serial_number' => $serialNumber,
            'status' => ProductSerialNumber::STATUS_RETURNED,
            'location_id' => $this->location->id,
        ]);

        // 2. Setup Purchase/Receiving
        $purchase = Purchase::create([
            'date' => now(),
            'due_date' => now(),
            'supplier_id' => \Modules\People\Entities\Supplier::create([
                'supplier_name' => 'Sup2', 
                'supplier_phone' => '001', 
                'city' => 'C', 
                'address' => 'A', 
                'supplier_email' => 'sup2@test.com',
                'country' => 'Indonesia', // Added
                'setting_id' => $this->setting->id
            ])->id,
            'supplier_purchase_number' => 'SUP-003',
            'tax_ref_no' => 'TAX-003',
            'total_amount' => 100,
            'due_amount' => 100,
            'status' => Purchase::STATUS_APPROVED,
            'payment_status' => 'Unpaid',
            'setting_id' => $this->setting->id,
            'paid_amount' => 0,
            'is_tax_included' => false,
            'payment_method' => '',
            // 'reference' => 'PO-H', 
        ]);
        
        $purchaseDetail = PurchaseDetail::create([
            'purchase_id' => $purchase->id, 
            'product_id' => $product->id, 
            'quantity' => 1, 
            'price' => 100, 
            'unit_price' => 100, 
            'sub_total' => 100, 
            'product_name' => $product->product_name, 
            'product_code' => $product->product_code,
            'product_discount_amount' => 0,
            'product_discount_type' => 'fixed',
            'product_tax_amount' => 0,
            'tax_id' => null
        ]);
        
        $receivedNote = ReceivedNote::create(['po_id' => $purchase->id, 'status' => ReceivedNote::STATUS_PENDING, 'location_id' => $this->location->id, 'date' => now()]);
        ReceivedNoteDetail::create(['received_note_id' => $receivedNote->id, 'po_detail_id' => $purchaseDetail->id, 'quantity_received' => 1, 'pending_serial_numbers' => [$serialNumber]]);

        // 3. Approve
        $this->post(route('receivings.approve', $receivedNote->id));

        // 4. Assert History
        // We expect a new history entry for EVENT_RECEIVED on this ID
        $this->assertDatabaseHas('serial_number_histories', [
            'product_serial_number_id' => $returnedSerial->id,
            'event_type' => SerialNumberHistory::EVENT_RECEIVED,
            // 'reference_type' => ReceivedNoteDetail::class // checking type usually reliably
        ]);
        
        // Count history - assuming we started with 0 or 1.
        // The service adds one.
        $this->assertEquals(1, SerialNumberHistory::where('product_serial_number_id', $returnedSerial->id)->where('event_type', SerialNumberHistory::EVENT_RECEIVED)->count());
    }

    /** @test */
    public function it_throws_exception_on_conflict_with_active_serial()
    {
        // 1. Setup ACTIVE serial
        $product = $this->createProduct();
        $serialNumber = 'SN-ACTIVE-1';
        $activeSerial = ProductSerialNumber::create([
            'product_id' => $product->id,
            'serial_number' => $serialNumber,
            'status' => ProductSerialNumber::STATUS_ACTIVE,
            'location_id' => $this->location->id,
        ]);

        // 2. Setup Purchase/Receiving
        $purchase = Purchase::create([
            'date' => now(), 'due_date' => now(),
            'supplier_id' => \Modules\People\Entities\Supplier::create(['supplier_name' => 'Sup3', 'supplier_phone' => '002', 'city' => 'C', 'address' => 'A', 'supplier_email' => 'sup3@test.com', 'country' => 'ID', 'setting_id' => $this->setting->id])->id,
            'reference' => 'PO-C', 'total_amount' => 100, 'due_amount' => 100, 'paid_amount' => 0, 'setting_id' => $this->setting->id, 'supplier_purchase_number' => 'S3', 'tax_ref_no' => 'T3',
            'status' => Purchase::STATUS_APPROVED,
            'payment_status' => 'Unpaid',
            'payment_method' => '',
            'is_tax_included' => false,
        ]);
        $purchaseDetail = PurchaseDetail::create(['purchase_id' => $purchase->id, 'product_id' => $product->id, 'quantity' => 1, 'price' => 100, 'unit_price' => 100, 'sub_total' => 100, 'product_name' => $product->product_name, 'product_code' => $product->product_code, 'product_discount_amount' => 0, 'product_discount_type' => 'fixed', 'product_tax_amount' => 0]);
        $receivedNote = ReceivedNote::create(['po_id' => $purchase->id, 'status' => ReceivedNote::STATUS_PENDING, 'location_id' => $this->location->id, 'date' => now()]);
        ReceivedNoteDetail::create(['received_note_id' => $receivedNote->id, 'po_detail_id' => $purchaseDetail->id, 'quantity_received' => 1, 'pending_serial_numbers' => [$serialNumber]]);

        // 3. Approve - Expect Conflict (422 JSON)
        $response = $this->postJson(route('receivings.approve', $receivedNote->id));

        $response->assertStatus(422)
            ->assertJson([
                'success' => false,
                'error' => 'serial_conflict',
                'message' => "Serial number {$serialNumber}: Serial number sudah ada untuk produk ini (Status: ACTIVE).",
            ]);
    }

    /** @test */
    public function it_reactivates_receiving_cancelled_serial_on_same_and_different_purchase_preserving_links_and_history()
    {
        $product = $this->createProduct();
        $secondLocation = \Modules\Setting\Entities\Location::create([
            'setting_id' => $this->setting->id,
            'name' => 'Second Warehouse',
        ]);
        $taxAId = \Illuminate\Support\Facades\DB::table('taxes')->insertGetId([
            'name' => 'PPN 11%',
            'value' => 11,
            'is_active' => true,
            'is_default' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $taxBId = \Illuminate\Support\Facades\DB::table('taxes')->insertGetId([
            'name' => 'PPN 12%',
            'value' => 12,
            'is_active' => true,
            'is_default' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $supplier = \Modules\People\Entities\Supplier::create([
            'supplier_name' => 'Sup Cancel',
            'supplier_phone' => '003',
            'city' => 'C',
            'address' => 'A',
            'supplier_email' => 'supcancel@test.com',
            'country' => 'ID',
            'setting_id' => $this->setting->id,
        ]);

        // 1. Same-purchase reuse: create Purchase A with a cancelled receipt, cancelled serial, pivot link, and cancellation history
        $purchaseA = Purchase::create([
            'date' => now(),
            'due_date' => now(),
            'supplier_id' => $supplier->id,
            'reference' => 'PO-CANCEL-A',
            'total_amount' => 1000,
            'due_amount' => 1000,
            'paid_amount' => 0,
            'setting_id' => $this->setting->id,
            'supplier_purchase_number' => 'SUP-CA',
            'tax_ref_no' => 'TAX-CA',
            'status' => Purchase::STATUS_APPROVED,
            'payment_status' => 'Unpaid',
            'payment_method' => '',
            'is_tax_included' => false,
        ]);
        $detailA = PurchaseDetail::create([
            'purchase_id' => $purchaseA->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'price' => 1000,
            'unit_price' => 1000,
            'sub_total' => 1000,
            'product_name' => $product->product_name,
            'product_code' => $product->product_code,
            'product_discount_amount' => 0,
            'product_discount_type' => 'fixed',
            'product_tax_amount' => 0,
            'tax_id' => $taxAId,
        ]);
        $cancelledNote = ReceivedNote::create([
            'po_id' => $purchaseA->id,
            'status' => ReceivedNote::STATUS_CANCELLED,
            'location_id' => $this->location->id,
            'date' => now(),
            'external_delivery_number' => 'SJ-REUSE-A',
        ]);
        $cancelledNoteDetail = ReceivedNoteDetail::create([
            'received_note_id' => $cancelledNote->id,
            'po_detail_id' => $detailA->id,
            'quantity_received' => 1,
        ]);

        $serial = ProductSerialNumber::create([
            'product_id' => $product->id,
            'serial_number' => 'SN-CANCEL-REUSE-1',
            'status' => ProductSerialNumber::STATUS_RECEIVING_CANCELLED,
            'location_id' => $this->location->id,
            'tax_id' => null,
        ]);
        $serial->receivedNoteDetails()->attach($cancelledNoteDetail->id);
        SerialNumberHistory::create([
            'product_serial_number_id' => $serial->id,
            'event_type' => SerialNumberHistory::EVENT_PURCHASE_RECEIVING_CANCELLED,
            'location_id' => $this->location->id,
            'reference_type' => ReceivedNoteDetail::class,
            'reference_id' => $cancelledNoteDetail->id,
            'user_id' => $this->user->id,
        ]);

        $newNoteA = ReceivedNote::create([
            'po_id' => $purchaseA->id,
            'status' => ReceivedNote::STATUS_PENDING,
            'location_id' => $secondLocation->id,
            'date' => now(),
            'external_delivery_number' => 'SJ-REUSE-A',
        ]);
        $newNoteDetailA = ReceivedNoteDetail::create([
            'received_note_id' => $newNoteA->id,
            'po_detail_id' => $detailA->id,
            'quantity_received' => 1,
            'pending_serial_numbers' => ['SN-CANCEL-REUSE-1'],
        ]);

        $responseA = $this->post(route('receivings.approve', $newNoteA->id));
        $responseA->assertRedirect();

        $this->assertDatabaseCount('product_serial_numbers', 1);
        $serial->refresh();
        $this->assertSame(ProductSerialNumber::STATUS_ACTIVE, $serial->status);
        $this->assertSame($secondLocation->id, $serial->location_id);
        $this->assertEquals($taxAId, $serial->tax_id);
        $this->assertEqualsCanonicalizing(
            [$cancelledNoteDetail->id, $newNoteDetailA->id],
            $serial->receivedNoteDetails()->pluck('received_note_details.id')->all()
        );
        $this->assertDatabaseHas('serial_number_histories', [
            'product_serial_number_id' => $serial->id,
            'event_type' => SerialNumberHistory::EVENT_PURCHASE_RECEIVING_CANCELLED,
            'reference_id' => $cancelledNoteDetail->id,
        ]);
        $this->assertDatabaseHas('serial_number_histories', [
            'product_serial_number_id' => $serial->id,
            'event_type' => SerialNumberHistory::EVENT_RECEIVED,
            'reference_id' => $newNoteDetailA->id,
            'location_id' => $secondLocation->id,
        ]);

        // 2. Different-purchase reuse: mark serial RECEIVING_CANCELLED again and receive on Purchase B
        $serial->update(['status' => ProductSerialNumber::STATUS_RECEIVING_CANCELLED]);
        $purchaseB = Purchase::create([
            'date' => now(),
            'due_date' => now(),
            'supplier_id' => $supplier->id,
            'reference' => 'PO-CANCEL-B',
            'total_amount' => 1000,
            'due_amount' => 1000,
            'paid_amount' => 0,
            'setting_id' => $this->setting->id,
            'supplier_purchase_number' => 'SUP-CB',
            'tax_ref_no' => 'TAX-CB',
            'status' => Purchase::STATUS_APPROVED,
            'payment_status' => 'Unpaid',
            'payment_method' => '',
            'is_tax_included' => false,
        ]);
        $detailB = PurchaseDetail::create([
            'purchase_id' => $purchaseB->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'price' => 1000,
            'unit_price' => 1000,
            'sub_total' => 1000,
            'product_name' => $product->product_name,
            'product_code' => $product->product_code,
            'product_discount_amount' => 0,
            'product_discount_type' => 'fixed',
            'product_tax_amount' => 0,
            'tax_id' => $taxBId,
        ]);
        $noteB = ReceivedNote::create([
            'po_id' => $purchaseB->id,
            'status' => ReceivedNote::STATUS_PENDING,
            'location_id' => $this->location->id,
            'date' => now(),
            'external_delivery_number' => 'SJ-REUSE-B',
        ]);
        $noteDetailB = ReceivedNoteDetail::create([
            'received_note_id' => $noteB->id,
            'po_detail_id' => $detailB->id,
            'quantity_received' => 1,
            'pending_serial_numbers' => ['SN-CANCEL-REUSE-1'],
        ]);

        $responseB = $this->post(route('receivings.approve', $noteB->id));
        $responseB->assertRedirect();

        $this->assertDatabaseCount('product_serial_numbers', 1);
        $serial->refresh();
        $this->assertSame(ProductSerialNumber::STATUS_ACTIVE, $serial->status);
        $this->assertSame($this->location->id, $serial->location_id);
        $this->assertEquals($taxBId, $serial->tax_id);
        $latestReceived = SerialNumberHistory::where('product_serial_number_id', $serial->id)
            ->where('event_type', SerialNumberHistory::EVENT_RECEIVED)
            ->latest('id')
            ->first();
        $this->assertSame($noteDetailB->id, $latestReceived->reference_id);
    }

    /** @test */
    public function it_rejects_receiving_cancelled_serial_if_reactivated_before_approval()
    {
        $product = $this->createProduct();
        $supplier = \Modules\People\Entities\Supplier::create([
            'supplier_name' => 'Sup Race',
            'supplier_phone' => '004',
            'city' => 'C',
            'address' => 'A',
            'supplier_email' => 'suprace@test.com',
            'country' => 'ID',
            'setting_id' => $this->setting->id,
        ]);

        $serial = ProductSerialNumber::create([
            'product_id' => $product->id,
            'serial_number' => 'SN-CANCEL-RACE-1',
            'status' => ProductSerialNumber::STATUS_RECEIVING_CANCELLED,
            'location_id' => $this->location->id,
        ]);

        $purchase1 = Purchase::create([
            'date' => now(), 'due_date' => now(), 'supplier_id' => $supplier->id,
            'reference' => 'PO-RACE-1', 'total_amount' => 100, 'due_amount' => 100, 'paid_amount' => 0,
            'setting_id' => $this->setting->id, 'supplier_purchase_number' => 'SR1', 'tax_ref_no' => 'TR1',
            'status' => Purchase::STATUS_APPROVED, 'payment_status' => 'Unpaid', 'payment_method' => '', 'is_tax_included' => false,
        ]);
        $detail1 = PurchaseDetail::create([
            'purchase_id' => $purchase1->id, 'product_id' => $product->id, 'quantity' => 1, 'price' => 100, 'unit_price' => 100,
            'sub_total' => 100, 'product_name' => $product->product_name, 'product_code' => $product->product_code,
            'product_discount_amount' => 0, 'product_discount_type' => 'fixed', 'product_tax_amount' => 0,
        ]);
        $note1 = ReceivedNote::create(['po_id' => $purchase1->id, 'status' => ReceivedNote::STATUS_PENDING, 'location_id' => $this->location->id, 'date' => now()]);
        ReceivedNoteDetail::create(['received_note_id' => $note1->id, 'po_detail_id' => $detail1->id, 'quantity_received' => 1, 'pending_serial_numbers' => ['SN-CANCEL-RACE-1']]);

        $purchase2 = Purchase::create([
            'date' => now(), 'due_date' => now(), 'supplier_id' => $supplier->id,
            'reference' => 'PO-RACE-2', 'total_amount' => 100, 'due_amount' => 100, 'paid_amount' => 0,
            'setting_id' => $this->setting->id, 'supplier_purchase_number' => 'SR2', 'tax_ref_no' => 'TR2',
            'status' => Purchase::STATUS_APPROVED, 'payment_status' => 'Unpaid', 'payment_method' => '', 'is_tax_included' => false,
        ]);
        $detail2 = PurchaseDetail::create([
            'purchase_id' => $purchase2->id, 'product_id' => $product->id, 'quantity' => 1, 'price' => 100, 'unit_price' => 100,
            'sub_total' => 100, 'product_name' => $product->product_name, 'product_code' => $product->product_code,
            'product_discount_amount' => 0, 'product_discount_type' => 'fixed', 'product_tax_amount' => 0,
        ]);
        $note2 = ReceivedNote::create(['po_id' => $purchase2->id, 'status' => ReceivedNote::STATUS_PENDING, 'location_id' => $this->location->id, 'date' => now()]);
        ReceivedNoteDetail::create(['received_note_id' => $note2->id, 'po_detail_id' => $detail2->id, 'quantity_received' => 1, 'pending_serial_numbers' => ['SN-CANCEL-RACE-1']]);

        // First approval succeeds and reactivates the serial
        $this->post(route('receivings.approve', $note1->id))->assertRedirect();
        $this->assertSame(ProductSerialNumber::STATUS_ACTIVE, $serial->fresh()->status);

        // Second approval fails atomically with 422 JSON conflict and leaves note2 PENDING and stock unchanged
        $response2 = $this->postJson(route('receivings.approve', $note2->id));
        $response2->assertStatus(422)
            ->assertJson([
                'success' => false,
                'error' => 'serial_conflict',
            ]);
        $this->assertSame(ReceivedNote::STATUS_PENDING, $note2->fresh()->status);
        $this->assertEquals(1, (float) $product->fresh()->product_quantity);
    }

    /** @test */
    public function it_rejects_receiving_cancelled_serial_marked_broken_before_approval()
    {
        $product = $this->createProduct();
        $supplier = \Modules\People\Entities\Supplier::create([
            'supplier_name' => 'Sup Broken',
            'supplier_phone' => '005',
            'city' => 'C',
            'address' => 'A',
            'supplier_email' => 'supbroken@test.com',
            'country' => 'ID',
            'setting_id' => $this->setting->id,
        ]);

        $serial = ProductSerialNumber::create([
            'product_id' => $product->id,
            'serial_number' => 'SN-CANCEL-BROKEN-APPR',
            'status' => ProductSerialNumber::STATUS_RECEIVING_CANCELLED,
            'location_id' => $this->location->id,
            'is_broken' => false,
            'is_in_return_process' => false,
        ]);

        $purchase = Purchase::create([
            'date' => now(), 'due_date' => now(), 'supplier_id' => $supplier->id,
            'reference' => 'PO-BRK-1', 'total_amount' => 100, 'due_amount' => 100, 'paid_amount' => 0,
            'setting_id' => $this->setting->id, 'supplier_purchase_number' => 'SB1', 'tax_ref_no' => 'TB1',
            'status' => Purchase::STATUS_APPROVED, 'payment_status' => 'Unpaid', 'payment_method' => '', 'is_tax_included' => false,
        ]);
        $detail = PurchaseDetail::create([
            'purchase_id' => $purchase->id, 'product_id' => $product->id, 'quantity' => 1, 'price' => 100, 'unit_price' => 100,
            'sub_total' => 100, 'product_name' => $product->product_name, 'product_code' => $product->product_code,
            'product_discount_amount' => 0, 'product_discount_type' => 'fixed', 'product_tax_amount' => 0,
        ]);
        $note = ReceivedNote::create(['po_id' => $purchase->id, 'status' => ReceivedNote::STATUS_PENDING, 'location_id' => $this->location->id, 'date' => now()]);
        ReceivedNoteDetail::create(['received_note_id' => $note->id, 'po_detail_id' => $detail->id, 'quantity_received' => 1, 'pending_serial_numbers' => ['SN-CANCEL-BROKEN-APPR']]);

        // Serial is flagged broken after submission but before approval
        $serial->update(['is_broken' => true]);

        $response = $this->postJson(route('receivings.approve', $note->id));
        $response->assertStatus(422)
            ->assertJson([
                'success' => false,
                'error' => 'serial_conflict',
            ]);
        $this->assertStringContainsString('SN-CANCEL-BROKEN-APPR', (string) $response->json('message'));

        $this->assertSame(ReceivedNote::STATUS_PENDING, $note->fresh()->status);
        $this->assertSame(ProductSerialNumber::STATUS_RECEIVING_CANCELLED, $serial->fresh()->status);
        $this->assertTrue((bool) $serial->fresh()->is_broken);
        $this->assertEquals(0, (float) $product->fresh()->product_quantity);
    }

    /** @test */
    public function it_rejects_receiving_cancelled_serial_put_in_return_process_before_approval()
    {
        $product = $this->createProduct();
        $supplier = \Modules\People\Entities\Supplier::create([
            'supplier_name' => 'Sup RetProc',
            'supplier_phone' => '006',
            'city' => 'C',
            'address' => 'A',
            'supplier_email' => 'supretproc@test.com',
            'country' => 'ID',
            'setting_id' => $this->setting->id,
        ]);

        $serial = ProductSerialNumber::create([
            'product_id' => $product->id,
            'serial_number' => 'SN-CANCEL-RETPROC-APPR',
            'status' => ProductSerialNumber::STATUS_RECEIVING_CANCELLED,
            'location_id' => $this->location->id,
            'is_broken' => false,
            'is_in_return_process' => false,
        ]);

        $purchase = Purchase::create([
            'date' => now(), 'due_date' => now(), 'supplier_id' => $supplier->id,
            'reference' => 'PO-RET-1', 'total_amount' => 100, 'due_amount' => 100, 'paid_amount' => 0,
            'setting_id' => $this->setting->id, 'supplier_purchase_number' => 'SRT1', 'tax_ref_no' => 'TRT1',
            'status' => Purchase::STATUS_APPROVED, 'payment_status' => 'Unpaid', 'payment_method' => '', 'is_tax_included' => false,
        ]);
        $detail = PurchaseDetail::create([
            'purchase_id' => $purchase->id, 'product_id' => $product->id, 'quantity' => 1, 'price' => 100, 'unit_price' => 100,
            'sub_total' => 100, 'product_name' => $product->product_name, 'product_code' => $product->product_code,
            'product_discount_amount' => 0, 'product_discount_type' => 'fixed', 'product_tax_amount' => 0,
        ]);
        $note = ReceivedNote::create(['po_id' => $purchase->id, 'status' => ReceivedNote::STATUS_PENDING, 'location_id' => $this->location->id, 'date' => now()]);
        ReceivedNoteDetail::create(['received_note_id' => $note->id, 'po_detail_id' => $detail->id, 'quantity_received' => 1, 'pending_serial_numbers' => ['SN-CANCEL-RETPROC-APPR']]);

        // Serial is put into return processing after submission but before approval
        $serial->update(['is_in_return_process' => true]);

        $response = $this->postJson(route('receivings.approve', $note->id));
        $response->assertStatus(422)
            ->assertJson([
                'success' => false,
                'error' => 'serial_conflict',
            ]);
        $this->assertStringContainsString('SN-CANCEL-RETPROC-APPR', (string) $response->json('message'));

        $this->assertSame(ReceivedNote::STATUS_PENDING, $note->fresh()->status);
        $this->assertSame(ProductSerialNumber::STATUS_RECEIVING_CANCELLED, $serial->fresh()->status);
        $this->assertTrue((bool) $serial->fresh()->is_in_return_process);
        $this->assertEquals(0, (float) $product->fresh()->product_quantity);
    }
}
