<?php

namespace Modules\Pos\Services;

use App\Models\User;
use App\Support\SalesReturn\SaleReturnLifecycleSyncService;
use DomainException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Pos\Entities\PosActionApprovalRequest;
use Modules\Pos\Entities\PosActionApprovalToken;
use Modules\Pos\Entities\PosReturn;
use Modules\Pos\Entities\PosReturnRefundClaim;
use Modules\Pos\Entities\PosReturnRefundPayout;
use Modules\Pos\Entities\PosReturnRefundPayoutAllocation;
use Modules\Pos\Entities\PosSession;
use Modules\Pos\Entities\PosSessionCashEvent;
use Modules\SalesReturn\Entities\SaleReturn;
use Modules\SalesReturn\Entities\SaleReturnPayment;

class PosReturnRefundPayoutService
{
    public const TARGET_TYPE_CLAIM = 'pos_return_refund_claim';

    public function __construct(
        private readonly PosRolePolicyService $rolePolicy,
        private readonly PosApprovalRequestService $approvalRequestService,
        private readonly PosApprovalTokenService $approvalTokenService,
        private readonly PosSessionExpectedCashCalculator $expectedCashCalculator
    ) {
    }

    public function listEligibleClaims(
        int $settingId,
        ?string $search = null,
        int $perPage = 15,
        ?User $requester = null,
        ?int $activeSessionId = null
    ): LengthAwarePaginator {
        $query = PosReturnRefundClaim::query()
            ->with(['posReturn', 'allocations'])
            ->where('setting_id', $settingId)
            ->where('status', PosReturnRefundClaim::STATUS_UNPAID)
            ->whereHas('posReturn', function ($q) use ($settingId) {
                $q->where('setting_id', $settingId)
                    ->where('is_reversed', false)
                    ->where('approval_status', PosReturn::APPROVAL_STATUS_APPROVED)
                    ->where('status', PosReturn::STATUS_AWAITING_SETTLEMENT);
            })
            ->orderByDesc('approved_at')
            ->orderByDesc('id');

        if ($search !== null && trim($search) !== '') {
            $term = '%' . trim($search) . '%';
            $query->whereHas('posReturn', function ($q) use ($term) {
                $q->where('reference', 'like', $term)
                    ->orWhere('receipt_number', 'like', $term)
                    ->orWhere('transaction_code', 'like', $term)
                    ->orWhere('customer_name', 'like', $term);
            });
        }

        $paginator = $query->paginate($perPage);

        if ($requester !== null) {
            $claimIds = collect($paginator->items())->pluck('id')->all();
            $requestsQuery = PosActionApprovalRequest::query()
                ->with('token')
                ->where('setting_id', $settingId)
                ->where('action_type', PosActionApprovalRequest::ACTION_RETURN_REFUND_PAYOUT)
                ->where('target_type', self::TARGET_TYPE_CLAIM)
                ->where('requested_by', $requester->id)
                ->whereIn('target_id', $claimIds);

            if ($activeSessionId !== null && $activeSessionId > 0) {
                $requestsQuery->where('pos_session_id', $activeSessionId);
            }

            $requestsByClaim = $requestsQuery
                ->latest('id')
                ->get()
                ->groupBy('target_id')
                ->map(fn ($group) => $group->first());

            foreach ($paginator->items() as $claim) {
                $latestReq = $requestsByClaim->get($claim->id);
                $claim->setAttribute('latest_approval_request', $latestReq ? [
                    'id' => $latestReq->id,
                    'status' => $latestReq->status,
                    'pos_session_id' => $latestReq->pos_session_id,
                    'decision_reason' => $latestReq->decision_reason,
                    'token' => ($latestReq->status === PosActionApprovalRequest::STATUS_APPROVED && $latestReq->token && $latestReq->token->consumed_at === null && ! $latestReq->token->expires_at->isPast())
                        ? $latestReq->token->token_hash
                        : null,
                    'expires_at' => $latestReq->token?->expires_at?->toIso8601String(),
                ] : null);
            }
        }

        return $paginator;
    }

    public function createApprovalRequest(
        int $claimId,
        int $settingId,
        int $sessionId,
        User $requester
    ): PosActionApprovalRequest {
        if (! $this->rolePolicy->hasReturnPayoutAuthority($requester)) {
            throw new DomainException('REFUND_PAYOUT_PERMISSION_REQUIRED');
        }

        $session = PosSession::query()->find($sessionId);
        $this->assertValidPayingSession($session, $settingId, $requester);

        $claim = PosReturnRefundClaim::query()
            ->with(['posReturn', 'allocations'])
            ->where('id', $claimId)
            ->where('setting_id', $settingId)
            ->first();

        if (! $claim) {
            throw new DomainException('CLAIM_NOT_FOUND');
        }

        $this->assertClaimEligibleForPayout($claim, $settingId);

        $posReturn = $claim->posReturn;
        $snapshot = is_array($posReturn->source_snapshot) ? $posReturn->source_snapshot : [];
        $originalPaymentMethods = collect($snapshot['payments'] ?? [])
            ->map(fn ($p) => is_array($p) ? ($p['method_name'] ?? $p['payment_method'] ?? $p['method'] ?? $p['name'] ?? null) : null)
            ->filter()
            ->unique()
            ->values()
            ->all();

        $payload = [
            'claim_id' => $claim->id,
            'claim_version' => (int) $claim->version,
            'pos_return_id' => $posReturn->id,
            'return_reference' => $posReturn->reference,
            'receipt_number' => $posReturn->receipt_number,
            'transaction_code' => $posReturn->transaction_code,
            'customer_name' => $posReturn->customer_name ?: 'Guest',
            'amount' => (float) $claim->amount,
            'amount_minor' => (int) $claim->amount_minor,
            'setting_id' => $settingId,
            'pos_session_id' => $sessionId,
            'requester_id' => $requester->id,
            'original_payment_methods' => $originalPaymentMethods,
        ];

        return $this->approvalRequestService->createRequest(
            $settingId,
            $sessionId,
            $requester,
            PosActionApprovalRequest::ACTION_RETURN_REFUND_PAYOUT,
            self::TARGET_TYPE_CLAIM,
            $claim->id,
            $payload
        );
    }

    /**
     * Execute full physical cash handover atomically.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function executePayout(
        int $claimId,
        int $settingId,
        int $sessionId,
        User $cashier,
        array $options = []
    ): array {
        $idempotencyKey = isset($options['idempotency_key']) && trim((string) $options['idempotency_key']) !== ''
            ? trim((string) $options['idempotency_key'])
            : null;
        $approvalTokenString = isset($options['approval_token']) && trim((string) $options['approval_token']) !== ''
            ? trim((string) $options['approval_token'])
            : null;
        $requestedAmountMinor = array_key_exists('amount_minor', $options) && $options['amount_minor'] !== null
            ? (int) $options['amount_minor']
            : null;
        $notes = isset($options['notes']) ? trim((string) $options['notes']) : null;
        $afterPaymentHook = $options['after_payment_hook'] ?? null;

        return DB::transaction(function () use (
            $claimId,
            $settingId,
            $sessionId,
            $cashier,
            $idempotencyKey,
            $approvalTokenString,
            $requestedAmountMinor,
            $notes,
            $afterPaymentHook
        ) {
            // 1. Lock paying session first (same ordering as session close/finalize)
            $session = PosSession::query()
                ->whereKey($sessionId)
                ->lockForUpdate()
                ->first();

            $this->assertValidPayingSession($session, $settingId, $cashier);

            // 2. Lock claim, return, and allocations in deterministic order
            $claim = PosReturnRefundClaim::query()
                ->whereKey($claimId)
                ->lockForUpdate()
                ->first();

            if (! $claim || (int) $claim->setting_id !== $settingId) {
                throw new DomainException('CLAIM_NOT_FOUND');
            }

            // Check replay / already paid
            $existingPayout = PosReturnRefundPayout::query()
                ->with(['allocations', 'cashEvent'])
                ->where('pos_return_refund_claim_id', $claim->id)
                ->where('setting_id', $settingId)
                ->first();

            if ($existingPayout !== null || $claim->isPaid()) {
                $isIdempotentReplay = $existingPayout !== null
                    && (
                        ($idempotencyKey !== null && $existingPayout->idempotency_key === $idempotencyKey)
                        || ((int) $existingPayout->cashier_id === (int) $cashier->id && (int) $existingPayout->pos_session_id === $sessionId)
                    );

                if ($isIdempotentReplay) {
                    $calc = $this->expectedCashCalculator->calculate($session->id);

                    return [
                        'status' => 'already_paid',
                        'replayed' => true,
                        'payout' => $existingPayout,
                        'expected_cash_total' => $calc['expected_cash_total'],
                    ];
                }

                throw new DomainException('CLAIM_ALREADY_PAID');
            }

            $posReturn = PosReturn::query()
                ->whereKey($claim->pos_return_id)
                ->lockForUpdate()
                ->first();

            if (! $posReturn) {
                throw new DomainException('POS_RETURN_NOT_FOUND');
            }

            $claim->setRelation('posReturn', $posReturn);
            $allocations = $claim->allocations()->orderBy('id')->lockForUpdate()->get();
            $claim->setRelation('allocations', $allocations);

            $this->assertClaimEligibleForPayout($claim, $settingId);

            if ($requestedAmountMinor !== null && $requestedAmountMinor !== (int) $claim->amount_minor) {
                throw new DomainException('PARTIAL_PAYOUT_NOT_ALLOWED');
            }

            // 3. Validate authorization (direct permission vs. supervisor approval token)
            $authorizationMode = null;
            $authorizedBy = null;
            $approvalRequest = null;
            $approvalToken = null;

            if ($this->rolePolicy->hasDirectReturnPayoutAuthority($cashier)) {
                $authorizationMode = PosReturnRefundPayout::AUTH_MODE_DIRECT;
                $authorizedBy = (int) $cashier->id;
            } elseif ($this->rolePolicy->hasRequestReturnPayoutAuthority($cashier)) {
                if ($approvalTokenString === null) {
                    throw new DomainException('APPROVAL_REQUIRED');
                }

                // Lock token row and parent approval request row in deterministic order,
                // then validate the locked models directly so MySQL repeatable-read cannot
                // observe a stale APPROVED snapshot after concurrent cancellation.
                $lockedToken = PosActionApprovalToken::query()
                    ->where('token_hash', $approvalTokenString)
                    ->lockForUpdate()
                    ->first();

                if (! $lockedToken) {
                    throw new DomainException('TOKEN_INVALID_OR_EXPIRED');
                }

                $lockedRequest = PosActionApprovalRequest::query()
                    ->whereKey($lockedToken->approval_request_id)
                    ->lockForUpdate()
                    ->first();

                if ($lockedToken->consumed_at !== null) {
                    throw new DomainException('TOKEN_ALREADY_USED');
                }

                if ($lockedToken->expires_at->lte(now())) {
                    if ($lockedRequest && $lockedRequest->status === PosActionApprovalRequest::STATUS_APPROVED) {
                        $lockedRequest->update(['status' => PosActionApprovalRequest::STATUS_EXPIRED]);
                    }
                    throw new DomainException('TOKEN_INVALID_OR_EXPIRED');
                }

                if ($lockedRequest && $lockedRequest->decided_by !== null) {
                    $approver = User::query()->find($lockedRequest->decided_by);
                    if (! $approver || ! app(PosActionApprovalPolicyService::class)->canApproveAction(
                        $approver,
                        PosActionApprovalRequest::ACTION_RETURN_REFUND_PAYOUT,
                        $settingId
                    )) {
                        throw new DomainException('APPROVER_AUTHORITY_REVOKED');
                    }
                }

                if (
                    ! $lockedRequest
                    || $lockedRequest->status !== PosActionApprovalRequest::STATUS_APPROVED
                    || strcasecmp((string) $lockedRequest->action_type, PosActionApprovalRequest::ACTION_RETURN_REFUND_PAYOUT) !== 0
                    || (int) $lockedRequest->requested_by !== (int) $cashier->id
                    || (int) $lockedRequest->pos_session_id !== $sessionId
                    || strcasecmp((string) $lockedRequest->target_type, self::TARGET_TYPE_CLAIM) !== 0
                    || (int) $lockedRequest->target_id !== (int) $claim->id
                ) {
                    throw new DomainException('TOKEN_INVALID_OR_EXPIRED');
                }

                $lockedToken->setRelation('approvalRequest', $lockedRequest);
                $approvalToken = $lockedToken;
                $approvalRequest = $lockedRequest;
                $payload = is_array($approvalRequest->request_payload) ? $approvalRequest->request_payload : [];

                if (
                    (int) ($payload['claim_id'] ?? 0) !== (int) $claim->id
                    || (int) ($payload['claim_version'] ?? 0) !== (int) $claim->version
                    || (int) ($payload['setting_id'] ?? 0) !== $settingId
                    || (int) ($payload['pos_session_id'] ?? 0) !== $sessionId
                    || (int) ($payload['amount_minor'] ?? -1) !== (int) $claim->amount_minor
                ) {
                    throw new DomainException('APPROVAL_CONTEXT_MISMATCH');
                }

                $authorizationMode = PosReturnRefundPayout::AUTH_MODE_SUPERVISOR_APPROVAL;
                $authorizedBy = $approvalRequest->decided_by ? (int) $approvalRequest->decided_by : null;
            } else {
                throw new DomainException('UNAUTHORIZED_PAYOUT');
            }

            $paidAt = now();
            $reference = $this->generatePayoutReference();

            // 4. Create single RETURN_REFUND_OUT cash event on the paying session
            $cashEvent = PosSessionCashEvent::create([
                'setting_id' => $settingId,
                'pos_session_id' => $session->id,
                'event_type' => PosSessionCashEvent::EVENT_RETURN_REFUND_OUT,
                'direction' => PosSessionCashEvent::DIRECTION_OUT,
                'amount' => PosReturnRefundClaim::fromMinorUnits((int) $claim->amount_minor),
                'reference_type' => 'pos_return_refund_payout',
                'reference_id' => null,
                'performed_by' => $cashier->id,
                'approved_by' => $authorizedBy,
                'notes' => $notes ?: ('Pembayaran retur POS ' . $posReturn->reference),
                'metadata' => [
                    'payout_reference' => $reference,
                    'pos_return_id' => $posReturn->id,
                    'pos_return_reference' => $posReturn->reference,
                    'claim_id' => $claim->id,
                    'authorization_mode' => $authorizationMode,
                ],
                'occurred_at' => $paidAt,
            ]);

            // 5. Create payout header
            $payout = PosReturnRefundPayout::create([
                'reference' => $reference,
                'pos_return_refund_claim_id' => $claim->id,
                'pos_return_id' => $posReturn->id,
                'setting_id' => $settingId,
                'pos_session_id' => $session->id,
                'pos_terminal_id' => $session->terminal_id,
                'cashier_id' => $cashier->id,
                'amount' => PosReturnRefundClaim::fromMinorUnits((int) $claim->amount_minor),
                'amount_minor' => (int) $claim->amount_minor,
                'authorization_mode' => $authorizationMode,
                'authorized_by' => $authorizedBy,
                'pos_action_approval_request_id' => $approvalRequest?->id,
                'pos_action_approval_token_id' => $approvalToken?->id,
                'pos_session_cash_event_id' => $cashEvent->id,
                'idempotency_key' => $idempotencyKey,
                'paid_at' => $paidAt,
                'notes' => $notes,
                'metadata' => [
                    'return_reference' => $posReturn->reference,
                    'receipt_number' => $posReturn->receipt_number,
                    'customer_name' => $posReturn->customer_name,
                ],
            ]);

            $cashEvent->update(['reference_id' => $payout->id]);

            // 6. Create owner-specific SaleReturnPayment rows from frozen allocations
            $lifecycleSync = app(SaleReturnLifecycleSyncService::class);
            foreach ($allocations as $claimAlloc) {
                $saleReturn = SaleReturn::query()
                    ->whereKey($claimAlloc->sale_return_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $paymentAmount = PosReturnRefundClaim::fromMinorUnits((int) $claimAlloc->refund_amount_minor);

                $payment = SaleReturnPayment::create([
                    'sale_return_id' => $saleReturn->id,
                    'amount' => $paymentAmount,
                    'date' => $paidAt->toDateString(),
                    'reference' => 'SRPAY/' . $payout->reference . '/' . $saleReturn->id,
                    'payment_method' => 'CASH',
                    'note' => 'Pembayaran tunai retur POS (' . $payout->reference . ')',
                ]);

                PosReturnRefundPayoutAllocation::create([
                    'pos_return_refund_payout_id' => $payout->id,
                    'pos_return_refund_claim_allocation_id' => $claimAlloc->id,
                    'sale_return_id' => $saleReturn->id,
                    'sale_return_payment_id' => $payment->id,
                    'owner_setting_id' => $claimAlloc->owner_setting_id,
                    'amount' => $paymentAmount,
                    'amount_minor' => (int) $claimAlloc->refund_amount_minor,
                ]);

                $newPaidAmount = round((float) $saleReturn->paid_amount + $paymentAmount, 2);
                $debtReduction = PosReturnRefundClaim::fromMinorUnits((int) $claimAlloc->debt_reduction_minor);
                $newDueAmount = max(0.0, round((float) $saleReturn->total_amount - ($newPaidAmount + $debtReduction), 2));

                $saleReturn->update([
                    'paid_amount' => $newPaidAmount,
                    'due_amount' => $newDueAmount,
                    'payment_status' => $newDueAmount <= 0 ? 'Paid' : 'Partial',
                    'status' => 'COMPLETED',
                    'settled_at' => $paidAt,
                    'settled_by' => $cashier->id,
                ]);

                $lifecycleSync->archiveSourceSaleIfFullyReturnedAndCompleted($saleReturn->fresh(), (int) $cashier->id);
            }

            // Optional test hook to verify full atomic rollback after payment creation
            if (is_callable($afterPaymentHook)) {
                $afterPaymentHook($payout, $cashEvent);
            }

            // 7. Consume approval token if supervised
            if ($approvalToken !== null) {
                $this->approvalTokenService->consumeToken($approvalToken, (int) $cashier->id, [
                    'payout_id' => $payout->id,
                    'payout_reference' => $payout->reference,
                    'claim_id' => $claim->id,
                    'amount_minor' => (int) $claim->amount_minor,
                ]);
            }

            // 8. Mark claim paid and POS Return completed
            $claim->update([
                'status' => PosReturnRefundClaim::STATUS_PAID,
                'paid_at' => $paidAt,
            ]);

            $posReturn->update([
                'status' => PosReturn::STATUS_COMPLETED,
                'settled_at' => $paidAt,
                'settled_by' => $cashier->id,
            ]);

            // 9. Recalculate signed expected cash (allows negative balance)
            $calc = $this->expectedCashCalculator->calculate($session->id);
            $expectedCashTotal = $calc['expected_cash_total'];

            return [
                'status' => 'paid',
                'replayed' => false,
                'payout' => $payout->fresh(['allocations', 'cashEvent']),
                'expected_cash_total' => $expectedCashTotal,
            ];
        });
    }

    private function assertValidPayingSession(?PosSession $session, int $settingId, User $cashier): void
    {
        if (! $session) {
            throw new DomainException('SESSION_NOT_FOUND');
        }

        if ((int) $session->setting_id !== $settingId) {
            throw new DomainException('SESSION_WRONG_BUSINESS');
        }

        if ((int) $session->cashier_user_id !== (int) $cashier->id) {
            throw new DomainException('SESSION_NOT_OWNED');
        }

        if ($session->status !== PosSession::STATUS_OPEN) {
            throw new DomainException('SESSION_NOT_OPEN');
        }

        if (! $session->terminal_id) {
            throw new DomainException('SESSION_NON_TERMINAL');
        }
    }

    private function assertClaimEligibleForPayout(PosReturnRefundClaim $claim, int $settingId): void
    {
        if ((int) $claim->setting_id !== $settingId) {
            throw new DomainException('CLAIM_WRONG_BUSINESS');
        }

        if (! $claim->isUnpaid()) {
            throw new DomainException('CLAIM_NOT_UNPAID');
        }

        if ((int) $claim->amount_minor <= 0) {
            throw new DomainException('CLAIM_AMOUNT_INVALID');
        }

        if (! $claim->allocationsMatchClaimTotal()) {
            throw new DomainException('CLAIM_ALLOCATION_MISMATCH');
        }

        $posReturn = $claim->posReturn;
        if (
            ! $posReturn
            || (int) $posReturn->setting_id !== $settingId
            || $posReturn->is_reversed
            || $posReturn->approval_status !== PosReturn::APPROVAL_STATUS_APPROVED
            || $posReturn->status !== PosReturn::STATUS_AWAITING_SETTLEMENT
        ) {
            throw new DomainException('POS_RETURN_NOT_ELIGIBLE');
        }
    }

    private function generatePayoutReference(): string
    {
        return 'PRP-' . now()->format('YmdHis') . '-' . strtoupper(Str::random(5));
    }
}
