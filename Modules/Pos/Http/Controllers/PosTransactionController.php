<?php

namespace Modules\Pos\Http\Controllers;

use Illuminate\Contracts\Support\Renderable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Modules\Pos\Entities\PosActionApprovalRequest;
use Modules\Pos\Entities\PosCheckout;
use Modules\Pos\Entities\PosReceiptPrintLog;
use Modules\Pos\Entities\PosSession;
use Modules\Pos\Entities\PosTransaction;
use Modules\Pos\Http\Requests\StorePosTransactionLoadRequest;
use Modules\Pos\Http\Requests\StorePosTransactionSaveAndPrintRequest;
use Modules\Pos\Http\Requests\StorePosTransactionSaveRequest;
use Modules\Pos\Services\Exceptions\PosTransactionConflictException;
use Modules\Pos\Services\Exceptions\PosTransactionValidationException;
use Modules\Pos\Services\PosCartService;
use Modules\Pos\Services\PosReceiptService;
use Modules\Pos\Services\PosTransactionFilterOptionService;
use Modules\Pos\Services\PosTransactionListRequestNormalizer;
use Modules\Pos\Services\PosTransactionService;
use Modules\Setting\Entities\Setting;

class PosTransactionController extends Controller
{
    public function __construct(
        private readonly PosTransactionService $transactionService,
        private readonly PosCartService $cartService,
        private readonly PosTransactionListRequestNormalizer $listRequestNormalizer,
        private readonly PosTransactionFilterOptionService $filterOptionService
    ) {}

    /**
     * POST /pos/sell/transactions/save-and-new
     * Save current cart as DRAFT and open a new cart.
     */
    public function saveAndNew(StorePosTransactionSaveRequest $request): JsonResponse
    {
        try {
            $settingId = $this->currentSettingId();
            if ($guardResponse = $this->transactionsDisabledResponse($request, $settingId)) {
                return $guardResponse;
            }
            $posSession = $request->attributes->get('pos_active_session');

            if (!$posSession instanceof PosSession) {
                return response()->json([
                    'message' => 'Sesi POS tidak aktif.',
                ], 500);
            }

            $transaction = $this->transactionService->saveAndNew(
                $settingId,
                $posSession,
                $request->user()
            );

            $cartSnapshot = $this->cartService->getSnapshot($settingId, $posSession->id);

            return response()->json([
                'message' => 'Transaksi disimpan berhasil.',
                'transaction' => [
                    'id' => $transaction->id,
                    'code' => $transaction->code,
                    'status' => $transaction->status,
                ],
                'cart_snapshot' => $cartSnapshot,
            ], 201);
        } catch (PosTransactionValidationException $e) {
            return response()->json([
                'code' => $e->errorCode(),
                'message' => $e->getMessage(),
            ], 422);
        } catch (PosTransactionConflictException $e) {
            return response()->json([
                'code' => $e->errorCode(),
                'message' => $e->getMessage(),
            ], 409);
        } catch (\DomainException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * POST /pos/sell/transactions/save-and-print
     * Save current cart as a draft, keep it loaded, and return its receipt URL.
     */
    public function saveAndPrint(StorePosTransactionSaveAndPrintRequest $request): JsonResponse
    {
        try {
            $settingId = $this->currentSettingId();
            if ($guardResponse = $this->transactionsDisabledResponse($request, $settingId)) {
                return $guardResponse;
            }
            $posSession = $request->attributes->get('pos_active_session');

            if (! $posSession instanceof PosSession) {
                return response()->json([
                    'message' => 'Sesi POS tidak aktif.',
                ], 500);
            }

            $transaction = $this->transactionService->saveAndRetain(
                $settingId,
                $posSession,
                $request->user()
            );

            $cartSnapshot = $this->cartService->getSnapshot($settingId, $posSession->id);

            return response()->json([
                'message' => 'Transaksi disimpan dan siap dicetak.',
                'transaction' => [
                    'id' => $transaction->id,
                    'code' => $transaction->code,
                    'status' => $transaction->status,
                ],
                'receipt_url' => route('pos.sell.transactions.print-receipt', $transaction),
                'cart_snapshot' => $cartSnapshot,
            ], 200);
        } catch (PosTransactionValidationException $e) {
            return response()->json([
                'code' => $e->errorCode(),
                'message' => $e->getMessage(),
            ], 422);
        } catch (PosTransactionConflictException $e) {
            return response()->json([
                'code' => $e->errorCode(),
                'message' => $e->getMessage(),
            ], 409);
        } catch (\DomainException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * GET /pos/transactions
     * Show transaction list page.
     */
    public function index(Request $request): Renderable
    {
        $settingId = $this->currentSettingId();
        abort_if(
            ! $this->transactionsEnabled($settingId),
            403,
            'Fitur transaksi POS belum diaktifkan untuk bisnis ini.'
        );

        $bootstrap = $this->listRequestNormalizer->normalizePageBootstrap($request);
        $criteria = $bootstrap['criteria'];
        $bootstrap['selected_labels'] = [
            'customer' => $criteria['customer_ids'] !== []
                ? $this->filterOptionService->lookup($settingId, 'customer', '', $criteria['customer_ids'])['selected']
                : [],
            'product' => $criteria['product_ids'] !== []
                ? $this->filterOptionService->lookup($settingId, 'product', '', $criteria['product_ids'])['selected']
                : [],
            'category' => $criteria['category_ids'] !== []
                ? $this->filterOptionService->lookup($settingId, 'category', '', $criteria['category_ids'])['selected']
                : [],
        ];

        return view('pos::transactions.index', [
            'settingId' => $settingId,
            'defaultDateFrom' => $bootstrap['default_date_from'],
            'defaultDateTo' => $bootstrap['default_date_to'],
            'listBootstrap' => $bootstrap,
        ]);
    }

    /**
     * GET /pos/transactions/data
     * Get paginated transaction list data for AJAX/DataTables.
     */
    public function data(Request $request): JsonResponse
    {
        try {
            $settingId = $this->currentSettingId();
            if ($guardResponse = $this->transactionsDisabledResponse($request, $settingId)) {
                return $guardResponse;
            }

            $normalized = $this->listRequestNormalizer->normalizeDataRequest($request);
            if (! $normalized['ok']) {
                $payload = [
                    'message' => $normalized['message'] ?? 'Parameter filter transaksi tidak valid.',
                ];
                if (! empty($normalized['code'])) {
                    $payload['code'] = $normalized['code'];
                }
                if (! empty($normalized['errors'])) {
                    $payload['errors'] = $normalized['errors'];
                }

                return response()->json($payload, (int) ($normalized['status'] ?? 422));
            }

            $filters = $normalized['filters'];
            $perPage = (int) $normalized['per_page'];
            $paginator = $this->transactionService->list($settingId, $filters, $perPage);
            $approvalMap = $this->transactionCancelApprovalMap(
                collect($paginator->items())->pluck('id')->map(fn ($id) => (int) $id)->all(),
                (int) $request->user()->id
            );

            $data = collect($paginator->items())
                ->map(fn (PosTransaction $transaction) => $this->serializeTransaction($transaction, $approvalMap))
                ->values()
                ->all();

            return response()->json([
                'data' => $data,
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
                'meta' => [
                    'date_mode' => $filters['date_mode'],
                    'date_from' => $filters['date_from'],
                    'date_to' => $filters['date_to'],
                    'today' => now()->toDateString(),
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Gagal memuat daftar transaksi.',
            ], 500);
        }
    }

    /**
     * GET /pos/transactions/filter-options
     * Search historical filter options (customer, product, category) scoped to current business.
     */
    public function filterOptions(Request $request): JsonResponse
    {
        $settingId = $this->currentSettingId();
        if ($guardResponse = $this->transactionsDisabledResponse($request, $settingId)) {
            return $guardResponse;
        }

        $validator = Validator::make($request->query(), [
            'type' => ['required', 'string', 'in:customer,product,category'],
            'q' => ['nullable', 'string', 'max:200'],
            'selected_ids' => ['nullable', 'array', 'max:100'],
            'selected_ids.*' => ['integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Parameter pencarian opsi filter tidak valid.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();
        $result = $this->filterOptionService->lookup(
            $settingId,
            (string) $validated['type'],
            (string) ($validated['q'] ?? ''),
            array_map('intval', $validated['selected_ids'] ?? [])
        );

        return response()->json($result);
    }

    /**
     * GET /pos/transactions/{transaction}
     * Show transaction detail.
     */
    public function show(PosTransaction $transaction, Request $request, PosReceiptService $receiptService): Renderable
    {
        $settingId = $this->currentSettingId();
        abort_if(
            ! $this->transactionsEnabled($settingId),
            403,
            'Fitur transaksi POS belum diaktifkan untuk bisnis ini.'
        );
        $this->assertSettingScope($transaction, $settingId);

        $transaction->load([
            'lines.serials',
            'owner',
            'customer',
            'completedCheckout.sales.customer',
            'completedCheckout.sales.saleDetails.bundleItems.product',
        ]);

        return view('pos::transactions.show', [
            'transaction' => $transaction,
            'bundleCompositionByLine' => $receiptService->bundleCompositionByTransactionLine($transaction),
            'cancelApproval' => $this->serializeCancelApproval(
                $this->transactionCancelApprovalMap([$transaction->id], (int) $request->user()->id)->get((int) $transaction->id)
            ),
            'backUrl' => $this->resolveSafeListReturnUrl($request),
        ]);
    }

    /**
     * GET /pos/transactions/{transaction}/receipt
     * Show draft receipt for a transaction.
     */
    public function receipt(
        PosTransaction $transaction,
        PosReceiptService $receiptService,
        Request $request,
        \Modules\Pos\Services\PosReceiptReprintProjectionService $reprintProjectionService
    ): \Symfony\Component\HttpFoundation\Response {
        $settingId = $this->currentSettingId();
        abort_if(
            ! $this->transactionsEnabled($settingId),
            403,
            'Fitur transaksi POS belum diaktifkan untuk bisnis ini.'
        );
        $this->assertSettingScope($transaction, $settingId);

        $isHistorical = (bool) $request->query('historical', false);

        $checkout = $transaction->completedCheckout
            ?? PosCheckout::where('pos_transaction_id', $transaction->id)->first()
            ?? PosCheckout::find($transaction->completed_checkout_id);

        $isCompleted = strtoupper((string) $transaction->status) === PosTransaction::STATUS_COMPLETED
            || ($checkout instanceof PosCheckout && $checkout->status === PosCheckout::STATUS_POSTED);

        if ($isCompleted && $checkout instanceof PosCheckout && ! $isHistorical) {
            try {
                $receiptData = $reprintProjectionService->getCompletedReceiptData($checkout);
            } catch (\Modules\Pos\Exceptions\PosReprintProjectionException $e) {
                return response()->view('pos::receipt-historical-ambiguous', [
                    'message' => $e->getMessage(),
                    'historicalReceiptUrl' => route('pos.transactions.receipt', ['transaction' => $transaction, 'historical' => 1]),
                ], 422);
            }
            $receiptData['print_history'] = $receiptService->getTransactionPrintHistory($transaction->id);
            $receiptData['is_draft'] = false;
        } else {
            $receiptData = $receiptService->getTransactionReceiptData($transaction);
            if ($isHistorical) {
                $receiptData['is_historical_checkout'] = true;
            }
        }

        // Log the initial print only upon success
        $receiptService->logTransactionPrint(
            $settingId,
            $transaction->id,
            (int) $request->user()->id,
            PosReceiptPrintLog::TYPE_PRINT
        );

        return response()->view('pos::receipt', compact('receiptData'));
    }

    /**
     * GET /pos/sell/transactions/{transaction}/print-receipt
     * Draft receipt for the transaction currently loaded in this session's cart,
     * authorized by the current-transaction print permissions instead of
     * pos.transactions.view.
     */
    public function printCurrentReceipt(
        PosTransaction $transaction,
        PosReceiptService $receiptService,
        Request $request,
        \Modules\Pos\Services\PosReceiptReprintProjectionService $reprintProjectionService
    ): \Symfony\Component\HttpFoundation\Response {
        $settingId = $this->currentSettingId();
        $posSession = $request->attributes->get('pos_active_session');
        abort_unless($posSession instanceof PosSession, 403, 'Sesi POS tidak aktif.');

        $cart = app(\Modules\Pos\Services\PosCartSessionStore::class)->getCart($settingId, (int) $posSession->id);
        abort_unless(
            (int) ($cart['active_transaction_id'] ?? 0) === (int) $transaction->id,
            403,
            'Struk hanya dapat dicetak untuk transaksi yang sedang aktif di keranjang.'
        );
        abort_unless(
            $transaction->status === PosTransaction::STATUS_LOADED,
            409,
            'Transaksi tidak lagi aktif dan struknya tidak dapat dicetak.'
        );

        return $this->receipt($transaction, $receiptService, $request, $reprintProjectionService);
    }

    /**
     * POST /pos/transactions/{transaction}/receipt/reprint
     * Reprint a transaction receipt.
     */
    public function receiptReprint(
        PosTransaction $transaction,
        PosReceiptService $receiptService,
        \Modules\Pos\Services\PosReceiptReprintProjectionService $reprintProjectionService,
        Request $request
    ): \Symfony\Component\HttpFoundation\Response {
        $settingId = $this->currentSettingId();
        abort_if(
            ! $this->transactionsEnabled($settingId),
            403,
            'Fitur transaksi POS belum diaktifkan untuk bisnis ini.'
        );
        $this->assertSettingScope($transaction, $settingId);

        // Check permission to reprint receipts
        abort_unless(
            $request->user()->can('pos.receipts.reprint'),
            403,
            'Anda tidak memiliki izin untuk mencetak ulang struk.'
        );

        $checkout = $transaction->completedCheckout
            ?? PosCheckout::where('pos_transaction_id', $transaction->id)->first()
            ?? PosCheckout::find($transaction->completed_checkout_id);

        $isCompleted = strtoupper((string) $transaction->status) === PosTransaction::STATUS_COMPLETED
            || ($checkout instanceof PosCheckout && $checkout->status === PosCheckout::STATUS_POSTED);

        // If completed transaction with checkout, project current Sale prices
        if ($isCompleted && $checkout instanceof PosCheckout) {
            try {
                $receiptData = $reprintProjectionService->getCompletedReprintReceiptData($checkout);
            } catch (\Modules\Pos\Exceptions\PosReprintProjectionException $e) {
                // Do NOT log REPRINT on failure
                return response()->view('pos::receipt-historical-ambiguous', [
                    'message' => $e->getMessage(),
                    'historicalReceiptUrl' => route('pos.transactions.receipt', ['transaction' => $transaction, 'historical' => 1]),
                ], 422);
            }

            $receiptData['print_history'] = $receiptService->getTransactionPrintHistory($transaction->id);
            $receiptData['is_draft'] = false;
        } else {
            // Draft / loaded / uncompleted transaction keeps snapshot preview
            $receiptData = $receiptService->getTransactionReceiptData($transaction);
        }

        // Log the reprint only upon success
        $receiptService->logTransactionPrint(
            $settingId,
            $transaction->id,
            (int) $request->user()->id,
            PosReceiptPrintLog::TYPE_REPRINT
        );

        return response()->view('pos::receipt', compact('receiptData'));
    }

    /**
     * POST /pos/transactions/{transaction}/load
     * Load a DRAFT transaction into the session cart.
     */
    public function load(PosTransaction $transaction, StorePosTransactionLoadRequest $request): JsonResponse
    {
        try {
            $settingId = $this->currentSettingId();
            if ($guardResponse = $this->transactionsDisabledResponse($request, $settingId)) {
                return $guardResponse;
            }
            $this->assertSettingScope($transaction, $settingId);

            $activeSession = $request->attributes->get('pos_active_session');
            if (!$activeSession instanceof PosSession) {
                return response()->json([
                    'message' => 'Sesi POS tidak aktif.',
                ], 500);
            }

            $acknowledge = (bool) $request->input('acknowledge_lifecycle_warning', false);

            $cartSnapshot = $this->transactionService->loadToCart(
                $settingId,
                $activeSession->id,
                $transaction,
                $request->user(),
                $acknowledge
            );

            return response()->json([
                'message' => 'Transaksi dimuat ke keranjang.',
                'cart_snapshot' => $cartSnapshot,
                'transaction' => [
                    'id' => $transaction->id,
                    'code' => $transaction->code,
                    'status' => $transaction->status,
                ],
            ], 200);
        } catch (PosTransactionValidationException $e) {
            $payload = [
                'code' => $e->errorCode(),
                'message' => $e->getMessage(),
            ];
            $details = $e->details();
            if ($details !== []) {
                $payload = array_merge($payload, $details);
            }

            return response()->json($payload, 422);
        } catch (PosTransactionConflictException $e) {
            return response()->json([
                'code' => $e->errorCode(),
                'message' => $e->getMessage(),
            ], 409);
        } catch (\DomainException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * POST /pos/transactions/{transaction}/cancel
     * Cancel a DRAFT or LOADED transaction.
     */
    public function cancel(PosTransaction $transaction, Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'approval_token' => ['nullable', 'string', 'max:100'],
            ]);

            $settingId = $this->currentSettingId();
            if ($guardResponse = $this->transactionsDisabledResponse($request, $settingId)) {
                return $guardResponse;
            }
            $this->assertSettingScope($transaction, $settingId);

            $sessionId = (int) $request->attributes->get('pos_session_id');
            if ($sessionId <= 0 && $request->attributes->get('pos_active_session') instanceof \Modules\Pos\Entities\PosSession) {
                $sessionId = (int) $request->attributes->get('pos_active_session')->id;
            }
            if ($sessionId <= 0 && $request->user()) {
                $sessionId = (int) (\Modules\Pos\Entities\PosSession::query()
                    ->where('setting_id', $settingId)
                    ->where('cashier_user_id', $request->user()->id)
                    ->where('status', \Modules\Pos\Entities\PosSession::STATUS_OPEN)
                    ->value('id') ?? 0);
            }

            $transaction = $this->transactionService->cancel(
                $transaction,
                $request->user(),
                $validated['approval_token'] ?? null,
                $sessionId > 0 ? $sessionId : null
            );

            return response()->json([
                'message' => 'Transaksi dibatalkan.',
                'transaction' => [
                    'id' => $transaction->id,
                    'code' => $transaction->code,
                    'status' => $transaction->status,
                ],
            ], 200);
        } catch (PosTransactionValidationException $e) {
            return response()->json([
                'code' => $e->errorCode(),
                'message' => $e->getMessage(),
            ], 422);
        } catch (PosTransactionConflictException $e) {
            return response()->json([
                'code' => $e->errorCode(),
                'message' => $e->getMessage(),
            ], 409);
        } catch (\DomainException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Manually return an abandoned LOADED transaction to DRAFT so it can be loaded again.
     */
    public function resetToDraft(PosTransaction $transaction, Request $request): JsonResponse
    {
        $settingId = $this->currentSettingId();
        if ($guardResponse = $this->transactionsDisabledResponse($request, $settingId)) {
            return $guardResponse;
        }

        if ($transaction->setting_id !== $settingId) {
            abort(403, 'Transaksi ini tidak termasuk dalam setting Anda.');
        }

        try {
            $transaction = $this->transactionService->resetLoadedToDraft($settingId, $transaction->id);
        } catch (PosTransactionValidationException $e) {
            return response()->json([
                'code' => $e->errorCode(),
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'message' => 'Transaksi dikembalikan ke draf.',
            'transaction' => [
                'id' => $transaction->id,
                'code' => $transaction->code,
                'status' => $transaction->status,
            ],
        ], 200);
    }

    /**
     * Assert transaction belongs to current setting.
     */
    private function assertSettingScope(PosTransaction $transaction, int $settingId): void
    {
        if (\Illuminate\Support\Facades\Gate::allows('globalSalesSearch.access')) {
            return;
        }

        if ($transaction->setting_id !== $settingId) {
            abort(403, 'Transaksi ini tidak termasuk dalam setting Anda.');
        }
    }

    private function currentSettingId(): int
    {
        $settingId = (int) session('setting_id');
        abort_if($settingId <= 0, 403, 'Setting context is required.');

        return $settingId;
    }

    private function transactionsEnabled(int $settingId): bool
    {
        return (bool) Setting::query()
            ->whereKey($settingId)
            ->value('pos_transactions_enabled');
    }

    private function resolveSafeListReturnUrl(Request $request): string
    {
        $fallback = route('pos.transactions.index');
        $returnTo = $request->query('return_to');

        if (! is_string($returnTo)) {
            return $fallback;
        }

        $returnTo = trim($returnTo);
        if ($returnTo === '' || str_starts_with($returnTo, '//') || preg_match('/[\r\n]/', $returnTo) === 1) {
            return $fallback;
        }

        $parsed = parse_url($returnTo);
        if (! is_array($parsed) || isset($parsed['scheme']) || isset($parsed['host'])) {
            return $fallback;
        }

        $path = (string) ($parsed['path'] ?? '');
        $indexPath = (string) (parse_url($fallback, PHP_URL_PATH) ?: '/pos/transactions');
        if ($path !== $indexPath) {
            return $fallback;
        }

        $query = isset($parsed['query']) && $parsed['query'] !== '' ? '?' . $parsed['query'] : '';

        return $indexPath . $query;
    }

    private function dateQueryValueOrDefault(Request $request, string $key, string $default): string
    {
        $value = $request->query($key);

        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            return $value;
        }

        return $default;
    }

    private function transactionsDisabledResponse(Request $request, int $settingId): ?JsonResponse
    {
        if ($this->transactionsEnabled($settingId)) {
            return null;
        }

        if ($request->expectsJson()) {
            return response()->json([
                'code' => 'POS_TRANSACTIONS_DISABLED',
                'message' => 'Fitur transaksi POS belum diaktifkan untuk bisnis ini.',
            ], 403);
        }

        abort(403, 'Fitur transaksi POS belum diaktifkan untuk bisnis ini.');
    }

    /**
     * @param  array<int, int>  $transactionIds
     * @return Collection<int, PosActionApprovalRequest>
     */
    private function transactionCancelApprovalMap(array $transactionIds, int $userId): Collection
    {
        if ($transactionIds === [] || $userId <= 0) {
            return collect();
        }

        return PosActionApprovalRequest::query()
            ->where('requested_by', $userId)
            ->where('action_type', PosActionApprovalRequest::ACTION_TRANSACTION_CANCEL)
            ->where('target_type', 'pos_transaction')
            ->whereIn('target_id', $transactionIds)
            ->whereIn('status', [
                PosActionApprovalRequest::STATUS_PENDING,
                PosActionApprovalRequest::STATUS_APPROVED,
            ])
            ->with('token')
            ->latest('id')
            ->get()
            ->unique('target_id')
            ->keyBy(fn (PosActionApprovalRequest $approval) => (int) $approval->target_id);
    }

    /**
     * @param  Collection<int, PosActionApprovalRequest>  $approvalMap
     * @return array<string, mixed>
     */
    private function serializeTransaction(PosTransaction $transaction, Collection $approvalMap): array
    {
        $note = trim((string) ($transaction->note ?? ''));
        $note = $note === '' ? null : preg_replace('/\s+/u', ' ', $note);

        return [
            'id' => (int) $transaction->id,
            'code' => $transaction->code,
            'status' => $transaction->status,
            'note' => $note,
            'note_excerpt' => $note !== null ? Str::limit($note, 80) : null,
            'owner_user_id' => (int) $transaction->owner_user_id,
            'created_at' => $transaction->created_at?->toIso8601String(),
            'updated_at' => $transaction->updated_at?->toIso8601String(),
            'snapshot_totals' => $transaction->snapshot_totals,
            'owner' => $transaction->owner ? [
                'id' => (int) $transaction->owner->id,
                'name' => $transaction->owner->name,
            ] : null,
            'customer' => $transaction->customer ? [
                'id' => (int) $transaction->customer->id,
                'customer_name' => $transaction->customer->customer_name,
            ] : null,
            'cancel_approval' => $this->serializeCancelApproval($approvalMap->get((int) $transaction->id)),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function serializeCancelApproval(?PosActionApprovalRequest $approval): ?array
    {
        if (! $approval) {
            return null;
        }

        $token = null;

        if (
            $approval->status === PosActionApprovalRequest::STATUS_APPROVED
            && $approval->relationLoaded('token')
            && $approval->token
        ) {
            $token = $approval->token->token_hash;
        }

        return [
            'request_id' => (int) $approval->id,
            'status' => $approval->status,
            'state' => strtolower((string) $approval->status),
            'approval_token' => $token,
            'token' => $token,
            'decision_reason' => $approval->decision_reason,
        ];
    }
}
