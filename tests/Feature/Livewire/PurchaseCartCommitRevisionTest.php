<?php

namespace Tests\Feature\Livewire;

use App\Livewire\Purchase\CreateForm;
use App\Livewire\Purchase\EditForm;
use App\Livewire\Purchase\ProductCart;
use App\Models\User;
use Gloudemans\Shoppingcart\Facades\Cart;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Modules\Currency\Entities\Currency;
use Modules\People\Entities\Supplier;
use Modules\Product\Entities\Product;
use Modules\Purchase\Entities\PaymentTerm;
use Modules\Purchase\Entities\Purchase;
use Modules\Purchase\Entities\PurchaseDetail;
use Modules\Purchase\Services\PurchaseLinePricingCalculator;
use Modules\Setting\Entities\Setting;
use Modules\Setting\Entities\Unit;
use Tests\TestCase;

class PurchaseCartCommitRevisionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Setting $setting;
    private Unit $unit;
    private Supplier $supplier;
    private PaymentTerm $paymentTerm;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        Gate::before(fn () => true);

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
            'company_name' => 'Test Company',
            'company_email' => 'test@example.com',
            'company_phone' => '123456789',
            'default_currency_id' => $currency->id,
            'default_currency_position' => 'prefix',
            'notification_email' => 'notify@example.com',
            'footer_text' => 'Footer',
            'company_address' => 'Address',
            'is_pkp' => false,
        ]);

        session(['setting_id' => $this->setting->id]);

        $this->unit = Unit::create([
            'name' => 'PCS',
            'short_name' => 'PCS',
            'is_active' => true,
        ]);

        $this->paymentTerm = PaymentTerm::create([
            'name' => 'Cash',
            'longevity' => 0,
            'is_active' => true,
        ]);

        $this->supplier = Supplier::create([
            'setting_id' => $this->setting->id,
            'supplier_name' => 'Test Supplier',
            'supplier_email' => 'supplier@example.com',
            'supplier_phone' => '08123456789',
            'address' => 'Jl. Test No. 1',
            'city' => 'Jakarta',
            'country' => 'Indonesia',
            'payment_term_id' => $this->paymentTerm->id,
            'is_active' => true,
        ]);

        $this->product = Product::create([
            'product_name' => 'Panel Listrik',
            'product_code' => 'PNL-01',
            'product_quantity' => 100,
            'setting_id' => $this->setting->id,
            'product_cost' => 2435000,
            'product_price' => 2500000,
            'product_unit' => 'PCS',
            'unit_id' => $this->unit->id,
            'base_unit_id' => $this->unit->id,
        ]);

        Cart::instance('purchase')->destroy();
    }

    protected function tearDown(): void
    {
        Cart::instance('purchase')->destroy();
        parent::tearDown();
    }

    public function test_commit_pending_edits_applies_alternating_edits_and_create_form_checks_revision(): void
    {
        $create = Livewire::test(CreateForm::class, ['idempotencyToken' => 'tok-rev-1'])
            ->set('supplier_id', $this->supplier->id)
            ->set('payment_term', $this->paymentTerm->id);

        $cart = Livewire::test(ProductCart::class, [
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

        $item = Cart::instance('purchase')->content()->first();
        $cart->set("quantity.{$item->rowId}", 3)->call('updateQuantity', $item->rowId, $this->product->id);

        $item = Cart::instance('purchase')->content()->first();
        $lineId = (string) $item->options->cart_line_id;
        $staleRevision = (int) $cart->get('cartRevision');

        // Alternating price -> total -> price edits via commitPendingEdits
        $cart->call('commitPendingEdits', [
            ['lineId' => $lineId, 'rowId' => $item->rowId, 'productId' => $this->product->id, 'field' => 'unit_price', 'value' => '2000000'],
            ['lineId' => $lineId, 'rowId' => $item->rowId, 'productId' => $this->product->id, 'field' => 'line_total', 'value' => '6000000'],
            ['lineId' => $lineId, 'rowId' => $item->rowId, 'productId' => $this->product->id, 'field' => 'unit_price', 'value' => '2185000'],
        ]);

        $newRevision = (int) $cart->get('cartRevision');
        $this->assertGreaterThan($staleRevision, $newRevision);

        // Stale revision must block CreateForm::submit
        $create->call('submit', (string) $this->supplier->id, (string) $this->paymentTerm->id, $staleRevision)
            ->assertHasErrors('cart');
        $this->assertSame(0, Purchase::count());

        // Current revision succeeds and persists 2185000 / 6555000
        $create->call('submit', (string) $this->supplier->id, (string) $this->paymentTerm->id, $newRevision)
            ->assertHasNoErrors();

        $detail = PurchaseDetail::query()->firstOrFail();
        $this->assertSame(2185000.0, (float) $detail->entered_unit_price);
        $this->assertSame(2185000.0, (float) $detail->unit_price);
        $this->assertSame(6555000.0, (float) $detail->sub_total);
        $this->assertSame(PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE, $detail->pricing_source);
    }

    public function test_edit_form_monetary_only_blocks_stale_revision(): void
    {
        $purchase = Purchase::create([
            'date' => now()->toDateString(),
            'due_date' => now()->toDateString(),
            'supplier_id' => $this->supplier->id,
            'payment_term_id' => $this->paymentTerm->id,
            'reference' => 'PR-REV-MON-1',
            'supplier_name' => $this->supplier->supplier_name,
            'tax_percentage' => 0,
            'tax_amount' => 0,
            'discount_percentage' => 0,
            'discount_amount' => 0,
            'shipping_amount' => 0,
            'total_amount' => 7305000,
            'due_amount' => 7305000,
            'paid_amount' => 0,
            'status' => Purchase::STATUS_RECEIVED,
            'payment_status' => Purchase::PAYMENT_STATUS_UNPAID,
            'payment_method' => 'Cash',
            'setting_id' => $this->setting->id,
            'is_tax_included' => false,
        ]);

        $detail = PurchaseDetail::create([
            'purchase_id' => $purchase->id,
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
            'product_discount_type' => 'fixed',
            'product_tax_amount' => 0,
            'purchase_unit_id' => $this->unit->id,
            'conversion_factor' => 1.0,
            'unit_name' => 'PCS',
            'base_unit_name' => 'PCS',
        ]);

        $rnId = DB::table('received_notes')->insertGetId([
            'po_id' => $purchase->id,
            'external_delivery_number' => 'DN-REV-1',
            'date' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('received_note_details')->insert([
            'received_note_id' => $rnId,
            'po_detail_id' => $detail->id,
            'quantity_received' => 3,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $edit = Livewire::test(EditForm::class, ['purchaseId' => $purchase->id]);
        $cart = Livewire::test(ProductCart::class, [
            'cartInstance' => 'purchase',
            'data' => $purchase,
            'selectedSettingId' => $this->setting->id,
        ]);

        $staleRevision = (int) $cart->get('cartRevision');
        $item = Cart::instance('purchase')->content()->first();
        $cart->call('commitPendingEdits', [[
            'lineId' => (string) $item->options->cart_line_id,
            'rowId' => $item->rowId,
            'productId' => $this->product->id,
            'field' => 'unit_price',
            'value' => '2185000',
        ]]);

        // Stale revision must block monetary-only submit
        $edit->call('submit', null, null, $staleRevision)
            ->assertHasErrors('cart');

        $this->assertSame(7305000.0, (float) $purchase->fresh()->total_amount);
    }
}
