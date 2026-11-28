<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Currency\Entities\Currency;
use Modules\Product\Entities\Category;
use Modules\Product\Entities\Product;
use Modules\Product\Entities\ProductSerialNumber;
use Modules\Product\Entities\SerialDispatchLinkRepairAudit;
use Modules\Product\Entities\SerialNumberHistory;
use Modules\Purchase\Entities\Purchase;
use Modules\Purchase\Entities\PurchaseDetail;
use Modules\Purchase\Entities\ReceivedNote;
use Modules\Purchase\Entities\ReceivedNoteDetail;
use Modules\Sale\Entities\DispatchDetail;
use Modules\Setting\Entities\Location;
use Modules\Setting\Entities\Setting;
use Modules\Setting\Entities\Unit;
use Tests\TestCase;

class SerialDispatchLinkRepairCommandTest extends TestCase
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

        $this->user = User::factory()->create(['email' => 'operator@test.com']);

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
            'id' => 6,
            'name' => 'Location 6',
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

        $this->product = Product::create([
            'product_name' => 'Serial 2148 Product',
            'product_code' => 'P-2148',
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

    public function test_synthetic_2148_dry_run_apply_and_idempotency(): void
    {
        // 1. Seed synthetic #2148: RECEIVED #1 -> SOLD (dispatch #435880) -> RECEIVED #2 (approved)
        $serial = ProductSerialNumber::create([
            'id' => 2148,
            'product_id' => $this->product->id,
            'location_id' => $this->location->id,
            'serial_number' => 'X9LU895494',
            'tax_id' => null,
            'status' => ProductSerialNumber::STATUS_ACTIVE,
            'dispatch_detail_id' => 435880,
            'is_broken' => false,
            'is_in_return_process' => false,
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
            'date' => now()->subDays(5),
            'reference' => 'SL-OLD-1',
            'customer_id' => 1,
            'customer_name' => 'Cust',
            'setting_id' => $this->setting->id,
            'tax_percentage' => 0,
            'tax_amount' => 0,
            'discount_percentage' => 0,
            'discount_amount' => 0,
            'shipping_amount' => 0,
            'total_amount' => 2000,
            'paid_amount' => 2000,
            'due_amount' => 0,
            'status' => 'Completed',
            'payment_status' => 'Paid',
            'payment_method' => 'Cash',
        ]);

        \Modules\Sale\Entities\SaleDetails::create([
            'id' => 1,
            'sale_id' => 1,
            'product_id' => $this->product->id,
            'product_name' => $this->product->product_name,
            'product_code' => $this->product->product_code,
            'quantity' => 1,
            'price' => 2000,
            'unit_price' => 2000,
            'sub_total' => 2000,
            'product_discount_amount' => 0,
            'product_tax_amount' => 0,
        ]);

        DB::table('dispatches')->insert([
            'id' => 1,
            'sale_id' => 1,
            'dispatch_date' => now()->subDays(5),
            'status' => 'Completed',
            'created_at' => now()->subDays(5),
            'updated_at' => now()->subDays(5),
        ]);

        DB::table('dispatch_details')->insert([
            'id' => 435880,
            'dispatch_id' => 1,
            'sale_id' => 1,
            'sale_detail_id' => 1,
            'product_id' => $this->product->id,
            'location_id' => $this->location->id,
            'dispatched_quantity' => 1,
            'serial_numbers' => json_encode(['X9LU895494']),
            'created_at' => now()->subDays(5),
            'updated_at' => now()->subDays(5),
        ]);

        $po1 = Purchase::create([
            'date' => now()->subDays(10),
            'due_date' => now(),
            'reference' => 'PO-OLD-1',
            'supplier_id' => 1,
            'supplier_name' => 'Sup 1',
            'status' => Purchase::STATUS_APPROVED,
            'payment_status' => 'Paid',
            'payment_method' => 'Cash',
            'total_amount' => 1000,
            'paid_amount' => 1000,
            'due_amount' => 0,
            'setting_id' => $this->setting->id,
        ]);
        $pd1 = PurchaseDetail::create([
            'purchase_id' => $po1->id,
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
        $rn1 = ReceivedNote::create([
            'po_id' => $po1->id,
            'setting_id' => $this->setting->id,
            'location_id' => $this->location->id,
            'status' => ReceivedNote::STATUS_APPROVED,
            'date' => now()->subDays(10),
        ]);
        $rnd1 = ReceivedNoteDetail::create([
            'received_note_id' => $rn1->id,
            'po_detail_id' => $pd1->id,
            'product_id' => $this->product->id,
            'quantity_received' => 1,
        ]);

        // Initial RECEIVED
        SerialNumberHistory::create([
            'product_serial_number_id' => $serial->id,
            'event_type' => SerialNumberHistory::EVENT_RECEIVED,
            'location_id' => $this->location->id,
            'reference_type' => ReceivedNoteDetail::class,
            'reference_id' => $rnd1->id,
            'user_id' => $this->user->id,
        ]);

        // SOLD on dispatch #435880
        SerialNumberHistory::create([
            'product_serial_number_id' => $serial->id,
            'event_type' => SerialNumberHistory::EVENT_SOLD,
            'location_id' => $this->location->id,
            'reference_type' => DispatchDetail::class,
            'reference_id' => 435880,
            'user_id' => $this->user->id,
        ]);

        // Repurchase PO #2
        $po2 = Purchase::create([
            'date' => now()->subDay(),
            'due_date' => now()->addDays(7),
            'reference' => 'PD-BL-2026-11-00180',
            'supplier_id' => 1,
            'supplier_name' => 'Sup 2',
            'status' => Purchase::STATUS_APPROVED,
            'payment_status' => 'Unpaid',
            'payment_method' => 'Cash',
            'total_amount' => 1000,
            'paid_amount' => 0,
            'due_amount' => 1000,
            'setting_id' => $this->setting->id,
        ]);
        $pd2 = PurchaseDetail::create([
            'purchase_id' => $po2->id,
            'product_id' => $this->product->id,
            'product_name' => $this->product->product_name,
            'product_code' => $this->product->product_code,
            'quantity' => 1,
            'price' => 1000,
            'unit_price' => 1000,
            'sub_total' => 1000,
            'product_discount_amount' => 0,
            'product_tax_amount' => 0,
            'tax_id' => null,
        ]);
        $rn2 = ReceivedNote::create([
            'po_id' => $po2->id,
            'setting_id' => $this->setting->id,
            'location_id' => $this->location->id,
            'status' => ReceivedNote::STATUS_APPROVED,
            'date' => now()->subDay(),
        ]);
        $rnd2 = ReceivedNoteDetail::create([
            'received_note_id' => $rn2->id,
            'po_detail_id' => $pd2->id,
            'product_id' => $this->product->id,
            'quantity_received' => 1,
        ]);

        // Later RECEIVED
        SerialNumberHistory::create([
            'product_serial_number_id' => $serial->id,
            'event_type' => SerialNumberHistory::EVENT_RECEIVED,
            'location_id' => $this->location->id,
            'reference_type' => ReceivedNoteDetail::class,
            'reference_id' => $rnd2->id,
            'user_id' => $this->user->id,
        ]);

        // 2. Dry-run reports eligible without mutating
        $this->artisan('serials:repair-stale-dispatch-links', ['--serial-id' => [$serial->id]])
            ->expectsOutputToContain('Mode: DRY-RUN | Scanned: 1 | Eligible: 1 | Repaired: 0 | Skipped: 0')
            ->assertExitCode(0);

        $this->assertEquals(435880, $serial->fresh()->dispatch_detail_id);
        $this->assertSame(0, SerialDispatchLinkRepairAudit::count());

        // 3. Apply without actor/reason fails
        $this->artisan('serials:repair-stale-dispatch-links', ['--serial-id' => [$serial->id], '--apply' => true])
            ->assertExitCode(1);

        // 4. Apply with actor and reason clears only dispatch_detail_id and writes 1 audit
        $historyCountBefore = SerialNumberHistory::where('product_serial_number_id', $serial->id)->count();

        $this->artisan('serials:repair-stale-dispatch-links', [
            '--serial-id' => [$serial->id],
            '--apply' => true,
            '--actor' => 'operator@test.com',
            '--reason' => 'Incident fix for repurchased serial #2148',
        ])
            ->expectsOutputToContain('Mode: APPLY | Scanned: 1 | Eligible: 1 | Repaired: 1 | Skipped: 0')
            ->assertExitCode(0);

        $serial->refresh();
        $this->assertNull($serial->dispatch_detail_id);
        $this->assertEquals(ProductSerialNumber::STATUS_ACTIVE, $serial->status);
        // Verify sellable eligibility via the actual sellable() scope and unchanged stock / financial balances
        $this->assertTrue(
            ProductSerialNumber::query()
                ->sellable()
                ->whereKey($serial->id)
                ->exists()
        );
        $this->assertEquals(1, $this->product->fresh()->product_quantity);
        $this->assertEquals(1000, (float) $po1->fresh()->total_amount);
        $this->assertEquals(1000, (float) $po2->fresh()->total_amount);
        $this->assertSame($historyCountBefore, SerialNumberHistory::where('product_serial_number_id', $serial->id)->count());
        $this->assertSame(1, SerialDispatchLinkRepairAudit::count());

        $audit = SerialDispatchLinkRepairAudit::first();
        $this->assertSame((int) $serial->id, (int) $audit->product_serial_number_id);
        $this->assertSame(435880, (int) $audit->old_dispatch_detail_id);
        $this->assertNull($audit->new_dispatch_detail_id);
        $this->assertSame('operator@test.com', $audit->actor_identifier);

        // 5. Repeat-run is idempotent (no duplicate audit)
        $this->artisan('serials:repair-stale-dispatch-links', [
            '--serial-id' => [$serial->id],
            '--apply' => true,
            '--actor' => 'operator@test.com',
            '--reason' => 'Repeat check',
        ])
            ->expectsOutputToContain('Mode: APPLY | Scanned: 1 | Eligible: 0 | Repaired: 0 | Skipped: 1')
            ->assertExitCode(0);

        $this->assertSame(1, SerialDispatchLinkRepairAudit::count());
    }

    public function test_skips_ambiguous_equal_timestamps_and_legacy_later_movement(): void
    {
        $ts = now()->subDays(3)->startOfSecond();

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
            'date' => $ts,
            'reference' => 'SL-AMBIG-1',
            'customer_id' => 1,
            'customer_name' => 'Cust',
            'setting_id' => $this->setting->id,
            'tax_percentage' => 0,
            'tax_amount' => 0,
            'discount_percentage' => 0,
            'discount_amount' => 0,
            'shipping_amount' => 0,
            'total_amount' => 2000,
            'paid_amount' => 2000,
            'due_amount' => 0,
            'status' => 'Completed',
            'payment_status' => 'Paid',
            'payment_method' => 'Cash',
        ]);
        \Modules\Sale\Entities\SaleDetails::create([
            'id' => 1,
            'sale_id' => 1,
            'product_id' => $this->product->id,
            'product_name' => $this->product->product_name,
            'product_code' => $this->product->product_code,
            'quantity' => 1,
            'price' => 2000,
            'unit_price' => 2000,
            'sub_total' => 2000,
            'product_discount_amount' => 0,
            'product_tax_amount' => 0,
        ]);
        DB::table('dispatches')->insert([
            'id' => 1,
            'sale_id' => 1,
            'dispatch_date' => $ts,
            'status' => 'Completed',
            'created_at' => $ts,
            'updated_at' => $ts,
        ]);

        // Case A: Legacy pivot with linked_at EQUAL to dispatch_details.created_at (no history_id)
        $serialA = ProductSerialNumber::create([
            'product_id' => $this->product->id,
            'location_id' => $this->location->id,
            'serial_number' => 'SN-AMBIG-EQ',
            'tax_id' => null,
            'status' => ProductSerialNumber::STATUS_ACTIVE,
            'dispatch_detail_id' => 7001,
            'is_broken' => false,
            'is_in_return_process' => false,
        ]);

        DB::table('dispatch_details')->insert([
            'id' => 7001,
            'dispatch_id' => 1,
            'sale_id' => 1,
            'sale_detail_id' => 1,
            'product_id' => $this->product->id,
            'location_id' => $this->location->id,
            'dispatched_quantity' => 1,
            'serial_numbers' => json_encode(['SN-AMBIG-EQ']),
            'created_at' => $ts,
            'updated_at' => $ts,
        ]);

        $po = Purchase::create([
            'date' => $ts,
            'due_date' => now()->addDays(7),
            'reference' => 'PO-AMBIG-1',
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
            'tax_id' => null,
        ]);
        $rn = ReceivedNote::create([
            'po_id' => $po->id,
            'setting_id' => $this->setting->id,
            'location_id' => $this->location->id,
            'status' => ReceivedNote::STATUS_APPROVED,
            'date' => $ts,
        ]);
        $rnd = ReceivedNoteDetail::create([
            'received_note_id' => $rn->id,
            'po_detail_id' => $pd->id,
            'product_id' => $this->product->id,
            'quantity_received' => 1,
        ]);

        DB::table('received_note_detail_serial_numbers')->insert([
            'received_note_detail_id' => $rnd->id,
            'product_serial_number_id' => $serialA->id,
            'source_history_id' => null,
            'linked_at' => $ts,
            'created_at' => $ts,
            'updated_at' => $ts,
        ]);

        $this->artisan('serials:repair-stale-dispatch-links', [
            '--serial-id' => [$serialA->id],
            '--apply' => true,
            '--actor' => 'operator@test.com',
            '--reason' => 'Should skip equal timestamps',
        ])
            ->expectsOutputToContain('ambiguous_equal_timestamps')
            ->assertExitCode(0);

        $this->assertEquals(7001, $serialA->fresh()->dispatch_detail_id);
        $this->assertSame(0, SerialDispatchLinkRepairAudit::count());

        // Case B: Legacy pivot strictly after dispatch, but later LOCATION_TRANSFER exists
        $serialB = ProductSerialNumber::create([
            'product_id' => $this->product->id,
            'location_id' => $this->location->id,
            'serial_number' => 'SN-LEGACY-MOVED',
            'tax_id' => null,
            'status' => ProductSerialNumber::STATUS_ACTIVE,
            'dispatch_detail_id' => 7002,
            'is_broken' => false,
            'is_in_return_process' => false,
        ]);

        DB::table('dispatch_details')->insert([
            'id' => 7002,
            'dispatch_id' => 1,
            'sale_id' => 1,
            'sale_detail_id' => 1,
            'product_id' => $this->product->id,
            'location_id' => $this->location->id,
            'dispatched_quantity' => 1,
            'serial_numbers' => json_encode(['SN-LEGACY-MOVED']),
            'created_at' => $ts->copy()->subDays(2),
            'updated_at' => $ts->copy()->subDays(2),
        ]);

        DB::table('received_note_detail_serial_numbers')->insert([
            'received_note_detail_id' => $rnd->id,
            'product_serial_number_id' => $serialB->id,
            'source_history_id' => null,
            'linked_at' => $ts,
            'created_at' => $ts,
            'updated_at' => $ts,
        ]);

        DB::table('serial_number_histories')->insert([
            'product_serial_number_id' => $serialB->id,
            'event_type' => SerialNumberHistory::EVENT_LOCATION_TRANSFER,
            'location_id' => $this->location->id,
            'user_id' => $this->user->id,
            'created_at' => $ts->copy()->addHour(),
        ]);

        $this->artisan('serials:repair-stale-dispatch-links', [
            '--serial-id' => [$serialB->id],
            '--apply' => true,
            '--actor' => 'operator@test.com',
            '--reason' => 'Should skip later movement on legacy pivot',
        ])
            ->expectsOutputToContain('later_invalidating_movement')
            ->assertExitCode(0);

        $this->assertEquals(7002, $serialB->fresh()->dispatch_detail_id);
        $this->assertSame(0, SerialDispatchLinkRepairAudit::count());
    }

    public function test_audit_failure_rolls_back_dispatch_link_repair(): void
    {
        $ts = now()->subDays(2);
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
            'date' => $ts,
            'reference' => 'SL-ROLLBACK-1',
            'customer_id' => 1,
            'customer_name' => 'Cust',
            'setting_id' => $this->setting->id,
            'tax_percentage' => 0,
            'tax_amount' => 0,
            'discount_percentage' => 0,
            'discount_amount' => 0,
            'shipping_amount' => 0,
            'total_amount' => 2000,
            'paid_amount' => 2000,
            'due_amount' => 0,
            'status' => 'Completed',
            'payment_status' => 'Paid',
            'payment_method' => 'Cash',
        ]);
        \Modules\Sale\Entities\SaleDetails::create([
            'id' => 1,
            'sale_id' => 1,
            'product_id' => $this->product->id,
            'product_name' => $this->product->product_name,
            'product_code' => $this->product->product_code,
            'quantity' => 1,
            'price' => 2000,
            'unit_price' => 2000,
            'sub_total' => 2000,
            'product_discount_amount' => 0,
            'product_tax_amount' => 0,
        ]);
        DB::table('dispatches')->insert([
            'id' => 1,
            'sale_id' => 1,
            'dispatch_date' => $ts,
            'status' => 'Completed',
            'created_at' => $ts,
            'updated_at' => $ts,
        ]);
        DB::table('dispatch_details')->insert([
            'id' => 8001,
            'dispatch_id' => 1,
            'sale_id' => 1,
            'sale_detail_id' => 1,
            'product_id' => $this->product->id,
            'location_id' => $this->location->id,
            'dispatched_quantity' => 1,
            'serial_numbers' => json_encode(['SN-AUDIT-FAIL']),
            'created_at' => $ts,
            'updated_at' => $ts,
        ]);

        $serial = ProductSerialNumber::create([
            'product_id' => $this->product->id,
            'location_id' => $this->location->id,
            'serial_number' => 'SN-AUDIT-FAIL',
            'tax_id' => null,
            'status' => ProductSerialNumber::STATUS_ACTIVE,
            'dispatch_detail_id' => 8001,
            'is_broken' => false,
            'is_in_return_process' => false,
        ]);

        SerialNumberHistory::create([
            'product_serial_number_id' => $serial->id,
            'event_type' => SerialNumberHistory::EVENT_SOLD,
            'location_id' => $this->location->id,
            'reference_type' => DispatchDetail::class,
            'reference_id' => 8001,
            'user_id' => $this->user->id,
        ]);

        $po = Purchase::create([
            'date' => now()->subDay(),
            'due_date' => now()->addDays(7),
            'reference' => 'PO-AUDIT-FAIL',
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
            'tax_id' => null,
        ]);
        $rn = ReceivedNote::create([
            'po_id' => $po->id,
            'setting_id' => $this->setting->id,
            'location_id' => $this->location->id,
            'status' => ReceivedNote::STATUS_APPROVED,
            'date' => now()->subDay(),
        ]);
        $rnd = ReceivedNoteDetail::create([
            'received_note_id' => $rn->id,
            'po_detail_id' => $pd->id,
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

        SerialDispatchLinkRepairAudit::creating(function () {
            throw new \RuntimeException('Simulated audit persistence failure');
        });

        try {
            app(\Modules\Product\Services\SerialDispatchLinkRepairService::class)
                ->repair($serial->id, $this->user, 'Test rollback');
            $this->fail('Expected RuntimeException from simulated audit failure.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated audit persistence failure', $e->getMessage());
        } finally {
            SerialDispatchLinkRepairAudit::flushEventListeners();
        }

        $this->assertEquals(8001, $serial->fresh()->dispatch_detail_id);
        $this->assertSame(0, SerialDispatchLinkRepairAudit::count());
    }

    public function test_rejects_invalid_actor_and_skips_missing_provenance_and_active_claims(): void
    {
        // Invalid actor fails before mutation
        $this->artisan('serials:repair-stale-dispatch-links', [
            '--apply' => true,
            '--actor' => 'nonexistent@test.com',
            '--reason' => 'Should fail',
        ])->assertExitCode(1);

        $ts = now()->subDays(2);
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
            'date' => $ts,
            'reference' => 'SL-NEG-1',
            'customer_id' => 1,
            'customer_name' => 'Cust',
            'setting_id' => $this->setting->id,
            'tax_percentage' => 0,
            'tax_amount' => 0,
            'discount_percentage' => 0,
            'discount_amount' => 0,
            'shipping_amount' => 0,
            'total_amount' => 2000,
            'paid_amount' => 2000,
            'due_amount' => 0,
            'status' => 'Completed',
            'payment_status' => 'Paid',
            'payment_method' => 'Cash',
        ]);
        \Modules\Sale\Entities\SaleDetails::create([
            'id' => 1,
            'sale_id' => 1,
            'product_id' => $this->product->id,
            'product_name' => $this->product->product_name,
            'product_code' => $this->product->product_code,
            'quantity' => 1,
            'price' => 2000,
            'unit_price' => 2000,
            'sub_total' => 2000,
            'product_discount_amount' => 0,
            'product_tax_amount' => 0,
        ]);
        DB::table('dispatches')->insert([
            'id' => 1,
            'sale_id' => 1,
            'dispatch_date' => $ts,
            'status' => 'Completed',
            'created_at' => $ts,
            'updated_at' => $ts,
        ]);
        DB::table('dispatch_details')->insert([
            'id' => 9001,
            'dispatch_id' => 1,
            'sale_id' => 1,
            'sale_detail_id' => 1,
            'product_id' => $this->product->id,
            'location_id' => $this->location->id,
            'dispatched_quantity' => 1,
            'serial_numbers' => json_encode(['SN-NO-PROV']),
            'created_at' => $ts,
            'updated_at' => $ts,
        ]);

        // Missing acquisition provenance -> skipped
        $noProv = ProductSerialNumber::create([
            'product_id' => $this->product->id,
            'location_id' => $this->location->id,
            'serial_number' => 'SN-NO-PROV',
            'status' => ProductSerialNumber::STATUS_ACTIVE,
            'dispatch_detail_id' => 9001,
        ]);

        $this->artisan('serials:repair-stale-dispatch-links', ['--serial-id' => [$noProv->id]])
            ->expectsOutputToContain('missing_acquisition_provenance')
            ->assertExitCode(0);

        // Active standard return claim -> skipped
        $saleReturn = \Modules\SalesReturn\Entities\SaleReturn::create([
            'date' => now(),
            'reference' => 'SR-BLOCK-REPAIR',
            'sale_id' => 1,
            'customer_id' => 1,
            'customer_name' => 'Cust',
            'setting_id' => $this->setting->id,
            'location_id' => $this->location->id,
            'total_amount' => 1000,
            'paid_amount' => 0,
            'due_amount' => 1000,
            'status' => \Modules\SalesReturn\Entities\SaleReturn::STATUS_AWAITING_RECEIVING,
            'approval_status' => 'approved',
            'payment_status' => 'Unpaid',
            'payment_method' => 'Cash',
        ]);
        \Modules\SalesReturn\Entities\SaleReturnDetail::create([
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
            'serial_number_ids' => [$noProv->id],
        ]);

        $this->artisan('serials:repair-stale-dispatch-links', ['--serial-id' => [$noProv->id]])
            ->expectsOutputToContain('blocked:standard_sale_return_claim(SR-BLOCK-REPAIR)')
            ->assertExitCode(0);
    }
}
