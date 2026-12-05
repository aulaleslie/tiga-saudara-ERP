<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Documents\DetailReturnContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Modules\Currency\Entities\Currency;
use Modules\People\Entities\Customer;
use Modules\People\Entities\Supplier;
use Modules\Purchase\Entities\Purchase;
use Modules\Purchase\Support\PurchaseDetailActionResolver;
use Modules\Sale\Entities\Sale;
use Modules\Sale\Support\SaleDetailActionResolver;
use Modules\Setting\Entities\Setting;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DetailWorkflowActionsAndReturnContextTest extends TestCase
{
    use RefreshDatabase;

    private Setting $businessA;
    private Setting $businessB;
    private Setting $businessC;
    private Customer $customer;
    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $currency = Currency::create([
            'currency_name' => 'Rupiah',
            'code' => 'IDR',
            'symbol' => 'Rp',
            'thousand_separator' => '.',
            'decimal_separator' => ',',
            'exchange_rate' => 1,
        ]);

        $this->businessA = Setting::create([
            'company_name' => 'Business Alpha',
            'company_email' => 'alpha@example.test',
            'company_phone' => '0811111111',
            'company_address' => 'Address Alpha',
            'notification_email' => 'notif-a@example.test',
            'footer_text' => 'Footer A',
            'default_currency_id' => $currency->id,
            'default_currency_position' => 'prefix',
            'is_pkp' => true,
        ]);

        $this->businessB = Setting::create([
            'company_name' => 'Business Beta',
            'company_email' => 'beta@example.test',
            'company_phone' => '0822222222',
            'company_address' => 'Address Beta',
            'notification_email' => 'notif-b@example.test',
            'footer_text' => 'Footer B',
            'default_currency_id' => $currency->id,
            'default_currency_position' => 'prefix',
            'is_pkp' => false,
        ]);

        $this->businessC = Setting::create([
            'company_name' => 'Business Gamma',
            'company_email' => 'gamma@example.test',
            'company_phone' => '0833333333',
            'company_address' => 'Address Gamma',
            'notification_email' => 'notif-c@example.test',
            'footer_text' => 'Footer C',
            'default_currency_id' => $currency->id,
            'default_currency_position' => 'prefix',
            'is_pkp' => true,
        ]);

        $this->customer = Customer::create([
            'customer_name' => 'Customer One',
            'customer_email' => 'cust@example.test',
            'customer_phone' => '0812345678',
            'city' => 'Jakarta',
            'country' => 'Indonesia',
            'address' => 'Jl. Customer 1',
        ]);

        $this->supplier = Supplier::create([
            'supplier_name' => 'Supplier One',
            'supplier_email' => 'supp@example.test',
            'supplier_phone' => '0898765432',
            'city' => 'Bandung',
            'country' => 'Indonesia',
            'address' => 'Jl. Supplier 1',
            'setting_id' => $this->businessB->id,
        ]);

        foreach (require base_path('app/Config/Permissions.php') as $group) {
            foreach (array_keys($group) as $permission) {
                Permission::findOrCreate($permission, 'web');
            }
        }
        Permission::findOrCreate('documents.business.override', 'web');
    }

    private function makeUser(array $permissions, array $settingIds): User
    {
        $role = Role::create(['name' => 'Role-' . uniqid(), 'guard_name' => 'web']);
        $role->syncPermissions($permissions);

        $user = User::factory()->create();
        $user->assignRole($role);

        $pivot = [];
        foreach ($settingIds as $id) {
            $pivot[$id] = ['role_id' => $role->id];
        }
        $user->settings()->attach($pivot);

        return $user;
    }

    private function makeSale(int $settingId, string $status, ?string $archivedAt = null): Sale
    {
        return Sale::create([
            'date' => now()->toDateString(),
            'reference' => 'SL-' . uniqid(),
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->customer_name,
            'tax_percentage' => 0,
            'tax_amount' => 0,
            'discount_percentage' => 0,
            'discount_amount' => 0,
            'shipping_amount' => 0,
            'total_amount' => 100000,
            'paid_amount' => 0,
            'due_amount' => 100000,
            'status' => $status,
            'payment_status' => 'Unpaid',
            'payment_method' => 'Cash',
            'setting_id' => $settingId,
            'archived_at' => $archivedAt,
        ]);
    }

    private function makePurchase(int $settingId, string $status, ?string $archivedAt = null): Purchase
    {
        return Purchase::create([
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'reference' => 'PR-' . uniqid(),
            'supplier_id' => $this->supplier->id,
            'supplier_name' => $this->supplier->supplier_name,
            'tax_percentage' => 0,
            'tax_amount' => 0,
            'discount_percentage' => 0,
            'discount_amount' => 0,
            'shipping_amount' => 0,
            'total_amount' => 100000,
            'paid_amount' => 0,
            'due_amount' => 100000,
            'status' => $status,
            'payment_status' => 'Unpaid',
            'payment_method' => 'Cash',
            'setting_id' => $settingId,
            'archived_at' => $archivedAt,
        ]);
    }

    public function test_sale_and_purchase_action_resolvers_enforce_business_and_lifecycle_rules(): void
    {
        $user = $this->makeUser(
            [
                'documents.business.override',
                'sales.show', 'sales.edit', 'sales.approval', 'sales.delete', 'sales.archive',
                'purchases.show', 'purchases.update', 'purchases.approval', 'purchases.delete', 'purchases.archive', 'purchases.create',
            ],
            [$this->businessA->id, $this->businessB->id]
        );
        $this->actingAs($user);
        session(['setting_id' => $this->businessA->id]);

        $saleResolver = app(SaleDetailActionResolver::class);
        $purchaseResolver = app(PurchaseDetailActionResolver::class);

        $draftSaleB = $this->makeSale($this->businessB->id, 'DRAFTED');
        $saleActions = $saleResolver->resolve($user, $draftSaleB, 'global');
        $this->assertTrue($saleActions['can_submit_approval']);
        $this->assertTrue($saleActions['can_delete']);
        $this->assertFalse($saleActions['can_approve']);
        $this->assertFalse($saleActions['can_archive']);

        $draftSaleC = $this->makeSale($this->businessC->id, 'DRAFTED');
        $saleActionsC = $saleResolver->resolve($user, $draftSaleC, 'global');
        $this->assertFalse($saleActionsC['can_submit_approval']);
        $this->assertFalse($saleActionsC['can_delete']);

        $approvedPurchaseB = $this->makePurchase($this->businessB->id, 'APPROVED');
        $purchaseActions = $purchaseResolver->resolve($user, $approvedPurchaseB, 'global');
        $this->assertTrue($purchaseActions['can_archive']);
        $this->assertTrue($purchaseActions['can_duplicate']);
        $this->assertFalse($purchaseActions['can_delete']);
        $this->assertFalse($purchaseActions['can_submit_approval']);
    }

    public function test_cross_business_delete_and_archive_succeed_for_assigned_business_and_reject_unassigned(): void
    {
        $user = $this->makeUser(
            ['documents.business.override', 'sales.delete', 'sales.access', 'purchases.delete', 'purchases.access'],
            [$this->businessA->id, $this->businessB->id]
        );

        $draftSaleB = $this->makeSale($this->businessB->id, 'DRAFTED');
        $draftSaleC = $this->makeSale($this->businessC->id, 'DRAFTED');

        // Assigned foreign business succeeds and falls back to sales.index without changing session
        $response = $this->actingAs($user)
            ->withSession(['setting_id' => $this->businessA->id])
            ->delete(route('sales.destroy', $draftSaleB->id), ['return_context' => 'global']);

        $response->assertRedirect(route('sales.index'));
        $this->assertDatabaseMissing('sales', ['id' => $draftSaleB->id]);
        $this->assertEquals($this->businessA->id, session('setting_id'));

        // Unassigned business C is rejected without deleting
        $this->actingAs($user)
            ->withSession(['setting_id' => $this->businessA->id])
            ->delete(route('sales.destroy', $draftSaleC->id))
            ->assertForbidden();
        $this->assertDatabaseHas('sales', ['id' => $draftSaleC->id]);

        // Purchase delete in assigned foreign business
        $draftPurchaseB = $this->makePurchase($this->businessB->id, 'DRAFTED');
        $purchaseResponse = $this->actingAs($user)
            ->withSession(['setting_id' => $this->businessA->id])
            ->delete(route('purchases.destroy', $draftPurchaseB->id), ['return_context' => 'global']);

        $purchaseResponse->assertRedirect(route('purchases.index'));
        $this->assertDatabaseMissing('purchases', ['id' => $draftPurchaseB->id]);
        $this->assertEquals($this->businessA->id, session('setting_id'));
    }

    public function test_detail_return_context_validates_and_rejects_tampered_or_external_targets(): void
    {
        $user = $this->makeUser(
            ['documents.business.override', 'sales.show', 'sales.access'],
            [$this->businessA->id, $this->businessB->id]
        );
        $this->actingAs($user);
        session(['setting_id' => $this->businessA->id]);

        $saleB = $this->makeSale($this->businessB->id, 'APPROVED');

        // Tampered / external URL values are rejected (fromRequest returns null)
        $tampered = Request::create('/test', 'POST', [
            'return_doc_type' => 'https://evil.example.com',
            'return_doc_id' => '1',
            'return_context' => 'global',
        ]);
        $this->assertNull(DetailReturnContext::fromRequest($tampered));

        // Invalid doc id rejected
        $invalidId = Request::create('/test', 'POST', [
            'return_doc_type' => 'sale',
            'return_doc_id' => '../admin',
            'return_context' => 'global',
        ]);
        $this->assertNull(DetailReturnContext::fromRequest($invalidId));

        // Valid foreign sale returns to sales.global.show
        $valid = Request::create('/test', 'POST', DetailReturnContext::params('sale', $saleB->id, 'global'));
        $parsed = DetailReturnContext::fromRequest($valid);
        $this->assertNotNull($parsed);
        $this->assertSame(
            route('sales.global.show', $saleB->id),
            DetailReturnContext::resolveRedirectUrl($parsed, 'sale', route('sales.index'), $user)
        );

        // Mismatched doc type falls back to defaultUrl
        $this->assertSame(
            route('purchases.index'),
            DetailReturnContext::resolveRedirectUrl($parsed, 'purchase', route('purchases.index'), $user)
        );
    }

    public function test_cross_business_purchase_edit_payments_ajax_fulfillment_and_correction_endpoints(): void
    {
        $user = $this->makeUser(
            [
                'documents.business.override',
                'purchases.show', 'purchases.update', 'purchases.receive', 'purchases.received.correct',
                'purchasePayments.access', 'purchasePayments.create',
                'sales.show', 'sales.dispatch',
            ],
            [$this->businessA->id, $this->businessB->id]
        );

        $draftPurchaseB = $this->makePurchase($this->businessB->id, 'DRAFTED');
        $draftPurchaseC = $this->makePurchase($this->businessC->id, 'DRAFTED');
        $approvedPurchaseB = $this->makePurchase($this->businessB->id, 'APPROVED');
        $receivedPurchaseB = $this->makePurchase($this->businessB->id, 'RECEIVED');
        $receivedPurchaseC = $this->makePurchase($this->businessC->id, 'RECEIVED');
        $approvedSaleB = $this->makeSale($this->businessB->id, 'APPROVED');
        $approvedSaleC = $this->makeSale($this->businessC->id, 'APPROVED');

        // Purchase edit
        $this->actingAs($user)
            ->withSession(['setting_id' => $this->businessA->id])
            ->get(route('purchases.edit', $draftPurchaseB->id))
            ->assertOk();

        $this->actingAs($user)
            ->withSession(['setting_id' => $this->businessA->id])
            ->get(route('purchases.edit', $draftPurchaseC->id))
            ->assertForbidden();

        // Purchase payment-table AJAX endpoint
        $this->actingAs($user)
            ->withSession(['setting_id' => $this->businessA->id])
            ->get(route('datatable.purchase_payments', $receivedPurchaseB->id))
            ->assertOk();

        $this->actingAs($user)
            ->withSession(['setting_id' => $this->businessA->id])
            ->get(route('datatable.purchase_payments', $receivedPurchaseC->id))
            ->assertNotFound();

        // Purchase single-payment create
        $this->actingAs($user)
            ->withSession(['setting_id' => $this->businessA->id])
            ->get(route('purchase-payments.create', $receivedPurchaseB->id))
            ->assertOk();

        $this->actingAs($user)
            ->withSession(['setting_id' => $this->businessA->id])
            ->get(route('purchase-payments.create', $receivedPurchaseC->id))
            ->assertNotFound();

        // Purchase receive & Sale dispatch
        $this->actingAs($user)
            ->withSession(['setting_id' => $this->businessA->id])
            ->get(route('purchases.receive', $approvedPurchaseB->id))
            ->assertOk();

        $this->actingAs($user)
            ->withSession(['setting_id' => $this->businessA->id])
            ->get(route('sales.dispatch', $approvedSaleB->id))
            ->assertOk();

        $this->actingAs($user)
            ->withSession(['setting_id' => $this->businessA->id])
            ->get(route('sales.dispatch', $approvedSaleC->id))
            ->assertForbidden();

        // Correction policy
        $this->actingAs($user);
        session(['setting_id' => $this->businessA->id]);
        $this->assertTrue($user->can('correct', $receivedPurchaseB));
        $this->assertFalse($user->can('correct', $receivedPurchaseC));
    }

    public function test_sale_status_transition_enforces_transition_specific_permission_and_current_state(): void
    {
        $editOnlyUser = $this->makeUser(
            ['documents.business.override', 'sales.edit'],
            [$this->businessA->id, $this->businessB->id]
        );
        $approverUser = $this->makeUser(
            ['documents.business.override', 'sales.approval'],
            [$this->businessA->id, $this->businessB->id]
        );

        $waitingSaleB = $this->makeSale($this->businessB->id, 'WAITING_APPROVAL');

        // Edit-only user cannot approve or reject a WAITING_APPROVAL sale
        $this->actingAs($editOnlyUser)
            ->withSession(['setting_id' => $this->businessA->id])
            ->patch(route('sales.updateStatus', $waitingSaleB->id), ['status' => 'APPROVED'])
            ->assertForbidden();
        $this->assertSame('WAITING_APPROVAL', $waitingSaleB->fresh()->status);

        $this->actingAs($editOnlyUser)
            ->withSession(['setting_id' => $this->businessA->id])
            ->patch(route('sales.updateStatus', $waitingSaleB->id), ['status' => 'REJECTED'])
            ->assertForbidden();
        $this->assertSame('WAITING_APPROVAL', $waitingSaleB->fresh()->status);

        // Approver can approve WAITING_APPROVAL sale
        $this->actingAs($approverUser)
            ->withSession(['setting_id' => $this->businessA->id])
            ->patch(route('sales.updateStatus', $waitingSaleB->id), ['status' => 'APPROVED'])
            ->assertRedirect();
        $this->assertSame('APPROVED', $waitingSaleB->fresh()->status);

        // Cannot re-submit an APPROVED sale to WAITING_APPROVAL
        $this->actingAs($editOnlyUser)
            ->withSession(['setting_id' => $this->businessA->id])
            ->patch(route('sales.updateStatus', $waitingSaleB->id), ['status' => 'WAITING_APPROVAL'])
            ->assertForbidden();
    }
}
