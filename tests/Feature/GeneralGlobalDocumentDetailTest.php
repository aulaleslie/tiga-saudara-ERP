<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Currency\Entities\Currency;
use Modules\People\Entities\Customer;
use Modules\People\Entities\Supplier;
use Modules\Purchase\Entities\Purchase;
use Modules\Sale\Entities\Sale;
use Modules\Setting\Entities\Setting;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GeneralGlobalDocumentDetailTest extends TestCase
{
    use RefreshDatabase;

    private Setting $businessA;
    private Setting $businessB;
    private Setting $businessC;
    private Customer $customer;
    private Supplier $supplier;
    private Role $staffRole;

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

        $this->staffRole = Role::findOrCreate('Staff', 'web');
    }

    private function createUserWithBusinesses(array $permissions, array $settingIds): User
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

    private function createSale(int $settingId, string $status, ?string $archivedAt = null): Sale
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

    private function createPurchase(int $settingId, string $status, ?string $archivedAt = null): Purchase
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

    public function test_override_user_can_view_foreign_sales_across_lifecycle_states_without_changing_session_business(): void
    {
        $user = $this->createUserWithBusinesses(
            ['documents.business.override', 'sales.show'],
            [$this->businessA->id, $this->businessB->id]
        );

        foreach ([
            'DRAFTED',
            'WAITING_APPROVAL',
            'REJECTED',
            'APPROVED',
            'DISPATCHED',
        ] as $status) {
            $sale = $this->createSale($this->businessB->id, $status);

            $response = $this->actingAs($user)
                ->withSession(['setting_id' => $this->businessA->id])
                ->get(route('sales.global.show', $sale->id));

            $response->assertOk();
            $response->assertSee('BUSINESS BETA');
            $this->assertEquals($this->businessA->id, session('setting_id'));
        }

        // Unassigned business C is forbidden
        $saleC = $this->createSale($this->businessC->id, 'DRAFTED');
        $this->actingAs($user)
            ->withSession(['setting_id' => $this->businessA->id])
            ->get(route('sales.global.show', $saleC->id))
            ->assertForbidden();
    }

    public function test_override_user_can_view_foreign_purchases_across_lifecycle_and_archive_rules(): void
    {
        $user = $this->createUserWithBusinesses(
            ['documents.business.override', 'purchases.show'],
            [$this->businessA->id, $this->businessB->id]
        );

        foreach ([
            'DRAFTED',
            'WAITING_APPROVAL',
            'REJECTED',
            'APPROVED',
            'RECEIVED',
        ] as $status) {
            $purchase = $this->createPurchase($this->businessB->id, $status);

            $response = $this->actingAs($user)
                ->withSession(['setting_id' => $this->businessA->id])
                ->get(route('purchases.global.show', $purchase->id));

            $response->assertOk();
            $response->assertSee('BUSINESS BETA');
            $this->assertEquals($this->businessA->id, session('setting_id'));
        }

        // Archived purchase denied without purchases.archive
        $archivedPurchase = $this->createPurchase($this->businessB->id, 'RECEIVED', now()->toDateTimeString());
        $this->actingAs($user)
            ->withSession(['setting_id' => $this->businessA->id])
            ->get(route('purchases.global.show', $archivedPurchase->id))
            ->assertForbidden();

        // Allowed once purchases.archive is granted
        $user->roles()->first()->givePermissionTo('purchases.archive');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($user->fresh())
            ->withSession(['setting_id' => $this->businessA->id])
            ->get(route('purchases.global.show', $archivedPurchase->id))
            ->assertOk();
    }

    public function test_payment_only_user_cannot_inspect_drafts_on_global_payment_or_general_global_routes(): void
    {
        $paymentOnlyUser = $this->createUserWithBusinesses(
            ['salePayments.global.access', 'purchasePayments.global.access'],
            [$this->businessA->id]
        );

        $draftSaleB = $this->createSale($this->businessB->id, 'DRAFTED');
        $draftPurchaseB = $this->createPurchase($this->businessB->id, 'DRAFTED');

        $this->actingAs($paymentOnlyUser)
            ->withSession(['setting_id' => $this->businessA->id])
            ->get(route('sales.global.show', $draftSaleB->id))
            ->assertForbidden();

        $this->actingAs($paymentOnlyUser)
            ->withSession(['setting_id' => $this->businessA->id])
            ->get(route('sales.global-payments.show', $draftSaleB->id))
            ->assertNotFound();

        $this->actingAs($paymentOnlyUser)
            ->withSession(['setting_id' => $this->businessA->id])
            ->get(route('purchases.global.show', $draftPurchaseB->id))
            ->assertForbidden();

        $this->actingAs($paymentOnlyUser)
            ->withSession(['setting_id' => $this->businessA->id])
            ->get(route('purchases.global-payments.show', $draftPurchaseB->id))
            ->assertNotFound();
    }
}
