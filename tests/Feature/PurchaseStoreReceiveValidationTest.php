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
use Modules\Setting\Entities\Setting;
use Modules\Currency\Entities\Currency;
use Modules\Product\Entities\Category;
use Modules\Setting\Entities\Unit;
use Tests\TestCase;

class PurchaseStoreReceiveValidationTest extends TestCase
{
    use RefreshDatabase;
    use WithFaker;

    protected $setting;
    protected $unit;
    protected $category;
    protected $user;
    protected $location;
    protected $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        
        $this->withoutMiddleware(\App\Http\Middleware\CheckUserRoleForSetting::class);

        // Create dependencies manually since factories are missing or flaky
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

        // Mock Location
        $this->location = \Modules\Setting\Entities\Location::create([
            'setting_id' => $this->setting->id,
            'name' => 'Main Warehouse',
        ]);

        $this->supplier = \Modules\People\Entities\Supplier::create([
            'supplier_name' => 'Supplier A',
            'supplier_phone' => '123456',
            'supplier_email' => 'supplier@example.com',
            'city' => 'City',
            'country' => 'Country',
            'address' => 'Address',
            'setting_id' => $this->setting->id,
        ]);

        \Illuminate\Support\Facades\Gate::define('purchases.receive', fn() => true);
        session(['setting_id' => $this->setting->id]);
    }

    private function createProduct()
    {
        return Product::create([
            'setting_id' => $this->setting->id,
            'category_id' => $this->category->id,
            'product_name' => 'Sample Product ' . uniqid(),
            'product_code' => 'PRD-' . uniqid(),
            'product_barcode_symbology' => null,
            'product_quantity' => 100,
            'product_cost' => 500,
            'product_price' => 1000,
            'product_unit' => 'PCS',
            'product_stock_alert' => 5,
            'unit_id' => $this->unit->id,
            'base_unit_id' => $this->unit->id,
        ]);
    }

    private function createPurchase($product, $qty = 1, $reference = null)
    {
        $purchase = Purchase::create([
            'date' => now()->format('Y-m-d'),
            'due_date' => now()->format('Y-m-d'),
            'reference' => $reference ?? ('PO-' . uniqid()),
            'supplier_id' => $this->supplier->id,
            'tax_percentage' => 0,
            'tax_amount' => 0,
            'discount_percentage' => 0,
            'discount_amount' => 0,
            'shipping_amount' => 0,
            'total_amount' => 1000 * $qty,
            'paid_amount' => 0,
            'due_amount' => 1000 * $qty,
            'status' => Purchase::STATUS_APPROVED,
            'payment_status' => 'Unpaid',
            'payment_method' => 'Cash',
            'note' => null,
            'setting_id' => $this->setting->id,
        ]);

        $detail = PurchaseDetail::create([
            'purchase_id' => $purchase->id,
            'product_id' => $product->id,
            'product_name' => $product->product_name,
            'product_code' => $product->product_code,
            'quantity' => $qty,
            'price' => 1000,
            'unit_price' => 1000,
            'sub_total' => 1000 * $qty,
            'product_discount_amount' => 0,
            'product_discount_type' => 'fixed',
            'product_tax_amount' => 0,
        ]);

        return [$purchase, $detail];
    }

    /** @test */
    public function it_rejects_receiving_with_missing_location()
    {
        $product = $this->createProduct();
        list($purchase, $detail) = $this->createPurchase($product, 1);

        $response = $this->post(route('purchases.storeReceive', $purchase->id), [
            'received' => [$detail->id => 1],
            'serial_numbers' => [$detail->id => ['SN-123']],
            'location_id' => '', // Missing location
            'external_delivery_number' => 'DEL-001',
            'notes' => [$detail->id => 'Test note'],
        ]);

        $response->assertSessionHasErrors(['location_id' => 'Lokasi wajib dipilih.']);

        $response->assertSessionHas('_old_input', function ($oldInput) use ($detail) {
            return $oldInput['received'][$detail->id] == 1
                && $oldInput['serial_numbers'][$detail->id][0] === 'SN-123'
                && $oldInput['external_delivery_number'] === 'DEL-001'
                && $oldInput['notes'][$detail->id] === 'Test note';
        });

        $this->assertDatabaseMissing('received_notes', [
            'po_id' => $purchase->id,
        ]);
    }

    /** @test */
    public function it_renders_missing_location_error_and_invalid_state_after_redirect_to_receive_page()
    {
        $product = $this->createProduct();
        list($purchase, $detail) = $this->createPurchase($product, 1);

        $response = $this->from(route('purchases.receive', $purchase->id))
            ->followingRedirects()
            ->post(route('purchases.storeReceive', $purchase->id), [
                'received' => [$detail->id => 1],
                'location_id' => '',
                'external_delivery_number' => 'DEL-REDIRECT-001',
            ]);

        $response->assertOk();
        $response->assertSee('Lokasi wajib dipilih.');
        $response->assertSee('is-invalid', false);
        $response->assertSee('data-location-dropdown-trigger', false);
    }

    /** @test */
    public function it_rejects_receiving_with_all_zero_quantities()
    {
        $product1 = $this->createProduct();
        $product2 = $this->createProduct();

        list($purchase, $detail1) = $this->createPurchase($product1, 1);
        $detail2 = PurchaseDetail::create([
            'purchase_id' => $purchase->id,
            'product_id' => $product2->id,
            'product_name' => $product2->product_name,
            'product_code' => $product2->product_code,
            'quantity' => 1,
            'price' => 1000,
            'unit_price' => 1000,
            'sub_total' => 1000,
            'product_discount_amount' => 0,
            'product_discount_type' => 'fixed',
            'product_tax_amount' => 0,
        ]);

        $response = $this->post(route('purchases.storeReceive', $purchase->id), [
            'received' => [
                $detail1->id => 0,
                $detail2->id => 0,
            ],
            'location_id' => $this->location->id,
            'external_delivery_number' => 'DEL-002',
            'notes' => [
                $detail1->id => 'Note 1',
                $detail2->id => 'Note 2',
            ],
        ]);

        $response->assertSessionHasErrors(['received' => 'Minimal satu produk harus memiliki jumlah diterima lebih dari 0.']);

        $response->assertSessionHas('_old_input', function ($oldInput) use ($detail1, $detail2) {
            return $oldInput['received'][$detail1->id] == 0
                && $oldInput['received'][$detail2->id] == 0
                && $oldInput['location_id'] == $this->location->id
                && $oldInput['external_delivery_number'] === 'DEL-002'
                && $oldInput['notes'][$detail1->id] === 'Note 1'
                && $oldInput['notes'][$detail2->id] === 'Note 2';
        });

        $this->assertDatabaseMissing('received_notes', [
            'po_id' => $purchase->id,
        ]);
    }

    /** @test */
    public function it_allows_reusing_external_delivery_number_from_cancelled_receipt_and_preserves_cancelled_history()
    {
        $product = $this->createProduct();
        $product->forceFill(['serial_number_required' => false])->save();
        list($purchase, $detail) = $this->createPurchase($product, 2);

        $cancelledNote = ReceivedNote::create([
            'po_id' => $purchase->id,
            'location_id' => $this->location->id,
            'received_by' => $this->user->id,
            'date' => now()->format('Y-m-d'),
            'status' => ReceivedNote::STATUS_CANCELLED,
            'external_delivery_number' => 'SJ-CANCEL-001',
            'cancelled_at' => now()->subMinute(),
            'cancelled_by' => $this->user->id,
            'cancellation_reason' => 'Wrong warehouse',
        ]);

        $response = $this->post(route('purchases.storeReceive', $purchase->id), [
            'received' => [$detail->id => 1],
            'location_id' => $this->location->id,
            'external_delivery_number' => 'SJ-CANCEL-001',
        ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect(route('purchases.receiving.index'));

        $notes = ReceivedNote::where('po_id', $purchase->id)
            ->where('external_delivery_number', 'SJ-CANCEL-001')
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $notes);
        $this->assertSame($cancelledNote->id, $notes[0]->id);
        $this->assertSame(ReceivedNote::STATUS_CANCELLED, $notes[0]->status);
        $this->assertSame('SJ-CANCEL-001', $notes[0]->external_delivery_number);
        $this->assertSame('Wrong warehouse', $notes[0]->cancellation_reason);

        $this->assertNotSame($cancelledNote->id, $notes[1]->id);
        $this->assertSame(ReceivedNote::STATUS_PENDING, $notes[1]->status);
        $this->assertSame('SJ-CANCEL-001', $notes[1]->external_delivery_number);

        $pendingDetail = ReceivedNoteDetail::where('received_note_id', $notes[1]->id)->firstOrFail();
        $this->assertSame($product->id, $pendingDetail->product_id);
        $this->assertSame($detail->product_name, $pendingDetail->product_name);
    }

    /** @test */
    public function it_rejects_reusing_external_delivery_number_held_by_non_cancelled_receipts()
    {
        $statuses = [
            ReceivedNote::STATUS_PENDING,
            ReceivedNote::STATUS_APPROVED,
            ReceivedNote::STATUS_REJECTED,
        ];

        foreach ($statuses as $index => $status) {
            $product = $this->createProduct();
            list($purchase, $detail) = $this->createPurchase($product, 2);
            $deliveryNumber = 'SJ-BLOCK-' . $index;

            ReceivedNote::create([
                'po_id' => $purchase->id,
                'location_id' => $this->location->id,
                'received_by' => $this->user->id,
                'date' => now()->format('Y-m-d'),
                'status' => $status,
                'external_delivery_number' => $deliveryNumber,
            ]);

            $response = $this->post(route('purchases.storeReceive', $purchase->id), [
                'received' => [$detail->id => 1],
                'location_id' => $this->location->id,
                'external_delivery_number' => $deliveryNumber,
            ]);

            $response->assertSessionHasErrors([
                'external_delivery_number' => 'Nomor pengiriman eksternal sudah digunakan untuk pembelian ini.',
            ]);

            $this->assertSame(
                1,
                ReceivedNote::where('po_id', $purchase->id)
                    ->where('external_delivery_number', $deliveryNumber)
                    ->count(),
                "Expected no new receipt for blocking status {$status}"
            );
        }
    }

    /** @test */
    public function it_detects_concurrent_duplicate_delivery_number_unique_constraint_violation()
    {
        $product = $this->createProduct();
        list($purchase) = $this->createPurchase($product, 2);

        ReceivedNote::create([
            'po_id' => $purchase->id,
            'location_id' => $this->location->id,
            'date' => now()->format('Y-m-d'),
            'status' => ReceivedNote::STATUS_PENDING,
            'external_delivery_number' => 'SJ-RACE-001',
        ]);

        $controller = app(\Modules\Purchase\Http\Controllers\PurchaseController::class);

        $caught = null;
        try {
            ReceivedNote::create([
                'po_id' => $purchase->id,
                'location_id' => $this->location->id,
                'date' => now()->format('Y-m-d'),
                'status' => ReceivedNote::STATUS_PENDING,
                'external_delivery_number' => 'SJ-RACE-001',
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            $caught = $e;
        }

        $this->assertNotNull($caught, 'Expected DB partial unique index to reject duplicate non-cancelled delivery number.');
        $method = new \ReflectionMethod($controller, 'isDuplicateExternalDeliveryNumberException');
        $method->setAccessible(true);
        $this->assertTrue($method->invoke($controller, $caught));
        $this->assertSame(1, ReceivedNote::where('po_id', $purchase->id)->where('external_delivery_number', 'SJ-RACE-001')->count());
    }
}
