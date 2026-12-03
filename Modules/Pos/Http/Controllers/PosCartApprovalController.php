<?php

namespace Modules\Pos\Http\Controllers;

use App\Http\Controllers\Controller;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Pos\Entities\PosSession;
use Modules\Pos\Services\Exceptions\PosOtpRateLimitedException;
use Modules\Pos\Services\PosApprovalRequestService;
use Modules\Pos\Services\PosCartService;

class PosCartApprovalController extends Controller
{
    public function __construct(
        private readonly PosApprovalRequestService $requestService,
        private readonly PosCartService $cartService
    ) {
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'action_type' => 'required|string',
            'target_type' => 'required|string',
            'target_id'   => 'required|integer',
            'payload'     => 'nullable|array',
            'reason'      => 'nullable|string|max:255',
        ]);

        $actionType = (string) $request->input('action_type');
        if (
            $actionType === \Modules\Pos\Entities\PosActionApprovalRequest::ACTION_TOTAL_PRICE_OVERRIDE
            || $actionType === \Modules\Pos\Entities\PosActionApprovalRequest::ACTION_PRICE_OVERRIDE
        ) {
            return response()->json([
                'message' => 'Tindakan penyesuaian harga ini telah digantikan oleh total baris.',
            ], 422);
        }

        if (strcasecmp($actionType, \Modules\Pos\Entities\PosActionApprovalRequest::ACTION_RETURN_REFUND_PAYOUT) === 0) {
            return response()->json([
                'message' => 'Permintaan persetujuan pembayaran retur harus diajukan melalui endpoint Pembayaran Retur.',
            ], 422);
        }

        $settingId = $this->currentSettingId();
        $sessionId = $this->activeSessionId($request);

        $payload = (array) $request->input('payload', []);
        $reason = $request->filled('reason') ? $request->string('reason')->value() : ($payload['reason'] ?? null);

        if (\Modules\Pos\Entities\PosActionApprovalRequest::isRowOverrideAction($actionType)) {
            $lineId = (int) $request->input('target_id');
            $cart = app(\Modules\Pos\Services\PosCartSessionStore::class)->getCart($settingId, $sessionId);
            $line = $cart['lines'][$lineId] ?? null;

            if ($line === null) {
                return response()->json([
                    'message' => 'Baris keranjang tidak ditemukan.',
                ], 422);
            }

            // Only the requested value and reason are accepted from the client.
            // Source values, customer context, and the fingerprint are all
            // derived server-side from the authoritative cart.
            $requestedValue = $payload['requested_value']
                ?? $payload['requested_unit_price']
                ?? $payload['requested_total']
                ?? null;

            if ($requestedValue === null || ! is_numeric($requestedValue)) {
                return response()->json([
                    'message' => 'Nilai yang diminta wajib diisi dan berupa angka.',
                ], 422);
            }

            if ((float) $requestedValue < 0) {
                return response()->json([
                    'message' => 'Nilai yang diminta tidak boleh negatif.',
                ], 422);
            }

            try {
                $payload = app(\Modules\Pos\Services\PosRowOverrideApprovalPayloadBuilder::class)->build(
                    $actionType,
                    $settingId,
                    $sessionId,
                    $lineId,
                    $cart,
                    $line,
                    (int) round(((float) $requestedValue) * 100),
                    (int) $request->user()->id,
                    $reason
                );
            } catch (DomainException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        } else {
            $contextService = app(\Modules\Pos\Services\PosActionContextService::class);

            if ($actionType === \Modules\Pos\Entities\PosActionApprovalRequest::ACTION_QTY_REDUCE) {
                $lineId = (int) $request->input('target_id');
                $cart = app(\Modules\Pos\Services\PosCartSessionStore::class)->getCart($settingId, $sessionId);
                $line = $cart['lines'][$lineId] ?? null;

                if ($line === null) {
                    return response()->json([
                        'message' => 'Baris keranjang tidak ditemukan.',
                    ], 422);
                }

                $requestedQty = $payload['qty']
                    ?? $payload['to_qty']
                    ?? $payload['new_qty']
                    ?? $payload['requested_qty']
                    ?? null;

                if ($requestedQty === null || ! is_numeric($requestedQty)) {
                    return response()->json([
                        'message' => 'Kuantitas yang diminta wajib diisi dan berupa angka.',
                    ], 422);
                }

                try {
                    $contextPayload = $contextService->buildQtyReduceContext($cart, $lineId, $line, (int) $requestedQty);
                } catch (DomainException $e) {
                    return response()->json(['message' => $e->getMessage()], 422);
                }

                $payload = array_merge($payload, $contextPayload);
            } elseif ($actionType === \Modules\Pos\Entities\PosActionApprovalRequest::ACTION_LINE_REMOVE) {
                $lineId = (int) $request->input('target_id');
                $cart = app(\Modules\Pos\Services\PosCartSessionStore::class)->getCart($settingId, $sessionId);
                $line = $cart['lines'][$lineId] ?? null;

                if ($line === null) {
                    return response()->json([
                        'message' => 'Baris keranjang tidak ditemukan.',
                    ], 422);
                }

                $payload = array_merge($payload, $contextService->buildLineRemoveContext($cart, $lineId, $line));
            } elseif ($actionType === \Modules\Pos\Entities\PosActionApprovalRequest::ACTION_CART_CLEAR) {
                $cart = app(\Modules\Pos\Services\PosCartSessionStore::class)->getCart($settingId, $sessionId);
                $payload = array_merge($payload, $contextService->buildCartClearContext($cart));
            } elseif ($actionType === \Modules\Pos\Entities\PosActionApprovalRequest::ACTION_TRANSACTION_CANCEL) {
                $transactionId = (int) $request->input('target_id');
                $transaction = \Modules\Pos\Entities\PosTransaction::query()
                    ->where('setting_id', $settingId)
                    ->whereKey($transactionId)
                    ->first();

                if (! $transaction) {
                    return response()->json([
                        'message' => 'Transaksi tidak ditemukan.',
                    ], 422);
                }

                if ($transaction->status !== \Modules\Pos\Entities\PosTransaction::STATUS_DRAFT) {
                    return response()->json([
                        'message' => 'Hanya transaksi draft yang dapat dibatalkan.',
                    ], 422);
                }

                $payload = array_merge($payload, $contextService->buildTransactionCancelContext($transaction));
            } elseif ($actionType === \Modules\Pos\Entities\PosActionApprovalRequest::ACTION_CHECKOUT_AS_DEBT) {
                $cartSnapshotForDebt = $this->cartService->getSnapshot($settingId, $sessionId);
                $paymentTermId = isset($payload['payment_term_id']) && is_numeric($payload['payment_term_id'])
                    ? (int) $payload['payment_term_id']
                    : null;

                $chainPayments = null;
                $cartToken = isset($payload['cart_token']) && is_string($payload['cart_token'])
                    ? trim($payload['cart_token'])
                    : null;
                if ($cartToken !== null && $cartToken !== '') {
                    $chain = $request->session()->get("payment_chain_{$cartToken}");
                    if (is_array($chain) && is_array($chain['payments'] ?? null)) {
                        $chainPayments = $chain['payments'];
                    }
                }

                $debtPaymentState = [
                    'amount_paid' => (float) ($payload['amount_paid'] ?? ($payload['payment']['amount_paid'] ?? 0)),
                    'payments' => $chainPayments !== null ? $chainPayments : (
                        is_array($payload['payments'] ?? null) ? $payload['payments'] : (
                            ((float) ($payload['amount_paid'] ?? ($payload['payment']['amount_paid'] ?? 0)) > 0)
                                ? [['payment_method_id' => $payload['payment']['payment_method_id'] ?? ($payload['payment_method_id'] ?? null), 'amount' => (float) ($payload['amount_paid'] ?? ($payload['payment']['amount_paid'] ?? 0))]]
                                : []
                        )
                    ),
                ];
                $payload = array_merge($payload, $contextService->buildDebtCheckoutContext($cartSnapshotForDebt, $paymentTermId, $debtPaymentState));
            }

            if ($reason !== null) {
                $payload['reason'] = $reason;
            }
        }

        $targetType = match ($actionType) {
            \Modules\Pos\Entities\PosActionApprovalRequest::ACTION_QTY_REDUCE,
            \Modules\Pos\Entities\PosActionApprovalRequest::ACTION_LINE_REMOVE => 'pos_cart_line',
            \Modules\Pos\Entities\PosActionApprovalRequest::ACTION_CART_CLEAR => 'pos_session',
            \Modules\Pos\Entities\PosActionApprovalRequest::ACTION_TRANSACTION_CANCEL => 'pos_transaction',
            \Modules\Pos\Entities\PosActionApprovalRequest::ACTION_CHECKOUT_AS_DEBT => 'pos_cart',
            default => (string) $request->input('target_type'),
        };

        $targetId = match ($actionType) {
            \Modules\Pos\Entities\PosActionApprovalRequest::ACTION_CART_CLEAR => $sessionId,
            \Modules\Pos\Entities\PosActionApprovalRequest::ACTION_CHECKOUT_AS_DEBT => 0,
            default => (int) $request->input('target_id'),
        };

        try {
            $approvalRequest = $this->requestService->createRequest(
                $settingId,
                $sessionId,
                $request->user(),
                $actionType,
                $targetType,
                $targetId,
                $payload
            );
        } catch (DomainException $e) {
            if ($e->getMessage() === 'DEBT_PERMISSION_REQUIRED') {
                return response()->json([
                    'code' => 'DEBT_PERMISSION_REQUIRED',
                    'message' => 'Anda tidak memiliki izin untuk mengajukan atau menyelesaikan Kasbon.',
                ], 403);
            }

            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }

        $cartSnapshot = $this->cartService->getSnapshot($settingId, $sessionId);

        return response()->json([
            'request_id' => $approvalRequest->id,
            'status'     => $approvalRequest->status,
            'cart_snapshot' => $cartSnapshot,
        ], 201);
    }

    public function show(int $id, Request $request): JsonResponse
    {
        try {
            $statusData = $this->requestService->checkStatus($id, $request->user());
            return response()->json($statusData);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    public function cancel(int $id, Request $request): JsonResponse
    {
        try {
            $this->requestService->cancelRequest($id, $request->user());
            return response()->json(['message' => 'Layanan telah dibatalkan']);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function approveWithOtp(int $id, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'supervisor_id' => ['required', 'integer'],
            'otp_code' => ['required', 'string', 'max:20'],
        ]);

        $settingId = $this->currentSettingId();
        $sessionId = $this->activeSessionId($request);

        try {
            $result = $this->requestService->approveRequestWithOtp(
                $id,
                $request->user(),
                $settingId,
                $sessionId,
                (int) $validated['supervisor_id'],
                (string) $validated['otp_code']
            );

            return response()->json($result);
        } catch (PosOtpRateLimitedException $e) {
            return response()->json([
                'code' => 'OTP_RATE_LIMITED',
                'retry_after' => $e->retryAfterSeconds,
                'scope' => $e->scope,
                'message' => "Terlalu banyak percobaan OTP gagal. Coba lagi dalam {$e->retryAfterSeconds} detik atau gunakan antrian persetujuan.",
            ], 429);
        } catch (DomainException $e) {
            $code = $e->getMessage();

            if ($code === 'Request was not found.') {
                return response()->json([
                    'code' => 'REQUEST_NOT_FOUND',
                    'message' => 'Permintaan persetujuan tidak ditemukan.',
                ], 404);
            }

            $messages = [
                'REQUEST_EXPIRED' => 'Permintaan persetujuan telah kedaluwarsa. Silakan ajukan permintaan baru.',
                'ALREADY_DECIDED' => 'Permintaan persetujuan sudah diproses sebelumnya.',
                'OTP_REUSED' => 'Kode OTP ini sudah digunakan. Silakan tunggu kode baru dari authenticator atau gunakan antrian persetujuan.',
                'INVALID_OTP' => 'Kode OTP tidak valid. Periksa kembali kode atau gunakan antrian persetujuan.',
                'INVALID_SUPERVISOR' => 'Supervisor tidak aktif atau tidak terdaftar pada toko ini.',
                'MISSING_PERMISSION' => 'Supervisor tidak memiliki izin untuk menyetujui tindakan ini.',
                'TOTP_NOT_CONFIGURED' => 'Supervisor belum mengaktifkan authenticator OTP.',
            ];

            return response()->json([
                'code' => $code,
                'message' => $messages[$code] ?? $code,
            ], 422);
        }
    }

    private function currentSettingId(): int
    {
        $settingId = (int) session('setting_id');
        abort_if($settingId <= 0, 403, 'Setting context is required.');
        return $settingId;
    }

    private function activeSessionId(Request $request): int
    {
        $sessionId = (int) $request->attributes->get('pos_session_id');

        if ($sessionId > 0) {
            return $sessionId;
        }

        $activeSession = $request->attributes->get('pos_active_session');

        if ($activeSession instanceof PosSession) {
            return (int) $activeSession->id;
        }

        abort(403, 'Active POS session context is required.');
    }
}
