<?php

namespace Modules\Pos\Tests\Feature;

use App\Models\User;
use App\Services\TwoFactorService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Modules\Currency\Entities\Currency;
use Modules\Pos\Entities\PosActionApprovalRequest;
use Modules\Pos\Entities\PosActionApprovalToken;
use Modules\Pos\Entities\PosSession;
use Modules\Pos\Entities\PosSupervisorApproval;
use Modules\Pos\Entities\PosSupervisorOtpState;
use Modules\Pos\Entities\PosTerminal;
use Modules\Pos\Entities\PosTerminalPolicy;
use Modules\Pos\Services\PosApprovalRequestService;
use Modules\Pos\Services\PosApprovalTokenService;
use Modules\Setting\Entities\Setting;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PosActionOtpApprovalTest extends TestCase
{
    use RefreshDatabase;

    private Setting $setting;
    private PosTerminal $terminal;
    private User $cashier;
    private User $supervisor;
    private PosSession $session;
    private Role $staffRole;
    private string $supervisorSecret;
    private Google2FA $google2fa;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->google2fa = new Google2FA();
        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        $currency = Currency::create([
            'currency_name' => 'Rupiah',
            'code' => 'IDR',
            'symbol' => 'Rp',
            'thousand_separator' => '.',
            'decimal_separator' => ',',
            'exchange_rate' => 1,
        ]);

        $this->setting = Setting::create([
            'company_name' => 'OTP Test Store',
            'company_email' => 'otp-store@example.com',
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

        foreach ([
            'pos.access',
            'pos.sell',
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
            'pos.safeDrops.create',
            'pos.safeDrops.approve',
        ] as $perm) {
            Permission::findOrCreate($perm, 'web');
        }

        Role::findOrCreate('Super Admin', 'web');
        $this->staffRole = Role::findOrCreate('POS Staff', 'web');

        $this->terminal = PosTerminal::create([
            'setting_id' => $this->setting->id,
            'code' => 'T-OTP-1',
            'name' => 'Terminal OTP 1',
            'is_active' => true,
        ]);

        PosTerminalPolicy::create([
            'terminal_id' => $this->terminal->id,
            'approval_threshold' => 1000000,
            'require_pickup_supervisor_approval' => true,
        ]);

        $this->cashier = User::factory()->create(['is_active' => true]);
        $this->cashier->settings()->attach($this->setting->id, ['role_id' => $this->staffRole->id]);
        $this->cashier->givePermissionTo(['pos.access', 'pos.sell', 'pos.safeDrops.create']);

        $this->supervisor = User::factory()->create(['is_active' => true]);
        $this->supervisor->settings()->attach($this->setting->id, ['role_id' => $this->staffRole->id]);
        $this->supervisor->givePermissionTo([
            'pos.access',
            'pos.supervisor.approval',
            'pos.cart.line.reduce',
            'pos.cart.clear',
            'pos.safeDrops.approve',
        ]);

        $twoFactor = app(TwoFactorService::class);
        $this->supervisorSecret = $twoFactor->generateSecretKey();
        $twoFactor->enableTwoFactor($this->supervisor, $this->supervisorSecret);

        $this->session = PosSession::create([
            'setting_id' => $this->setting->id,
            'terminal_id' => $this->terminal->id,
            'cashier_user_id' => $this->cashier->id,
            'opened_by' => $this->cashier->id,
            'status' => PosSession::STATUS_OPEN,
            'opened_at' => now(),
            'opening_float_total' => 500000,
            'expected_cash_total' => 500000,
            'active_marker' => 1,
        ]);
    }

    private function createPendingRequest(string $actionType = PosActionApprovalRequest::ACTION_QTY_REDUCE, int $targetId = 1): PosActionApprovalRequest
    {
        return PosActionApprovalRequest::create([
            'setting_id' => $this->setting->id,
            'pos_session_id' => $this->session->id,
            'action_type' => $actionType,
            'target_type' => 'pos_cart_line',
            'target_id' => $targetId,
            'request_payload' => ['from_qty' => 3, 'to_qty' => 1, 'reason' => 'Salah input'],
            'requested_by' => $this->cashier->id,
            'status' => PosActionApprovalRequest::STATUS_PENDING,
        ]);
    }

    public function test_otp_approves_pending_request_records_audit_without_code_and_blocks_replay(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 2, 10, 0, 0));

        $request = $this->createPendingRequest();
        $otpCode = $this->google2fa->oathTotp($this->supervisorSecret, (int) floor(now()->timestamp / 30));

        $this->actingAs($this->cashier);
        session(['setting_id' => $this->setting->id]);

        $response = $this->postJson(route('pos.sell.approval-requests.approve-otp', ['id' => $request->id]), [
            'supervisor_id' => $this->supervisor->id,
            'otp_code' => $otpCode,
        ]);

        $response->assertOk()
            ->assertJsonPath('status', PosActionApprovalRequest::STATUS_APPROVED)
            ->assertJsonPath('authorization_method', PosActionApprovalRequest::METHOD_OTP)
            ->assertJsonPath('token_ready', true);

        $token = $response->json('approval_token');
        $this->assertNotEmpty($token);
        $this->assertStringNotContainsString($otpCode, $response->getContent());

        // Audit record has OTP provenance and no raw OTP code or secret
        $audit = PosSupervisorApproval::query()->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame(PosSupervisorApproval::METHOD_OTP, $audit->authorization_method);
        $this->assertStringNotContainsString($otpCode, json_encode($audit->toArray()));
        $this->assertStringNotContainsString($this->supervisorSecret, json_encode($audit->toArray()));

        // Re-submitting OTP on the same already-approved request returns the SAME token without extending expiry
        $originalExpiresAt = $response->json('expires_at');
        Carbon::setTestNow(now()->addMinutes(2));

        $repeatResponse = $this->postJson(route('pos.sell.approval-requests.approve-otp', ['id' => $request->id]), [
            'supervisor_id' => $this->supervisor->id,
            'otp_code' => '000000',
        ]);
        $repeatResponse->assertOk()
            ->assertJsonPath('approval_token', $token)
            ->assertJsonPath('expires_at', $originalExpiresAt);
        $this->assertSame(1, PosActionApprovalToken::where('approval_request_id', $request->id)->count());

        // Reset clock to same TOTP step and try reusing the SAME OTP code on a DIFFERENT request -> OTP_REUSED
        Carbon::setTestNow(Carbon::create(2026, 12, 2, 10, 0, 5));
        $request2 = $this->createPendingRequest(PosActionApprovalRequest::ACTION_CART_CLEAR, 2);

        $replayResponse = $this->postJson(route('pos.sell.approval-requests.approve-otp', ['id' => $request2->id]), [
            'supervisor_id' => $this->supervisor->id,
            'otp_code' => $otpCode,
        ]);
        $replayResponse->assertStatus(422)
            ->assertJsonPath('code', 'OTP_REUSED');

        // Request 2 remains PENDING (queue fallback preserved)
        $this->assertSame(PosActionApprovalRequest::STATUS_PENDING, $request2->fresh()->status);

        // Advance 30 seconds -> fresh code succeeds
        Carbon::setTestNow(Carbon::create(2026, 12, 2, 10, 0, 35));
        $freshOtp = $this->google2fa->oathTotp($this->supervisorSecret, (int) floor(now()->timestamp / 30));

        $freshResponse = $this->postJson(route('pos.sell.approval-requests.approve-otp', ['id' => $request2->id]), [
            'supervisor_id' => $this->supervisor->id,
            'otp_code' => $freshOtp,
        ]);
        $freshResponse->assertOk()
            ->assertJsonPath('status', PosActionApprovalRequest::STATUS_APPROVED);

        Carbon::setTestNow();
    }

    public function test_pending_and_approved_ten_minute_expiry_boundaries(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 2, 11, 0, 0));

        $requestService = app(PosApprovalRequestService::class);
        $pendingReq = $this->createPendingRequest();

        // At T+9m59s, still pending
        Carbon::setTestNow(Carbon::create(2026, 12, 2, 11, 9, 59));
        $statusBefore = $requestService->checkStatus($pendingReq->id, $this->cashier);
        $this->assertSame(PosActionApprovalRequest::STATUS_PENDING, $statusBefore['status']);

        // At T+10m00s, expired
        Carbon::setTestNow(Carbon::create(2026, 12, 2, 11, 10, 0));
        $statusAfter = $requestService->checkStatus($pendingReq->id, $this->cashier);
        $this->assertSame(PosActionApprovalRequest::STATUS_EXPIRED, $statusAfter['status']);
        $this->assertTrue($statusAfter['requires_fresh_request']);
        $this->assertNull($statusAfter['approval_token']);

        // Queue approve on expired pending request fails
        $pendingReq2 = $this->createPendingRequest(PosActionApprovalRequest::ACTION_CART_CLEAR, 2);
        $pendingReq2->forceFill(['created_at' => Carbon::create(2026, 12, 2, 10, 59, 0)])->save();

        try {
            $requestService->approveRequest($pendingReq2->id, $this->supervisor, null, $this->setting->id);
            $this->fail('Expected REQUEST_EXPIRED');
        } catch (DomainException $e) {
            $this->assertSame('REQUEST_EXPIRED', $e->getMessage());
        }

        // Approved token expires at T+10m00s from approval
        $req3 = $this->createPendingRequest(PosActionApprovalRequest::ACTION_CART_CLEAR, 3);
        $requestService->approveRequest($req3->id, $this->supervisor, 'ok', $this->setting->id);

        Carbon::setTestNow(Carbon::create(2026, 12, 2, 11, 19, 59));
        $approvedValid = $requestService->checkStatus($req3->id, $this->cashier);
        $this->assertTrue($approvedValid['token_ready']);
        $this->assertNotEmpty($approvedValid['approval_token']);

        Carbon::setTestNow(Carbon::create(2026, 12, 2, 11, 20, 0));
        $approvedExpired = $requestService->checkStatus($req3->id, $this->cashier);
        $this->assertSame(PosActionApprovalRequest::STATUS_EXPIRED, $approvedExpired['status']);
        $this->assertFalse($approvedExpired['token_ready']);
        $this->assertNull($approvedExpired['approval_token']);

        Carbon::setTestNow();
    }

    public function test_pair_rate_limit_blocks_sixth_attempt_while_preserving_queue_approval(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 2, 12, 0, 0));

        $request = $this->createPendingRequest();
        $this->actingAs($this->cashier);
        session(['setting_id' => $this->setting->id]);

        for ($i = 1; $i <= 5; $i++) {
            $this->postJson(route('pos.sell.approval-requests.approve-otp', ['id' => $request->id]), [
                'supervisor_id' => $this->supervisor->id,
                'otp_code' => '111111',
            ])->assertStatus(422)->assertJsonPath('code', 'INVALID_OTP');
        }

        // 6th attempt is blocked with 429 even with a valid OTP
        $validOtp = $this->google2fa->oathTotp($this->supervisorSecret, (int) floor(now()->timestamp / 30));
        $blocked = $this->postJson(route('pos.sell.approval-requests.approve-otp', ['id' => $request->id]), [
            'supervisor_id' => $this->supervisor->id,
            'otp_code' => $validOtp,
        ]);
        $blocked->assertStatus(429)
            ->assertJsonPath('code', 'OTP_RATE_LIMITED');
        $this->assertGreaterThan(0, (int) $blocked->json('retry_after'));

        // Business request is STILL pending and can be approved via queue!
        $this->assertSame(PosActionApprovalRequest::STATUS_PENDING, $request->fresh()->status);

        $queueResult = app(PosApprovalRequestService::class)->approveRequest(
            $request->id,
            $this->supervisor,
            'Approved via queue fallback',
            $this->setting->id
        );
        $this->assertSame(PosActionApprovalRequest::STATUS_APPROVED, $queueResult['status']);
        $this->assertSame(PosActionApprovalRequest::METHOD_QUEUE, $queueResult['authorization_method']);

        Carbon::setTestNow();
    }

    public function test_unconditional_requester_ownership_and_approver_revocation_at_execution(): void
    {
        $requestService = app(PosApprovalRequestService::class);
        $tokenService = app(PosApprovalTokenService::class);

        $request = $this->createPendingRequest();
        $result = $requestService->approveRequest($request->id, $this->supervisor, null, $this->setting->id);
        $token = $result['_issued_token'];

        // Different requester cannot validate token even when requested_by is NOT in $expected
        $otherCashier = User::factory()->create(['is_active' => true]);
        try {
            $tokenService->validateToken($token, $otherCashier->id, [
                'action_type' => PosActionApprovalRequest::ACTION_QTY_REDUCE,
            ]);
            $this->fail('Expected TOKEN_INVALID_OR_EXPIRED for cross-requester');
        } catch (DomainException $e) {
            $this->assertSame('TOKEN_INVALID_OR_EXPIRED', $e->getMessage());
        }

        // Revoke supervisor's action permission before execution -> APPROVER_AUTHORITY_REVOKED without consuming token
        $this->supervisor->revokePermissionTo('pos.cart.line.reduce');
        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        try {
            $tokenService->validateToken($token, $this->cashier->id, [
                'action_type' => PosActionApprovalRequest::ACTION_QTY_REDUCE,
            ]);
            $this->fail('Expected APPROVER_AUTHORITY_REVOKED');
        } catch (DomainException $e) {
            $this->assertSame('APPROVER_AUTHORITY_REVOKED', $e->getMessage());
        }

        // Token was NOT consumed
        $this->assertNull(PosActionApprovalToken::where('token_hash', $token)->first()->consumed_at);
    }

    public function test_aggregate_cashier_rate_limit_prevents_supervisor_cycling_and_enrollment_replacement_resets_replay(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 2, 13, 0, 0));
        config()->set('pos.otp.cashier_max_attempts', 6);

        $supervisor2 = User::factory()->create(['is_active' => true]);
        $supervisor2->settings()->attach($this->setting->id, ['role_id' => $this->staffRole->id]);
        $supervisor2->givePermissionTo(['pos.access', 'pos.supervisor.approval', 'pos.cart.line.reduce']);
        $twoFactor = app(TwoFactorService::class);
        $secret2 = $twoFactor->generateSecretKey();
        $twoFactor->enableTwoFactor($supervisor2, $secret2);

        $request = $this->createPendingRequest();
        $this->actingAs($this->cashier);
        session(['setting_id' => $this->setting->id]);

        // 3 failures with supervisor 1 + 3 failures with supervisor 2 = 6 aggregate failures
        for ($i = 0; $i < 3; $i++) {
            $this->postJson(route('pos.sell.approval-requests.approve-otp', ['id' => $request->id]), [
                'supervisor_id' => $this->supervisor->id,
                'otp_code' => '111111',
            ])->assertStatus(422);
        }
        for ($i = 0; $i < 3; $i++) {
            $this->postJson(route('pos.sell.approval-requests.approve-otp', ['id' => $request->id]), [
                'supervisor_id' => $supervisor2->id,
                'otp_code' => '222222',
            ])->assertStatus(422);
        }

        // 7th attempt with supervisor 2 is blocked by cashier-wide aggregate limit
        $this->postJson(route('pos.sell.approval-requests.approve-otp', ['id' => $request->id]), [
            'supervisor_id' => $supervisor2->id,
            'otp_code' => $this->google2fa->oathTotp($secret2, (int) floor(now()->timestamp / 30)),
        ])->assertStatus(429)->assertJsonPath('scope', 'cashier');

        // Enrollment replacement creates an independent replay state
        Cache::flush();
        $otp1 = $this->google2fa->oathTotp($this->supervisorSecret, (int) floor(now()->timestamp / 30));
        $this->postJson(route('pos.sell.approval-requests.approve-otp', ['id' => $request->id]), [
            'supervisor_id' => $this->supervisor->id,
            'otp_code' => $otp1,
        ])->assertOk();

        // Re-enroll supervisor with a new secret -> independent replay state succeeds in same time window
        $newSecret = $twoFactor->generateSecretKey();
        $twoFactor->enableTwoFactor($this->supervisor, $newSecret);
        $request2 = $this->createPendingRequest(PosActionApprovalRequest::ACTION_CART_CLEAR, 99);
        $otpNew = $this->google2fa->oathTotp($newSecret, (int) floor(now()->timestamp / 30));

        $this->postJson(route('pos.sell.approval-requests.approve-otp', ['id' => $request2->id]), [
            'supervisor_id' => $this->supervisor->id,
            'otp_code' => $otpNew,
        ])->assertOk();

        $this->assertSame(2, PosSupervisorOtpState::where('supervisor_id', $this->supervisor->id)->count());

        Carbon::setTestNow();
    }

    public function test_valid_otp_releases_attempt_slot_on_persistence_rollback(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 2, 15, 0, 0));
        Cache::flush();

        $request = $this->createPendingRequest();
        $otpCode = $this->google2fa->oathTotp($this->supervisorSecret, (int) floor(now()->timestamp / 30));

        // Simulate a persistence failure during token issuance AFTER OTP verification succeeded
        $failingTokenService = new class extends PosApprovalTokenService {
            public function issueToken(PosActionApprovalRequest $request, int $ttlMinutes = 10): string
            {
                throw new \RuntimeException('Simulated DB failure during token persistence');
            }
        };

        $service = new PosApprovalRequestService($failingTokenService);

        $caught = false;
        try {
            $service->approveRequestWithOtp(
                $request->id,
                $this->cashier,
                $this->setting->id,
                $this->session->id,
                $this->supervisor->id,
                $otpCode
            );
        } catch (\RuntimeException $e) {
            $caught = true;
            $this->assertSame('Simulated DB failure during token persistence', $e->getMessage());
        }

        $this->assertTrue($caught);

        // Non-credential persistence failure MUST release the reserved attempt slot
        $pairCount = (int) Cache::get("pos:otp:fail:pair:{$this->cashier->id}:{$this->supervisor->id}", 0);
        $cashierCount = (int) Cache::get("pos:otp:fail:cashier:{$this->cashier->id}", 0);
        $this->assertSame(0, $pairCount);
        $this->assertSame(0, $cashierCount);

        // Request remains PENDING and the OTP step was rolled back so the same code still works
        $this->assertSame(PosActionApprovalRequest::STATUS_PENDING, $request->fresh()->status);

        $realService = app(PosApprovalRequestService::class);
        $ok = $realService->approveRequestWithOtp(
            $request->id,
            $this->cashier,
            $this->setting->id,
            $this->session->id,
            $this->supervisor->id,
            $otpCode
        );
        $this->assertSame(PosActionApprovalRequest::STATUS_APPROVED, $ok['status']);

        Carbon::setTestNow();
    }

    public function test_reasonless_cart_request_otp_approval_stays_approval_only_and_executes_exact_mutation_once(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 2, 13, 0, 0));

        $this->actingAs($this->cashier);
        session(['setting_id' => $this->setting->id]);

        // 1. Reasonless pending request (as created by fast cart OTP flow)
        $request = PosActionApprovalRequest::create([
            'setting_id' => $this->setting->id,
            'pos_session_id' => $this->session->id,
            'action_type' => PosActionApprovalRequest::ACTION_QTY_REDUCE,
            'target_type' => 'pos_cart_line',
            'target_id' => 99,
            'requested_by' => $this->cashier->id,
            'request_payload' => ['qty' => 2],
            'reason' => null,
            'status' => PosActionApprovalRequest::STATUS_PENDING,
            'expires_at' => now()->addMinutes(10),
        ]);

        $this->assertNull($request->reason);

        // 2. OTP approval endpoint approves and issues token WITHOUT mutating or fabricating a reason
        $otpCode = $this->google2fa->oathTotp($this->supervisorSecret, (int) floor(now()->timestamp / 30));
        $approveResp = $this->postJson(route('pos.sell.approval-requests.approve-otp', ['id' => $request->id]), [
            'supervisor_id' => $this->supervisor->id,
            'otp_code' => $otpCode,
        ]);
        $approveResp->assertOk()
            ->assertJsonPath('status', PosActionApprovalRequest::STATUS_APPROVED)
            ->assertJsonPath('authorization_method', PosActionApprovalRequest::METHOD_OTP);

        $token = (string) $approveResp->json('approval_token');
        $this->assertNotEmpty($token);

        $freshRequest = $request->fresh();
        $this->assertNull($freshRequest->reason);
        $this->assertSame(['qty' => 2], $freshRequest->request_payload);

        // 3. Token validates for exact target/action and rejects mismatched target
        $tokenService = app(PosApprovalTokenService::class);
        try {
            $tokenService->validateToken($token, $this->cashier->id, [
                'action_type' => PosActionApprovalRequest::ACTION_QTY_REDUCE,
                'target_id' => 100,
            ]);
            $this->fail('Expected mismatched target_id to be rejected');
        } catch (DomainException $e) {
            $this->assertSame('TOKEN_INVALID_OR_EXPIRED', $e->getMessage());
        }

        // 4. Consuming the token once succeeds and replay is rejected
        $validated = $tokenService->consumeToken($token, $this->cashier->id, [
            'action_type' => PosActionApprovalRequest::ACTION_QTY_REDUCE,
            'target_id' => 99,
        ]);
        $this->assertSame($request->id, $validated->id);

        try {
            $tokenService->consumeToken($token, $this->cashier->id, [
                'action_type' => PosActionApprovalRequest::ACTION_QTY_REDUCE,
                'target_id' => 99,
            ]);
            $this->fail('Expected replayed token to be rejected');
        } catch (DomainException $e) {
            $this->assertSame('TOKEN_ALREADY_USED', $e->getMessage());
        }

        Carbon::setTestNow();
    }
}
