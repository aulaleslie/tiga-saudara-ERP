<?php

namespace Tests\Feature\Livewire;

use App\Livewire\Purchase\EditForm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\People\Entities\Supplier;
use Modules\Purchase\Entities\PaymentTerm;
use Modules\Purchase\Entities\Purchase;
use Modules\Setting\Entities\Setting;
use Tests\TestCase;

class PurchaseEditFormPaymentTermTest extends TestCase
{
    use RefreshDatabase;

    protected $setting;
    protected $supplier;
    protected $codTerm;
    protected $net30Term;
    protected $net60Term;
    protected $customTerm;

    protected function setUp(): void
    {
        parent::setUp();

        $this->codTerm = PaymentTerm::where('name', 'Cash on Delivery')->first();
        $this->net30Term = PaymentTerm::where('name', 'Net 30')->first();
        $this->net60Term = PaymentTerm::where('name', 'Net 60')->first();
        $this->customTerm = PaymentTerm::where('name', 'Custom')->first();

        $user = User::factory()->create();
        $this->actingAs($user);

        $currency = \Modules\Currency\Entities\Currency::create([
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
            'company_phone' => '1234567890',
            'default_currency_id' => $currency->id,
            'default_currency_position' => 'prefix',
            'notification_email' => 'notify@example.com',
            'footer_text' => 'Footer',
            'company_address' => 'Address',
        ]);

        $this->supplier = Supplier::factory()->create([
            'payment_term_id' => $this->codTerm->id,
            'setting_id' => $this->setting->id,
        ]);

        session(['setting_id' => $this->setting->id]);
    }

    public function test_non_custom_payment_term_change_recalculates_due_date(): void
    {
        $purchase = $this->createPurchase($this->codTerm->id, $this->supplier->id);
        $today = now()->format('Y-m-d');
        $expectedDueDate = now()->addDays(30)->format('Y-m-d');

        Livewire::test(EditForm::class, ['purchaseId' => $purchase->id])
            ->set('date', $today)
            ->dispatch('payment-term-changed', $this->net30Term->id)
            ->assertSet('payment_term', $this->net30Term->id)
            ->assertSet('dueDateIsManual', false)
            ->assertSet('due_date', $expectedDueDate);
    }

    public function test_supplier_selection_with_non_custom_term_recalculates_due_date_and_refreshes_input(): void
    {
        $supplierA = Supplier::factory()->create([
            'payment_term_id' => $this->net30Term->id,
            'setting_id' => $this->setting->id,
        ]);
        $supplierB = Supplier::factory()->create([
            'payment_term_id' => $this->net60Term->id,
            'setting_id' => $this->setting->id,
        ]);
        $purchase = $this->createPurchase($this->net30Term->id, $supplierA->id);
        $today = now()->format('Y-m-d');
        $expectedDueDate = now()->addDays(60)->format('Y-m-d');

        $component = Livewire::test(EditForm::class, ['purchaseId' => $purchase->id])
            ->set('date', $today)
            ->assertSet('payment_term', $this->net30Term->id);

        $renderVersionBefore = (int) $component->get('dueDateRenderVersion');

        $component->dispatch('supplierSelected', $supplierB->id)
            ->assertSet('supplier_id', $supplierB->id)
            ->assertSet('payment_term', $this->net60Term->id)
            ->assertSet('dueDateIsManual', false)
            ->assertSet('due_date', $expectedDueDate);

        $this->assertGreaterThan($renderVersionBefore, (int) $component->get('dueDateRenderVersion'));
        $this->assertDueDateInputValue($component->html(), $expectedDueDate);
    }

    public function test_manual_due_date_edit_switches_to_custom_and_preserves_due_date(): void
    {
        $purchase = $this->createPurchase($this->codTerm->id, $this->supplier->id);
        $manualDueDate = now()->addDays(9)->format('Y-m-d');

        Livewire::test(EditForm::class, ['purchaseId' => $purchase->id])
            ->set('due_date', $manualDueDate)
            ->assertSet('payment_term', $this->customTerm->id)
            ->assertSet('dueDateIsManual', true)
            ->assertSet('due_date', $manualDueDate);
    }

    public function test_switching_from_custom_manual_to_non_custom_recalculates_due_date(): void
    {
        $purchase = $this->createPurchase($this->codTerm->id, $this->supplier->id);
        $manualDueDate = now()->addDays(5)->format('Y-m-d');
        $expectedDueDate = now()->addDays(30)->format('Y-m-d');

        Livewire::test(EditForm::class, ['purchaseId' => $purchase->id])
            ->set('due_date', $manualDueDate)
            ->assertSet('payment_term', $this->customTerm->id)
            ->assertSet('dueDateIsManual', true)
            ->dispatch('payment-term-changed', $this->net30Term->id)
            ->assertSet('payment_term', $this->net30Term->id)
            ->assertSet('dueDateIsManual', false)
            ->assertSet('due_date', $expectedDueDate);
    }

    public function test_supplier_selection_with_custom_term_preserves_current_due_date(): void
    {
        $customSupplier = Supplier::factory()->create([
            'payment_term_id' => $this->customTerm->id,
            'setting_id' => $this->setting->id,
        ]);
        $purchase = $this->createPurchase($this->codTerm->id, $this->supplier->id);
        $currentDueDate = now()->addDays(30)->format('Y-m-d');

        Livewire::test(EditForm::class, ['purchaseId' => $purchase->id])
            ->set('payment_term', $this->net30Term->id)
            ->assertSet('due_date', $currentDueDate)
            ->dispatch('supplierSelected', $customSupplier->id)
            ->assertSet('supplier_id', $customSupplier->id)
            ->assertSet('payment_term', $this->customTerm->id)
            ->assertSet('dueDateIsManual', true)
            ->assertSet('due_date', $currentDueDate);
    }

    public function test_edit_initialization_preserves_saved_override_differing_from_supplier_default(): void
    {
        $supplier = Supplier::factory()->create([
            'payment_term_id' => $this->net30Term->id,
            'setting_id' => $this->setting->id,
        ]);
        $purchase = $this->createPurchase($this->codTerm->id, $supplier->id);

        Livewire::test(EditForm::class, ['purchaseId' => $purchase->id])
            ->assertSet('supplier_id', $supplier->id)
            ->assertSet('payment_term', $this->codTerm->id);
    }

    public function test_supplier_default_override_survives_unrelated_update_and_resets_on_supplier_switch(): void
    {
        $supplierA = Supplier::factory()->create([
            'payment_term_id' => $this->net30Term->id,
            'setting_id' => $this->setting->id,
        ]);
        $supplierB = Supplier::factory()->create([
            'payment_term_id' => $this->net60Term->id,
            'setting_id' => $this->setting->id,
        ]);
        $purchase = $this->createPurchase($this->codTerm->id, $this->supplier->id);
        $today = now()->format('Y-m-d');

        Livewire::test(EditForm::class, ['purchaseId' => $purchase->id])
            ->set('date', $today)
            ->dispatch('supplierSelected', $supplierA->id)
            ->assertSet('payment_term', $this->net30Term->id)
            ->assertSet('due_date', now()->addDays(30)->format('Y-m-d'))
            ->dispatch('payment-term-changed', $this->codTerm->id)
            ->assertSet('payment_term', $this->codTerm->id)
            ->assertSet('due_date', $today)
            ->set('note', 'Unrelated edit note')
            ->assertSet('payment_term', $this->codTerm->id)
            ->assertSet('due_date', $today)
            ->dispatch('supplierSelected', $supplierB->id)
            ->assertSet('supplier_id', $supplierB->id)
            ->assertSet('payment_term', $this->net60Term->id)
            ->assertSet('due_date', now()->addDays(60)->format('Y-m-d'));

        $this->assertSame($this->net30Term->id, $supplierA->fresh()->payment_term_id);
    }

    public function test_manual_payment_term_override_persists_on_purchase_edit_without_changing_supplier_default(): void
    {
        $unit = \Modules\Setting\Entities\Unit::create([
            'name' => 'Piece',
            'short_name' => 'PCS',
            'operator' => '*',
            'operation_value' => 1,
        ]);
        $product = \Modules\Product\Entities\Product::create([
            'product_name' => 'Edit Persistence Product',
            'product_code' => 'PUR-EDIT-TERM-01',
            'product_quantity' => 50,
            'setting_id' => $this->setting->id,
            'product_cost' => 10000,
            'product_price' => 15000,
            'product_unit' => 'PCS',
            'unit_id' => $unit->id,
        ]);
        $supplier = Supplier::factory()->create([
            'payment_term_id' => $this->net30Term->id,
            'setting_id' => $this->setting->id,
        ]);
        $purchase = $this->createPurchase($this->net30Term->id, $supplier->id);
        \Modules\Purchase\Entities\PurchaseDetail::create([
            'purchase_id' => $purchase->id,
            'product_id' => $product->id,
            'product_name' => $product->product_name,
            'product_code' => $product->product_code,
            'quantity' => 1,
            'price' => 10000,
            'unit_price' => 10000,
            'sub_total' => 10000,
            'product_discount_amount' => 0,
            'product_discount_type' => 'fixed',
            'product_tax_amount' => 0,
        ]);

        Livewire::test(EditForm::class, ['purchaseId' => $purchase->id])
            ->dispatch('payment-term-changed', $this->codTerm->id)
            ->assertSet('payment_term', $this->codTerm->id)
            ->call('submit', (string) $supplier->id, (string) $this->codTerm->id)
            ->assertHasNoErrors();

        $this->assertSame($this->codTerm->id, $purchase->fresh()->payment_term_id);
        $this->assertSame($this->net30Term->id, $supplier->fresh()->payment_term_id);
    }

    private function createPurchase(?int $paymentTermId, int $supplierId): Purchase
    {
        return Purchase::create([
            'date' => now()->format('Y-m-d'),
            'due_date' => now()->format('Y-m-d'),
            'supplier_id' => $supplierId,
            'total_amount' => 1000,
            'paid_amount' => 0,
            'due_amount' => 1000,
            'status' => Purchase::STATUS_DRAFTED,
            'payment_status' => 'Unpaid',
            'payment_method' => 'Cash',
            'setting_id' => $this->setting->id,
            'payment_term_id' => $paymentTermId,
        ]);
    }

    private function assertDueDateInputValue(string $html, string $expectedValue): void
    {
        $pattern = '/id="due_date"[^>]*value="' . preg_quote($expectedValue, '/') . '"/';
        $this->assertMatchesRegularExpression($pattern, $html);
    }
}
