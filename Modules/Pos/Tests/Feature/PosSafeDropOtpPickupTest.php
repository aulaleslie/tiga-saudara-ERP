<?php

namespace Modules\Pos\Tests\Feature;

use App\Models\User;
use App\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Pos\Entities\PosSession;
use Modules\Pos\Entities\PosTerminal;
use Modules\Pos\Entities\PosTerminalPolicy;
use Modules\Setting\Entities\Setting;
use Modules\Currency\Entities\Currency;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PosSafeDropOtpPickupTest extends TestCase
{
    use RefreshDatabase;

    private TwoFactorService $twoFactorService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoFactorService = app(TwoFactorService::class);

        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        // Create default currency
        Currency::create([
            'currency_name' => 'Rupiah',
            'code' => 'IDR',
            'symbol' => 'Rp',
            'thousand_separator' => '.',
            'decimal_separator' => ',',
            'exchange_rate' => 1,
        ]);

        // Create necessary permissions
        foreach ([
            'pos.access',
            'pos.sell',
            'pos.safeDrops.create',
            'pos.safeDrops.approve',
            'pos.supervisor.approval',
        ] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        // Create roles
        Role::findOrCreate('Cashier', 'web');
        Role::findOrCreate('Supervisor', 'web');
        Role::findOrCreate('Super Admin', 'web');
    }

    private function createSetting(string $name): Setting
    {
        $currency = Currency::first();
        return Setting::create([
            'company_name' => $name,
            'company_email' => strtolower(str_replace(' ', '.', $name)) . '@example.com',
            'company_phone' => '0800000000',
            'company_address' => 'Test Address',
            'default_currency_id' => $currency->id,
            'default_currency_position' => 'prefix',
            'notification_email' => 'notify@example.com',
            'footer_text' => 'Test',
            'pos_enabled' => true,
        ]);
    }

    private function createTerminal(Setting $setting, string $name): PosTerminal
    {
        $terminal = PosTerminal::create([
            'setting_id' => (int) $setting->id,
            'code' => $name,
            'name' => $name,
            'description' => 'Test Terminal',
        ]);

        PosTerminalPolicy::create([
            'terminal_id' => (int) $terminal->id,
            'approval_threshold' => 1000000,
        ]);

        return $terminal;
    }

    private function createPosSession(Setting $setting, PosTerminal $terminal, User $cashier, float $expectedCash = 500000): PosSession
    {
        return PosSession::create([
            'setting_id' => (int) $setting->id,
            'terminal_id' => (int) $terminal->id,
            'opened_by' => (int) $cashier->id,
            'cashier_user_id' => (int) $cashier->id,
            'status' => 'open',
            'opened_at' => now(),
            'expected_cash_total' => $expectedCash,
            'active_marker' => 1,
        ]);
    }

    private function createSupervisorWithTotp(Setting $setting, string $name, string $email): User
    {
        $user = User::create([
            'name' => $name,
            'email' => $email,
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);

        $supervisorRole = Role::where('name', 'Supervisor')->first();
        $user->settings()->attach($setting->id, ['role_id' => $supervisorRole->id]);
        $user->assignRole('Supervisor');
        $user->givePermissionTo(['pos.access', 'pos.safeDrops.approve', 'pos.supervisor.approval']);

        $secret = $this->twoFactorService->generateSecretKey();
        $this->twoFactorService->enableTwoFactor($user, $secret);

        return $user;
    }

    private function createCashier(Setting $setting, string $name, string $email): User
    {
        $user = User::create([
            'name' => $name,
            'email' => $email,
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);

        $cashierRole = Role::where('name', 'Cashier')->firstOrCreate(['name' => 'Cashier']);
        $user->settings()->attach($setting->id, ['role_id' => $cashierRole->id]);
        $user->assignRole('Cashier');
        $user->givePermissionTo(['pos.access', 'pos.sell', 'pos.safeDrops.create']);

        return $user;
    }

    public function test_valid_otp_succeeds()
    {
        $setting = $this->createSetting('Test Setting');
        $terminal = $this->createTerminal($setting, 'Terminal 1');
        $cashier = $this->createCashier($setting, 'Cashier', 'cashier@example.com');
        $this->actingAs($cashier);
        $supervisor = $this->createSupervisorWithTotp($setting, 'Supervisor', 'supervisor@example.com');
        $session = $this->createPosSession($setting, $terminal, $cashier, 500000);

        session(['setting_id' => $setting->id]);

        // Get a valid OTP code
        $validOtp = (new \PragmaRX\Google2FA\Google2FA())->oathTotp(
            (string) $supervisor->two_factor_secret,
            (int) floor(now()->timestamp / 30)
        );

        $response = $this->postJson(route('pos.sessions.pickup', $session->id), [
            'amount' => 100000,
            'supervisor_id' => $supervisor->id,
            'otp_code' => $validOtp,
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('message', 'Pengambilan kas berhasil.');
    }

    public function test_invalid_otp_returns_422()
    {
        $setting = $this->createSetting('Test Setting');
        $terminal = $this->createTerminal($setting, 'Terminal 1');
        $cashier = $this->createCashier($setting, 'Cashier', 'cashier@example.com');
        $this->actingAs($cashier);
        $supervisor = $this->createSupervisorWithTotp($setting, 'Supervisor', 'supervisor@example.com');
        $session = $this->createPosSession($setting, $terminal, $cashier, 500000);

        session(['setting_id' => $setting->id]);

        $response = $this->postJson(route('pos.sessions.pickup', $session->id), [
            'amount' => 100000,
            'supervisor_id' => $supervisor->id,
            'otp_code' => '000000',
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('message', 'Kode OTP tidak valid atau telah kadaluarsa.');
    }

    public function test_supervisor_without_totp_returns_422()
    {
        $setting = $this->createSetting('Test Setting');
        $terminal = $this->createTerminal($setting, 'Terminal 1');
        $cashier = $this->createCashier($setting, 'Cashier', 'cashier@example.com');
        $this->actingAs($cashier);
        
        // Create supervisor without TOTP
        $supervisor = User::create([
            'name' => 'No TOTP Supervisor',
            'email' => 'notp@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);
        $supervisorRole = Role::where('name', 'Supervisor')->first();
        $supervisor->settings()->attach($setting->id, ['role_id' => $supervisorRole->id]);
        $supervisor->assignRole('Supervisor');
        $supervisor->givePermissionTo(['pos.access', 'pos.safeDrops.approve', 'pos.supervisor.approval']);

        $session = $this->createPosSession($setting, $terminal, $cashier, 500000);

        session(['setting_id' => $setting->id]);

        $response = $this->postJson(route('pos.sessions.pickup', $session->id), [
            'amount' => 100000,
            'supervisor_id' => $supervisor->id,
            'otp_code' => '123456',
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('message', 'Supervisor belum mengaktifkan autentikasi dua faktor.');
    }

    public function test_nonexistent_supervisor_returns_422()
    {
        $setting = $this->createSetting('Test Setting');
        $terminal = $this->createTerminal($setting, 'Terminal 1');
        $cashier = $this->createCashier($setting, 'Cashier', 'cashier@example.com');
        $this->actingAs($cashier);
        $session = $this->createPosSession($setting, $terminal, $cashier, 500000);

        session(['setting_id' => $setting->id]);

        $response = $this->postJson(route('pos.sessions.pickup', $session->id), [
            'amount' => 100000,
            'supervisor_id' => 99999,
            'otp_code' => '123456',
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('message', 'Supervisor tidak ditemukan atau tidak aktif.');
    }

    public function test_non_positive_amount_returns_422()
    {
        $setting = $this->createSetting('Test Setting');
        $terminal = $this->createTerminal($setting, 'Terminal 1');
        $cashier = $this->createCashier($setting, 'Cashier', 'cashier@example.com');
        $this->actingAs($cashier);
        $supervisor = $this->createSupervisorWithTotp($setting, 'Supervisor', 'supervisor@example.com');
        $session = $this->createPosSession($setting, $terminal, $cashier, 100000); // Only 100k expected

        session(['setting_id' => $setting->id]);

        $validOtp = (new \PragmaRX\Google2FA\Google2FA())->oathTotp(
            (string) $supervisor->two_factor_secret,
            (int) floor(now()->timestamp / 30)
        );

        $response = $this->postJson(route('pos.sessions.pickup', $session->id), [
            'amount' => 0,
            'supervisor_id' => $supervisor->id,
            'otp_code' => $validOtp,
        ]);

        $response->assertStatus(422);
    }

    public function test_cross_action_otp_reuse_rejected_and_fresh_code_succeeds()
    {
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::create(2026, 12, 2, 14, 0, 0));
        \Illuminate\Support\Facades\Cache::flush();

        \Spatie\Permission\Models\Permission::findOrCreate('pos.cart.clear', 'web');
        $setting = $this->createSetting('Cross Action Store');
        $terminal = $this->createTerminal($setting, 'T-CROSS');
        $cashier = $this->createCashier($setting, 'Cashier Cross', 'cashier.cross@example.com');
        $supervisor = $this->createSupervisorWithTotp($setting, 'Supervisor Cross', 'sup.cross@example.com');
        $supervisor->givePermissionTo('pos.cart.clear');
        $session = $this->createPosSession($setting, $terminal, $cashier, 500000);

        $this->actingAs($cashier);
        session(['setting_id' => $setting->id]);

        $actionRequest = \Modules\Pos\Entities\PosActionApprovalRequest::create([
            'setting_id' => $setting->id,
            'pos_session_id' => $session->id,
            'action_type' => \Modules\Pos\Entities\PosActionApprovalRequest::ACTION_CART_CLEAR,
            'target_type' => 'pos_session',
            'target_id' => $session->id,
            'request_payload' => ['reason' => 'Reset cart'],
            'requested_by' => $cashier->id,
            'status' => \Modules\Pos\Entities\PosActionApprovalRequest::STATUS_PENDING,
        ]);

        $g2fa = new \PragmaRX\Google2FA\Google2FA();
        $otp = $g2fa->oathTotp((string) $supervisor->two_factor_secret, (int) floor(now()->timestamp / 30));

        // 1. Use OTP for CART_CLEAR approval -> succeeds
        $this->postJson(route('pos.sell.approval-requests.approve-otp', ['id' => $actionRequest->id]), [
            'supervisor_id' => $supervisor->id,
            'otp_code' => $otp,
        ])->assertOk();

        // 2. Reuse the exact same OTP for cash pickup -> rejected as OTP_REUSED
        $this->postJson(route('pos.sessions.pickup', $session->id), [
            'amount' => 100000,
            'supervisor_id' => $supervisor->id,
            'otp_code' => $otp,
        ])->assertStatus(422)
            ->assertJsonPath('code', 'OTP_REUSED');

        // 3. Advance 30s -> fresh OTP succeeds for cash pickup
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::create(2026, 12, 2, 14, 0, 35));
        $freshOtp = $g2fa->oathTotp((string) $supervisor->two_factor_secret, (int) floor(now()->timestamp / 30));

        $this->postJson(route('pos.sessions.pickup', $session->id), [
            'amount' => 100000,
            'supervisor_id' => $supervisor->id,
            'otp_code' => $freshOtp,
        ])->assertOk();

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_pickup_failure_rolls_back_approval_and_redacts_otp_in_middleware_log()
    {
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::create(2026, 12, 2, 14, 10, 0));
        \Illuminate\Support\Facades\Cache::flush();

        $setting = $this->createSetting('Rollback Store');
        $terminal = $this->createTerminal($setting, 'T-ROLL');
        $cashier = $this->createCashier($setting, 'Cashier Roll', 'cashier.roll@example.com');
        $supervisor = $this->createSupervisorWithTotp($setting, 'Supervisor Roll', 'sup.roll@example.com');
        $session = $this->createPosSession($setting, $terminal, $cashier, 500000);
        // Remove terminal policy so safe-drop business validation fails inside the transaction
        PosTerminalPolicy::where('terminal_id', $terminal->id)->delete();

        $this->actingAs($cashier);
        session(['setting_id' => $setting->id]);

        $g2fa = new \PragmaRX\Google2FA\Google2FA();
        $otp = $g2fa->oathTotp((string) $supervisor->two_factor_secret, (int) floor(now()->timestamp / 30));

        $loggedContexts = [];
        \Illuminate\Support\Facades\Log::shouldReceive('channel')
            ->with('single')
            ->andReturnSelf();
        \Illuminate\Support\Facades\Log::shouldReceive('info')
            ->andReturnUsing(function ($message, $context = []) use (&$loggedContexts) {
                $loggedContexts[] = $context;
            });
        \Illuminate\Support\Facades\Log::shouldReceive('warning')->andReturnNull();
        \Illuminate\Support\Facades\Log::shouldReceive('error')->andReturnNull();

        $this->postJson(route('pos.sessions.pickup', $session->id), [
            'amount' => 100000,
            'supervisor_id' => $supervisor->id,
            'otp_code' => $otp,
        ])->assertStatus(403);

        // No orphan APPROVED audit record was committed
        $this->assertSame(0, \Modules\Pos\Entities\PosSupervisorApproval::where('approval_result', 'APPROVED')->count());

        // Middleware log must NOT contain the submitted OTP code
        $this->assertNotEmpty($loggedContexts);
        $this->assertStringNotContainsString($otp, json_encode($loggedContexts));

        \Illuminate\Support\Carbon::setTestNow();
    }
}
