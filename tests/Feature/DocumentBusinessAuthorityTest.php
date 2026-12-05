<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Documents\DocumentBusinessAuthority;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Purchase\Entities\Purchase;
use Modules\Sale\Entities\Sale;
use Modules\Setting\Entities\Setting;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DocumentBusinessAuthorityTest extends TestCase
{
    use RefreshDatabase;

    private Setting $businessA;
    private Setting $businessB;
    private Setting $businessC;
    private Role $staffRole;
    private DocumentBusinessAuthority $authority;

    protected function setUp(): void
    {
        parent::setUp();

        $this->authority = app(DocumentBusinessAuthority::class);

        $this->businessA = Setting::create([
            'company_name' => 'Business A',
            'company_email' => 'a@example.test',
            'company_phone' => '0811111111',
            'company_address' => 'Address A',
            'notification_email' => 'notif-a@example.test',
            'footer_text' => 'Footer A',
            'default_currency_id' => 1,
            'default_currency_position' => 'prefix',
            'is_pkp' => true,
        ]);

        $this->businessB = Setting::create([
            'company_name' => 'Business B',
            'company_email' => 'b@example.test',
            'company_phone' => '0822222222',
            'company_address' => 'Address B',
            'notification_email' => 'notif-b@example.test',
            'footer_text' => 'Footer B',
            'default_currency_id' => 1,
            'default_currency_position' => 'prefix',
            'is_pkp' => false,
        ]);

        $this->businessC = Setting::create([
            'company_name' => 'Business C',
            'company_email' => 'c@example.test',
            'company_phone' => '0833333333',
            'company_address' => 'Address C',
            'notification_email' => 'notif-c@example.test',
            'footer_text' => 'Footer C',
            'default_currency_id' => 1,
            'default_currency_position' => 'prefix',
            'is_pkp' => true,
        ]);

        foreach ([
            'documents.business.override',
            'sales.show',
            'sales.edit',
            'sales.delete',
            'salePayments.global.access',
            'globalSalesSearch.access',
            'purchases.show',
            'purchases.update',
            'purchases.delete',
            'purchases.archive',
            'purchasePayments.global.access',
        ] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        Role::findOrCreate('Super Admin', 'web');
        $this->staffRole = Role::findOrCreate('Staff', 'web');
    }

    private function attachBusinesses(User $user, array $settingIds): void
    {
        $pivot = [];
        foreach ($settingIds as $id) {
            $pivot[$id] = ['role_id' => $this->staffRole->id];
        }
        $user->settings()->attach($pivot);
    }

    public function test_override_user_can_inspect_assigned_foreign_business_without_global_payment_permission(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo(['documents.business.override', 'sales.show', 'purchases.show']);
        $this->attachBusinesses($user, [$this->businessA->id, $this->businessB->id]);

        session(['setting_id' => $this->businessA->id]);

        $saleB = new Sale(['setting_id' => $this->businessB->id]);
        $saleC = new Sale(['setting_id' => $this->businessC->id]);
        $purchaseB = new Purchase(['setting_id' => $this->businessB->id]);
        $purchaseC = new Purchase(['setting_id' => $this->businessC->id]);

        $this->assertTrue($this->authority->canViewSaleGeneralGlobal($user, $saleB));
        $this->assertFalse($this->authority->canViewSaleGeneralGlobal($user, $saleC));
        $this->assertTrue($this->authority->canViewPurchaseGeneralGlobal($user, $purchaseB));
        $this->assertFalse($this->authority->canViewPurchaseGeneralGlobal($user, $purchaseC));
    }

    public function test_super_admin_can_access_any_existing_business(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('Super Admin');
        $admin->givePermissionTo(['sales.show', 'sales.edit', 'purchases.show', 'purchases.update']);

        session(['setting_id' => $this->businessA->id]);

        $saleC = new Sale(['setting_id' => $this->businessC->id]);
        $purchaseC = new Purchase(['setting_id' => $this->businessC->id]);

        $this->assertTrue($this->authority->canAccessCrossBusiness($admin, $this->businessC->id));
        $this->assertTrue($this->authority->canViewSaleGeneralGlobal($admin, $saleC));
        $this->assertTrue($this->authority->canPerformSaleAction($admin, $saleC, 'sales.edit'));
        $this->assertTrue($this->authority->canViewPurchaseGeneralGlobal($admin, $purchaseC));
        $this->assertTrue($this->authority->canPerformPurchaseAction($admin, $purchaseC, 'purchases.update'));
    }

    public function test_override_permission_alone_does_not_grant_missing_action_permissions(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo(['documents.business.override', 'sales.show', 'purchases.show']);
        $this->attachBusinesses($user, [$this->businessA->id, $this->businessB->id]);

        session(['setting_id' => $this->businessA->id]);

        $saleB = new Sale(['setting_id' => $this->businessB->id]);
        $purchaseB = new Purchase(['setting_id' => $this->businessB->id]);

        $this->assertFalse($this->authority->canPerformSaleAction($user, $saleB, 'sales.edit'));
        $this->assertFalse($this->authority->canPerformSaleAction($user, $saleB, 'sales.delete'));
        $this->assertFalse($this->authority->canPerformPurchaseAction($user, $purchaseB, 'purchases.update'));
        $this->assertFalse($this->authority->canPerformPurchaseAction($user, $purchaseB, 'purchases.delete'));
    }

    public function test_legacy_global_metadata_privileges_work_in_global_payment_context_only(): void
    {
        $paymentEditor = User::factory()->create();
        $paymentEditor->givePermissionTo([
            'salePayments.global.access',
            'sales.edit',
            'purchasePayments.global.access',
            'purchases.update',
        ]);
        $this->attachBusinesses($paymentEditor, [$this->businessA->id]);

        session(['setting_id' => $this->businessA->id]);

        $saleB = new Sale(['setting_id' => $this->businessB->id]);
        $archivedSaleB = new Sale(['setting_id' => $this->businessB->id, 'archived_at' => now()]);
        $purchaseB = new Purchase(['setting_id' => $this->businessB->id]);
        $archivedPurchaseB = new Purchase(['setting_id' => $this->businessB->id, 'archived_at' => now()]);

        // Legacy global metadata privilege in global-payment context
        $this->assertTrue($this->authority->canEditSaleInlineMetadata($paymentEditor, $saleB, true));
        $this->assertFalse($this->authority->canEditSaleInlineMetadata($paymentEditor, $archivedSaleB, true));
        $this->assertTrue($this->authority->canEditPurchaseInlineMetadata($paymentEditor, $purchaseB, true));
        $this->assertFalse($this->authority->canEditPurchaseInlineMetadata($paymentEditor, $archivedPurchaseB, true));

        // Outside global-payment context, user lacks documents.business.override + businessB assignment
        $this->assertFalse($this->authority->canEditSaleInlineMetadata($paymentEditor, $saleB, false));
        $this->assertFalse($this->authority->canEditPurchaseInlineMetadata($paymentEditor, $purchaseB, false));
        $this->assertFalse($this->authority->canPerformSaleAction($paymentEditor, $saleB, 'sales.edit'));
        $this->assertFalse($this->authority->canPerformPurchaseAction($paymentEditor, $purchaseB, 'purchases.update'));
    }

    public function test_archived_purchase_requires_archive_permission(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo(['documents.business.override', 'purchases.show']);
        $this->attachBusinesses($user, [$this->businessA->id, $this->businessB->id]);

        session(['setting_id' => $this->businessA->id]);

        $archivedPurchaseB = new Purchase(['setting_id' => $this->businessB->id, 'archived_at' => now()]);

        $this->assertFalse($this->authority->canViewPurchaseGeneralGlobal($user, $archivedPurchaseB));

        $user->givePermissionTo('purchases.archive');
        $this->assertTrue($this->authority->canViewPurchaseGeneralGlobal($user, $archivedPurchaseB));
    }
}
