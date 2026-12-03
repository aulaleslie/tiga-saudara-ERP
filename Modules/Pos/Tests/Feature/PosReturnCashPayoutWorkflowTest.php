<?php

namespace Modules\Pos\Tests\Feature;

use Modules\Pos\Entities\PosActionApprovalRequest;
use Modules\Pos\Entities\PosActionApprovalToken;
use Modules\Pos\Entities\PosReturn;
use Modules\Pos\Entities\PosReturnRefundClaim;
use Modules\Pos\Entities\PosReturnRefundClaimAllocation;
use Modules\Pos\Entities\PosReturnRefundPayout;
use Modules\Pos\Entities\PosSession;
use Modules\Pos\Entities\PosSessionCashEvent;
use Modules\Pos\Services\PosApprovalRequestService;
use Modules\Pos\Services\PosReturnLifecycleService;
use Modules\Pos\Services\PosReturnRefundPayoutService;
use Modules\Pos\Tests\Feature\Support\PosTransactionFeatureTestCase;
use Modules\SalesReturn\Entities\SaleReturn;
use Modules\SalesReturn\Entities\SaleReturnPayment;
use Spatie\Permission\Models\Permission;

class PosReturnCashPayoutWorkflowTest extends PosTransactionFeatureTestCase
{
    protected $setting;
    protected $ownerSetting2;
    protected $directCashier;
    protected $restrictedCashier;
    protected $supervisor;
    protected $supervisorWithoutPayoutPerm;
    protected $terminal;
    protected $terminal2;
    protected $session;
    protected $session2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setting = $this->createSetting('POS Payout Store 1');
        $this->ownerSetting2 = $this->createSetting('POS Payout Owner 2');

        foreach ([
            'pos.returns.view',
            'pos.returns.payout',
            'pos.returns.payout.request',
            'pos.supervisor.approval',
            'pos.sessions.viewExpectedCash',
            'pos.cart.clear',
        ] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $this->directCashier = $this->createUserForSetting($this->setting, 'Direct Cashier', [
            'pos.access',
            'pos.sell',
            'pos.returns.view',
            'pos.returns.payout',
        ]);

        $this->restrictedCashier = $this->createUserForSetting($this->setting, 'Restricted Cashier', [
            'pos.access',
            'pos.sell',
            'pos.returns.view',
            'pos.returns.payout.request',
        ]);

        $this->supervisor = $this->createUserForSetting($this->setting, 'Supervisor', [
            'pos.access',
            'pos.supervisor.approval',
            'pos.returns.payout',
        ]);

        $this->supervisorWithoutPayoutPerm = $this->createUserForSetting($this->setting, 'Limited Supervisor', [
            'pos.access',
            'pos.supervisor.approval',
        ]);

        [$this->terminal] = $this->createTerminalWithLocation($this->setting);
        [$this->terminal2] = $this->createTerminalWithLocation($this->setting);

        $this->session = $this->openSession($this->setting, $this->terminal, $this->directCashier, 100000);
        PosSessionCashEvent::create([
            'setting_id' => $this->setting->id,
            'pos_session_id' => $this->session->id,
            'event_type' => PosSessionCashEvent::EVENT_OPEN_FLOAT,
            'direction' => PosSessionCashEvent::DIRECTION_IN,
            'amount' => 100000,
            'performed_by' => $this->directCashier->id,
            'occurred_at' => now()->subMinutes(5),
        ]);
        $this->session2 = $this->openSession($this->setting, $this->terminal2, $this->restrictedCashier, 500000);
    }

    public function test_direct_split_owner_payout_commits_atomically_and_allows_negative_expected_cash(): void
    {
        [$posReturn, $claim, $sr1, $sr2] = $this->seedSplitOwnerClaim(120000, 80000);

        $this->actingAsInSetting($this->directCashier, $this->setting);

        $response = $this->postJson(route('pos.return-payouts.confirm', $claim->id), [
            'idempotency_key' => 'idem-direct-1',
        ]);

        $response->assertOk()
            ->assertJsonPath('status', 'paid')
            ->assertJsonPath('replayed', false)
            ->assertJsonPath('payout.return_reference', $posReturn->reference)
            ->assertJsonPath('payout.receipt_number', $posReturn->receipt_number)
            ->assertJsonPath('payout.amount_minor', 20000000)
            ->assertJsonPath('payout.authorization_mode', PosReturnRefundPayout::AUTH_MODE_DIRECT)
            ->assertJsonMissingPath('expected_cash_total'); // directCashier lacks pos.sessions.viewExpectedCash

        // Verify split-owner payments total 200000 and single RETURN_REFUND_OUT cash event
        $this->assertSame(2, SaleReturnPayment::whereIn('sale_return_id', [$sr1->id, $sr2->id])->count());
        $this->assertSame(120000.0, (float) SaleReturnPayment::where('sale_return_id', $sr1->id)->sum('amount'));
        $this->assertSame(80000.0, (float) SaleReturnPayment::where('sale_return_id', $sr2->id)->sum('amount'));

        $events = PosSessionCashEvent::where('pos_session_id', $this->session->id)
            ->where('event_type', PosSessionCashEvent::EVENT_RETURN_REFUND_OUT)
            ->get();
        $this->assertCount(1, $events);
        $this->assertSame(200000.0, (float) $events->first()->amount);

        // Expected cash: 100000 opening - 200000 payout = -100000 (signed negative allowed)
        $this->assertSame(-100000.0, (float) $this->session->fresh()->expected_cash_total);

        // Completion state
        $this->assertSame(PosReturn::STATUS_COMPLETED, $posReturn->fresh()->status);
        $this->assertSame(PosReturnRefundClaim::STATUS_PAID, $claim->fresh()->status);
        $this->assertSame('COMPLETED', strtoupper($sr1->fresh()->status));
        $this->assertSame('COMPLETED', strtoupper($sr2->fresh()->status));

        // Idempotent replay returns existing payout without second deduction
        $replay = $this->postJson(route('pos.return-payouts.confirm', $claim->id), [
            'idempotency_key' => 'idem-direct-1',
        ]);
        $replay->assertOk()
            ->assertJsonPath('status', 'already_paid')
            ->assertJsonPath('replayed', true)
            ->assertJsonPath('payout.return_reference', $posReturn->reference)
            ->assertJsonPath('payout.receipt_number', $posReturn->receipt_number);
        $this->assertSame(1, PosSessionCashEvent::where('event_type', PosSessionCashEvent::EVENT_RETURN_REFUND_OUT)->count());

        // Paid return cannot be cancelled or archived via ordinary mutations
        $this->expectException(\RuntimeException::class);
        app(PosReturnLifecycleService::class)->cancel($posReturn->id, 'Try cancel after payout');
    }

    public function test_supervised_payout_requires_both_supervisor_permissions_and_consumes_bound_token(): void
    {
        [$posReturn, $claim] = $this->seedSplitOwnerClaim(200000, 0);

        $this->actingAsInSetting($this->restrictedCashier, $this->setting);

        // Without token -> 422 APPROVAL_REQUIRED
        $this->postJson(route('pos.return-payouts.confirm', $claim->id))
            ->assertStatus(422)
            ->assertJsonPath('code', 'APPROVAL_REQUIRED');

        // Create approval request
        $reqResp = $this->postJson(route('pos.return-payouts.request-approval', $claim->id));
        $reqResp->assertStatus(201);
        $requestId = $reqResp->json('request_id');

        // Supervisor without pos.returns.payout cannot approve
        $this->actingAsInSetting($this->supervisorWithoutPayoutPerm, $this->setting);
        $this->postJson(route('pos.supervisor.approval-requests.approve', $requestId))
            ->assertStatus(422)
            ->assertJsonPath('message', 'MISSING_PERMISSION');

        // Authorized supervisor approves -> creates NO payment or cash event yet
        $this->actingAsInSetting($this->supervisor, $this->setting);
        $this->postJson(route('pos.supervisor.approval-requests.approve', $requestId))
            ->assertOk()
            ->assertJsonPath('status', PosActionApprovalRequest::STATUS_APPROVED);

        $this->assertSame(0, PosReturnRefundPayout::count());
        $this->assertSame(0, PosSessionCashEvent::where('event_type', PosSessionCashEvent::EVENT_RETURN_REFUND_OUT)->count());

        // Restricted cashier checks status and gets token
        $this->actingAsInSetting($this->restrictedCashier, $this->setting);
        $statusResp = $this->getJson(route('pos.return-payouts.approval-status', $requestId));
        $statusResp->assertOk()->assertJsonPath('token_ready', true);
        $token = $statusResp->json('approval_token');

        // Partial amount is rejected
        $this->postJson(route('pos.return-payouts.confirm', $claim->id), [
            'approval_token' => $token,
            'amount_minor' => 10000000,
        ])->assertStatus(422)->assertJsonPath('code', 'PARTIAL_PAYOUT_NOT_ALLOWED');

        // Full handover succeeds
        $confirmResp = $this->postJson(route('pos.return-payouts.confirm', $claim->id), [
            'approval_token' => $token,
        ]);
        $confirmResp->assertOk()
            ->assertJsonPath('status', 'paid')
            ->assertJsonPath('payout.authorization_mode', PosReturnRefundPayout::AUTH_MODE_SUPERVISOR_APPROVAL);

        // Token is consumed
        $tokenModel = PosActionApprovalToken::where('token_hash', $token)->first();
        $this->assertNotNull($tokenModel->consumed_at);

        // Competing session gets 409 CLAIM_ALREADY_PAID
        $this->actingAsInSetting($this->directCashier, $this->setting);
        $this->postJson(route('pos.return-payouts.confirm', $claim->id))
            ->assertStatus(409)
            ->assertJsonPath('code', 'CLAIM_ALREADY_PAID');
    }

    public function test_atomic_rollback_on_failure_after_payment_insertion_preserves_unpaid_claim_and_token(): void
    {
        [$posReturn, $claim] = $this->seedSplitOwnerClaim(150000, 0);

        $payoutService = app(PosReturnRefundPayoutService::class);
        $approvalReq = $payoutService->createApprovalRequest($claim->id, $this->setting->id, $this->session2->id, $this->restrictedCashier);
        app(PosApprovalRequestService::class)->approveRequest($approvalReq->id, $this->supervisor);
        $token = PosActionApprovalToken::where('approval_request_id', $approvalReq->id)->firstOrFail()->token_hash;

        try {
            $payoutService->executePayout($claim->id, $this->setting->id, $this->session2->id, $this->restrictedCashier, [
                'approval_token' => $token,
                'after_payment_hook' => function () {
                    throw new \RuntimeException('Simulated failure after payment insert');
                },
            ]);
            $this->fail('Expected simulated exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated failure after payment insert', $e->getMessage());
        }

        // Everything rolled back: claim unpaid, 0 payments, 0 cash events, token unconsumed
        $this->assertSame(PosReturnRefundClaim::STATUS_UNPAID, $claim->fresh()->status);
        $this->assertSame(0, PosReturnRefundPayout::count());
        $this->assertSame(0, SaleReturnPayment::count());
        $this->assertSame(0, PosSessionCashEvent::where('event_type', PosSessionCashEvent::EVENT_RETURN_REFUND_OUT)->count());
        $this->assertNull(PosActionApprovalToken::where('token_hash', $token)->first()->consumed_at);
    }

    public function test_session_reconciliation_reflects_distinct_return_refund_outflow_with_zero_variance(): void
    {
        // Opening 500,000 + Net cash sales 1,000,000 - Refund 200,000 = 1,300,000
        PosSessionCashEvent::create([
            'setting_id' => $this->setting->id,
            'pos_session_id' => $this->session2->id,
            'event_type' => PosSessionCashEvent::EVENT_OPEN_FLOAT,
            'direction' => PosSessionCashEvent::DIRECTION_IN,
            'amount' => 500000,
            'performed_by' => $this->restrictedCashier->id,
            'occurred_at' => now()->subMinutes(10),
        ]);
        PosSessionCashEvent::create([
            'setting_id' => $this->setting->id,
            'pos_session_id' => $this->session2->id,
            'event_type' => PosSessionCashEvent::EVENT_CASH_SALE_IN,
            'direction' => PosSessionCashEvent::DIRECTION_IN,
            'amount' => 1000000,
            'performed_by' => $this->restrictedCashier->id,
            'occurred_at' => now()->subMinutes(5),
        ]);

        [$posReturn, $claim] = $this->seedSplitOwnerClaim(200000, 0);

        $payoutService = app(PosReturnRefundPayoutService::class);
        $approvalReq = $payoutService->createApprovalRequest($claim->id, $this->setting->id, $this->session2->id, $this->restrictedCashier);
        app(PosApprovalRequestService::class)->approveRequest($approvalReq->id, $this->supervisor);
        $token = PosActionApprovalToken::where('approval_request_id', $approvalReq->id)->firstOrFail()->token_hash;

        $payoutService->executePayout($claim->id, $this->setting->id, $this->session2->id, $this->restrictedCashier, [
            'approval_token' => $token,
        ]);

        $summary = app(\Modules\Pos\Services\PosSessionSummaryService::class)
            ->getSummary($this->session2->id, $this->supervisor->id, $this->setting->id);

        $this->assertSame(1300000.0, $summary['expected_cash_total']);
        $this->assertSame(1300000.0, $summary['cached_expected_cash_total']);
        $this->assertSame(1, $summary['return_refund_out_count']);
        $this->assertSame(200000.0, $summary['return_refund_out_total']);
        // Counted 1,300,000 yields zero variance
        $this->assertSame(0.0, round(1300000.0 - $summary['expected_cash_total'], 2));

        // Expected-cash visibility projection hides return_refund_out_total for users without permission
        $projectedHidden = \Modules\Pos\Support\PosExpectedCashVisibility::projectSummary($summary, $this->restrictedCashier);
        $this->assertArrayNotHasKey('return_refund_out_total', $projectedHidden);
        $this->assertArrayNotHasKey('return_refund_out_count', $projectedHidden);
    }

    public function test_cross_business_supervisor_cannot_approve_and_cart_approval_endpoint_rejects_refund_action(): void
    {
        [$posReturn, $claim] = $this->seedSplitOwnerClaim(100000, 0);
        // Seed canonical snapshot using method_name
        $posReturn->update([
            'source_snapshot' => [
                'payments' => [
                    ['method_name' => 'QRIS', 'amount' => 100000],
                ],
            ],
        ]);

        // Generic cart-approval endpoint must reject RETURN_REFUND_PAYOUT
        $this->actingAsInSetting($this->restrictedCashier, $this->setting);
        $this->postJson(route('pos.sell.approval-requests.store'), [
            'action_type' => PosActionApprovalRequest::ACTION_RETURN_REFUND_PAYOUT,
            'target_type' => PosReturnRefundPayoutService::TARGET_TYPE_CLAIM,
            'target_id' => $claim->id,
            'payload' => ['customer_name' => 'Spoofed Customer'],
        ])->assertStatus(422);

        // Request via canonical payout endpoint extracts method_name ('QRIS')
        $reqResp = $this->postJson(route('pos.return-payouts.request-approval', $claim->id));
        $reqResp->assertStatus(201);
        $requestId = $reqResp->json('request_id');

        $reqModel = PosActionApprovalRequest::findOrFail($requestId);
        $this->assertSame(['QRIS'], $reqModel->request_payload['original_payment_methods']);

        // Supervisor in another business cannot approve this request
        $foreignSupervisor = $this->createUserForSetting($this->ownerSetting2, 'Foreign Supervisor', [
            'pos.access',
            'pos.supervisor.approval',
            'pos.returns.payout',
        ]);
        $this->actingAsInSetting($foreignSupervisor, $this->ownerSetting2);
        $this->postJson(route('pos.supervisor.approval-requests.approve', $requestId))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Request was not found.');

        $this->assertSame(PosActionApprovalRequest::STATUS_PENDING, $reqModel->fresh()->status);

        // Close session2 and open a fresh session3 for restrictedCashier:
        // list endpoint must NOT surface the old-session pending request
        $this->session2->update(['status' => PosSession::STATUS_CLOSED, 'closed_at' => now(), 'active_marker' => null]);
        $session3 = $this->openSession($this->setting, $this->terminal2, $this->restrictedCashier, 250000);
        $this->actingAsInSetting($this->restrictedCashier, $this->setting);
        $listResp = $this->getJson(route('pos.return-payouts.index'));
        $listResp->assertOk();
        $found = collect($listResp->json('data'))->firstWhere('claim_id', $claim->id);
        $this->assertNotNull($found);
        $this->assertNull($found['latest_approval_request']);
        $this->assertSame($session3->id, $session3->id);
    }

    public function test_payout_modal_renders_dedicated_result_modal_with_expected_copy(): void
    {
        $this->actingAsInSetting($this->directCashier, $this->setting);

        $rendered = \Illuminate\Support\Facades\Blade::render("@include('pos::sell.modals.return_cash_payout')\n@stack('page_scripts')");

        $this->assertStringContainsString('id="posReturnCashPayoutResultModal"', $rendered);
        $this->assertStringContainsString('Pembayaran Retur Berhasil', $rendered);
        $this->assertStringContainsString('Uang retur tunai:', $rendered);
        $this->assertStringContainsString('Pembayaran telah dicatat dan kas sesi telah dikurangi.', $rendered);
        $this->assertStringContainsString('Pembayaran Sudah Tercatat', $rendered);
        $this->assertStringContainsString('Jangan serahkan uang tunai lagi kepada pelanggan.', $rendered);
        $this->assertStringContainsString('hidden.bs.modal', $rendered);
        $this->assertStringNotContainsString('sisa yang harus dibayar', strtolower($rendered));
    }

    private function seedSplitOwnerClaim(float $owner1Amount, float $owner2Amount): array
    {
        $total = $owner1Amount + $owner2Amount;
        $posReturn = PosReturn::create([
            'reference' => 'PR-PAY-' . uniqid(),
            'setting_id' => $this->setting->id,
            'pos_transaction_id' => 1,
            'pos_checkout_id' => 1,
            'transaction_code' => 'TRX-' . uniqid(),
            'receipt_number' => 'RCP-' . uniqid(),
            'customer_name' => 'Budi',
            'return_option' => PosReturn::OPTION_CASH_RETURN,
            'status' => PosReturn::STATUS_AWAITING_SETTLEMENT,
            'approval_status' => PosReturn::APPROVAL_STATUS_APPROVED,
            'source_snapshot' => [
                'payments' => [
                    ['payment_method' => 'TRANSFER', 'amount' => $total],
                ],
            ],
            'source_snapshot_hash' => sha1(uniqid()),
            'total_amount' => $total,
            'approved_by' => $this->supervisor->id,
            'approved_at' => now(),
            'created_by' => $this->supervisor->id,
        ]);

        $claim = PosReturnRefundClaim::create([
            'pos_return_id' => $posReturn->id,
            'setting_id' => $this->setting->id,
            'amount' => $total,
            'amount_minor' => PosReturnRefundClaim::toMinorUnits($total),
            'policy_version' => PosReturnRefundClaim::POLICY_DEFERRED_CASH_PAYOUT_V1,
            'version' => 1,
            'status' => PosReturnRefundClaim::STATUS_UNPAID,
            'approved_by' => $this->supervisor->id,
            'approved_at' => now(),
        ]);

        $sr1 = SaleReturn::create([
            'date' => now()->toDateString(),
            'reference' => 'SR1-' . uniqid(),
            'customer_name' => 'Budi',
            'tax_percentage' => 0,
            'tax_amount' => 0,
            'discount_percentage' => 0,
            'discount_amount' => 0,
            'shipping_amount' => 0,
            'total_amount' => $owner1Amount,
            'paid_amount' => 0,
            'due_amount' => $owner1Amount,
            'status' => 'AWAITING SETTLEMENT',
            'approval_status' => 'APPROVED',
            'payment_status' => 'Unpaid',
            'payment_method' => 'CASH',
            'setting_id' => $this->setting->id,
            'pos_return_id' => $posReturn->id,
        ]);

        PosReturnRefundClaimAllocation::create([
            'pos_return_refund_claim_id' => $claim->id,
            'pos_return_id' => $posReturn->id,
            'sale_return_id' => $sr1->id,
            'owner_setting_id' => $this->setting->id,
            'refund_amount' => $owner1Amount,
            'refund_amount_minor' => PosReturnRefundClaim::toMinorUnits($owner1Amount),
        ]);

        $sr2 = null;
        if ($owner2Amount > 0) {
            $sr2 = SaleReturn::create([
                'date' => now()->toDateString(),
                'reference' => 'SR2-' . uniqid(),
                'customer_name' => 'Budi',
                'tax_percentage' => 0,
                'tax_amount' => 0,
                'discount_percentage' => 0,
                'discount_amount' => 0,
                'shipping_amount' => 0,
                'total_amount' => $owner2Amount,
                'paid_amount' => 0,
                'due_amount' => $owner2Amount,
                'status' => 'AWAITING SETTLEMENT',
                'approval_status' => 'APPROVED',
                'payment_status' => 'Unpaid',
                'payment_method' => 'CASH',
                'setting_id' => $this->ownerSetting2->id,
                'pos_return_id' => $posReturn->id,
            ]);

            PosReturnRefundClaimAllocation::create([
                'pos_return_refund_claim_id' => $claim->id,
                'pos_return_id' => $posReturn->id,
                'sale_return_id' => $sr2->id,
                'owner_setting_id' => $this->ownerSetting2->id,
                'refund_amount' => $owner2Amount,
                'refund_amount_minor' => PosReturnRefundClaim::toMinorUnits($owner2Amount),
            ]);
        }

        return [$posReturn, $claim, $sr1, $sr2];
    }

    public function test_return_cash_payout_modal_binds_coreui_and_bootstrap_lifecycle_events_without_duplicate_loads(): void
    {
        $blade = file_get_contents(module_path('Pos', 'Resources/views/sell/modals/return_cash_payout.blade.php'));
        $this->assertIsString($blade);

        $this->assertStringContainsString("['show.coreui.modal', 'show.bs.modal']", $blade);
        $this->assertStringContainsString("['shown.coreui.modal', 'shown.bs.modal']", $blade);
        $this->assertStringContainsString("['hide.coreui.modal', 'hide.bs.modal']", $blade);
        $this->assertStringContainsString("['hidden.coreui.modal', 'hidden.bs.modal']", $blade);
        $this->assertStringContainsString('hasLoadedForCurrentOpen', $blade);
        $this->assertStringContainsString("onceListEvents(['hidden.coreui.modal', 'hidden.bs.modal'], showResult)", $blade);
        $this->assertStringContainsString("onceListEvents(['shown.coreui.modal', 'shown.bs.modal'], hideThenShowResult)", $blade);
    }
}
