<?php

namespace Modules\Pos\Http\Controllers;

use App\Http\Controllers\Controller;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Pos\Entities\PosReturnRefundClaim;
use Modules\Pos\Entities\PosSession;
use Modules\Pos\Services\PosApprovalRequestService;
use Modules\Pos\Services\PosReturnRefundPayoutService;
use Modules\Pos\Services\PosRolePolicyService;

class PosReturnRefundPayoutController extends Controller
{
    public function __construct(
        private readonly PosReturnRefundPayoutService $payoutService,
        private readonly PosRolePolicyService $rolePolicy,
        private readonly PosApprovalRequestService $approvalRequestService
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->rolePolicy->hasReturnPayoutAuthority($user)) {
            return response()->json(['message' => 'Anda tidak memiliki izin untuk pembayaran retur tunai.'], 403);
        }

        $settingId = $this->currentSettingId();
        $activeSessionId = $this->resolveActiveSessionId($request, $settingId, (int) $user->id);
        $search = $request->query('search');
        $perPage = min(50, max(5, (int) $request->query('per_page', 15)));

        $paginator = $this->payoutService->listEligibleClaims(
            $settingId,
            is_string($search) ? $search : null,
            $perPage,
            $user,
            $activeSessionId > 0 ? $activeSessionId : null
        );

        $items = collect($paginator->items())->map(function (PosReturnRefundClaim $claim) {
            $posReturn = $claim->posReturn;
            $snapshot = is_array($posReturn?->source_snapshot) ? $posReturn->source_snapshot : [];
            $originalMethods = collect($snapshot['payments'] ?? [])
                ->map(fn ($p) => is_array($p) ? ($p['method_name'] ?? $p['payment_method'] ?? $p['method'] ?? $p['name'] ?? null) : null)
                ->filter()
                ->unique()
                ->values()
                ->all();

            return [
                'claim_id' => $claim->id,
                'claim_version' => (int) $claim->version,
                'pos_return_id' => $claim->pos_return_id,
                'return_reference' => $posReturn?->reference,
                'receipt_number' => $posReturn?->receipt_number,
                'transaction_code' => $posReturn?->transaction_code,
                'customer_name' => $posReturn?->customer_name ?: 'Guest',
                'amount' => (float) $claim->amount,
                'amount_minor' => (int) $claim->amount_minor,
                'debt_reduction_amount' => (float) $claim->debt_reduction_amount,
                'approved_at' => $claim->approved_at?->toIso8601String(),
                'original_payment_methods' => $originalMethods,
                'owner_count' => $claim->allocations->count(),
                'latest_approval_request' => $claim->getAttribute('latest_approval_request'),
            ];
        })->values();

        return response()->json([
            'data' => $items,
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'total' => $paginator->total(),
            'permissions' => [
                'can_payout_direct' => $this->rolePolicy->hasDirectReturnPayoutAuthority($user),
                'can_payout_request' => $this->rolePolicy->hasRequestReturnPayoutAuthority($user),
                'requires_approval' => $this->rolePolicy->requiresReturnPayoutApproval($user),
            ],
        ]);
    }

    public function requestApproval(Request $request, int $claimId): JsonResponse
    {
        $user = $request->user();
        if (! $this->rolePolicy->hasReturnPayoutAuthority($user)) {
            return response()->json(['message' => 'Anda tidak memiliki izin untuk mengajukan pembayaran retur tunai.'], 403);
        }

        $settingId = $this->currentSettingId();
        $sessionId = $this->resolveActiveSessionId($request, $settingId, (int) $user->id);

        if ($sessionId <= 0) {
            return response()->json(['message' => 'Tidak ada sesi terminal POS aktif untuk kasir ini.'], 422);
        }

        try {
            $approvalRequest = $this->payoutService->createApprovalRequest($claimId, $settingId, $sessionId, $user);

            return response()->json([
                'request_id' => $approvalRequest->id,
                'status' => $approvalRequest->status,
                'pos_session_id' => $approvalRequest->pos_session_id,
            ], 201);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function checkApprovalStatus(Request $request, int $requestId): JsonResponse
    {
        try {
            $status = $this->approvalRequestService->checkStatus($requestId, $request->user());

            return response()->json($status);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    public function confirm(Request $request, int $claimId): JsonResponse
    {
        $user = $request->user();
        if (! $this->rolePolicy->hasReturnPayoutAuthority($user)) {
            return response()->json(['message' => 'Anda tidak memiliki izin untuk pembayaran retur tunai.'], 403);
        }

        $settingId = $this->currentSettingId();
        $sessionId = $this->resolveActiveSessionId($request, $settingId, (int) $user->id);

        if ($sessionId <= 0) {
            return response()->json(['message' => 'Tidak ada sesi terminal POS aktif untuk kasir ini.'], 422);
        }

        $data = $request->validate([
            'approval_token' => ['nullable', 'string', 'max:120'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
            'amount_minor' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $result = $this->payoutService->executePayout($claimId, $settingId, $sessionId, $user, $data);

            $payout = $result['payout'];
            $responsePayload = [
                'status' => $result['status'],
                'replayed' => $result['replayed'],
                'payout' => [
                    'id' => $payout->id,
                    'reference' => $payout->reference,
                    'pos_return_id' => $payout->pos_return_id,
                    'return_reference' => $payout->metadata['return_reference'] ?? $payout->posReturn?->reference,
                    'receipt_number' => $payout->metadata['receipt_number'] ?? $payout->posReturn?->receipt_number,
                    'amount' => (float) $payout->amount,
                    'amount_minor' => (int) $payout->amount_minor,
                    'authorization_mode' => $payout->authorization_mode,
                    'paid_at' => $payout->paid_at?->toIso8601String(),
                    'pos_session_id' => $payout->pos_session_id,
                ],
            ];

            // Preserve pos.sessions.viewExpectedCash visibility restriction
            if ($user->can('pos.sessions.viewExpectedCash')) {
                $responsePayload['expected_cash_total'] = $result['expected_cash_total'];
            }

            return response()->json($responsePayload, 200);
        } catch (DomainException $e) {
            $code = $e->getMessage();
            $status = match ($code) {
                'UNAUTHORIZED_PAYOUT' => 403,
                'CLAIM_NOT_FOUND' => 404,
                'CLAIM_ALREADY_PAID' => 409,
                default => 422,
            };

            return response()->json([
                'message' => $code,
                'code' => $code,
            ], $status);
        }
    }

    private function currentSettingId(): int
    {
        $settingId = (int) session('setting_id');
        abort_if($settingId <= 0, 403, 'Setting context is required.');

        return $settingId;
    }

    private function resolveActiveSessionId(Request $request, int $settingId, int $userId): int
    {
        $explicit = (int) $request->input('pos_session_id', 0);
        if ($explicit > 0) {
            return $explicit;
        }

        $openSession = PosSession::query()
            ->where('setting_id', $settingId)
            ->where('cashier_user_id', $userId)
            ->where('status', PosSession::STATUS_OPEN)
            ->whereNotNull('terminal_id')
            ->latest('id')
            ->first();

        return $openSession ? (int) $openSession->id : 0;
    }
}
