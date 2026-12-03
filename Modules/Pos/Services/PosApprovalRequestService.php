<?php

namespace Modules\Pos\Services;

use App\Models\User;
use DomainException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Modules\Pos\Entities\PosActionApprovalRequest;
use Modules\Pos\Entities\PosActionApprovalToken;
use Modules\Pos\Entities\PosSupervisorApproval;
use Modules\Pos\Services\Exceptions\PosOtpRateLimitedException;

class PosApprovalRequestService
{
    public const PENDING_TTL_MINUTES = 10;
    public const TOKEN_TTL_MINUTES = 10;

    private readonly PosActionApprovalPolicyService $policyService;
    private readonly PosOtpVerificationService $otpService;

    public function __construct(
        private readonly PosApprovalTokenService $tokenService,
        ?PosActionApprovalPolicyService $policyService = null,
        ?PosOtpVerificationService $otpService = null
    ) {
        $this->policyService = $policyService ?? app(PosActionApprovalPolicyService::class);
        $this->otpService = $otpService ?? app(PosOtpVerificationService::class);
    }

    public function createRequest(
        int $settingId,
        int $sessionId,
        User $requester,
        string $actionType,
        string $targetType,
        int $targetId,
        array $payload
    ): PosActionApprovalRequest {
        $this->policyService->assertRequesterCanCreateRequest($requester, $actionType);

        // Cancel any existing PENDING or APPROVED requests for the same action+target from this user.
        // Lock tokens before requests to preserve the global lock order.
        return DB::transaction(function () use (
            $settingId,
            $sessionId,
            $requester,
            $actionType,
            $targetType,
            $targetId,
            $payload
        ) {
            $existingIds = PosActionApprovalRequest::query()
                ->where('requested_by', $requester->id)
                ->where('action_type', $actionType)
                ->where('target_id', $targetId)
                ->whereIn('status', [
                    PosActionApprovalRequest::STATUS_PENDING,
                    PosActionApprovalRequest::STATUS_APPROVED,
                ])
                ->orderBy('id')
                ->pluck('id')
                ->all();

            if (! empty($existingIds)) {
                PosActionApprovalToken::query()
                    ->whereIn('approval_request_id', $existingIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $existingRequests = PosActionApprovalRequest::query()
                    ->whereIn('id', $existingIds)
                    ->whereIn('status', [
                        PosActionApprovalRequest::STATUS_PENDING,
                        PosActionApprovalRequest::STATUS_APPROVED,
                    ])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                foreach ($existingRequests as $existing) {
                    $existing->update(['status' => PosActionApprovalRequest::STATUS_CANCELLED]);

                    PosActionApprovalToken::query()
                        ->where('approval_request_id', $existing->id)
                        ->whereNull('consumed_at')
                        ->update([
                            'consumed_at' => now(),
                            'consumed_by' => $requester->id,
                            'consumed_context' => json_encode([
                                'action' => 'replaced_by_new_request',
                            ]),
                            'updated_at' => now(),
                        ]);
                }
            }

            return PosActionApprovalRequest::create([
                'setting_id' => $settingId,
                'pos_session_id' => $sessionId,
                'action_type' => $actionType,
                'target_type' => $targetType,
                'target_id' => $targetId,
                'request_payload' => $payload,
                'requested_by' => $requester->id,
                'status' => PosActionApprovalRequest::STATUS_PENDING,
            ]);
        });
    }

    public function checkStatus(int $requestId, User $requester): array
    {
        $request = PosActionApprovalRequest::query()
            ->where('id', $requestId)
            ->where('requested_by', $requester->id)
            ->with('token')
            ->first();

        if (! $request) {
            throw new DomainException('Request was not found.');
        }

        if ($request->status === PosActionApprovalRequest::STATUS_PENDING && $this->isPendingExpired($request)) {
            $this->markPendingExpired($request);
        }

        $tokenStr = null;
        $expiresAt = null;

        if ($request->status === PosActionApprovalRequest::STATUS_APPROVED && $request->token) {
            if ($request->token->consumed_at !== null) {
                $this->markApprovedConsumed($request);
            } elseif ($request->token->expires_at->lte(now())) {
                $this->markApprovedExpired($request);
            } else {
                $tokenStr = $request->token->token_hash;
                $expiresAt = $request->token->expires_at->toIso8601String();
            }
        }

        $normalizedState = strtolower((string) $request->status);
        $requiresFreshRequest = in_array($request->status, [
            PosActionApprovalRequest::STATUS_EXPIRED,
            PosActionApprovalRequest::STATUS_REJECTED,
            PosActionApprovalRequest::STATUS_CANCELLED,
            PosActionApprovalRequest::STATUS_CONSUMED,
        ], true);

        return [
            'request_id' => (int) $request->id,
            'action_type' => $request->action_type,
            'status' => $request->status,
            'state' => $normalizedState,
            'authorization_method' => $request->decided_at ? $request->effectiveAuthorizationMethod() : null,
            'token_ready' => $tokenStr !== null,
            'can_retry_check' => $request->status === PosActionApprovalRequest::STATUS_PENDING,
            'requires_fresh_request' => $requiresFreshRequest,
            'approval_token' => $tokenStr,
            'token' => $tokenStr,
            'expires_at' => $expiresAt,
            'decision_reason' => $request->decision_reason,
            'message' => $request->status === PosActionApprovalRequest::STATUS_EXPIRED
                ? 'Permintaan atau token persetujuan telah kedaluwarsa. Silakan ajukan permintaan baru.'
                : null,
        ];
    }

    public function cancelRequest(int $requestId, User $requester): void
    {
        DB::transaction(function () use ($requestId, $requester) {
            // Lock token (if any) then request in the same order as payout execution
            // so concurrent cancellation cannot overwrite CONSUMED status or payout context.
            $token = PosActionApprovalToken::query()
                ->where('approval_request_id', $requestId)
                ->lockForUpdate()
                ->first();

            $request = PosActionApprovalRequest::query()
                ->where('id', $requestId)
                ->where('requested_by', $requester->id)
                ->lockForUpdate()
                ->first();

            if (! $request) {
                throw new DomainException('Request was not found.');
            }

            if ($request->status === PosActionApprovalRequest::STATUS_PENDING && $this->isPendingExpired($request)) {
                $this->markPendingExpired($request);
                throw new DomainException('REQUEST_EXPIRED');
            }

            if (! in_array($request->status, [
                PosActionApprovalRequest::STATUS_PENDING,
                PosActionApprovalRequest::STATUS_APPROVED,
            ], true)) {
                throw new DomainException('NOT_PENDING');
            }

            if ($token !== null && $token->consumed_at !== null) {
                throw new DomainException('NOT_PENDING');
            }

            $request->update(['status' => PosActionApprovalRequest::STATUS_CANCELLED]);

            if ($token !== null) {
                PosActionApprovalToken::query()
                    ->whereKey($token->getKey())
                    ->whereNull('consumed_at')
                    ->update([
                        'consumed_at' => now(),
                        'consumed_by' => $requester->id,
                        'consumed_context' => json_encode([
                            'action' => 'cancelled_by_requester',
                        ]),
                        'updated_at' => now(),
                    ]);
            }
        });
    }

    public function listPending(int $settingId, ?array $filters = []): LengthAwarePaginator
    {
        // Lazily expire stale pending requests for this setting before listing
        PosActionApprovalRequest::query()
            ->where('setting_id', $settingId)
            ->where('status', PosActionApprovalRequest::STATUS_PENDING)
            ->where('created_at', '<=', now()->subMinutes(self::PENDING_TTL_MINUTES))
            ->update([
                'status' => PosActionApprovalRequest::STATUS_EXPIRED,
                'updated_at' => now(),
            ]);

        $query = PosActionApprovalRequest::query()
            ->where('setting_id', $settingId)
            ->with(['requester', 'session']);

        if (empty($filters['status'])) {
            $query->where('status', PosActionApprovalRequest::STATUS_PENDING);
        } else {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['action_type'])) {
            $query->where('action_type', $filters['action_type']);
        }

        if (! empty($filters['requested_by'])) {
            $query->where('requested_by', $filters['requested_by']);
        }

        return $query->latest()->paginate(15);
    }

    public function approveRequest(
        int $requestId,
        User $supervisor,
        ?string $note = null,
        ?int $settingId = null,
        string $authorizationMethod = PosActionApprovalRequest::METHOD_QUEUE,
        array $extraAuditContext = []
    ): array {
        return DB::transaction(function () use (
            $requestId,
            $supervisor,
            $note,
            $settingId,
            $authorizationMethod,
            $extraAuditContext
        ) {
            // Lock order: token before request
            $existingToken = PosActionApprovalToken::query()
                ->where('approval_request_id', $requestId)
                ->lockForUpdate()
                ->first();

            $query = PosActionApprovalRequest::query()->whereKey($requestId);
            if ($settingId !== null) {
                $query->where('setting_id', $settingId);
            }
            $request = $query->lockForUpdate()->first();

            if (! $request) {
                throw new DomainException('Request was not found.');
            }

            if ($request->status === PosActionApprovalRequest::STATUS_PENDING && $this->isPendingExpired($request)) {
                $this->markPendingExpired($request);
                throw new DomainException('REQUEST_EXPIRED');
            }

            if ($request->status !== PosActionApprovalRequest::STATUS_PENDING || $existingToken !== null) {
                throw new DomainException('ALREADY_DECIDED');
            }

            $this->policyService->assertCanApproveAction(
                $supervisor,
                $request->action_type,
                (int) $request->setting_id
            );

            $actionParam = $this->policyService->supervisorActionFor($request->action_type);
            $decidedAt = now();

            $affected = PosActionApprovalRequest::query()
                ->whereKey($request->id)
                ->where('status', PosActionApprovalRequest::STATUS_PENDING)
                ->update([
                    'status' => PosActionApprovalRequest::STATUS_APPROVED,
                    'decided_by' => $supervisor->id,
                    'decided_at' => $decidedAt,
                    'decision_reason' => $note,
                    'authorization_method' => $authorizationMethod,
                    'updated_at' => $decidedAt,
                ]);

            if ($affected !== 1) {
                throw new DomainException('ALREADY_DECIDED');
            }

            $request->refresh();

            $contextSnapshot = $this->buildAuditContext($request, $supervisor, $authorizationMethod, $decidedAt, $extraAuditContext);

            PosSupervisorApproval::create([
                'setting_id' => $request->setting_id,
                'action_type' => $actionParam,
                'target_type' => 'pos_session',
                'target_id' => $request->pos_session_id,
                'requested_by' => $request->requested_by,
                'approved_by' => $supervisor->id,
                'approval_result' => PosSupervisorApproval::RESULT_APPROVED,
                'authorization_method' => $authorizationMethod,
                'reason' => $note,
                'context_snapshot' => $contextSnapshot,
                'occurred_at' => $decidedAt,
            ]);

            $tokenTTL = self::TOKEN_TTL_MINUTES;
            $tokenStr = $this->tokenService->issueToken($request, $tokenTTL);
            $tokenRecord = $request->token()->first();

            return [
                'request_id' => (int) $request->id,
                'status' => PosActionApprovalRequest::STATUS_APPROVED,
                'state' => 'approved',
                'authorization_method' => $authorizationMethod,
                'token_ttl_seconds' => $tokenTTL * 60,
                'expires_at' => $tokenRecord?->expires_at?->toIso8601String(),
                '_issued_token' => $tokenStr,
            ];
        });
    }

    /**
     * Approve an existing pending POS action request using a supervisor's TOTP code.
     * Scoped strictly to the owning requester, active setting, and POS session.
     *
     * @return array<string, mixed>
     */
    public function approveRequestWithOtp(
        int $requestId,
        User $requester,
        int $settingId,
        int $sessionId,
        int $supervisorId,
        string $otpCode
    ): array {
        $request = PosActionApprovalRequest::query()
            ->where('id', $requestId)
            ->where('requested_by', $requester->id)
            ->where('setting_id', $settingId)
            ->where('pos_session_id', $sessionId)
            ->with('token')
            ->first();

        if (! $request) {
            throw new DomainException('Request was not found.');
        }

        // If already approved and token is still valid, return the existing result without
        // reserving another OTP step, issuing a new token, or extending expiry.
        if ($request->status === PosActionApprovalRequest::STATUS_APPROVED) {
            $status = $this->checkStatus($requestId, $requester);
            if ($status['token_ready']) {
                return $status;
            }

            throw new DomainException($status['status'] === PosActionApprovalRequest::STATUS_EXPIRED ? 'REQUEST_EXPIRED' : 'ALREADY_DECIDED');
        }

        if ($request->status === PosActionApprovalRequest::STATUS_PENDING && $this->isPendingExpired($request)) {
            $this->markPendingExpired($request);
            throw new DomainException('REQUEST_EXPIRED');
        }

        if ($request->status !== PosActionApprovalRequest::STATUS_PENDING) {
            throw new DomainException('ALREADY_DECIDED');
        }

        // Atomic rate-limit admission: reserve a failure slot BEFORE verifying OTP so a parallel
        // burst cannot bypass the limit. Release the slot on success or already-decided race.
        $rateLimit = $this->otpService->reserveAttemptSlot((int) $requester->id, $supervisorId);
        if ($rateLimit['blocked']) {
            throw new PosOtpRateLimitedException(
                $rateLimit['retry_after'],
                (string) ($rateLimit['scope'] ?? 'pair')
            );
        }

        $supervisor = User::query()->find($supervisorId);
        if (! $supervisor) {
            throw new DomainException('INVALID_SUPERVISOR');
        }

        $this->policyService->assertCanApproveActionWithOtp($supervisor, $request->action_type, $settingId);

        $otpFailureReason = null;
        $otpVerified = false;
        $raceAlreadyApproved = false;

        try {
            $result = DB::transaction(function () use (
                $requestId,
                $supervisor,
                $settingId,
                $otpCode,
                &$otpFailureReason,
                &$otpVerified,
                &$raceAlreadyApproved
            ) {
                // Global lock order: supervisor OTP replay lock BEFORE token/request locks
                $verification = $this->otpService->verifyAndReserveStep($supervisor, $otpCode);
                if (! $verification['valid']) {
                    $otpFailureReason = $verification['reason'] ?? 'INVALID_OTP';
                    return null;
                }

                $otpVerified = true;

                try {
                    return $this->approveRequest(
                        $requestId,
                        $supervisor,
                        null,
                        $settingId,
                        PosActionApprovalRequest::METHOD_OTP
                    );
                } catch (DomainException $e) {
                    if ($e->getMessage() === 'ALREADY_DECIDED') {
                        $raceAlreadyApproved = true;
                    }
                    // Roll back OTP step reservation by rethrowing
                    throw $e;
                }
            });
        } catch (\Throwable $e) {
            // Release reserved attempt slot for any non-credential failure (valid OTP followed by
            // expiry, concurrent rejection/cancellation, or persistence rollback).
            if ($otpVerified) {
                $this->otpService->releaseAttemptSlot((int) $requester->id, $supervisorId);
            }

            if ($raceAlreadyApproved) {
                $status = $this->checkStatus($requestId, $requester);
                if ($status['token_ready']) {
                    return $status;
                }
            }
            throw $e;
        }

        if ($otpFailureReason !== null) {
            // If a concurrent duplicate submission won while we were verifying, return the
            // existing approved result and release the attempt slot instead of reporting a failure.
            $status = $this->checkStatus($requestId, $requester);
            if ($status['token_ready']) {
                $this->otpService->releaseAttemptSlot((int) $requester->id, $supervisorId);
                return $status;
            }

            throw new DomainException($otpFailureReason);
        }

        // OTP succeeded — release the reserved failure slot
        $this->otpService->releaseAttemptSlot((int) $requester->id, $supervisorId);

        return [
            'request_id' => (int) $result['request_id'],
            'action_type' => $request->action_type,
            'status' => $result['status'],
            'state' => $result['state'],
            'authorization_method' => PosActionApprovalRequest::METHOD_OTP,
            'token_ready' => true,
            'can_retry_check' => false,
            'requires_fresh_request' => false,
            'approval_token' => $result['_issued_token'],
            'token' => $result['_issued_token'],
            'expires_at' => $result['expires_at'],
            'decision_reason' => null,
            'message' => null,
        ];
    }

    public function rejectRequest(int $requestId, User $supervisor, string $reason, ?int $settingId = null): array
    {
        return DB::transaction(function () use ($requestId, $supervisor, $reason, $settingId) {
            // Lock order: token before request
            PosActionApprovalToken::query()
                ->where('approval_request_id', $requestId)
                ->lockForUpdate()
                ->first();

            $query = PosActionApprovalRequest::query()->whereKey($requestId);
            if ($settingId !== null) {
                $query->where('setting_id', $settingId);
            }
            $request = $query->lockForUpdate()->first();

            if (! $request) {
                throw new DomainException('Request was not found.');
            }

            if ($request->status === PosActionApprovalRequest::STATUS_PENDING && $this->isPendingExpired($request)) {
                $this->markPendingExpired($request);
                throw new DomainException('REQUEST_EXPIRED');
            }

            if ($request->status !== PosActionApprovalRequest::STATUS_PENDING) {
                throw new DomainException('ALREADY_DECIDED');
            }

            if (! (bool) $supervisor->is_active || ! $this->policyService->supervisorBelongsToSetting($supervisor, (int) $request->setting_id)) {
                throw new DomainException('INVALID_SUPERVISOR');
            }

            if (! $supervisor->hasRole('Super Admin') && ! $supervisor->can('pos.supervisor.approval')) {
                throw new DomainException('MISSING_PERMISSION');
            }

            $actionParam = $this->policyService->supervisorActionFor($request->action_type);
            $decidedAt = now();

            $affected = PosActionApprovalRequest::query()
                ->whereKey($request->id)
                ->where('status', PosActionApprovalRequest::STATUS_PENDING)
                ->update([
                    'status' => PosActionApprovalRequest::STATUS_REJECTED,
                    'decided_by' => $supervisor->id,
                    'decided_at' => $decidedAt,
                    'decision_reason' => $reason,
                    'authorization_method' => PosActionApprovalRequest::METHOD_QUEUE,
                    'updated_at' => $decidedAt,
                ]);

            if ($affected !== 1) {
                throw new DomainException('ALREADY_DECIDED');
            }

            $request->refresh();

            PosSupervisorApproval::create([
                'setting_id' => $request->setting_id,
                'action_type' => $actionParam,
                'target_type' => 'pos_session',
                'target_id' => $request->pos_session_id,
                'requested_by' => $request->requested_by,
                'approved_by' => $supervisor->id,
                'approval_result' => PosSupervisorApproval::RESULT_REJECTED,
                'authorization_method' => PosSupervisorApproval::METHOD_QUEUE,
                'reason' => $reason,
                'context_snapshot' => $this->buildAuditContext(
                    $request,
                    $supervisor,
                    PosSupervisorApproval::METHOD_QUEUE,
                    $decidedAt
                ),
                'occurred_at' => $decidedAt,
            ]);

            return [
                'request_id' => (int) $request->id,
                'status' => PosActionApprovalRequest::STATUS_REJECTED,
                'state' => 'rejected',
                'authorization_method' => PosActionApprovalRequest::METHOD_QUEUE,
                'decision_reason' => $reason,
            ];
        });
    }

    public function isPendingExpired(PosActionApprovalRequest $request): bool
    {
        if ($request->status !== PosActionApprovalRequest::STATUS_PENDING || $request->created_at === null) {
            return false;
        }

        return $request->created_at->copy()->addMinutes(self::PENDING_TTL_MINUTES)->lte(now());
    }

    private function markPendingExpired(PosActionApprovalRequest $request): void
    {
        PosActionApprovalRequest::query()
            ->whereKey($request->id)
            ->where('status', PosActionApprovalRequest::STATUS_PENDING)
            ->update([
                'status' => PosActionApprovalRequest::STATUS_EXPIRED,
                'updated_at' => now(),
            ]);

        $request->refresh();
    }

    private function markApprovedExpired(PosActionApprovalRequest $request): void
    {
        PosActionApprovalRequest::query()
            ->whereKey($request->id)
            ->where('status', PosActionApprovalRequest::STATUS_APPROVED)
            ->update([
                'status' => PosActionApprovalRequest::STATUS_EXPIRED,
                'updated_at' => now(),
            ]);

        $request->refresh();
    }

    private function markApprovedConsumed(PosActionApprovalRequest $request): void
    {
        PosActionApprovalRequest::query()
            ->whereKey($request->id)
            ->where('status', PosActionApprovalRequest::STATUS_APPROVED)
            ->update([
                'status' => PosActionApprovalRequest::STATUS_CONSUMED,
                'updated_at' => now(),
            ]);

        $request->refresh();
    }

    private function buildAuditContext(
        PosActionApprovalRequest $request,
        User $supervisor,
        string $authorizationMethod,
        \Illuminate\Support\Carbon $decidedAt,
        array $extra = []
    ): array {
        $payload = is_array($request->request_payload) ? $request->request_payload : [];

        // Strip any accidental credential keys before persisting audit evidence
        unset($payload['otp'], $payload['otp_code'], $payload['code'], $payload['two_factor_secret'], $payload['secret']);
        unset($extra['otp'], $extra['otp_code'], $extra['code'], $extra['two_factor_secret'], $extra['secret']);

        $base = [
            'approval_request_id' => (int) $request->id,
            'request_action_type' => $request->action_type,
            'target_type' => $request->target_type,
            'target_id' => (int) $request->target_id,
            'authorization_method' => $authorizationMethod,
            'requester_id' => (int) $request->requested_by,
            'approver_id' => (int) $supervisor->id,
            'approval_timestamp' => $decidedAt->toIso8601String(),
        ];

        if ($request->action_type === PosActionApprovalRequest::ACTION_LINE_TOTAL_OVERRIDE && ! empty($payload)) {
            $base = array_merge($base, [
                'line_id' => $request->target_id,
                'source_total' => $payload['source_total_minor'] ?? ($payload['source_total'] ?? null),
                'target_total' => $payload['requested_total_minor'] ?? ($payload['target_total'] ?? ($payload['line_total'] ?? null)),
                'fingerprint' => $payload['fingerprint'] ?? null,
                'reason' => $payload['reason'] ?? null,
            ]);
        } elseif ($request->action_type === PosActionApprovalRequest::ACTION_LINE_UNIT_PRICE_OVERRIDE && ! empty($payload)) {
            $base = array_merge($base, [
                'line_id' => $request->target_id,
                'source_unit_price' => $payload['source_unit_price_minor'] ?? ($payload['source_unit_price'] ?? null),
                'target_unit_price' => $payload['requested_unit_price_minor'] ?? ($payload['requested_unit_price'] ?? null),
                'fingerprint' => $payload['fingerprint'] ?? null,
                'reason' => $payload['reason'] ?? null,
            ]);
        } elseif ($request->action_type === PosActionApprovalRequest::ACTION_RETURN_REFUND_PAYOUT && ! empty($payload)) {
            $base = array_merge($base, [
                'claim_id' => $payload['claim_id'] ?? $request->target_id,
                'claim_version' => $payload['claim_version'] ?? null,
                'pos_return_id' => $payload['pos_return_id'] ?? null,
                'return_reference' => $payload['return_reference'] ?? null,
                'receipt_number' => $payload['receipt_number'] ?? null,
                'customer_name' => $payload['customer_name'] ?? null,
                'amount_minor' => $payload['amount_minor'] ?? null,
                'original_payment_methods' => $payload['original_payment_methods'] ?? [],
            ]);
        } elseif (! empty($payload)) {
            $base['request_payload'] = $payload;
        }

        return array_merge($base, $extra);
    }
}
