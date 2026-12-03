<?php

namespace Modules\Pos\Services;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Pos\Entities\PosActionApprovalRequest;
use Modules\Pos\Entities\PosSession;
use Modules\Pos\Entities\PosTransaction;
use Modules\Pos\Services\Exceptions\PosTransactionConflictException;
use Modules\Pos\Services\Exceptions\PosTransactionValidationException;

class PosTransactionService
{
    public function __construct(
        private readonly PosCartSessionStore $cartSessionStore,
        private readonly PosCartService $cartService,
        private readonly PosTransactionSnapshotMapper $mapper,
        private readonly PosTransactionCodeGenerator $codeGenerator,
        private readonly PosTransactionPolicyService $policyService,
        private readonly PosCartActionAuthorizationService $actionAuthorizationService,
        private readonly PosCartMutationLock $cartMutationLock
    ) {}

    /**
     * Save the current session cart as a DRAFT transaction and clear the cart.
     *
     * @throws PosTransactionValidationException('CART_EMPTY', ...)
     * @throws PosTransactionValidationException('TRANSACTION_NOT_FOUND', ...)
     * @throws PosTransactionValidationException('TRANSACTION_NOT_SAVEABLE', ...)
     * @throws PosTransactionConflictException('EDIT_FORBIDDEN', ...)
     */
    public function saveAndNew(
        int $settingId,
        PosSession $activeSession,
        User $user
    ): PosTransaction {
        // Cart lock is taken outside the database transaction so lock ordering
        // is uniform across POS (cart lock -> DB transaction) and the
        // read-validate-write sequence below is atomic against other writers.
        return $this->cartMutationLock->withLock(
            $settingId,
            (int) $activeSession->id,
            fn (): PosTransaction => $this->saveAndNewWithinLock($settingId, $activeSession, $user)
        );
    }

    /**
     * Save the current session cart as a draft and keep it as the active
     * (LOADED) transaction in the same cart so editing can continue.
     * Repeated calls update the same transaction and keep its code.
     *
     * @throws PosTransactionValidationException('CART_EMPTY', ...)
     * @throws PosTransactionValidationException('TRANSACTION_NOT_FOUND', ...)
     * @throws PosTransactionValidationException('TRANSACTION_NOT_SAVEABLE', ...)
     * @throws PosTransactionConflictException('EDIT_FORBIDDEN', ...)
     */
    public function saveAndRetain(
        int $settingId,
        PosSession $activeSession,
        User $user
    ): PosTransaction {
        return $this->cartMutationLock->withLock(
            $settingId,
            (int) $activeSession->id,
            fn (): PosTransaction => $this->saveAndNewWithinLock($settingId, $activeSession, $user, true)
        );
    }

    private function saveAndNewWithinLock(
        int $settingId,
        PosSession $activeSession,
        User $user,
        bool $retain = false
    ): PosTransaction {
        $cart = $this->cartSessionStore->getCart($settingId, $activeSession->id);

        // Validate cart is not empty
        if (empty($cart['lines'])) {
            throw new PosTransactionValidationException(
                'CART_EMPTY',
                'Keranjang kosong, tidak ada yang disimpan.'
            );
        }

        $activeTransactionId = (int) ($cart['active_transaction_id'] ?? 0);

        $transaction = DB::transaction(function () use ($settingId, $activeSession, $user, $cart, $activeTransactionId, $retain) {
            $snapshot = $this->cartService->getSnapshot($settingId, $activeSession->id);
            $snapshotTotals = $this->mapper->buildSnapshotTotals($snapshot['totals'] ?? []);

            if ($activeTransactionId > 0) {
                $transaction = PosTransaction::query()
                    ->where('setting_id', $settingId)
                    ->whereKey($activeTransactionId)
                    ->lockForUpdate()
                    ->first();

                if (! $transaction) {
                    throw new PosTransactionValidationException(
                        'TRANSACTION_NOT_FOUND',
                        'Transaksi aktif tidak ditemukan.'
                    );
                }

                $this->policyService->assertCanSaveDraft($user, $transaction);

                if (in_array($transaction->status, [
                    PosTransaction::STATUS_COMPLETED,
                    PosTransaction::STATUS_CANCELLED,
                ], true)) {
                    throw new PosTransactionValidationException(
                        'TRANSACTION_NOT_SAVEABLE',
                        'Transaksi ini tidak dapat disimpan ulang.'
                    );
                }

                $resolvedCustomerId = (int) ($snapshot['customer']['resolved_customer_id'] ?? 0);
                $resolvedCustomerId = $resolvedCustomerId > 0 ? $resolvedCustomerId : null;

                $transaction->update([
                    'status' => PosTransaction::STATUS_DRAFT,
                    'last_saved_by' => $user->id,
                    'customer_id' => $resolvedCustomerId,
                    'source_pos_session_id' => $activeSession->id,
                    'snapshot_totals' => $snapshotTotals,
                    'note' => $cart['note'] ?? null,
                ]);
            } else {
                $code = $this->codeGenerator->generate($settingId);
                $resolvedCustomerId = (int) ($snapshot['customer']['resolved_customer_id'] ?? 0);
                $resolvedCustomerId = $resolvedCustomerId > 0 ? $resolvedCustomerId : null;

                $transaction = PosTransaction::create([
                    'setting_id' => $settingId,
                    'code' => $code,
                    'status' => PosTransaction::STATUS_DRAFT,
                    'created_by' => $user->id,
                    'owner_user_id' => $user->id,
                    'last_saved_by' => $user->id,
                    'customer_id' => $resolvedCustomerId,
                    'source_pos_session_id' => $activeSession->id,
                    'snapshot_totals' => $snapshotTotals,
                    'note' => $cart['note'] ?? null,
                ]);
            }

            // Persist lines and serials from the calculated snapshot
            $snapshotLines = $this->normalizeSnapshotLines($snapshot['lines'] ?? []);
            $this->mapper->persistLines($transaction, $snapshotLines);

            $transaction->refresh();
            $transaction->update([
                'snapshot_hash' => $this->mapper->buildSnapshotHash($transaction),
            ]);

            if ($retain) {
                // Keep the same cart and bind it to the saved transaction.
                $transaction->update(['status' => PosTransaction::STATUS_LOADED]);
                $cart['active_transaction_id'] = $transaction->id;
                $this->cartSessionStore->putCart($settingId, $activeSession->id, $cart);

                return $transaction->fresh();
            }

            // Clear the session cart
            $emptyCart = $this->cartSessionStore->emptyCart($settingId, $activeSession->id);
            $this->cartSessionStore->putCart($settingId, $activeSession->id, $emptyCart);

            return $transaction->fresh();
        });

        return $transaction;
    }

    /**
     * Return a paginated, filtered list of transactions for the setting.
     *
     * @param  array<string, mixed>  $filters  with keys: status[], owner_user_id, q, date_from, date_to
     */
    public function list(
        int $settingId,
        array $filters = [],
        int $perPage = 20
    ): LengthAwarePaginator {
        $query = PosTransaction::query()
            ->where('setting_id', $settingId)
            ->with(['owner', 'customer']);

        // Filter by status
        if (!empty($filters['status']) && is_array($filters['status'])) {
            $query->whereIn('status', $filters['status']);
        }

        // Filter by owner
        if (!empty($filters['owner_user_id'])) {
            $query->where('owner_user_id', $filters['owner_user_id']);
        }

        // Search by code
        if (!empty($filters['q'])) {
            $query->where('code', 'like', '%' . $filters['q'] . '%');
        }

        if (! empty($filters['date_from'])) {
            $query->where('created_at', '>=', Carbon::createFromFormat('Y-m-d', (string) $filters['date_from'])->startOfDay());
        }

        if (! empty($filters['date_to'])) {
            $query->where('created_at', '<=', Carbon::createFromFormat('Y-m-d', (string) $filters['date_to'])->endOfDay());
        }

        return $query->orderByDesc('created_at')->paginate($perPage);
    }

    /**
     * Load a DRAFT transaction into the session cart.
     * Transitions status DRAFT -> LOADED (or keeps LOADED).
     * Stores active_transaction_id in cart session.
     *
     * @throws PosTransactionConflictException('CART_NOT_EMPTY', ...)
     * @throws PosTransactionConflictException('EDIT_FORBIDDEN', ...)
     * @throws PosTransactionValidationException('TRANSACTION_NOT_LOADABLE', ...)
     */
    public function loadToCart(
        int $settingId,
        int $sessionId,
        PosTransaction $transaction,
        User $user,
        bool $acknowledgeLifecycleWarning = false
    ): array {
        return $this->cartMutationLock->withLock(
            $settingId,
            $sessionId,
            fn (): array => $this->loadToCartWithinLock(
                $settingId,
                $sessionId,
                $transaction,
                $user,
                $acknowledgeLifecycleWarning
            )
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function loadToCartWithinLock(
        int $settingId,
        int $sessionId,
        PosTransaction $transaction,
        User $user,
        bool $acknowledgeLifecycleWarning = false
    ): array {
        // Check cart is empty
        $currentCart = $this->cartSessionStore->getCart($settingId, $sessionId);
        $this->policyService->assertCartEmpty($currentCart['lines']);

        // Check user has permission to edit this transaction
        $this->policyService->assertCanLoadDraft($user, $transaction);

        // Only DRAFT transactions can be loaded to prevent concurrent loading across terminals.
        if ($transaction->status !== PosTransaction::STATUS_DRAFT) {
            throw new PosTransactionValidationException(
                'TRANSACTION_NOT_LOADABLE',
                'Hanya transaksi draf yang dapat dimuat.'
            );
        }

        // Load into cart and update status
        $hydratedCart = DB::transaction(function () use ($transaction, $settingId, $sessionId, $acknowledgeLifecycleWarning) {
            $transaction = PosTransaction::query()
                ->where('setting_id', $settingId)
                ->whereKey($transaction->id)
                ->lockForUpdate()
                ->first();

            if (! $transaction) {
                throw new PosTransactionValidationException(
                    'TRANSACTION_NOT_FOUND',
                    'Transaksi aktif tidak ditemukan.'
                );
            }

            // Atomic status check after lock to prevent race conditions
            if ($transaction->status !== PosTransaction::STATUS_DRAFT) {
                throw new PosTransactionConflictException(
                    'TRANSACTION_ALREADY_LOADED',
                    'Transaksi ini sedang aktif atau telah dimuat di terminal lain dan tidak dapat diproses bersamaan.'
                );
            }

            $storedHash = (string) ($transaction->snapshot_hash ?? '');
            $currentHash = $this->mapper->buildSnapshotHash($transaction);

            $isValidCurrent = $storedHash !== '' && hash_equals($storedHash, $currentHash);
            if (! $isValidCurrent) {
                $legacyHash = $this->mapper->buildLegacySnapshotHash($transaction);
                $isValidLegacy = $storedHash !== '' && hash_equals($storedHash, $legacyHash);

                if (! $isValidLegacy) {
                    throw new PosTransactionConflictException(
                        'SNAPSHOT_DRIFT',
                        'Data transaksi berubah dan perlu disimpan ulang.'
                    );
                }

                // Atomically upgrade legacy hash to complete versioned hash under transaction lock
                $transaction->update([
                    'snapshot_hash' => $currentHash,
                ]);
            }

            // Always evaluate captured bundle lifecycle warnings before mutating transaction state
            $transaction->loadMissing(['lines']);
            $cartLinesForEval = [];
            foreach ($transaction->lines as $line) {
                $lineMeta = $line->line_meta ?? [];
                $cartLinesForEval[] = [
                    'product_id' => $line->product_id,
                    'product_name' => $line->product_name_snapshot,
                    'bundle_id' => $lineMeta['bundle_id'] ?? null,
                    'bundle_items' => $lineMeta['bundle_items'] ?? [],
                    'stock_managed' => isset($lineMeta['stock_managed']) ? (bool) $lineMeta['stock_managed'] : true,
                    'serial_number_required' => isset($lineMeta['serial_number_required']) ? (bool) $lineMeta['serial_number_required'] : false,
                ];
            }

            $evaluator = app(\Modules\Product\Services\BundleLifecycle\ProductBundleLifecycleEvaluator::class);
            $evalResult = $evaluator->evaluatePosCartSnapshot($cartLinesForEval, $settingId);

            // Only block if warnings exist and not acknowledged
            if ($evalResult->hasWarnings() && ! $acknowledgeLifecycleWarning) {
                throw new PosTransactionValidationException(
                    'BUNDLE_LIFECYCLE_WARNING',
                    'Terdapat perubahan status pada paket produk dalam transaksi ini.',
                    [
                        'warning' => [
                            'code' => 'BUNDLE_LIFECYCLE_WARNING',
                            'message' => 'Terdapat perubahan status pada paket produk dalam transaksi ini. Lanjutkan untuk tetap menggunakan komposisi yang tersimpan.',
                            'items' => $evalResult->warnings,
                        ],
                    ]
                );
            }

            $transaction->update(['status' => PosTransaction::STATUS_LOADED]);

            // Hydrate cart from transaction
            $hydratedCart = $this->mapper->hydrateCart($transaction);

            // Store in session
            $this->cartSessionStore->putCart($settingId, $sessionId, $hydratedCart);

            return $hydratedCart;
        });

        $transaction->refresh();

        // Return fresh snapshot
        return $this->cartService->getSnapshot($settingId, $sessionId);
    }

    /**
     * Cancel a DRAFT or LOADED transaction.
     *
     * @throws PosTransactionConflictException('EDIT_FORBIDDEN', ...)
     * @throws PosTransactionValidationException('TRANSACTION_NOT_CANCELLABLE', ...)
     */
    public function cancel(
        PosTransaction $transaction,
        User $user,
        ?string $approvalToken = null,
        ?int $sessionId = null
    ): PosTransaction {
        $driftedRequest = null;

        try {
            return \Illuminate\Support\Facades\DB::transaction(function () use ($transaction, $user, $approvalToken, $sessionId, &$driftedRequest): PosTransaction {
                $locked = PosTransaction::query()
                    ->whereKey($transaction->id)
                    ->lockForUpdate()
                    ->first();

                if (! $locked || $locked->status !== PosTransaction::STATUS_DRAFT) {
                    throw new PosTransactionValidationException(
                        'TRANSACTION_NOT_CANCELLABLE',
                        'Hanya transaksi draft yang dapat dibatalkan.'
                    );
                }

                $expected = [
                    'setting_id' => (int) $locked->setting_id,
                    'target_type' => 'pos_transaction',
                    'target_id' => (int) $locked->id,
                ];
                if ($approvalToken !== null && trim($approvalToken) !== '') {
                    $expected['pos_session_id'] = ($sessionId !== null && $sessionId > 0) ? $sessionId : 0;
                } elseif ($sessionId !== null && $sessionId > 0) {
                    $expected['pos_session_id'] = $sessionId;
                }

                $authResult = $this->actionAuthorizationService->authorizeWithoutConsuming(
                    $user,
                    PosActionApprovalRequest::ACTION_TRANSACTION_CANCEL,
                    $approvalToken,
                    $expected
                );

                if ($authResult['token_record'] !== null && $authResult['request'] !== null) {
                    $reqPayload = is_array($authResult['request']->request_payload) ? $authResult['request']->request_payload : [];
                    try {
                        app(PosActionContextService::class)->validateTransactionCancelContext($reqPayload, $locked);
                    } catch (\DomainException $e) {
                        if ($e->getMessage() === 'APPROVAL_CONTEXT_DRIFT') {
                            $driftedRequest = $authResult['request'];
                        }
                        throw $e;
                    }

                    app(PosApprovalTokenService::class)->consumeToken(
                        $authResult['token_record'],
                        (int) $user->id,
                        ['action_type' => PosActionApprovalRequest::ACTION_TRANSACTION_CANCEL, 'transaction_id' => (int) $locked->id]
                    );
                }

                $locked->update([
                    'status' => PosTransaction::STATUS_CANCELLED,
                ]);

                return $locked->fresh();
            });
        } catch (\DomainException $e) {
            if ($driftedRequest !== null) {
                app(PosActionContextService::class)->invalidateRequestOnDrift($driftedRequest);
            }
            throw $e;
        }
    }

    /**
     * Mark a transaction as COMPLETED and link the checkout.
     * Called by FinalizePosCheckoutService after successful posting.
     */
    public function markCompleted(
        PosTransaction $transaction,
        int $checkoutId
    ): void {
        $transaction->update([
            'status' => PosTransaction::STATUS_COMPLETED,
            'completed_checkout_id' => $checkoutId,
        ]);
    }

    /**
     * Revert a LOADED transaction back to DRAFT status.
     * Called when a loaded transaction is cleared from the cart (unloaded).
     */
    public function unload(int $settingId, int $transactionId): void
    {
        $transaction = PosTransaction::query()
            ->where('setting_id', $settingId)
            ->whereKey($transactionId)
            ->first();

        if ($transaction && $transaction->status === PosTransaction::STATUS_LOADED) {
            $transaction->update(['status' => PosTransaction::STATUS_DRAFT]);
        }
    }

    /**
     * Manually recover an abandoned LOADED transaction back to DRAFT.
     * Unlike unload(), this rechecks the status under a row lock and rejects ineligible transactions.
     *
     * @throws PosTransactionValidationException('TRANSACTION_NOT_FOUND', ...)
     * @throws PosTransactionValidationException('TRANSACTION_NOT_LOADED', ...)
     */
    public function resetLoadedToDraft(int $settingId, int $transactionId): PosTransaction
    {
        return DB::transaction(function () use ($settingId, $transactionId) {
            $transaction = PosTransaction::query()
                ->where('setting_id', $settingId)
                ->whereKey($transactionId)
                ->lockForUpdate()
                ->first();

            if (! $transaction) {
                throw new PosTransactionValidationException(
                    'TRANSACTION_NOT_FOUND',
                    'Transaksi tidak ditemukan.'
                );
            }

            if ($transaction->status !== PosTransaction::STATUS_LOADED) {
                throw new PosTransactionValidationException(
                    'TRANSACTION_NOT_LOADED',
                    'Hanya transaksi berstatus dimuat yang dapat dikembalikan ke draf.'
                );
            }

            $transaction->update(['status' => PosTransaction::STATUS_DRAFT]);

            return $transaction;
        });
    }

    /**
     * Ensure checkout completion is always represented in POS transaction history.
     * If cart comes from loaded draft, update that transaction; otherwise create a completed transaction.
     *
     * @param  array<string, mixed>  $cartSnapshot
     */
    public function completeFromCartSnapshot(
        int $settingId,
        PosSession $activeSession,
        int $actorUserId,
        array $cartSnapshot,
        int $checkoutId,
        array $allocations = [],
        ?string $presetCode = null
    ): PosTransaction {
        $activeTransactionId = (int) ($cartSnapshot['active_transaction_id'] ?? 0);
        $snapshotLines = (array) ($cartSnapshot['lines'] ?? []);
        $resolvedCustomerId = (int) ($cartSnapshot['customer']['resolved_customer_id'] ?? 0);
        $selectedCustomerId = (int) ($cartSnapshot['customer']['selected_customer']['id'] ?? 0);
        $customerId = $resolvedCustomerId > 0
            ? $resolvedCustomerId
            : ($selectedCustomerId > 0 ? $selectedCustomerId : null);

        return DB::transaction(function () use (
            $settingId,
            $activeSession,
            $actorUserId,
            $checkoutId,
            $activeTransactionId,
            $customerId,
            $cartSnapshot,
            $snapshotLines
        ) {
            $transaction = null;
            if ($activeTransactionId > 0) {
                $transaction = PosTransaction::query()
                    ->where('setting_id', $settingId)
                    ->whereKey($activeTransactionId)
                    ->lockForUpdate()
                    ->first();
            }

            $totals = $this->mapper->buildSnapshotTotals($cartSnapshot['totals'] ?? []);

            if (! $transaction) {
                $transaction = PosTransaction::query()->create([
                    'setting_id' => $settingId,
                    'code' => $presetCode ?? $this->codeGenerator->generate($settingId),
                    'status' => PosTransaction::STATUS_DRAFT,
                    'created_by' => $actorUserId,
                    'owner_user_id' => $actorUserId,
                    'last_saved_by' => $actorUserId,
                    'customer_id' => $customerId,
                    'source_pos_session_id' => $activeSession->id,
                    'snapshot_totals' => $totals,
                    'note' => $cartSnapshot['note'] ?? null,
                ]);
            } else {
                $transaction->update([
                    'last_saved_by' => $actorUserId,
                    'customer_id' => $customerId,
                    'source_pos_session_id' => $activeSession->id,
                    'snapshot_totals' => $totals,
                    'note' => $cartSnapshot['note'] ?? null,
                ]);
            }

            $normalizedSnapshotLines = $this->normalizeSnapshotLines($snapshotLines);
            $this->mapper->persistLines($transaction, $normalizedSnapshotLines);
            $transaction->refresh();
            $transaction->update([
                'snapshot_hash' => $this->mapper->buildSnapshotHash($transaction),
                'status' => PosTransaction::STATUS_COMPLETED,
                'completed_checkout_id' => $checkoutId,
            ]);

            return $transaction->fresh();
        });
    }

    /**
     * Resolve the POS transaction code for a checkout based on the cart snapshot.
     * If the cart is loaded from a draft in the current setting, returns its existing code.
     * Otherwise, generates a new code.
     */
    public function resolveCodeFromCartSnapshot(int $settingId, array $cartSnapshot): string
    {
        $activeTransactionId = (int) ($cartSnapshot['active_transaction_id'] ?? 0);

        if ($activeTransactionId > 0) {
            $existingCode = PosTransaction::query()
                ->where('setting_id', $settingId)
                ->whereKey($activeTransactionId)
                ->value('code');

            if ($existingCode) {
                return (string) $existingCode;
            }
        }

        return $this->codeGenerator->generate($settingId);
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, array<string, mixed>>
     */
    private function normalizeSnapshotLines(array $lines): array
    {
        $normalized = [];
        $fallbackLineId = 1;

        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }

            $lineId = (int) ($line['line_id'] ?? 0);
            if ($lineId <= 0) {
                $lineId = $fallbackLineId;
            }

            $normalized[$lineId] = $line;
            $fallbackLineId = max($fallbackLineId + 1, $lineId + 1);
        }

        return $normalized;
    }
}
