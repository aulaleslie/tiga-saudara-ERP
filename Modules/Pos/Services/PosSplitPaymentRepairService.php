<?php

namespace Modules\Pos\Services;

use App\Models\User;
use App\Scopes\ArchivingScope;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Pos\Entities\PosCheckout;
use Modules\Pos\Entities\PosCheckoutPayment;
use Modules\Pos\Entities\PosCheckoutPaymentAllocation;
use Modules\Pos\Entities\PosCheckoutSale;
use Modules\Pos\Entities\PosOwnerPaymentTransfer;
use Modules\Pos\Entities\PosReplacementAccountingRepairAudit;
use Modules\Pos\Entities\PosReturn;
use Modules\Pos\Entities\PosSplitPaymentRepairAudit;
use Modules\Pos\Entities\PosTransaction;
use Modules\Sale\Entities\Sale;
use Modules\Sale\Entities\SalePayment;
use Modules\SalesReturn\Entities\SalePaymentCreditApplication;
use Modules\SalesReturn\Entities\SaleReturn;
use Modules\Setting\Entities\Setting;

/**
 * Historical evidence classifier, read-only dry-run auditor, and atomic audited repair service
 * for inherited checkout payments on owner-split POS Sales.
 */
class PosSplitPaymentRepairService
{
    public const CLASSIFICATION_CLEAN = 'clean';
    public const CLASSIFICATION_VERIFIED_REPAIRABLE = 'verified-repairable';
    public const CLASSIFICATION_MANUAL_REVIEW = 'manual-review';
    public const CLASSIFICATION_ALREADY_REPAIRED = 'already-repaired';

    public const FINGERPRINT_VERSION = PosSplitPaymentRepairAudit::FINGERPRINT_VERSION;
    public const INVALIDATION_SOURCE = PosSplitPaymentRepairAudit::INVALIDATION_SOURCE;

    protected const DEADLOCK_RETRY_ATTEMPTS = 3;

    protected ?bool $auditTableExists = null;

    public function __construct(
        protected PosSettlementProjectionService $settlementProjectionService = new PosSettlementProjectionService()
    ) {}

    /**
     * Read-only bounded historical audit across posted split checkouts.
     * Performs zero database writes.
     *
     * @param  array{
     *     setting_id?: int|null,
     *     transactions?: array<int, int|string>,
     *     from?: string|null,
     *     to?: string|null,
     *     chunk_size?: int,
     *     include_clean?: bool,
     *     limit?: int|null
     * }  $filters
     * @return array<string, mixed>
     */
    public function audit(array $filters = []): array
    {
        $settingId = isset($filters['setting_id']) && (int) $filters['setting_id'] > 0
            ? (int) $filters['setting_id']
            : null;
        $transactionInputs = array_values(array_filter(array_map(
            static fn ($v): string => trim((string) $v),
            is_array($filters['transactions'] ?? null) ? $filters['transactions'] : []
        ), static fn (string $v): bool => $v !== ''));
        $fromDate = isset($filters['from']) && trim((string) $filters['from']) !== ''
            ? Carbon::parse(trim((string) $filters['from']))->startOfDay()
            : null;
        $toDate = isset($filters['to']) && trim((string) $filters['to']) !== ''
            ? Carbon::parse(trim((string) $filters['to']))->endOfDay()
            : null;
        $chunkSize = max(1, min(500, (int) ($filters['chunk_size'] ?? 100)));
        $includeClean = (bool) ($filters['include_clean'] ?? ($transactionInputs !== []));
        $limit = isset($filters['limit']) && (int) $filters['limit'] > 0
            ? (int) $filters['limit']
            : null;

        $summary = [
            'scanned_checkouts' => 0,
            'classifications' => [
                self::CLASSIFICATION_VERIFIED_REPAIRABLE => 0,
                self::CLASSIFICATION_MANUAL_REVIEW => 0,
                self::CLASSIFICATION_CLEAN => 0,
                self::CLASSIFICATION_ALREADY_REPAIRED => 0,
            ],
            'candidate_checkouts' => 0,
            'verified_repairable_checkouts' => 0,
            'verified_repairable_payments' => 0,
            'manual_review_checkouts' => 0,
            'manual_review_suspect_payments' => 0,
            'zero_total_candidate_sales' => 0,
            'positive_total_zero_alloc_candidate_sales' => 0,
            'total_proposed_invalidation_amount' => 0.0,
            'truncated' => false,
        ];

        $items = [];
        $unmatchedTransactions = [];

        if ($transactionInputs !== []) {
            foreach ($transactionInputs as $trxInput) {
                $eval = $this->planByTransaction($trxInput, $settingId);
                if (($eval['found'] ?? true) === false) {
                    $unmatchedTransactions[] = $trxInput;
                }
                $this->accumulateEvaluation($summary, $items, $eval, $includeClean, $limit);
            }
        } else {
            $query = PosCheckout::query()
                ->where('status', PosCheckout::STATUS_POSTED)
                ->whereHas('checkoutSales', null, '>=', 2)
                ->orderBy('id', 'asc');

            if ($settingId !== null) {
                $query->where('setting_id', $settingId);
            }

            if ($fromDate !== null) {
                $fromStr = $fromDate->toDateTimeString();
                $query->where(function ($q) use ($fromStr) {
                    $q->where(function ($sub) use ($fromStr) {
                        $sub->whereNotNull('finalized_at')->where('finalized_at', '>=', $fromStr);
                    })->orWhere(function ($sub) use ($fromStr) {
                        $sub->whereNull('finalized_at')->where('created_at', '>=', $fromStr);
                    });
                });
            }

            if ($toDate !== null) {
                $toStr = $toDate->toDateTimeString();
                $query->where(function ($q) use ($toStr) {
                    $q->where(function ($sub) use ($toStr) {
                        $sub->whereNotNull('finalized_at')->where('finalized_at', '<=', $toStr);
                    })->orWhere(function ($sub) use ($toStr) {
                        $sub->whereNull('finalized_at')->where('created_at', '<=', $toStr);
                    });
                });
            }

            $query->with([
                'transaction',
                'setting',
                'payments',
                'paymentAllocations',
                'checkoutSales.sale' => static function ($saleQuery): void {
                    $saleQuery->withoutGlobalScope(ArchivingScope::class)
                        ->with([
                            'salePayments' => static function ($spQuery): void {
                                $spQuery->orderBy('id', 'asc')->with('creditApplications');
                            },
                            'incomingOwnerPaymentTransfers',
                            'outgoingOwnerPaymentTransfers',
                        ]);
                },
            ]);

            $query->chunkById($chunkSize, function (Collection $checkouts) use (&$summary, &$items, $includeClean, $limit): void {
                foreach ($checkouts as $checkout) {
                    $eval = $this->evaluateCheckout($checkout);
                    $this->accumulateEvaluation($summary, $items, $eval, $includeClean, $limit);
                }
            });
        }

        $summary['total_proposed_invalidation_amount'] = round($summary['total_proposed_invalidation_amount'], 2);

        return [
            'mode' => 'dry-run',
            'fingerprint_version' => self::FINGERPRINT_VERSION,
            'filters' => [
                'setting_id' => $settingId,
                'transactions' => $transactionInputs,
                'from' => $fromDate?->toDateString(),
                'to' => $toDate?->toDateString(),
                'date_boundary' => 'inclusive_posting_date_local_day (COALESCE(finalized_at, created_at) between 00:00:00 and 23:59:59)',
                'chunk_size' => $chunkSize,
                'include_clean' => $includeClean,
                'limit' => $limit,
            ],
            'summary' => $summary,
            'unmatched_transactions' => $unmatchedTransactions,
            'items' => $items,
        ];
    }

    /**
     * Evaluate a single POS transaction by numeric ID or transaction code (read-only).
     *
     * @return array<string, mixed>
     */
    public function planByTransaction(int|string $transactionIdOrCode, ?int $settingId = null): array
    {
        $transaction = $this->resolveTransaction($transactionIdOrCode);
        if (! $transaction) {
            return [
                'found' => false,
                'transaction_input' => (string) $transactionIdOrCode,
                'pos_transaction_id' => is_numeric($transactionIdOrCode) ? (int) $transactionIdOrCode : null,
                'pos_transaction_code' => is_numeric($transactionIdOrCode) ? null : (string) $transactionIdOrCode,
                'pos_checkout_id' => null,
                'setting_id' => $settingId,
                'classification' => self::CLASSIFICATION_MANUAL_REVIEW,
                'blocking_reasons' => ['TRANSACTION_NOT_FOUND'],
                'blocking_messages' => ["POS transaction '{$transactionIdOrCode}' was not found."],
                'evidence_inconsistencies' => [],
                'proposed_invalidations' => [],
                'retained_payments' => [],
                'sales' => [],
                'current_summary' => null,
                'proposed_summary' => null,
                'fingerprint_version' => self::FINGERPRINT_VERSION,
                'evidence_fingerprint' => null,
            ];
        }

        if ($settingId !== null && (int) $transaction->setting_id !== $settingId) {
            return [
                'found' => true,
                'transaction_input' => (string) $transactionIdOrCode,
                'pos_transaction_id' => (int) $transaction->id,
                'pos_transaction_code' => (string) ($transaction->code ?? ''),
                'pos_checkout_id' => (int) ($transaction->completed_checkout_id ?? 0) ?: null,
                'setting_id' => (int) $transaction->setting_id,
                'classification' => self::CLASSIFICATION_MANUAL_REVIEW,
                'blocking_reasons' => ['SETTING_SCOPE_MISMATCH'],
                'blocking_messages' => [
                    "POS transaction #{$transaction->id} belongs to originating setting #{$transaction->setting_id}, not #{$settingId}.",
                ],
                'evidence_inconsistencies' => [],
                'proposed_invalidations' => [],
                'retained_payments' => [],
                'sales' => [],
                'current_summary' => null,
                'proposed_summary' => null,
                'fingerprint_version' => self::FINGERPRINT_VERSION,
                'evidence_fingerprint' => null,
            ];
        }

        $checkout = $this->resolveCheckoutForTransaction($transaction);
        if (! $checkout) {
            return [
                'found' => true,
                'transaction_input' => (string) $transactionIdOrCode,
                'pos_transaction_id' => (int) $transaction->id,
                'pos_transaction_code' => (string) ($transaction->code ?? ''),
                'pos_checkout_id' => null,
                'setting_id' => (int) $transaction->setting_id,
                'classification' => self::CLASSIFICATION_MANUAL_REVIEW,
                'blocking_reasons' => ['MISSING_POSTED_CHECKOUT'],
                'blocking_messages' => ["POS transaction #{$transaction->id} does not have a posted checkout."],
                'evidence_inconsistencies' => [],
                'proposed_invalidations' => [],
                'retained_payments' => [],
                'sales' => [],
                'current_summary' => null,
                'proposed_summary' => null,
                'fingerprint_version' => self::FINGERPRINT_VERSION,
                'evidence_fingerprint' => null,
            ];
        }

        $this->loadCheckoutRelationsForEvaluation($checkout);

        return $this->evaluateCheckout($checkout, $transaction);
    }

    /**
     * Atomically apply a reviewed repair for one explicitly selected POS transaction.
     *
     * @param  callable|null  $afterInvalidationHook  Optional test-only hook invoked after invalidation and before commit.
     * @return array<string, mixed>
     */
    public function apply(
        int|string $transactionIdOrCode,
        int $settingId,
        int $actorId,
        string $reason,
        string $expectedFingerprint,
        ?callable $afterInvalidationHook = null
    ): array {
        if ($settingId <= 0 || ! Setting::query()->whereKey($settingId)->exists()) {
            throw new \InvalidArgumentException("Invalid originating business setting ID: {$settingId}.");
        }

        if ($actorId <= 0 || ! User::query()->whereKey($actorId)->exists()) {
            throw new \InvalidArgumentException("Invalid actor user ID: {$actorId}.");
        }

        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new \InvalidArgumentException('A non-empty audit reason is required when applying a repair.');
        }

        $trimmedFingerprint = trim($expectedFingerprint);
        if ($trimmedFingerprint === '') {
            throw new \InvalidArgumentException('A reviewed preview evidence fingerprint is required when applying a repair.');
        }

        $transaction = $this->resolveTransaction($transactionIdOrCode);
        if (! $transaction) {
            throw new \DomainException("POS transaction '{$transactionIdOrCode}' was not found.");
        }

        if ((int) $transaction->setting_id !== $settingId) {
            throw new \DomainException(
                "POS transaction #{$transaction->id} belongs to originating setting #{$transaction->setting_id}, not #{$settingId}."
            );
        }

        $checkout = $this->resolveCheckoutForTransaction($transaction);
        if (! $checkout) {
            throw new \DomainException("POS transaction #{$transaction->id} does not have a posted checkout.");
        }

        $checkoutId = (int) $checkout->id;
        $transactionId = (int) $transaction->id;

        return $this->executeTransactionWithDeadlockRetry(function () use (
            $checkoutId,
            $transactionId,
            $settingId,
            $actorId,
            $trimmedReason,
            $trimmedFingerprint,
            $afterInvalidationHook
        ): array {
            // 1. Lock in canonical settlement order matching GlobalPosMultiPaymentService:
            //    PosTransaction -> PosCheckout -> PosCheckoutSale -> Sale (asc) -> SalePayment (asc) -> Audit
            /** @var PosTransaction|null $lockedTransaction */
            $lockedTransaction = PosTransaction::query()->whereKey($transactionId)->lockForUpdate()->first();
            /** @var PosCheckout|null $lockedCheckout */
            $lockedCheckout = PosCheckout::query()->whereKey($checkoutId)->lockForUpdate()->first();

            if (! $lockedTransaction || ! $lockedCheckout) {
                throw new \DomainException('POS transaction or checkout disappeared during lock acquisition.');
            }

            $checkoutSales = PosCheckoutSale::query()
                ->where('pos_checkout_id', $checkoutId)
                ->orderBy('id', 'asc')
                ->lockForUpdate()
                ->get();

            $saleIds = $checkoutSales
                ->pluck('sale_id')
                ->filter(static fn ($id): bool => (int) $id > 0)
                ->map(static fn ($id): int => (int) $id)
                ->unique()
                ->sort()
                ->values()
                ->all();

            // Lock Sales in ascending ID order (same lock convention as GlobalPosMultiPaymentService / PosKasBonSettlementService)
            if ($saleIds !== []) {
                Sale::withoutGlobalScope(ArchivingScope::class)
                    ->whereIn('id', $saleIds)
                    ->orderBy('id', 'asc')
                    ->lockForUpdate()
                    ->get();

                SalePayment::query()
                    ->whereIn('sale_id', $saleIds)
                    ->orderBy('id', 'asc')
                    ->lockForUpdate()
                    ->get();
            }

            // Lock any existing audit row for this checkout
            $existingAudit = PosSplitPaymentRepairAudit::query()
                ->where('pos_checkout_id', $checkoutId)
                ->lockForUpdate()
                ->first();

            // 2. Reload full evidence from locked DB state and re-evaluate
            $this->loadCheckoutRelationsForEvaluation($lockedCheckout);
            $evaluation = $this->evaluateCheckout($lockedCheckout, $lockedTransaction);

            if ($evaluation['classification'] === self::CLASSIFICATION_ALREADY_REPAIRED) {
                return array_merge($evaluation, [
                    'mode' => 'apply',
                    'applied' => false,
                    'already_repaired' => true,
                    'audit_id' => $existingAudit?->id,
                ]);
            }

            if ($evaluation['classification'] !== self::CLASSIFICATION_VERIFIED_REPAIRABLE) {
                $reasons = implode(', ', $evaluation['blocking_reasons'] ?: [$evaluation['classification']]);
                throw new \DomainException(
                    "Repair refused for POS transaction #{$transactionId}: classification is '{$evaluation['classification']}' ({$reasons})."
                );
            }

            if ((string) $evaluation['evidence_fingerprint'] !== $trimmedFingerprint) {
                throw new \DomainException(
                    "EVIDENCE_FINGERPRINT_MISMATCH: Expected '{$trimmedFingerprint}', actual '{$evaluation['evidence_fingerprint']}'. Re-run preview before applying."
                );
            }

            $proposedInvalidations = $evaluation['proposed_invalidations'];
            if ($proposedInvalidations === []) {
                throw new \DomainException('No verified erroneous payments were selected for invalidation.');
            }

            $targetPaymentIds = array_values(array_map(
                static fn (array $item): int => (int) $item['sale_payment_id'],
                $proposedInvalidations
            ));
            sort($targetPaymentIds);

            $retainedPaymentIds = array_values(array_map(
                static fn (array $item): int => (int) $item['sale_payment_id'],
                $evaluation['retained_payments']
            ));
            sort($retainedPaymentIds);

            $beforeValues = [
                'pos_settlement' => $evaluation['current_summary'],
                'sales' => array_map(static fn (array $s): array => [
                    'sale_id' => $s['sale_id'],
                    'setting_id' => $s['setting_id'],
                    'total_amount' => $s['current']['total_amount'],
                    'paid_amount' => $s['current']['paid_amount'],
                    'due_amount' => $s['current']['due_amount'],
                    'payment_status' => $s['current']['payment_status'],
                    'active_payment_ids' => $s['active_payment_ids'],
                ], $evaluation['sales']),
            ];

            // 3. Create audit record inside the same transaction so audit ID is linked on invalidated SalePayments
            $audit = PosSplitPaymentRepairAudit::query()->create([
                'setting_id' => $settingId,
                'pos_transaction_id' => $transactionId,
                'pos_checkout_id' => $checkoutId,
                'actor_id' => $actorId,
                'reason' => $trimmedReason,
                'status' => PosSplitPaymentRepairAudit::STATUS_APPLIED,
                'fingerprint_version' => self::FINGERPRINT_VERSION,
                'evidence_fingerprint' => $trimmedFingerprint,
                'affected_sale_ids' => $saleIds,
                'invalidated_payment_ids' => $targetPaymentIds,
                'retained_payment_ids' => $retainedPaymentIds,
                'evidence_payload' => [
                    'checkout_grand_total' => $evaluation['checkout_grand_total'],
                    'checkout_paid_total' => $evaluation['checkout_paid_total'],
                    'checkout_change_total' => $evaluation['checkout_change_total'],
                    'evidence_inconsistencies' => $evaluation['evidence_inconsistencies'],
                    'proposed_invalidations' => $proposedInvalidations,
                ],
                'before_values' => $beforeValues,
                'after_values' => [],
            ]);

            // 4. Targeted full-amount invalidation of ONLY verified erroneous SalePayment IDs
            $expectedInvalidationMinor = 0;
            $actualInvalidatedMinor = 0;

            foreach ($proposedInvalidations as $target) {
                $paymentId = (int) $target['sale_payment_id'];
                $expectedAmount = round((float) $target['amount'], 2);
                $expectedInvalidationMinor += $this->toMinor($expectedAmount);

                $cut = SalePayment::reduceSpecificActivePayment(
                    $paymentId,
                    $expectedAmount,
                    self::INVALIDATION_SOURCE,
                    (int) $audit->id
                );

                $actualInvalidatedMinor += $this->toMinor($cut);

                // Attribute invalidated_by explicitly to the CLI actor (auth()->id() is null in CLI)
                SalePayment::query()
                    ->whereKey($paymentId)
                    ->update(['invalidated_by' => $actorId]);
            }

            if ($actualInvalidatedMinor !== $expectedInvalidationMinor) {
                throw new \RuntimeException(
                    "Invalidation delta mismatch: expected {$expectedInvalidationMinor} minor units, invalidated {$actualInvalidatedMinor}."
                );
            }

            // Optional test hook for injected failure / rollback verification
            if ($afterInvalidationHook !== null) {
                $afterInvalidationHook($audit, $lockedCheckout, $lockedTransaction);
            }

            // 5. Reconcile Sale headers from canonical active payments
            $reconciledSales = Sale::withoutGlobalScope(ArchivingScope::class)
                ->whereIn('id', $saleIds)
                ->orderBy('id', 'asc')
                ->get();

            foreach ($reconciledSales as $sale) {
                $sale->reconcileFromActivePayments();
            }

            // 6. Verify post-repair state: exact invalidations, intact retained payments, exact Sale & POS balances
            $postPayments = SalePayment::query()
                ->whereIn('sale_id', $saleIds)
                ->orderBy('id', 'asc')
                ->get()
                ->keyBy('id');

            foreach ($targetPaymentIds as $pid) {
                $sp = $postPayments->get($pid);
                if (! $sp || $sp->status !== SalePayment::STATUS_INVALIDATED || $sp->invalidation_source !== self::INVALIDATION_SOURCE) {
                    throw new \RuntimeException("Post-repair verification failed: payment #{$pid} was not cleanly invalidated.");
                }
            }

            foreach ($evaluation['retained_payments'] as $retained) {
                $pid = (int) $retained['sale_payment_id'];
                $sp = $postPayments->get($pid);
                if (! $sp || $sp->status !== SalePayment::STATUS_ACTIVE || $this->toMinor((float) $sp->amount) !== $this->toMinor((float) $retained['amount'])) {
                    throw new \RuntimeException("Post-repair verification failed: retained payment #{$pid} was unexpectedly altered.");
                }
            }

            $freshTransaction = PosTransaction::query()
                ->with(PosSettlementProjectionService::reachableSalesEagerLoad())
                ->findOrFail($transactionId);
            $postProjection = $this->settlementProjectionService->project($freshTransaction);

            $proposedSummary = $evaluation['proposed_summary'];
            if (
                $this->toMinor((float) $postProjection['effective_paid']) !== $this->toMinor((float) $proposedSummary['effective_paid'])
                || $this->toMinor((float) $postProjection['live_due']) !== $this->toMinor((float) $proposedSummary['live_due'])
                || strtoupper((string) $postProjection['payment_status']) !== strtoupper((string) $proposedSummary['payment_status'])
            ) {
                throw new \RuntimeException(
                    'Post-repair POS settlement projection does not match proposed values.'
                );
            }

            $afterSalesSnapshot = [];
            foreach ($reconciledSales as $sale) {
                $sale->refresh();
                $afterSalesSnapshot[] = [
                    'sale_id' => (int) $sale->id,
                    'setting_id' => (int) $sale->setting_id,
                    'total_amount' => round((float) $sale->total_amount, 2),
                    'paid_amount' => round((float) $sale->paid_amount, 2),
                    'due_amount' => round((float) $sale->due_amount, 2),
                    'payment_status' => (string) $sale->payment_status,
                    'active_payment_ids' => $postPayments
                        ->filter(static fn (SalePayment $sp): bool => (int) $sp->sale_id === (int) $sale->id && $sp->status === SalePayment::STATUS_ACTIVE)
                        ->pluck('id')
                        ->map(static fn ($id): int => (int) $id)
                        ->values()
                        ->all(),
                ];
            }

            $afterValues = [
                'pos_settlement' => [
                    'total_amount' => round((float) $postProjection['total_amount'], 2),
                    'effective_paid' => round((float) $postProjection['effective_paid'], 2),
                    'live_due' => round((float) $postProjection['live_due'], 2),
                    'payment_status' => (string) $postProjection['payment_status'],
                ],
                'sales' => $afterSalesSnapshot,
            ];

            $audit->after_values = $afterValues;
            $audit->save();

            return array_merge($evaluation, [
                'mode' => 'apply',
                'applied' => true,
                'already_repaired' => false,
                'audit_id' => (int) $audit->id,
                'invalidated_payment_ids' => $targetPaymentIds,
                'retained_payment_ids' => $retainedPaymentIds,
                'before_values' => $beforeValues,
                'after_values' => $afterValues,
            ]);
        });
    }

    /**
     * Evaluate a single loaded split PosCheckout (100% read-only).
     *
     * @return array<string, mixed>
     */
    public function evaluateCheckout(PosCheckout $checkout, ?PosTransaction $transaction = null): array
    {
        $transaction = $transaction ?? $checkout->transaction ?? PosTransaction::query()
            ->where('completed_checkout_id', $checkout->id)
            ->first();

        $checkoutSales = $checkout->checkoutSales->sortBy('id')->values();
        $checkoutPayments = $checkout->payments->sortBy('sequence_order')->values();
        $checkoutAllocations = $checkout->paymentAllocations;

        $blockingReasons = [];
        $blockingMessages = [];
        $inconsistencies = [];

        $existingAudit = $this->hasAuditTable()
            ? PosSplitPaymentRepairAudit::query()
                ->where('pos_checkout_id', $checkout->id)
                ->where('status', PosSplitPaymentRepairAudit::STATUS_APPLIED)
                ->first()
            : null;

        $checkoutGrandMinor = $this->toMinor((float) $checkout->grand_total);
        $checkoutTenderMinor = $this->toMinor((float) $checkout->paid_total);
        $checkoutChangeMinor = $this->toMinor((float) $checkout->change_total);
        $expectedAppliedMinor = max(0, $checkoutTenderMinor - $checkoutChangeMinor);
        $isDebt = (bool) (($checkout->metadata ?? [])['is_debt'] ?? false);

        // 1. Validate basic split checkout structure
        if ($checkoutSales->count() < 2) {
            $blockingReasons[] = 'NOT_A_SPLIT_CHECKOUT';
            $blockingMessages[] = 'Checkout does not have multiple owner split Sales.';
        }

        if (! $isDebt && $expectedAppliedMinor !== $checkoutGrandMinor) {
            $blockingReasons[] = 'CHECKOUT_TENDER_CHANGE_MISMATCH';
            $blockingMessages[] = 'Non-debt checkout applied payment (tender - change) does not equal grand total.';
        }

        // Index split_summary and response_payload groups by split_key
        $summaryGroupsByKey = $this->indexGroupsByKey(
            is_array($checkout->split_summary['groups'] ?? null) ? $checkout->split_summary['groups'] : []
        );
        $responseGroupsByKey = $this->indexGroupsByKey(
            is_array($checkout->response_payload['split_groups'] ?? null) ? $checkout->response_payload['split_groups'] : []
        );
        $responseSalePaymentsByKey = $this->indexGroupsByKey(
            is_array($checkout->response_payload['sale_payments'] ?? null) ? $checkout->response_payload['sale_payments'] : []
        );

        // Build captured payment entries from PosCheckoutPayment or response_payload['payments']
        $capturedEntries = $this->extractCapturedCheckoutPayments($checkout, $checkoutPayments);
        if ($capturedEntries !== []) {
            $capturedSumMinor = array_sum(array_column($capturedEntries, 'amount_minor_units'));
            if ($capturedSumMinor !== $checkoutTenderMinor) {
                $blockingReasons[] = 'CAPTURED_PAYMENT_TOTAL_MISMATCH';
                $blockingMessages[] = "Captured checkout payment entries sum ({$capturedSumMinor}) disagrees with checkout paid_total ({$checkoutTenderMinor}).";
            }
        }

        // 2. Validate split group provenance and gather Sales
        $salesById = [];
        $intendedPaidMinorBySaleId = [];
        $intendedGrandMinorBySaleId = [];
        $linkedPaymentIdsBySaleId = [];
        $stageMappedPaymentIdsBySaleId = [];

        $sumIntendedGrandMinor = 0;
        $sumIntendedPaidMinor = 0;

        foreach ($checkoutSales as $cs) {
            $splitKey = (string) $cs->split_key;
            $saleId = (int) ($cs->sale_id ?? 0);
            $sale = $cs->sale;

            if ($saleId <= 0 || ! $sale) {
                $blockingReasons[] = 'MISSING_OR_UNMAPPED_SALE';
                $blockingMessages[] = "Split group '{$splitKey}' is missing its linked Sale record.";
                continue;
            }

            $salesById[$saleId] = $sale;

            $csGrandMinor = $this->toMinor((float) $cs->grand_total);
            $csPaidMinor = $this->toMinor((float) $cs->paid_total);

            // Cross-check with split_summary and response_payload
            if (isset($summaryGroupsByKey[$splitKey])) {
                $sg = $summaryGroupsByKey[$splitKey];
                $sgPaidMinor = $this->toMinor((float) ($sg['paid_total'] ?? 0));
                $sgGrandMinor = $this->toMinor((float) ($sg['grand_total'] ?? 0));
                if ($sgPaidMinor !== $csPaidMinor || $sgGrandMinor !== $csGrandMinor) {
                    $blockingReasons[] = 'CONTRADICTORY_SPLIT_SUMMARY';
                    $blockingMessages[] = "Split group '{$splitKey}' disagrees between pos_checkout_sales and split_summary.";
                }
            }

            if (isset($responseGroupsByKey[$splitKey])) {
                $rg = $responseGroupsByKey[$splitKey];
                $rgPaidMinor = $this->toMinor((float) ($rg['paid_total'] ?? 0));
                $rgGrandMinor = $this->toMinor((float) ($rg['grand_total'] ?? 0));
                if ($rgPaidMinor !== $csPaidMinor || $rgGrandMinor !== $csGrandMinor) {
                    $blockingReasons[] = 'CONTRADICTORY_RESPONSE_PAYLOAD';
                    $blockingMessages[] = "Split group '{$splitKey}' disagrees between pos_checkout_sales and response_payload.";
                }
            }

            // Check monetary drift on Sale header vs original split grand_total
            if ($this->toMinor((float) $sale->total_amount) !== $csGrandMinor) {
                $blockingReasons[] = 'MONETARY_DRIFT_ON_SALE';
                $blockingMessages[] = "Sale #{$saleId} total_amount ({$sale->total_amount}) differs from original split grand_total ({$cs->grand_total}).";
            }

            $intendedGrandMinorBySaleId[$saleId] = $csGrandMinor;
            $intendedPaidMinorBySaleId[$saleId] = $csPaidMinor;
            $sumIntendedGrandMinor += $csGrandMinor;
            $sumIntendedPaidMinor += $csPaidMinor;

            // Collect explicit checkout-origin payment links and detect cross-source contradictions
            $explicitLinks = [];
            $csLinkId = (int) ($cs->sale_payment_id ?? 0);
            if ($csLinkId > 0) {
                $explicitLinks[] = $csLinkId;
            }
            $summaryLinkId = (int) ($summaryGroupsByKey[$splitKey]['sale_payment_id'] ?? 0);
            if ($summaryLinkId > 0) {
                $explicitLinks[] = $summaryLinkId;
            }
            $responseLinkId = (int) ($responseGroupsByKey[$splitKey]['sale_payment_id'] ?? 0);
            if ($responseLinkId > 0) {
                $explicitLinks[] = $responseLinkId;
            }
            $uniqueExplicitLinks = array_values(array_unique($explicitLinks));
            if (count($uniqueExplicitLinks) > 1) {
                $blockingReasons[] = 'CONTRADICTORY_PAYMENT_LINKS';
                $blockingMessages[] = "Split group '{$splitKey}' has contradictory sale_payment_id links across checkout records (" . implode(', ', $uniqueExplicitLinks) . ').';
            }
            $linkedPaymentIdsBySaleId[$saleId] = $uniqueExplicitLinks;

            $summaryStageMap = is_array($summaryGroupsByKey[$splitKey]['stage_mappings'] ?? null)
                ? $summaryGroupsByKey[$splitKey]['stage_mappings']
                : [];
            $responseStageMap = is_array($responseSalePaymentsByKey[$splitKey]['stage_mappings'] ?? null)
                ? $responseSalePaymentsByKey[$splitKey]['stage_mappings']
                : [];
            if ($summaryStageMap !== [] && $responseStageMap !== [] && $summaryStageMap != $responseStageMap) {
                $blockingReasons[] = 'CONTRADICTORY_PAYMENT_LINKS';
                $blockingMessages[] = "Split group '{$splitKey}' has contradictory stage_mappings between split_summary and response_payload.";
            }

            $stageMapIds = [];
            foreach ([$summaryStageMap, $responseStageMap] as $map) {
                foreach ($map as $spId) {
                    if ((int) $spId > 0) {
                        $stageMapIds[] = (int) $spId;
                    }
                }
            }
            $stageMappedPaymentIdsBySaleId[$saleId] = array_values(array_unique($stageMapIds));
        }

        if ($checkoutSales->count() >= 2 && $sumIntendedGrandMinor !== $checkoutGrandMinor) {
            $blockingReasons[] = 'SPLIT_GRAND_TOTAL_MISMATCH';
            $blockingMessages[] = "Sum of split grand totals ({$sumIntendedGrandMinor}) disagrees with checkout grand total ({$checkoutGrandMinor}).";
        }

        if ($checkoutSales->count() >= 2 && $sumIntendedPaidMinor !== $expectedAppliedMinor) {
            $blockingReasons[] = 'SPLIT_PAID_TOTAL_MISMATCH';
            $blockingMessages[] = "Sum of intended split paid totals ({$sumIntendedPaidMinor}) disagrees with checkout applied payment ({$expectedAppliedMinor}).";
        }

        // 3. Evaluate PosCheckoutPaymentAllocation rows (exposing POS 16924 placeholder-zero pattern)
        if ($checkoutAllocations->isNotEmpty()) {
            $allocSumMinor = (int) $checkoutAllocations->sum('allocated_amount_minor_units');
            if ($allocSumMinor === 0 && $expectedAppliedMinor > 0) {
                $inconsistencies[] = [
                    'code' => 'PLACEHOLDER_ZERO_ALLOCATIONS',
                    'message' => 'Persisted pos_checkout_payment_allocations are all zero placeholders; intended split is corroborated by pos_checkout_sales, split_summary, and checkout tender/change.',
                ];
            } elseif ($allocSumMinor > 0) {
                $allocByKey = [];
                foreach ($checkoutAllocations as $alloc) {
                    $k = (string) $alloc->split_group_key;
                    $allocByKey[$k] = ($allocByKey[$k] ?? 0) + (int) $alloc->allocated_amount_minor_units;
                }
                foreach ($checkoutSales as $cs) {
                    $k = (string) $cs->split_key;
                    $expectedGroupMinor = $this->toMinor((float) $cs->paid_total);
                    $actualAllocMinor = (int) ($allocByKey[$k] ?? 0);
                    if ($actualAllocMinor !== $expectedGroupMinor) {
                        $blockingReasons[] = 'CONTRADICTORY_PAYMENT_ALLOCATIONS';
                        $blockingMessages[] = "Persisted payment allocations for '{$k}' ({$actualAllocMinor}) contradict split paid_total ({$expectedGroupMinor}).";
                    }
                }
            }
        }

        // 4. Dependency checks across transaction & all linked Sales
        $saleIds = array_keys($salesById);
        sort($saleIds);
        $this->checkDependencies($checkout, $transaction, $salesById, $saleIds, $existingAudit, $blockingReasons, $blockingMessages);

        // 5. Inspect payments on each linked Sale to identify exact erroneous checkout-origin payments
        $proposedInvalidations = [];
        $retainedPayments = [];
        $suspectPaymentCount = 0;
        $zeroTotalCandidateSales = 0;
        $positiveTotalZeroAllocCandidateSales = 0;
        $hasAnyAnomaly = false;
        $salesReport = [];

        $checkoutPostedAt = $checkout->finalized_at ?? $checkout->created_at;

        foreach ($saleIds as $saleId) {
            /** @var Sale $sale */
            $sale = $salesById[$saleId];
            $intendedGrandMinor = $intendedGrandMinorBySaleId[$saleId] ?? 0;
            $intendedPaidMinor = $intendedPaidMinorBySaleId[$saleId] ?? 0;
            $explicitLinks = $linkedPaymentIdsBySaleId[$saleId] ?? [];
            $stageLinks = $stageMappedPaymentIdsBySaleId[$saleId] ?? [];
            $allPayments = $sale->salePayments->sortBy('id')->values();
            $allPaymentsById = $allPayments->keyBy('id');
            $activePayments = $allPayments->where('status', SalePayment::STATUS_ACTIVE)->values();

            // Validate every persisted checkout-origin payment link exists on THIS Sale
            $allSuppliedLinksForSale = array_values(array_unique(array_merge($explicitLinks, $stageLinks)));
            foreach ($allSuppliedLinksForSale as $suppliedLinkId) {
                if (! $allPaymentsById->has($suppliedLinkId)) {
                    $blockingReasons[] = 'CONTRADICTORY_PAYMENT_LINKS';
                    $blockingMessages[] = "Persisted checkout payment link #{$suppliedLinkId} does not exist on Sale #{$saleId}.";
                }
            }

            $activeSumMinor = 0;
            foreach ($activePayments as $sp) {
                $activeSumMinor += $this->toMinor((float) $sp->amount);
            }

            $saleProposedInvalidationIds = [];
            $saleRetainedPayments = [];

            if ($intendedPaidMinor === 0) {
                // Zero-allocation split Sale! Check for inherited checkout-origin active payments.
                if ($activePayments->isNotEmpty()) {
                    $identification = $this->identifyInheritedPaymentsOnZeroAllocationSale(
                        sale: $sale,
                        allPayments: $allPayments,
                        activePayments: $activePayments,
                        explicitLinks: $explicitLinks,
                        stageLinks: $stageLinks,
                        capturedEntries: $capturedEntries,
                        checkoutPostedAt: $checkoutPostedAt,
                        existingAudit: $existingAudit
                    );

                    if ($identification['has_suspect']) {
                        $hasAnyAnomaly = true;
                        $suspectPaymentCount += $identification['verified']
                            ? count($identification['erroneous_payments'])
                            : $activePayments->count();
                        if ($intendedGrandMinor === 0) {
                            $zeroTotalCandidateSales++;
                        } else {
                            $positiveTotalZeroAllocCandidateSales++;
                        }
                    }

                    if ($identification['verified']) {
                        foreach ($identification['erroneous_payments'] as $errSp) {
                            $saleProposedInvalidationIds[] = (int) $errSp->id;
                            $proposedInvalidations[] = [
                                'sale_id' => $saleId,
                                'setting_id' => (int) $sale->setting_id,
                                'sale_payment_id' => (int) $errSp->id,
                                'amount' => round((float) $errSp->amount, 2),
                                'payment_method_id' => $errSp->payment_method_id !== null ? (int) $errSp->payment_method_id : null,
                                'payment_method' => (string) ($errSp->payment_method ?? ''),
                                'stage_order' => $errSp->stage_order !== null ? (int) $errSp->stage_order : null,
                                'reference' => $errSp->reference,
                                'sale_total_amount' => round((float) $sale->total_amount, 2),
                                'provenance_reason' => $identification['provenance_reason'],
                            ];
                        }
                        foreach ($identification['retained_later_payments'] as $retSp) {
                            $saleRetainedPayments[] = $retSp;
                        }
                    } else {
                        foreach ($identification['blocking_reasons'] as $br) {
                            $blockingReasons[] = $br;
                        }
                        foreach ($identification['blocking_messages'] as $bm) {
                            $blockingMessages[] = $bm;
                        }
                        foreach ($activePayments as $sp) {
                            $saleRetainedPayments[] = $sp;
                        }
                    }
                }
            } else {
                // Non-zero allocation Sale: all legitimate active payments are retained.
                // Check if active payments are less than intended (e.g. missing payment) -> note if unexpected.
                foreach ($activePayments as $sp) {
                    $saleRetainedPayments[] = $sp;
                }
            }

            foreach ($saleRetainedPayments as $retSp) {
                $retainedPayments[] = [
                    'sale_id' => $saleId,
                    'setting_id' => (int) $sale->setting_id,
                    'sale_payment_id' => (int) $retSp->id,
                    'amount' => round((float) $retSp->amount, 2),
                    'payment_method_id' => $retSp->payment_method_id !== null ? (int) $retSp->payment_method_id : null,
                    'payment_method' => (string) ($retSp->payment_method ?? ''),
                    'reference' => $retSp->reference,
                ];
            }

            $invalidationMinorForSale = 0;
            foreach ($activePayments as $sp) {
                if (in_array((int) $sp->id, $saleProposedInvalidationIds, true)) {
                    $invalidationMinorForSale += $this->toMinor((float) $sp->amount);
                }
            }

            $currentPaid = round($activeSumMinor / 100, 2);
            $currentTotal = round((float) $sale->total_amount, 2);
            $currentDue = max(0.0, round($currentTotal - $currentPaid, 2));

            $proposedPaidMinor = max(0, $activeSumMinor - $invalidationMinorForSale);
            $proposedPaid = round($proposedPaidMinor / 100, 2);
            $proposedDue = max(0.0, round($currentTotal - $proposedPaid, 2));
            $proposedStatus = $proposedDue <= 0.0 ? 'PAID' : ($proposedPaid > 0.01 ? 'PARTIAL' : 'UNPAID');

            $salesReport[] = [
                'sale_id' => $saleId,
                'reference' => (string) ($sale->reference ?? ''),
                'setting_id' => (int) $sale->setting_id,
                'is_archived' => (bool) ($sale->archived_at !== null),
                'intended_grand_total' => round($intendedGrandMinor / 100, 2),
                'intended_paid_total' => round($intendedPaidMinor / 100, 2),
                'active_payment_ids' => $activePayments->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all(),
                'proposed_invalidation_payment_ids' => $saleProposedInvalidationIds,
                'current' => [
                    'total_amount' => $currentTotal,
                    'paid_amount' => round((float) $sale->paid_amount, 2),
                    'effective_paid' => $currentPaid,
                    'due_amount' => round((float) $sale->due_amount, 2),
                    'live_due' => $currentDue,
                    'payment_status' => (string) $sale->payment_status,
                ],
                'proposed' => [
                    'total_amount' => $currentTotal,
                    'paid_amount' => $proposedPaid,
                    'due_amount' => $proposedDue,
                    'payment_status' => $proposedStatus,
                ],
                'all_payments_snapshot' => $allPayments->map(fn (SalePayment $sp): array => [
                    'id' => (int) $sp->id,
                    'amount_minor' => $this->toMinor((float) $sp->amount),
                    'payment_method_id' => $sp->payment_method_id !== null ? (int) $sp->payment_method_id : null,
                    'status' => (string) $sp->status,
                    'stage_order' => $sp->stage_order !== null ? (int) $sp->stage_order : null,
                    'reference' => $sp->reference,
                    'invalidation_source' => $sp->invalidation_source,
                    'created_at' => $sp->created_at?->toISOString(),
                ])->values()->all(),
            ];
        }

        // 6. Compute aggregate current & proposed POS settlement summaries
        $currentSummary = $this->computeAggregateSummary($salesReport, 'current');
        $proposedSummary = $this->computeAggregateSummary($salesReport, 'proposed');

        // 7. Determine final classification
        $blockingReasons = array_values(array_unique($blockingReasons));
        $blockingMessages = array_values(array_unique($blockingMessages));

        if ($existingAudit !== null) {
            if ($hasAnyAnomaly || $proposedInvalidations !== [] || $blockingReasons !== []) {
                $classification = self::CLASSIFICATION_MANUAL_REVIEW;
                $blockingReasons[] = 'POST_REPAIR_ANOMALY';
                $blockingMessages[] = "Checkout #{$checkout->id} already has repair audit #{$existingAudit->id}, but a new anomaly or conflict was detected.";
            } else {
                $classification = self::CLASSIFICATION_ALREADY_REPAIRED;
            }
        } elseif ($blockingReasons !== []) {
            $classification = self::CLASSIFICATION_MANUAL_REVIEW;
        } elseif ($proposedInvalidations !== []) {
            $classification = self::CLASSIFICATION_VERIFIED_REPAIRABLE;
        } else {
            $classification = self::CLASSIFICATION_CLEAN;
        }

        // 8. Compute versioned canonical evidence fingerprint covering all classifier inputs
        $fingerprint = $this->computeEvidenceFingerprint(
            checkout: $checkout,
            transactionId: $transaction ? (int) $transaction->id : null,
            checkoutSales: $checkoutSales,
            capturedEntries: $capturedEntries,
            checkoutAllocations: $checkoutAllocations,
            linkedPaymentIdsBySaleId: $linkedPaymentIdsBySaleId,
            stageMappedPaymentIdsBySaleId: $stageMappedPaymentIdsBySaleId,
            salesReport: $salesReport,
            proposedInvalidations: $proposedInvalidations,
            classification: $classification
        );

        // Strip internal snapshot from outward salesReport items
        $publicSalesReport = array_map(static function (array $item): array {
            unset($item['all_payments_snapshot']);
            return $item;
        }, $salesReport);

        return [
            'found' => true,
            'pos_checkout_id' => (int) $checkout->id,
            'pos_transaction_id' => $transaction ? (int) $transaction->id : null,
            'pos_transaction_code' => $transaction ? (string) ($transaction->code ?? '') : null,
            'setting_id' => (int) $checkout->setting_id,
            'posted_at' => ($checkout->finalized_at ?? $checkout->created_at)?->toISOString(),
            'checkout_grand_total' => round((float) $checkout->grand_total, 2),
            'checkout_paid_total' => round((float) $checkout->paid_total, 2),
            'checkout_change_total' => round((float) $checkout->change_total, 2),
            'classification' => $classification,
            'existing_audit_id' => $existingAudit?->id,
            'blocking_reasons' => $blockingReasons,
            'blocking_messages' => $blockingMessages,
            'evidence_inconsistencies' => $inconsistencies,
            'suspect_payment_count' => $suspectPaymentCount,
            'zero_total_candidate_sales' => $zeroTotalCandidateSales,
            'positive_total_zero_alloc_candidate_sales' => $positiveTotalZeroAllocCandidateSales,
            'proposed_invalidations' => $proposedInvalidations,
            'retained_payments' => $retainedPayments,
            'current_summary' => $currentSummary,
            'proposed_summary' => $proposedSummary,
            'sales' => $publicSalesReport,
            'fingerprint_version' => self::FINGERPRINT_VERSION,
            'evidence_fingerprint' => $fingerprint,
        ];
    }

    /**
     * Identify exact erroneous checkout-origin payments on a zero-allocation split Sale,
     * unambiguously distinguishing them from any independent later collection.
     *
     * @param  Collection<int, SalePayment>  $activePayments
     * @param  array<int, int>  $explicitLinks
     * @param  array<int, int>  $stageLinks
     * @param  array<int, array<string, mixed>>  $capturedEntries
     * @return array{
     *     has_suspect: bool,
     *     verified: bool,
     *     erroneous_payments: array<int, SalePayment>,
     *     retained_later_payments: array<int, SalePayment>,
     *     provenance_reason: string,
     *     blocking_reasons: array<int, string>,
     *     blocking_messages: array<int, string>
     * }
     */
    protected function identifyInheritedPaymentsOnZeroAllocationSale(
        Sale $sale,
        Collection $allPayments,
        Collection $activePayments,
        array $explicitLinks,
        array $stageLinks,
        array $capturedEntries,
        ?Carbon $checkoutPostedAt,
        ?PosSplitPaymentRepairAudit $existingAudit = null
    ): array {
        $saleId = (int) $sale->id;
        $allById = $allPayments->keyBy('id');
        $activeById = $activePayments->keyBy('id');

        // Positive-total Sale with zero original allocation and NO checkout-origin links:
        // active payments may simply be legitimate later collections (clean, not suspect!).
        $allDirectLinkIds = array_values(array_unique(array_merge($explicitLinks, $stageLinks)));

        if ($allDirectLinkIds === []) {
            // No persisted checkout-origin payment link exists on this zero-allocation Sale.
            // If Sale total == 0, any active payment is still suspicious (overpayment on Rp0 Sale) -> manual review.
            // If Sale total > 0, check if all payments are cleanly post-checkout collections; if any looks
            // ambiguous (e.g. matching checkout reference & timestamp without link), flag manual review.
            if ($this->toMinor((float) $sale->total_amount) === 0) {
                return [
                    'has_suspect' => true,
                    'verified' => false,
                    'erroneous_payments' => [],
                    'retained_later_payments' => $activePayments->all(),
                    'provenance_reason' => '',
                    'blocking_reasons' => ['MISSING_CHECKOUT_PAYMENT_PROVENANCE'],
                    'blocking_messages' => [
                        "Zero-total Sale #{$saleId} has active payment(s) without persisted checkout-origin payment link (cannot verify by amount/timestamp alone).",
                    ],
                ];
            }

            // Positive-total Sale with zero allocation and no checkout-origin links:
            // Check if any payment looks like an unlinked checkout-time payment (same reference as Sale)
            $unlinkedSameRef = $activePayments->filter(
                fn (SalePayment $sp): bool => $this->isLikelyCheckoutTimeUnlinked($sp, $sale, $checkoutPostedAt)
            );
            if ($unlinkedSameRef->isNotEmpty()) {
                return [
                    'has_suspect' => true,
                    'verified' => false,
                    'erroneous_payments' => [],
                    'retained_later_payments' => $activePayments->all(),
                    'provenance_reason' => '',
                    'blocking_reasons' => ['MISSING_CHECKOUT_PAYMENT_PROVENANCE'],
                    'blocking_messages' => [
                        "Positive-total zero-allocation Sale #{$saleId} has checkout-time payment(s) without persisted checkout-origin link.",
                    ],
                ];
            }

            // All payments are clearly independent later collections on an unpaid positive-total Sale -> clean!
            return [
                'has_suspect' => false,
                'verified' => true,
                'erroneous_payments' => [],
                'retained_later_payments' => $activePayments->all(),
                'provenance_reason' => '',
                'blocking_reasons' => [],
                'blocking_messages' => [],
            ];
        }

        // Validate every supplied link exists on THIS Sale; never silently drop missing or foreign IDs.
        foreach ($allDirectLinkIds as $linkId) {
            if (! $allById->has($linkId)) {
                return [
                    'has_suspect' => true,
                    'verified' => false,
                    'erroneous_payments' => [],
                    'retained_later_payments' => $activePayments->all(),
                    'provenance_reason' => '',
                    'blocking_reasons' => ['CONTRADICTORY_PAYMENT_LINKS'],
                    'blocking_messages' => [
                        "Persisted checkout payment link #{$linkId} does not belong to Sale #{$saleId} or does not exist.",
                    ],
                ];
            }
        }

        // Check if every linked checkout-origin payment was already invalidated by this checkout's committed repair audit.
        $allLinksInvalidatedByExistingAudit = $existingAudit !== null && collect($allDirectLinkIds)->every(
            function (int $linkId) use ($allById, $existingAudit): bool {
                /** @var SalePayment $sp */
                $sp = $allById->get($linkId);
                return $sp->status === SalePayment::STATUS_INVALIDATED
                    && $sp->invalidation_source === self::INVALIDATION_SOURCE
                    && (int) $sp->invalidation_source_id === (int) $existingAudit->id;
            }
        );

        if ($allLinksInvalidatedByExistingAudit) {
            $maxAuditInvalidatedId = max($allDirectLinkIds);
            foreach ($activePayments as $remainingSp) {
                if (! $this->isUnambiguouslyIndependentLaterCollection($remainingSp, $sale, $maxAuditInvalidatedId, $checkoutPostedAt)) {
                    return [
                        'has_suspect' => true,
                        'verified' => false,
                        'erroneous_payments' => [],
                        'retained_later_payments' => $activePayments->all(),
                        'provenance_reason' => '',
                        'blocking_reasons' => ['AMBIGUOUS_LATER_PAYMENT'],
                        'blocking_messages' => [
                            "Active payment #{$remainingSp->id} on repaired Sale #{$saleId} cannot be unambiguously verified as an independent later collection.",
                        ],
                    ];
                }
            }

            // All linked erroneous payments were cleanly invalidated by our audit, and only legitimate later collections remain.
            return [
                'has_suspect' => false,
                'verified' => true,
                'erroneous_payments' => [],
                'retained_later_payments' => $activePayments->all(),
                'provenance_reason' => '',
                'blocking_reasons' => [],
                'blocking_messages' => [],
            ];
        }

        $activeDirectLinks = array_values(array_filter(
            $allDirectLinkIds,
            static fn (int $id): bool => $activeById->has($id)
        ));

        // We HAVE persisted checkout-origin payment links on this zero-allocation Sale, and every linked row must be active.
        if (count($activeDirectLinks) !== count($allDirectLinkIds)) {
            return [
                'has_suspect' => true,
                'verified' => false,
                'erroneous_payments' => [],
                'retained_later_payments' => $activePayments->all(),
                'provenance_reason' => '',
                'blocking_reasons' => ['LINKED_PAYMENT_NOT_ACTIVE'],
                'blocking_messages' => [
                    "One or more linked checkout-origin payment(s) on Sale #{$saleId} are no longer active, while other active payment(s) remain.",
                ],
            ];
        }

        // Determine the exact erroneous checkout-origin payment set:
        $erroneousSet = collect();
        $provenanceReason = '';

        if ($capturedEntries === []) {
            return [
                'has_suspect' => true,
                'verified' => false,
                'erroneous_payments' => [],
                'retained_later_payments' => $activePayments->all(),
                'provenance_reason' => '',
                'blocking_reasons' => ['MISSING_CAPTURED_CHECKOUT_PAYMENTS'],
                'blocking_messages' => [
                    "Cannot verify inherited payment entries on Sale #{$saleId} because captured checkout payment entries are missing.",
                ],
            ];
        }

        $expectedEntryCount = count($capturedEntries);

        if (count($activeDirectLinks) === $expectedEntryCount) {
            // Every captured checkout payment entry MUST be explicitly linked by persisted ID
            // (PosCheckoutSale.sale_payment_id / split_summary / response_payload / stage_mappings).
            // Never expand a single linked ID into unlinked rows by reference/timing/amount matching.
            foreach ($activeDirectLinks as $pid) {
                $erroneousSet->push($activeById->get($pid));
            }
            $provenanceReason = 'direct_checkout_sale_and_stage_links';
        } else {
            return [
                'has_suspect' => true,
                'verified' => false,
                'erroneous_payments' => [],
                'retained_later_payments' => $activePayments->all(),
                'provenance_reason' => '',
                'blocking_reasons' => ['UNLINKED_CHECKOUT_PAYMENT_ENTRIES'],
                'blocking_messages' => [
                    "Sale #{$saleId} has " . count($activeDirectLinks) . " explicitly linked checkout payment(s), but {$expectedEntryCount} captured checkout payment entries exist. Automatic repair requires explicit persisted provenance for every selected row.",
                ],
            ];
        }

        // Verify exact 1-to-1 multiset match of (payment_method_id, amount_minor_units) against captured checkout entries
        $expectedSig = array_map(static fn (array $e): string => implode('|', [
            (int) ($e['payment_method_id'] ?? 0),
            (int) ($e['amount_minor_units'] ?? 0),
        ]), $capturedEntries);
        $actualSig = $erroneousSet->map(fn (SalePayment $sp): string => implode('|', [
            (int) ($sp->payment_method_id ?? 0),
            $this->toMinor((float) $sp->amount),
        ]))->values()->all();

        sort($expectedSig);
        sort($actualSig);

        if ($expectedSig !== $actualSig) {
            return [
                'has_suspect' => true,
                'verified' => false,
                'erroneous_payments' => [],
                'retained_later_payments' => $activePayments->all(),
                'provenance_reason' => '',
                'blocking_reasons' => ['INHERITED_PAYMENT_SIGNATURE_MISMATCH'],
                'blocking_messages' => [
                    "Linked payment(s) on Sale #{$saleId} do not match the exact captured checkout payment methods and amounts.",
                ],
            ];
        }

        // Verify any remaining active payments on this Sale are unambiguously independent later collections
        $erroneousIds = $erroneousSet->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $maxErroneousId = max($erroneousIds);
        $otherActivePayments = $activePayments->reject(
            static fn (SalePayment $sp): bool => in_array((int) $sp->id, $erroneousIds, true)
        )->values();

        foreach ($otherActivePayments as $otherSp) {
            if (! $this->isUnambiguouslyIndependentLaterCollection($otherSp, $sale, $maxErroneousId, $checkoutPostedAt)) {
                return [
                    'has_suspect' => true,
                    'verified' => false,
                    'erroneous_payments' => [],
                    'retained_later_payments' => $activePayments->all(),
                    'provenance_reason' => '',
                    'blocking_reasons' => ['AMBIGUOUS_LATER_PAYMENT'],
                    'blocking_messages' => [
                        "Active payment #{$otherSp->id} on Sale #{$saleId} cannot be unambiguously distinguished as an independent later collection.",
                    ],
                ];
            }
        }

        return [
            'has_suspect' => true,
            'verified' => true,
            'erroneous_payments' => $erroneousSet->all(),
            'retained_later_payments' => $otherActivePayments->all(),
            'provenance_reason' => $provenanceReason,
            'blocking_reasons' => [],
            'blocking_messages' => [],
        ];
    }

    /**
     * Check dependency history (returns, refunds, credits, owner transfers, replacements, invalidations).
     *
     * @param  array<int, Sale>  $salesById
     * @param  array<int, int>  $saleIds
     * @param  array<int, string>  &$blockingReasons
     * @param  array<int, string>  &$blockingMessages
     */
    protected function checkDependencies(
        PosCheckout $checkout,
        ?PosTransaction $transaction,
        array $salesById,
        array $saleIds,
        ?PosSplitPaymentRepairAudit $existingAudit,
        array &$blockingReasons,
        array &$blockingMessages
    ): void {
        if ($transaction) {
            $hasPosReturns = PosReturn::query()
                ->where('pos_transaction_id', $transaction->id)
                ->exists();
            if ($hasPosReturns) {
                $blockingReasons[] = 'HAS_POS_OR_SALE_RETURNS';
                $blockingMessages[] = "POS transaction #{$transaction->id} has POS return/refund history.";
            }

            $hasReplacementAudit = PosReplacementAccountingRepairAudit::query()
                ->where('pos_transaction_id', $transaction->id)
                ->exists();
            if ($hasReplacementAudit) {
                $blockingReasons[] = 'HAS_REPLACEMENT_CHAIN';
                $blockingMessages[] = "POS transaction #{$transaction->id} has replacement accounting repair history.";
            }
        }

        if ($saleIds === []) {
            return;
        }

        if (SaleReturn::withoutGlobalScope(ArchivingScope::class)->whereIn('sale_id', $saleIds)->exists()) {
            $blockingReasons[] = 'HAS_POS_OR_SALE_RETURNS';
            $blockingMessages[] = 'One or more linked Sales have SaleReturn history (including archived returns).';
        }

        $hasTransfers = PosOwnerPaymentTransfer::query()
            ->where(function ($q) use ($saleIds) {
                $q->whereIn('source_sale_id', $saleIds)
                    ->orWhereIn('replacement_sale_id', $saleIds);
            })
            ->exists();
        if ($hasTransfers) {
            $blockingReasons[] = 'HAS_OWNER_PAYMENT_TRANSFERS';
            $blockingMessages[] = 'One or more linked Sales have owner payment transfer history.';
        }

        $allPaymentIds = [];
        foreach ($salesById as $sale) {
            foreach ($sale->salePayments as $sp) {
                $allPaymentIds[] = (int) $sp->id;

                if ($sp->status !== SalePayment::STATUS_ACTIVE) {
                    $isOwnRepair = $existingAudit !== null
                        && $sp->invalidation_source === self::INVALIDATION_SOURCE
                        && (int) $sp->invalidation_source_id === (int) $existingAudit->id;

                    if (! $isOwnRepair) {
                        $blockingReasons[] = 'HAS_INVALIDATED_OR_SPLIT_PAYMENTS';
                        $blockingMessages[] = "Sale #{$sale->id} has prior invalidated payment #{$sp->id} (source: " . ($sp->invalidation_source ?? 'unknown') . ').';
                    }
                }

                if ($sp->note !== null && str_contains((string) $sp->note, SalePayment::SPLIT_TRACE_NOTE_PREFIX)) {
                    $blockingReasons[] = 'HAS_INVALIDATED_OR_SPLIT_PAYMENTS';
                    $blockingMessages[] = "Sale #{$sale->id} has split/replacement payment history on payment #{$sp->id}.";
                }
            }
        }

        if ($allPaymentIds !== []) {
            if (SalePaymentCreditApplication::query()->whereIn('sale_payment_id', $allPaymentIds)->exists()) {
                $blockingReasons[] = 'HAS_CREDIT_APPLICATIONS';
                $blockingMessages[] = 'One or more SalePayments have credit application history.';
            }
        }
    }

    protected function isLikelyCheckoutTimeUnlinked(SalePayment $sp, Sale $sale, ?Carbon $checkoutPostedAt): bool
    {
        if ((string) ($sp->reference ?? '') === (string) ($sale->reference ?? '') && $checkoutPostedAt && $sp->created_at) {
            if (abs($checkoutPostedAt->diffInSeconds($sp->created_at)) <= 60) {
                return true;
            }
        }

        return false;
    }

    protected function isUnambiguouslyIndependentLaterCollection(
        SalePayment $sp,
        Sale $sale,
        int $maxErroneousId,
        ?Carbon $checkoutPostedAt
    ): bool {
        // Must have been created after the erroneous checkout-origin payments
        if ((int) $sp->id <= $maxErroneousId) {
            return false;
        }

        // Cannot be on a zero-total Sale (a Rp0 Sale should never receive a legitimate later collection)
        if ($this->toMinor((float) $sale->total_amount) <= 0) {
            return false;
        }

        // Check if linked to global POS payment allocation or kas bon collection (explicit independent provenance)
        $hasGlobalAlloc = DB::table('global_pos_payment_allocations')
            ->where('sale_payment_id', $sp->id)
            ->exists();
        if ($hasGlobalAlloc) {
            return true;
        }

        // Otherwise, require distinct non-checkout reference OR clearly later creation timestamp (> 60s after checkout)
        $hasDistinctReference = (string) ($sp->reference ?? '') !== ''
            && (string) ($sp->reference ?? '') !== (string) ($sale->reference ?? '');
        $isClearlyLater = $checkoutPostedAt !== null
            && $sp->created_at !== null
            && $sp->created_at->greaterThan($checkoutPostedAt->copy()->addSeconds(60));

        return $hasDistinctReference || $isClearlyLater;
    }

    /**
     * @param  Collection<int, PosCheckoutPayment>  $checkoutPayments
     * @return array<int, array{payment_method_id:int,amount_minor_units:int,reference:?string,sequence_order:int}>
     */
    protected function extractCapturedCheckoutPayments(PosCheckout $checkout, Collection $checkoutPayments): array
    {
        if ($checkoutPayments->isNotEmpty()) {
            return $checkoutPayments->map(static fn (PosCheckoutPayment $p): array => [
                'payment_method_id' => (int) $p->payment_method_id,
                'amount_minor_units' => (int) $p->amount_minor_units,
                'reference' => $p->reference,
                'sequence_order' => (int) $p->sequence_order,
            ])->values()->all();
        }

        $respPayments = is_array($checkout->response_payload['payments'] ?? null)
            ? $checkout->response_payload['payments']
            : [];

        if ($respPayments !== []) {
            $entries = [];
            foreach (array_values($respPayments) as $idx => $p) {
                $entries[] = [
                    'payment_method_id' => (int) ($p['payment_method_id'] ?? 0),
                    'amount_minor_units' => (int) ($p['amount_minor_units'] ?? 0),
                    'reference' => $p['reference'] ?? null,
                    'sequence_order' => $idx,
                ];
            }
            return $entries;
        }

        return [];
    }

    /**
     * @param  array<int, array<string, mixed>>  $salesReport
     * @return array{total_amount:float,effective_paid:float,live_due:float,payment_status:string}
     */
    protected function computeAggregateSummary(array $salesReport, string $key): array
    {
        $totalMinor = 0;
        $paidMinor = 0;
        $dueMinor = 0;

        foreach ($salesReport as $s) {
            $slice = $s[$key] ?? [];
            $totalMinor += $this->toMinor((float) ($slice['total_amount'] ?? 0));
            $paidMinor += $this->toMinor((float) ($slice[$key === 'current' ? 'effective_paid' : 'paid_amount'] ?? 0));
            $dueMinor += $this->toMinor((float) ($slice[$key === 'current' ? 'live_due' : 'due_amount'] ?? 0));
        }

        $total = round($totalMinor / 100, 2);
        $paid = round($paidMinor / 100, 2);
        $due = round($dueMinor / 100, 2);

        if ($due <= 0.0) {
            $status = PosSettlementProjectionService::PAYMENT_STATUS_PAID;
        } elseif ($paid > 0.0) {
            $status = PosSettlementProjectionService::PAYMENT_STATUS_PARTIAL;
        } else {
            $status = PosSettlementProjectionService::PAYMENT_STATUS_UNPAID;
        }

        return [
            'total_amount' => $total,
            'effective_paid' => $paid,
            'live_due' => $due,
            'payment_status' => $status,
        ];
    }

    /**
     * @param  Collection<int, PosCheckoutSale>  $checkoutSales
     * @param  array<int, array<string, mixed>>  $capturedEntries
     * @param  Collection<int, PosCheckoutPaymentAllocation>  $checkoutAllocations
     * @param  array<int, array<int, int>>  $linkedPaymentIdsBySaleId
     * @param  array<int, array<int, int>>  $stageMappedPaymentIdsBySaleId
     * @param  array<int, array<string, mixed>>  $salesReport
     * @param  array<int, array<string, mixed>>  $proposedInvalidations
     */
    protected function computeEvidenceFingerprint(
        PosCheckout $checkout,
        ?int $transactionId,
        Collection $checkoutSales,
        array $capturedEntries,
        Collection $checkoutAllocations,
        array $linkedPaymentIdsBySaleId,
        array $stageMappedPaymentIdsBySaleId,
        array $salesReport,
        array $proposedInvalidations,
        string $classification
    ): string {
        $canonicalSales = array_map(static fn (array $s): array => [
            'sale_id' => $s['sale_id'],
            'setting_id' => $s['setting_id'],
            'is_archived' => $s['is_archived'],
            'total_amount' => $s['current']['total_amount'],
            'paid_amount' => $s['current']['paid_amount'],
            'due_amount' => $s['current']['due_amount'],
            'payment_status' => $s['current']['payment_status'],
            'payments' => $s['all_payments_snapshot'] ?? [],
        ], $salesReport);

        $canonicalSplitMappings = $checkoutSales->sortBy('id')->map(fn (PosCheckoutSale $cs): array => [
            'id' => (int) $cs->id,
            'split_key' => (string) $cs->split_key,
            'source_setting_id' => (int) $cs->source_setting_id,
            'source_location_id' => (int) $cs->source_location_id,
            'sale_id' => $cs->sale_id !== null ? (int) $cs->sale_id : null,
            'sale_payment_id' => $cs->sale_payment_id !== null ? (int) $cs->sale_payment_id : null,
            'grand_total_minor' => $this->toMinor((float) $cs->grand_total),
            'paid_total_minor' => $this->toMinor((float) $cs->paid_total),
        ])->values()->all();

        $canonicalCapturedPayments = array_values(array_map(static fn (array $e): array => [
            'sequence_order' => (int) ($e['sequence_order'] ?? 0),
            'payment_method_id' => (int) ($e['payment_method_id'] ?? 0),
            'amount_minor_units' => (int) ($e['amount_minor_units'] ?? 0),
            'reference' => $e['reference'] ?? null,
        ], $capturedEntries));

        $canonicalAllocations = $checkoutAllocations->sortBy('id')->map(static fn (PosCheckoutPaymentAllocation $a): array => [
            'id' => (int) $a->id,
            'pos_checkout_payment_id' => (int) $a->pos_checkout_payment_id,
            'split_group_key' => (string) $a->split_group_key,
            'allocated_amount_minor_units' => (int) $a->allocated_amount_minor_units,
        ])->values()->all();

        ksort($linkedPaymentIdsBySaleId);
        ksort($stageMappedPaymentIdsBySaleId);
        foreach ($linkedPaymentIdsBySaleId as &$ids) {
            sort($ids);
        }
        unset($ids);
        foreach ($stageMappedPaymentIdsBySaleId as &$ids) {
            sort($ids);
        }
        unset($ids);

        $canonicalInvalidations = array_map(static fn (array $inv): array => [
            'sale_id' => $inv['sale_id'],
            'sale_payment_id' => $inv['sale_payment_id'],
            'amount' => $inv['amount'],
        ], $proposedInvalidations);
        usort($canonicalInvalidations, static fn (array $a, array $b): int => $a['sale_payment_id'] <=> $b['sale_payment_id']);

        $payload = [
            'version' => self::FINGERPRINT_VERSION,
            'pos_checkout_id' => (int) $checkout->id,
            'pos_transaction_id' => $transactionId,
            'setting_id' => (int) $checkout->setting_id,
            'posted_at' => ($checkout->finalized_at ?? $checkout->created_at)?->toISOString(),
            'checkout_grand_minor' => $this->toMinor((float) $checkout->grand_total),
            'checkout_paid_minor' => $this->toMinor((float) $checkout->paid_total),
            'checkout_change_minor' => $this->toMinor((float) $checkout->change_total),
            'classification' => $classification,
            'captured_payments' => $canonicalCapturedPayments,
            'split_mappings' => $canonicalSplitMappings,
            'payment_allocations' => $canonicalAllocations,
            'linked_payment_ids_by_sale' => $linkedPaymentIdsBySaleId,
            'stage_mapped_payment_ids_by_sale' => $stageMappedPaymentIdsBySaleId,
            'sales' => $canonicalSales,
            'proposed_invalidations' => $canonicalInvalidations,
        ];

        return hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  array<string, mixed>  &$summary
     * @param  array<int, array<string, mixed>>  &$items
     * @param  array<string, mixed>  $eval
     */
    protected function accumulateEvaluation(
        array &$summary,
        array &$items,
        array $eval,
        bool $includeClean,
        ?int $limit
    ): void {
        $summary['scanned_checkouts']++;
        $cls = (string) ($eval['classification'] ?? self::CLASSIFICATION_MANUAL_REVIEW);
        if (isset($summary['classifications'][$cls])) {
            $summary['classifications'][$cls]++;
        }

        if ($cls === self::CLASSIFICATION_VERIFIED_REPAIRABLE) {
            $summary['candidate_checkouts']++;
            $summary['verified_repairable_checkouts']++;
            $summary['verified_repairable_payments'] += count($eval['proposed_invalidations'] ?? []);
            foreach ($eval['proposed_invalidations'] ?? [] as $inv) {
                $summary['total_proposed_invalidation_amount'] += (float) ($inv['amount'] ?? 0);
            }
        } elseif ($cls === self::CLASSIFICATION_MANUAL_REVIEW) {
            $summary['candidate_checkouts']++;
            $summary['manual_review_checkouts']++;
            $summary['manual_review_suspect_payments'] += (int) ($eval['suspect_payment_count'] ?? 0);
        }

        $summary['zero_total_candidate_sales'] += (int) ($eval['zero_total_candidate_sales'] ?? 0);
        $summary['positive_total_zero_alloc_candidate_sales'] += (int) ($eval['positive_total_zero_alloc_candidate_sales'] ?? 0);

        $shouldInclude = $includeClean || $cls !== self::CLASSIFICATION_CLEAN;
        if (! $shouldInclude) {
            return;
        }

        if ($limit !== null && count($items) >= $limit) {
            $summary['truncated'] = true;
            return;
        }

        $items[] = $eval;
    }

    protected function resolveTransaction(int|string $transactionIdOrCode): ?PosTransaction
    {
        $query = PosTransaction::query();
        if (is_numeric($transactionIdOrCode)) {
            $query->whereKey((int) $transactionIdOrCode);
        } else {
            $query->where('code', trim((string) $transactionIdOrCode));
        }

        return $query->first();
    }

    protected function resolveCheckoutForTransaction(PosTransaction $transaction): ?PosCheckout
    {
        if ((int) ($transaction->completed_checkout_id ?? 0) > 0) {
            return PosCheckout::query()
                ->whereKey((int) $transaction->completed_checkout_id)
                ->where('status', PosCheckout::STATUS_POSTED)
                ->first();
        }

        return PosCheckout::query()
            ->where('pos_transaction_id', $transaction->id)
            ->where('status', PosCheckout::STATUS_POSTED)
            ->orderByDesc('id')
            ->first();
    }

    protected function loadCheckoutRelationsForEvaluation(PosCheckout $checkout): void
    {
        $checkout->load([
            'transaction',
            'setting',
            'payments',
            'paymentAllocations',
            'checkoutSales.sale' => static function ($saleQuery): void {
                $saleQuery->withoutGlobalScope(ArchivingScope::class)
                    ->with([
                        'salePayments' => static function ($spQuery): void {
                            $spQuery->orderBy('id', 'asc')->with('creditApplications');
                        },
                        'incomingOwnerPaymentTransfers',
                        'outgoingOwnerPaymentTransfers',
                    ]);
            },
        ]);
    }

    /**
     * @param  array<int, mixed>  $groups
     * @return array<string, array<string, mixed>>
     */
    protected function indexGroupsByKey(array $groups): array
    {
        $indexed = [];
        foreach ($groups as $g) {
            if (! is_array($g)) {
                continue;
            }
            $key = (string) ($g['split_key'] ?? '');
            if ($key !== '') {
                $indexed[$key] = $g;
            }
        }
        return $indexed;
    }

    /**
     * @template T
     * @param  callable(): T  $callback
     * @return T
     */
    protected function executeTransactionWithDeadlockRetry(callable $callback): mixed
    {
        if (DB::transactionLevel() > 0) {
            return DB::transaction($callback);
        }

        $attempt = 0;
        while (true) {
            try {
                return DB::transaction($callback);
            } catch (QueryException $e) {
                $attempt++;
                $code = (string) ($e->errorInfo[1] ?? '');
                $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
                $isDeadlock = $code === '1213' || $sqlState === '40001';
                if (! $isDeadlock || $attempt >= self::DEADLOCK_RETRY_ATTEMPTS) {
                    throw $e;
                }
                usleep(random_int(10000, 40000));
            }
        }
    }

    protected function hasAuditTable(): bool
    {
        if ($this->auditTableExists === null) {
            $this->auditTableExists = \Illuminate\Support\Facades\Schema::hasTable('pos_split_payment_repair_audits');
        }

        return $this->auditTableExists;
    }

    protected function toMinor(float $value): int
    {
        return (int) round($value * 100, 0, PHP_ROUND_HALF_UP);
    }
}
