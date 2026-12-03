<?php

namespace Modules\Pos\Tests\Unit;

use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Currency\Entities\Currency;
use Modules\Pos\Entities\PosActionApprovalRequest;
use Modules\Pos\Services\PosActionApprovalPolicyService;
use Modules\Setting\Entities\Setting;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PosActionApprovalPolicyServiceTest extends TestCase
{
    use RefreshDatabase;

    private PosActionApprovalPolicyService $policy;
    private Setting $setting;
    private Role $staffRole;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = new PosActionApprovalPolicyService();

        $currency = Currency::create([
            'currency_name' => 'Rupiah',
            'code' => 'IDR',
            'symbol' => 'Rp',
            'thousand_separator' => '.',
            'decimal_separator' => ',',
            'exchange_rate' => 1,
        ]);

        $this->setting = Setting::create([
            'company_name' => 'Test Biz',
            'company_email' => 'test@example.com',
            'company_phone' => '0800000000',
            'company_address' => 'Address',
            'default_currency_id' => $currency->id,
            'default_currency_position' => 'prefix',
            'notification_email' => 'notify@example.com',
            'footer_text' => 'Footer',
            'document_prefix' => 'DOC',
            'purchase_prefix_document' => 'PO',
            'sale_prefix_document' => 'SO',
            'pos_enabled' => true,
            'is_pkp' => true,
        ]);

        $permissions = [
            'pos.supervisor.approval',
            'pos.cart.clear',
            'pos.cart.line.remove',
            'pos.cart.line.reduce',
            'pos.overrides.price',
            'pos.void',
            'pos.checkout.debt',
            'pos.checkout.debt.request',
            'pos.returns.payout',
            'pos.returns.payout.request',
            'pos.safeDrops.approve',
        ];

        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        Role::findOrCreate('Super Admin', 'web');
        $this->staffRole = Role::findOrCreate('POS Staff', 'web');
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: ?string}>
     */
    public static function activeActionMatrixProvider(): array
    {
        return [
            'CART_CLEAR' => [PosActionApprovalRequest::ACTION_CART_CLEAR, 'pos.cart.clear', null],
            'LINE_REMOVE' => [PosActionApprovalRequest::ACTION_LINE_REMOVE, 'pos.cart.line.remove', null],
            'QTY_REDUCE' => [PosActionApprovalRequest::ACTION_QTY_REDUCE, 'pos.cart.line.reduce', null],
            'LINE_UNIT_PRICE_OVERRIDE' => [PosActionApprovalRequest::ACTION_LINE_UNIT_PRICE_OVERRIDE, 'pos.overrides.price', null],
            'LINE_TOTAL_OVERRIDE' => [PosActionApprovalRequest::ACTION_LINE_TOTAL_OVERRIDE, 'pos.overrides.price', null],
            'TRANSACTION_CANCEL' => [PosActionApprovalRequest::ACTION_TRANSACTION_CANCEL, 'pos.void', null],
            'CHECKOUT_AS_DEBT' => [PosActionApprovalRequest::ACTION_CHECKOUT_AS_DEBT, 'pos.checkout.debt', 'pos.checkout.debt.request'],
            'RETURN_REFUND_PAYOUT' => [PosActionApprovalRequest::ACTION_RETURN_REFUND_PAYOUT, 'pos.returns.payout', 'pos.returns.payout.request'],
        ];
    }

    /**
     * @dataProvider activeActionMatrixProvider
     */
    public function test_eight_action_permission_matrix(string $actionType, string $directPermission, ?string $requestPermission): void
    {
        $this->assertSame($directPermission, $this->policy->directPermissionForAction($actionType));

        // 1. User with only direct permission: has direct authority, cannot approve without pos.supervisor.approval
        $directUser = User::factory()->create(['is_active' => true]);
        $directUser->settings()->attach($this->setting->id, ['role_id' => $this->staffRole->id]);
        $directUser->givePermissionTo($directPermission);

        $this->assertTrue($this->policy->hasDirectAuthority($directUser, $actionType));
        $this->assertFalse($this->policy->canApproveAction($directUser, $actionType, $this->setting->id));

        // 2. User with supervisory permission alone: denied direct and approval
        $supOnly = User::factory()->create([
            'is_active' => true,
            'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
            'two_factor_confirmed_at' => now(),
        ]);
        $supOnly->settings()->attach($this->setting->id, ['role_id' => $this->staffRole->id]);
        $supOnly->givePermissionTo('pos.supervisor.approval');

        $this->assertFalse($this->policy->hasDirectAuthority($supOnly, $actionType));
        $this->assertFalse($this->policy->canApproveAction($supOnly, $actionType, $this->setting->id));
        $this->assertFalse($this->policy->canApproveActionWithOtp($supOnly, $actionType, $this->setting->id));

        // 3. User with supervisory + direct action permission: allowed queue, and OTP only when TOTP confirmed
        $eligible = User::factory()->create(['is_active' => true]);
        $eligible->settings()->attach($this->setting->id, ['role_id' => $this->staffRole->id]);
        $eligible->givePermissionTo(['pos.supervisor.approval', $directPermission]);

        $this->assertTrue($this->policy->canApproveAction($eligible, $actionType, $this->setting->id));
        $this->assertFalse($this->policy->canApproveActionWithOtp($eligible, $actionType, $this->setting->id));

        $eligible->forceFill([
            'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->assertTrue($this->policy->canApproveActionWithOtp($eligible, $actionType, $this->setting->id));

        // 4. Request permissions for debt/payout
        if ($requestPermission !== null) {
            $noPermUser = User::factory()->create(['is_active' => true]);
            try {
                $this->policy->assertRequesterCanCreateRequest($noPermUser, $actionType);
                $this->fail('Expected DomainException for user without request permission');
            } catch (DomainException $e) {
                $this->assertContains($e->getMessage(), ['DEBT_PERMISSION_REQUIRED', 'REFUND_PAYOUT_PERMISSION_REQUIRED']);
            }

            $requestOnlyUser = User::factory()->create(['is_active' => true]);
            $requestOnlyUser->givePermissionTo($requestPermission);
            $this->policy->assertRequesterCanCreateRequest($requestOnlyUser, $actionType);
            $this->assertFalse($this->policy->hasDirectAuthority($requestOnlyUser, $actionType));
        }

        // 5. Super Admin bypasses setting and permission checks, but still needs confirmed TOTP for OTP
        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole('Super Admin');

        $this->assertTrue($this->policy->hasDirectAuthority($superAdmin, $actionType));
        $this->assertTrue($this->policy->canApproveAction($superAdmin, $actionType, $this->setting->id));
        $this->assertFalse($this->policy->canApproveActionWithOtp($superAdmin, $actionType, $this->setting->id));

        $superAdmin->forceFill([
            'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->assertTrue($this->policy->canApproveActionWithOtp($superAdmin, $actionType, $this->setting->id));
    }

    public function test_retired_and_unknown_actions_are_rejected(): void
    {
        foreach (PosActionApprovalRequest::RETIRED_ACTIONS as $retired) {
            try {
                $this->policy->directPermissionForAction($retired);
                $this->fail("Expected ACTION_RETIRED for {$retired}");
            } catch (DomainException $e) {
                $this->assertSame('ACTION_RETIRED', $e->getMessage());
            }
        }

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Invalid action type.');
        $this->policy->directPermissionForAction('UNKNOWN_ACTION');
    }

    public function test_otp_replay_state_unique_identity_and_historical_queue_fallback(): void
    {
        $supervisor = User::factory()->create(['is_active' => true]);

        \Modules\Pos\Entities\PosSupervisorOtpState::create([
            'supervisor_id' => $supervisor->id,
            'enrollment_fingerprint' => str_repeat('a', 64),
            'last_accepted_step' => 100,
            'last_accepted_at' => now(),
        ]);

        $duplicateFailed = false;
        try {
            \Modules\Pos\Entities\PosSupervisorOtpState::create([
                'supervisor_id' => $supervisor->id,
                'enrollment_fingerprint' => str_repeat('a', 64),
                'last_accepted_step' => 101,
                'last_accepted_at' => now(),
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            $duplicateFailed = true;
        }
        $this->assertTrue($duplicateFailed, 'Duplicate supervisor_id + enrollment_fingerprint must be rejected');

        // Historical null authorization_method falls back to QUEUE
        $historicalRequest = new PosActionApprovalRequest(['authorization_method' => null]);
        $this->assertSame(PosActionApprovalRequest::METHOD_QUEUE, $historicalRequest->effectiveAuthorizationMethod());

        $otpRequest = new PosActionApprovalRequest(['authorization_method' => PosActionApprovalRequest::METHOD_OTP]);
        $this->assertSame(PosActionApprovalRequest::METHOD_OTP, $otpRequest->effectiveAuthorizationMethod());
    }
}
