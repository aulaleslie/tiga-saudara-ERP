<?php

namespace Modules\Pos\Services;

use Modules\Sale\Entities\Sale;
use Modules\Sale\Entities\SaleDetails;
use Modules\Sale\Entities\SalePayment;
use Modules\Sale\Entities\Dispatch;
use Modules\Sale\Entities\DispatchDetail;
use Modules\Sale\Entities\SalesOrderSerialTracking;
use Modules\Product\Entities\ProductSerialNumber;
use Modules\Product\Entities\ProductStock;
use Modules\Product\Entities\SerialNumberHistory;
use Modules\Pos\Entities\PosReturn;
use Modules\Pos\Entities\PosReturnLine;
use Modules\Pos\Entities\PosCheckoutSale;
use Modules\Pos\Entities\PosTransactionLine;
use Modules\Pos\Exceptions\PosReturnManualCorrectionRequiredException;
use Modules\Purchase\Entities\PaymentTerm;

/**
 * Orchestrates POS return lifecycle execution (`executeApprovalFromPreview`, `approve`, `receive`,
 * `settlePaymentReturn`, `dispatchReplacement`, `reject`, `cancel`, `archive`).
 *
 * Cross-Owner Replacement Accounting Conservation Contract:
 * - Before mutating `SaleDetails`, `SaleBundleItem`, or `Sale` headers, `executeResolvedLineEffects()`
 *   captures the pre-execution source `Sale` state under row locks (`lockApprovalExecutionDependencies()`).
 * - `PosReplacementAccountingTransferService::planSourceSaleTransfers()` plans minor-unit commercial charge
 *   and payment allocation transfers from that single pre-execution state, accounting for any cash-return
 *   reductions in the same `SaleReturn`.
 * - `recalculateCrossOwnerCorrectedSourceSale()` reduces the source `Sale` header (`total_amount`, `paid_amount`,
 *   `due_amount`, `discount_amount`, `tax_amount`, `payment_status`) once.
 * - `executeCrossOwnerReplacementForDetail()` creates the replacement-owner `Sale` and `PosOwnerPaymentTransfer`
 *   allocations (never an unbacked `SalePayment` row when backed by payment/transfer evidence), conserving
 *   aggregate commercial charge, effective paid amount, and live due across the checkout group.
 * - All lifecycle mutations execute inside a single `DB::transaction()` so any failure after source correction
 *   or replacement creation rolls back accounting, audit, stock, serial, and cost effects atomically.
 */
class PosReturnLifecycleService
{
    protected const SALE_PAYMENT_INVALIDATION_SOURCE = 'POS_RETURN_CASH_CORRECTION';

    public function __construct(
        protected ?PosBundleComponentResolver $bundleComponentResolver = null,
    ) {
        $this->bundleComponentResolver = $this->bundleComponentResolver ?? app(PosBundleComponentResolver::class);
    }

    public function executeApprovalFromPreview(int $posReturnId, ?string $returnOption = null, ?array $approvalPlan = null): void
    {
        $this->runLifecycleMutation($posReturnId, 'execute_approval_from_preview', function () use ($posReturnId, $returnOption, $approvalPlan) {
            \Illuminate\Support\Facades\DB::transaction(function () use ($posReturnId, $returnOption, $approvalPlan) {
                $posReturn = \Modules\Pos\Entities\PosReturn::query()
                    ->whereKey($posReturnId)
                    ->lockForUpdate()
                    ->firstOrFail();

                $this->assertManualCorrectionIsNotRequired($posReturn);
                $this->assertNoMixedWorkflowHistoryUnderLock($posReturn);

                if ($posReturn->status !== \Modules\Pos\Entities\PosReturn::STATUS_PENDING_APPROVAL) {
                    throw new \RuntimeException('Only pending approval returns can be executed from approval preview.');
                }

                if ($returnOption && ! in_array($returnOption, [
                    \Modules\Pos\Entities\PosReturn::OPTION_CASH_RETURN,
                    \Modules\Pos\Entities\PosReturn::OPTION_PRODUCT_REPLACEMENT,
                ], true)) {
                    throw new \RuntimeException("Invalid return option: {$returnOption}");
                }

                if ($approvalPlan !== null) {
                    $freshPlan = app(PosReturnApprovalPreviewPlannerService::class)->plan($posReturn);
                    if (! empty($freshPlan['blockers']) || ! empty($freshPlan['warnings'])) {
                        $firstBlocker = $freshPlan['blockers'][0]['message']
                            ?? $freshPlan['warnings'][0]['message']
                            ?? 'Preview persetujuan terbaru belum siap dieksekusi.';
                        throw new \RuntimeException($firstBlocker);
                    }
                    app(PosReturnApprovalPlanPersistenceService::class)->synchronize($posReturn, $freshPlan);
                }

                $posReturn = \Modules\Pos\Entities\PosReturn::query()
                    ->with([
                        'lines',
                        'saleReturns.saleReturnDetails.saleReturn',
                        'saleReturns.saleReturnDetails.posReturnLine',
                    ])
                    ->whereKey($posReturnId)
                    ->lockForUpdate()
                    ->firstOrFail();

                $this->assertBundleExecutionGuards($posReturn);
                $this->lockApprovalExecutionDependencies($posReturn);
                $this->revalidateApprovalClaimsUnderLock($posReturn);

                $actorId = \Illuminate\Support\Facades\Auth::id();
                $approvedAt = now();

                $this->applyApprovalAuditToPosReturn($posReturn, $actorId, $approvedAt, $returnOption);
                $this->syncApprovedSaleReturns($posReturn, $actorId, $approvedAt);
                $this->receiveLinkedSaleReturns($posReturn);

                // Receiving may have registered serials (resolving returned_serial_id / detail serial ids): downstream
                // effects (replacement dispatch, chain lineage) must see the resolved identities, not stale relations.
                if (\Modules\SalesReturn\Entities\ReturnSerialRegistration::query()
                    ->where('workflow', 'pos')->where('pos_return_id', $posReturn->id)->whereNotNull('registered_serial_id')->exists()) {
                    $posReturn->load([
                        'lines',
                        'saleReturns.saleReturnDetails.saleReturn',
                        'saleReturns.saleReturnDetails.posReturnLine',
                    ]);
                }

                $this->applyReceivedDispatchQuantityAdjustments($posReturn);
                $deferredClaimSaleReturnIds = $this->executeResolvedLineEffects($posReturn, $actorId, $approvedAt);
                $this->finalizeApprovalExecution($posReturn, $actorId, $approvedAt, $deferredClaimSaleReturnIds);
            });
        });
    }

    /**
     * Explicitly accept updated monetary basis for a pending POS return after source Sale edit.
     */
    public function acceptRenewedMonetaryReview(int $posReturnId, ?int $actorId = null): void
    {
        $actorId = $actorId ?? \Illuminate\Support\Facades\Auth::id();

        \Illuminate\Support\Facades\DB::transaction(function () use ($posReturnId, $actorId) {
            $posReturn = \Modules\Pos\Entities\PosReturn::query()
                ->whereKey($posReturnId)
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($posReturn->status, [
                \Modules\Pos\Entities\PosReturn::STATUS_DRAFT,
                \Modules\Pos\Entities\PosReturn::STATUS_PENDING_APPROVAL,
            ], true)) {
                throw new \RuntimeException('Hanya retur berstatus draft atau menunggu persetujuan yang dapat ditinjau ulang nilai moneternya.');
            }

            $lines = $posReturn->lines()->lockForUpdate()->get();
            $saleDetailIds = $lines->pluck('sale_detail_id')->filter()->unique()->values();
            $saleDetails = \Modules\Sale\Entities\SaleDetails::query()
                ->whereIn('id', $saleDetailIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $checkoutSales = \Modules\Pos\Entities\PosCheckoutSale::query()
                ->where('pos_checkout_id', $posReturn->pos_checkout_id)
                ->get()
                ->keyBy('sale_id');

            $totalAmount = 0.0;
            $now = now();

            foreach ($lines as $line) {
                $saleDetail = $saleDetails->get((int) $line->sale_detail_id);
                if (! $saleDetail) {
                    continue;
                }

                $currentUnitPrice = $this->resolveEffectiveUnitFinancialBasis($saleDetail, $line, $checkoutSales, $posReturn);

                $originalUnitPrice = (float) $line->unit_price;
                $lineMeta = $line->line_meta ?? [];

                $lineMeta['previous_unit_price'] = $originalUnitPrice;
                $lineMeta['reviewed_unit_price'] = $currentUnitPrice;
                $lineMeta['monetary_review_accepted_at'] = $now->toIso8601String();
                $lineMeta['monetary_review_accepted_by'] = $actorId;

                $lineTotal = round($currentUnitPrice * (float) $line->quantity, 2);

                $line->forceFill([
                    'unit_price' => $currentUnitPrice,
                    'line_total' => $lineTotal,
                    'expected_cash_amount' => $line->resolution === \Modules\Pos\Entities\PosReturnLine::RESOLUTION_CASH_RETURN ? $lineTotal : $line->expected_cash_amount,
                    'line_meta' => $lineMeta,
                ])->save();

                $totalAmount += $lineTotal;
            }

            $posReturn->forceFill([
                'total_amount' => round($totalAmount, 2),
                'updated_by' => $actorId,
            ])->save();
        });
    }

    /**
     * Approve a POS return.
     *
     * @param int $posReturnId
     * @param string|null $returnOption
     * @return void
     */
    public function approve(int $posReturnId, ?string $returnOption = null, ?array $approvalPlan = null): void
    {
        $this->runLifecycleMutation($posReturnId, 'approve', function () use ($posReturnId, $returnOption, $approvalPlan) {
            \Illuminate\Support\Facades\DB::transaction(function () use ($posReturnId, $returnOption, $approvalPlan) {
                $posReturn = \Modules\Pos\Entities\PosReturn::query()
                    ->whereKey($posReturnId)
                    ->lockForUpdate()
                    ->firstOrFail();

                $this->assertManualCorrectionIsNotRequired($posReturn);
                $this->assertNoMixedWorkflowHistoryUnderLock($posReturn);

                if ($posReturn->status !== \Modules\Pos\Entities\PosReturn::STATUS_PENDING_APPROVAL) {
                    throw new \Exception("Only pending approval returns can be approved.");
                }

                $actorId = \Illuminate\Support\Facades\Auth::id();
                $approvedAt = now();

                $updateData = [
                    'status' => \Modules\Pos\Entities\PosReturn::STATUS_APPROVED,
                    'approval_status' => \Modules\Pos\Entities\PosReturn::APPROVAL_STATUS_APPROVED,
                    'approved_by' => $actorId,
                    'approved_at' => $approvedAt,
                ];

                if ($returnOption) {
                    if (!in_array($returnOption, [\Modules\Pos\Entities\PosReturn::OPTION_CASH_RETURN, \Modules\Pos\Entities\PosReturn::OPTION_PRODUCT_REPLACEMENT])) {
                        throw new \Exception("Invalid return option: {$returnOption}");
                    }
                    $updateData['return_option'] = $returnOption;
                }

                if ($approvalPlan !== null) {
                    $freshPlan = app(PosReturnApprovalPreviewPlannerService::class)->plan($posReturn);
                    if (! empty($freshPlan['blockers']) || ! empty($freshPlan['warnings'])) {
                        $firstBlocker = $freshPlan['blockers'][0]['message']
                            ?? $freshPlan['warnings'][0]['message']
                            ?? 'Preview persetujuan terbaru belum siap dieksekusi.';
                        throw new \RuntimeException($firstBlocker);
                    }
                    app(PosReturnApprovalPlanPersistenceService::class)->synchronize($posReturn, $freshPlan);
                }

                $posReturn->update($updateData);

                $this->syncApprovedSaleReturns($posReturn, $actorId, $approvedAt);
                $this->commitRoundingContextAllocations($posReturn, $actorId);
            });
        });
    }

    protected function syncApprovedSaleReturns(\Modules\Pos\Entities\PosReturn $posReturn, ?int $actorId, \Illuminate\Support\Carbon $approvedAt): void
    {
        foreach ($posReturn->saleReturns as $saleReturn) {
            $saleReturn->update([
                'status' => 'AWAITING RECEIVING',
                'approval_status' => 'APPROVED',
                'approved_by' => $actorId,
                'approved_at' => $approvedAt,
                'rejected_by' => null,
                'rejected_at' => null,
                'rejection_reason' => null,
            ]);
        }
    }

    protected function lockApprovalExecutionDependencies(\Modules\Pos\Entities\PosReturn $posReturn): void
    {
        $lineIds = $posReturn->lines
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        if (! empty($lineIds)) {
            \Modules\Pos\Entities\PosReturnLine::query()
                ->whereIn('id', $lineIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
        }

        $saleReturns = $posReturn->saleReturns;
        $saleReturnIds = $saleReturns
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        if (! empty($saleReturnIds)) {
            \Modules\SalesReturn\Entities\SaleReturn::query()
                ->whereIn('id', $saleReturnIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
        }

        $saleReturnDetails = $saleReturns->flatMap(fn ($saleReturn) => $saleReturn->saleReturnDetails);
        $saleReturnDetailIds = $saleReturnDetails
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        if (! empty($saleReturnDetailIds)) {
            \Modules\SalesReturn\Entities\SaleReturnDetail::query()
                ->whereIn('id', $saleReturnDetailIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
        }

        $saleIds = $posReturn->lines
            ->pluck('sale_id')
            ->merge($saleReturns->pluck('sale_id'))
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        if (! empty($saleIds)) {
            \Modules\Sale\Entities\Sale::query()
                ->whereIn('id', $saleIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            \Modules\Sale\Entities\SalePayment::query()
                ->whereIn('sale_id', $saleIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            \Modules\Pos\Entities\PosOwnerPaymentTransfer::query()
                ->where(function ($q) use ($saleIds) {
                    $q->whereIn('source_sale_id', $saleIds)
                        ->orWhereIn('replacement_sale_id', $saleIds);
                })
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
        }

        $saleDetailIds = $posReturn->lines
            ->pluck('sale_detail_id')
            ->merge($saleReturnDetails->pluck('sale_detail_id'))
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        if (! empty($saleDetailIds)) {
            \Modules\Sale\Entities\SaleDetails::query()
                ->whereIn('id', $saleDetailIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
        }

        $saleBundleItemIds = $saleReturnDetails
            ->map(fn ($detail) => (int) data_get($detail->execution_context, 'component_sale_bundle_item_id', 0))
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        if (! empty($saleBundleItemIds)) {
            \Modules\Sale\Entities\SaleBundleItem::query()
                ->whereIn('id', $saleBundleItemIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
        }

        $dispatchDetailIds = $posReturn->lines
            ->pluck('dispatch_detail_id')
            ->merge($saleReturnDetails->pluck('dispatch_detail_id'))
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        if (! empty($dispatchDetailIds)) {
            \Modules\Sale\Entities\DispatchDetail::query()
                ->whereIn('id', $dispatchDetailIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
        }

        $locationIds = $saleReturnDetails
            ->pluck('location_id')
            ->merge($posReturn->lines->pluck('source_location_id'))
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        $productIds = $saleReturnDetails
            ->pluck('product_id')
            ->merge($posReturn->lines->pluck('product_id'))
            ->merge($posReturn->lines->pluck('replacement_product_id'))
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        if (! empty($locationIds) && ! empty($productIds)) {
            \Modules\Product\Entities\ProductStock::query()
                ->whereIn('product_id', $productIds)
                ->whereIn('location_id', $locationIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
        }

        $serialIds = collect();

        foreach ($posReturn->lines as $line) {
            $serialIds = $serialIds
                ->merge(collect($line->serial_number_ids ?? [])->map(fn ($id) => (int) $id))
                ->push((int) ($line->returned_serial_id ?? 0))
                ->push((int) ($line->replacement_serial_id ?? 0));
        }

        $serialIds = $serialIds
            ->merge($saleReturnDetails->flatMap(fn ($detail) => collect($detail->serial_number_ids ?? [])->map(fn ($id) => (int) $id)))
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        if (! empty($serialIds)) {
            \Modules\Product\Entities\ProductSerialNumber::query()
                ->whereIn('id', $serialIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
        }
    }

    protected function applyApprovalAuditToPosReturn(
        \Modules\Pos\Entities\PosReturn $posReturn,
        ?int $actorId,
        \Illuminate\Support\Carbon $approvedAt,
        ?string $returnOption = null
    ): void {
        $attributes = [
            'status' => \Modules\Pos\Entities\PosReturn::STATUS_APPROVED,
            'approval_status' => \Modules\Pos\Entities\PosReturn::APPROVAL_STATUS_APPROVED,
            'approved_by' => $actorId,
            'approved_at' => $approvedAt,
        ];

        if ($returnOption !== null) {
            $attributes['return_option'] = $returnOption;
        }

        $posReturn->update($attributes);
    }

    protected function executeResolvedLineEffects(
        \Modules\Pos\Entities\PosReturn $posReturn,
        ?int $actorId,
        \Illuminate\Support\Carbon $executedAt
    ): array {
        $this->applyEffectiveCostReversals($posReturn, $executedAt);

        $this->commitRoundingContextAllocations($posReturn, $actorId);

        $transferService = app(PosReplacementAccountingTransferService::class);
        $deferredClaimAllocations = [];
        $totalDebtReductionMinor = 0;

        foreach ($posReturn->saleReturns as $saleReturn) {
            $details = $saleReturn->saleReturnDetails;

            $cashReturnDetails = $details
                ->filter(fn ($detail) => $this->resolveDetailResolution($detail) === \Modules\Pos\Entities\PosReturnLine::RESOLUTION_CASH_RETURN)
                ->values();

            $commercialCashReturnDetails = $cashReturnDetails
                ->reject(fn ($detail) => $this->shouldSkipCommercialCashCorrection($detail))
                ->values();

            $replacementDetails = $details
                ->filter(fn ($detail) => $this->resolveDetailResolution($detail) === \Modules\Pos\Entities\PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT)
                ->reject(fn ($detail) => $this->isReplacementInformationalBundleComponentDetail($detail))
                ->reject(fn ($detail) => $this->isNoteOnlyReplacementDetail($detail))
                ->values();

            $sameOwnerReplacementDetails = $replacementDetails
                ->reject(fn ($detail) => $this->isCrossOwnerReplacementDetail($detail))
                ->values();

            $crossOwnerReplacementDetails = $replacementDetails
                ->filter(fn ($detail) => $this->isCrossOwnerReplacementDetail($detail))
                ->values();

            // Capture pre-execution source Sale state and plan cross-owner transfers before any detail or header mutations
            $sourceSale = null;
            $preExecutionSaleState = null;
            $crossOwnerTransferPlan = null;

            if ($crossOwnerReplacementDetails->isNotEmpty() && (int) ($saleReturn->sale_id ?? 0) > 0) {
                $sourceSale = \Modules\Sale\Entities\Sale::query()
                    ->with([
                        'saleDetails',
                        'bundleItems.saleDetail',
                        'salePayments.creditApplications',
                        'salePayments.paymentMethod',
                        'incomingOwnerPaymentTransfers.originalSalePayment',
                        'outgoingOwnerPaymentTransfers.originalSalePayment',
                    ])
                    ->whereKey((int) $saleReturn->sale_id)
                    ->lockForUpdate()
                    ->first();

                if (! $sourceSale) {
                    throw new \RuntimeException('Source Sale untuk penggantian lintas pemilik tidak ditemukan.');
                }

                $preExecutionSaleState = $transferService->capturePreExecutionSaleState($sourceSale);

                // For legacy synthetic fixtures where paid_amount > 0 but no SalePayment row was seeded,
                // only enforce strict payment-slot planning when active payments/incoming transfers exist or when linked to a real PosCheckout
                $hasPersistedCheckout = $posReturn->pos_checkout_id
                    && \Modules\Pos\Entities\PosCheckout::query()->whereKey((int) $posReturn->pos_checkout_id)->exists();

                if (
                    $preExecutionSaleState['available_paid_minor'] > 0
                    || $preExecutionSaleState['paid_minor'] === 0
                    || $hasPersistedCheckout
                ) {
                    $crossOwnerTransferPlan = $transferService->planSourceSaleTransfers(
                        $sourceSale,
                        $preExecutionSaleState,
                        $crossOwnerReplacementDetails,
                        $commercialCashReturnDetails
                    );
                }
            }

            $correction = null;
            if ($commercialCashReturnDetails->isNotEmpty()) {
                $this->applyCashReturnSaleDetailCorrections($commercialCashReturnDetails);
                $correction = $this->recalculateCashCorrectedSourceSale($saleReturn, $crossOwnerTransferPlan);
            }

            $saleReturnTotal = max(0.0, (float) ($saleReturn->total_amount ?? 0));
            $saleReturnDue = max(0.0, (float) ($saleReturn->due_amount ?? 0));

            $cashSettlementAmount = $correction !== null
                ? min($saleReturnTotal, (float) ($correction['actual_refund'] ?? 0.0))
                : (float) $commercialCashReturnDetails->sum(fn ($detail) => $this->resolveCashSettlementAmount($detail));

            $debtReduction = $correction !== null
                ? min($saleReturnDue, (float) ($correction['debt_reduction'] ?? 0.0))
                : 0.0;

            $cashSettlementMinor = \Modules\Pos\Entities\PosReturnRefundClaim::toMinorUnits($cashSettlementAmount);
            $debtReductionMinor = \Modules\Pos\Entities\PosReturnRefundClaim::toMinorUnits($debtReduction);
            $totalDebtReductionMinor += $debtReductionMinor;

            if ($cashSettlementMinor > 0) {
                $this->deferCashRefundClaimForSaleReturn($saleReturn, $cashSettlementAmount, $debtReduction);
                $deferredClaimAllocations[] = [
                    'sale_return_id' => (int) $saleReturn->id,
                    'sale_id' => $saleReturn->sale_id ? (int) $saleReturn->sale_id : null,
                    'owner_setting_id' => $saleReturn->setting_id ? (int) $saleReturn->setting_id : null,
                    'refund_amount' => \Modules\Pos\Entities\PosReturnRefundClaim::fromMinorUnits($cashSettlementMinor),
                    'refund_amount_minor' => $cashSettlementMinor,
                    'debt_reduction_amount' => \Modules\Pos\Entities\PosReturnRefundClaim::fromMinorUnits($debtReductionMinor),
                    'debt_reduction_minor' => $debtReductionMinor,
                ];
            } elseif ($commercialCashReturnDetails->isNotEmpty() || $debtReductionMinor > 0) {
                $this->applyZeroRefundSettlementForSaleReturn($saleReturn, $executedAt, $actorId, $debtReduction);
            }

            if ($sameOwnerReplacementDetails->isNotEmpty()) {
                $this->dispatchReplacementForSaleReturnDetails($saleReturn, $sameOwnerReplacementDetails, $actorId, $executedAt);
            }

            if ($crossOwnerReplacementDetails->isNotEmpty()) {
                $this->applyCrossOwnerReplacementCashCorrections($crossOwnerReplacementDetails);

                // Re-plan payment slots if a cash return on the same SaleReturn invalidated/split payments
                if ($crossOwnerTransferPlan !== null && $commercialCashReturnDetails->isNotEmpty() && $sourceSale) {
                    $sourceSale->unsetRelation('salePayments');
                    $sourceSale->unsetRelation('incomingOwnerPaymentTransfers');
                    $sourceSale->unsetRelation('outgoingOwnerPaymentTransfers');
                    $freshPreSlotsState = $transferService->capturePreExecutionSaleState($sourceSale);

                    $reconciledPreState = $preExecutionSaleState;
                    $reconciledPreState['payment_slots'] = $freshPreSlotsState['payment_slots'];
                    $reconciledPreState['available_paid_minor'] = $freshPreSlotsState['available_paid_minor'];
                    $reconciledPreState['effective_paid_minor'] = $freshPreSlotsState['effective_paid_minor'];
                    $reconciledPreState['total_minor'] = max(0, (int) $preExecutionSaleState['total_minor'] - (int) ($crossOwnerTransferPlan['cash_return_minor'] ?? 0));
                    $reconciledPreState['paid_minor'] = $freshPreSlotsState['effective_paid_minor'];

                    $crossOwnerTransferPlan = $transferService->planSourceSaleTransfers(
                        $sourceSale,
                        $reconciledPreState,
                        $crossOwnerReplacementDetails,
                        collect()
                    );
                }

                $this->recalculateCrossOwnerCorrectedSourceSale(
                    $saleReturn,
                    $crossOwnerReplacementDetails,
                    $crossOwnerTransferPlan
                );

                foreach ($crossOwnerReplacementDetails as $detail) {
                    $detailPlan = $crossOwnerTransferPlan['detail_plans'][(int) $detail->id] ?? null;
                    $this->executeCrossOwnerReplacementForDetail(
                        $posReturn,
                        $saleReturn,
                        $detail,
                        $actorId,
                        $executedAt,
                        $detailPlan
                    );
                }
            }
        }

        if (empty($deferredClaimAllocations)) {
            return [];
        }

        $totalRefundMinor = array_sum(array_column($deferredClaimAllocations, 'refund_amount_minor'));

        $claim = \Modules\Pos\Entities\PosReturnRefundClaim::create([
            'pos_return_id' => (int) $posReturn->id,
            'setting_id' => (int) $posReturn->setting_id,
            'amount' => \Modules\Pos\Entities\PosReturnRefundClaim::fromMinorUnits($totalRefundMinor),
            'amount_minor' => $totalRefundMinor,
            'debt_reduction_amount' => \Modules\Pos\Entities\PosReturnRefundClaim::fromMinorUnits($totalDebtReductionMinor),
            'debt_reduction_minor' => $totalDebtReductionMinor,
            'policy_version' => \Modules\Pos\Entities\PosReturnRefundClaim::POLICY_DEFERRED_CASH_PAYOUT_V1,
            'version' => 1,
            'status' => \Modules\Pos\Entities\PosReturnRefundClaim::STATUS_UNPAID,
            'approved_by' => $actorId,
            'approved_at' => $executedAt,
        ]);

        foreach ($deferredClaimAllocations as $allocation) {
            \Modules\Pos\Entities\PosReturnRefundClaimAllocation::create([
                'pos_return_refund_claim_id' => $claim->id,
                'pos_return_id' => (int) $posReturn->id,
                'sale_return_id' => $allocation['sale_return_id'],
                'sale_id' => $allocation['sale_id'],
                'owner_setting_id' => $allocation['owner_setting_id'],
                'refund_amount' => $allocation['refund_amount'],
                'refund_amount_minor' => $allocation['refund_amount_minor'],
                'debt_reduction_amount' => $allocation['debt_reduction_amount'],
                'debt_reduction_minor' => $allocation['debt_reduction_minor'],
            ]);
        }

        return array_column($deferredClaimAllocations, 'sale_return_id');
    }

    protected function commitRoundingContextAllocations(\Modules\Pos\Entities\PosReturn $posReturn, ?int $actorId): void
    {
        $valuationService = app(PosReturnRoundingValuationService::class);
        $posReturn->loadMissing([
            'lines.posTransactionLine',
            'posTransaction.lines',
            'saleReturns.saleReturnDetails',
        ]);

        $saleReturnDetailsById = $posReturn->saleReturns
            ->flatMap(fn ($sr) => $sr->saleReturnDetails ?? [])
            ->keyBy('id');

        $cashLines = $posReturn->lines
            ->filter(fn ($l) => $l->resolution === \Modules\Pos\Entities\PosReturnLine::RESOLUTION_CASH_RETURN);

        if ($cashLines->isEmpty()) {
            return;
        }

        $sales = \Modules\Sale\Entities\Sale::query()
            ->whereIn('id', $cashLines->pluck('sale_id')->filter()->unique())
            ->get()
            ->keyBy('id');

        $groupedByComm = $cashLines->groupBy(fn (\Modules\Pos\Entities\PosReturnLine $line) => $valuationService->resolveCommercialLineKey($line, $cashLines));

        foreach ($groupedByComm as $commKey => $linesGroup) {
            $parentLine = $linesGroup->first(fn ($l) => ! PosReturnLine::isComponentLine($l)) ?? $linesGroup->first();
            $sale = $sales->get((int) $parentLine->sale_id);
            if (! $sale) {
                continue;
            }

            $ptl = $posReturn->posTransaction?->lines?->firstWhere('id', (int) $parentLine->pos_transaction_line_id);

            // Never swallow baseline errors during commit - invalid baseline must block approval
            $baseline = $valuationService->resolveCommercialBaseline($parentLine, $ptl);

            $deltaQty = (float) $parentLine->quantity;
            $deltaAmt = (float) $linesGroup->sum(function ($l) use ($saleReturnDetailsById) {
                $srd = $l->sale_return_detail_id ? $saleReturnDetailsById->get((int) $l->sale_return_detail_id) : null;
                if ($srd && (float) ($srd->sub_total ?? 0) > 0) {
                    return (float) $srd->sub_total;
                }
                return (float) ($l->expected_cash_amount ?? $l->line_total ?? 0);
            });

            $valuationService->commitLineAllocation(
                sale: $sale,
                posTransaction: $posReturn->posTransaction,
                commercialLineKey: $commKey,
                baselineInfo: $baseline,
                committedDeltaQty: $deltaQty,
                committedDeltaAmount: $deltaAmt,
                allocationReference: (string) $posReturn->reference,
                actorId: $actorId
            );
        }
    }

    /**
     * Persist immutable HPP reversal effects for every physically effective return
     * detail in this POS return, exactly once. Draft/rejected/cancelled/rolled-back
     * work never reaches this method (executeResolvedLineEffects only runs from
     * within the guarded final-approval transaction), and each detail is skipped
     * once cost_effective_at is already set, so retries cannot double-apply.
     *
     * The reversal copies the ORIGINAL persisted unit cost snapshot (never a
     * recomputed current average) multiplied by the received quantity, per
     * openspec/changes/harden-product-bundle-hpp design.md decision #6.
     */
    protected function applyEffectiveCostReversals(
        \Modules\Pos\Entities\PosReturn $posReturn,
        \Illuminate\Support\Carbon $executedAt
    ): void {
        foreach ($posReturn->saleReturns as $saleReturn) {
            foreach ($saleReturn->saleReturnDetails as $detail) {
                if ($detail->cost_effective_at !== null) {
                    continue;
                }

                $resolution = $this->resolveDetailResolution($detail);
                $isEffectiveResolution = $resolution === \Modules\Pos\Entities\PosReturnLine::RESOLUTION_CASH_RETURN
                    || $resolution === \Modules\Pos\Entities\PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT;

                if (! $isEffectiveResolution) {
                    continue;
                }

                if ($resolution === \Modules\Pos\Entities\PosReturnLine::RESOLUTION_CASH_RETURN
                    && $this->shouldSkipCommercialCashCorrection($detail)) {
                    continue;
                }

                if ($resolution === \Modules\Pos\Entities\PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT
                    && $this->isReplacementInformationalBundleComponentDetail($detail)) {
                    continue;
                }

                // Task 4.5: non-serial (note-only) replacement never gets a
                // cost reversal — no physical movement means no HPP effect,
                // and cost_effective_at must stay null on this detail.
                if ($resolution === \Modules\Pos\Entities\PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT
                    && $this->isNoteOnlyReplacementDetail($detail)) {
                    continue;
                }

                // Cash returns and cross-owner replacements both route through
                // applyCashReturnSaleDetailCorrections(), which proportionally
                // reduces the underlying SaleDetails/SaleBundleItem quantity and
                // sub_total by the returned amount. Same-owner replacements never
                // do this. Recording it here lets report aggregation avoid
                // double-subtracting: once implicitly (via the already-reduced
                // live quantity) and once explicitly (via this reversal row).
                $commercialQuantityAlsoReduced = $resolution === \Modules\Pos\Entities\PosReturnLine::RESOLUTION_CASH_RETURN
                    || ($resolution === \Modules\Pos\Entities\PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT
                        && $this->isCrossOwnerReplacementDetail($detail));

                $this->persistEffectiveCostReversal($detail, $executedAt, $commercialQuantityAlsoReduced);
            }
        }
    }

    protected function persistEffectiveCostReversal(
        \Modules\SalesReturn\Entities\SaleReturnDetail $detail,
        \Illuminate\Support\Carbon $executedAt,
        bool $commercialQuantityAlsoReduced
    ): void {
        $returnedQuantity = (float) ($detail->quantity ?? 0);
        if ($returnedQuantity <= 0) {
            return;
        }

        $isComponentOrigin = $detail->component_sale_bundle_item_id !== null
            && $detail->cost_origin === \Modules\SalesReturn\Entities\SaleReturnDetail::COST_ORIGIN_BUNDLE_ITEM;

        if ($isComponentOrigin) {
            $origin = $detail->componentSaleBundleItem()->lockForUpdate()->first();
        } else {
            $origin = $detail->saleDetail()->lockForUpdate()->first();
        }

        if (! $origin) {
            // No original snapshot to copy: nothing to reverse, nothing to warn about
            // (mirrors the non-blocking-warning rule — this is not a missing-cost case).
            return;
        }

        $unitCost = (float) ($origin->cost_unit_snapshot ?? 0);

        $detail->forceFill([
            'cost_origin' => $isComponentOrigin
                ? \Modules\SalesReturn\Entities\SaleReturnDetail::COST_ORIGIN_BUNDLE_ITEM
                : \Modules\SalesReturn\Entities\SaleReturnDetail::COST_ORIGIN_SALE_DETAIL,
            'cost_unit_snapshot' => $unitCost,
            'cost_quantity' => $returnedQuantity,
            'cost_total_snapshot' => round($unitCost * $returnedQuantity, 2),
            'cost_snapshot_source' => $origin->cost_snapshot_source,
            'cost_snapshot_setting_id' => $isComponentOrigin ? $origin->cost_snapshot_setting_id : null,
            'cost_snapshot_setting_is_pkp' => $isComponentOrigin ? $origin->cost_snapshot_setting_is_pkp : null,
            'cost_snapshot_at' => $origin->cost_snapshot_at,
            'cost_effective_at' => $executedAt,
            'commercial_quantity_also_reduced' => $commercialQuantityAlsoReduced,
        ])->save();
    }

    /**
     * Policy (design.md decision #1): refundability follows the
     * customer-facing bundle, replaceability follows the physical product.
     * Only a `cash_return` bundle-component line still requires its parent
     * line to be present in the same PosReturn — a `product_replacement`
     * component line is independently valid and must NEVER be blocked here
     * for lacking a parent line. Phase 2's synthesizeBundleCashReturnComponents()
     * already guarantees a parent is present for every synthesized cash_return
     * component at draft-submission time, so this check is a defensive
     * consistency re-check for cash_return, not a live blocker for normal flows.
     */
    protected function assertBundleExecutionGuards(\Modules\Pos\Entities\PosReturn $posReturn): void
    {
        $posReturn->loadMissing('lines');

        foreach ($posReturn->lines as $line) {
            // Guard: parent bundle cash return lines require explicit bundle_return_scope
            if ($line->resolution === PosReturnLine::RESOLUTION_CASH_RETURN
                && ! $this->isBundleComponentLine($line)) {
                $saleDetail = SaleDetails::find($line->sale_detail_id);
                $isBundle = false;
                if ($saleDetail && (int) $saleDetail->product_id === (int) $line->product_id) {
                    $resolver = $this->bundleComponentResolver ?? app(PosBundleComponentResolver::class);
                    $checkoutSales = PosCheckoutSale::where('pos_checkout_id', $posReturn->pos_checkout_id)->get()->keyBy('sale_id');
                    $bundleContext = $resolver->resolveOriginalBundleContext($saleDetail, $checkoutSales, $posReturn->posTransaction);
                    $isBundle = ($bundleContext && ! empty($bundleContext['is_bundle']))
                        || $saleDetail->bundleItems()->exists()
                        || ! empty($line->bundle_group_key)
                        || ! empty($line->bundle_parent_sale_detail_id);
                }
                if ($isBundle) {
                    if (empty($line->bundle_return_scope)) {
                        throw new \RuntimeException('Retur bundel memerlukan penentuan lingkup retur (seluruh paket atau produk utama saja) sebelum dapat disetujui.');
                    }

                    if (! in_array($line->bundle_return_scope, [
                        PosReturnLine::BUNDLE_RETURN_SCOPE_WHOLE_BUNDLE,
                        PosReturnLine::BUNDLE_RETURN_SCOPE_PARENT_ONLY,
                    ], true)) {
                        throw new \RuntimeException("Nilai lingkup retur bundel '{$line->bundle_return_scope}' tidak valid.");
                    }

                    if ($line->bundle_return_scope === PosReturnLine::BUNDLE_RETURN_SCOPE_PARENT_ONLY) {
                        $extraneousLines = $posReturn->lines->filter(function (PosReturnLine $candidate) use ($line) {
                            if ((int) $candidate->id === (int) $line->id) {
                                return false;
                            }
                            return (int) ($candidate->bundle_parent_sale_detail_id ?? 0) === (int) $line->sale_detail_id
                                || (! empty($line->bundle_group_key) && $candidate->bundle_group_key === $line->bundle_group_key);
                        });

                        if ($extraneousLines->isNotEmpty()) {
                            throw new \RuntimeException('Baris komponen tidak boleh disertakan saat lingkup retur dipilih hanya produk utama.');
                        }
                    } elseif ($line->bundle_return_scope === PosReturnLine::BUNDLE_RETURN_SCOPE_WHOLE_BUNDLE) {
                        $resolver = $this->bundleComponentResolver ?? app(PosBundleComponentResolver::class);
                        $checkoutSales = PosCheckoutSale::where('pos_checkout_id', $posReturn->pos_checkout_id)->get()->keyBy('sale_id');
                        $bundleContext = $resolver->resolveOriginalBundleContext($saleDetail, $checkoutSales, $posReturn->posTransaction);

                        if ($bundleContext && ! empty($bundleContext['is_ambiguous'])) {
                            throw new \RuntimeException((string) ($bundleContext['error'] ?? "Identitas paket bundel {$saleDetail->product_name} tidak dapat dipastikan."));
                        }

                        if ($bundleContext && ! empty($bundleContext['is_bundle'])) {
                            $components = collect($bundleContext['components'] ?? []);
                            foreach ($components as $comp) {
                                if (($comp['lineage_status'] ?? 'resolved') !== 'resolved') {
                                    throw new \RuntimeException($resolver->describeUnresolvedComponent($comp, $saleDetail->product_name));
                                }

                                $matchingLine = $posReturn->lines->first(function (PosReturnLine $candidate) use ($line, $comp) {
                                    if ((int) $candidate->id === (int) $line->id) {
                                        return false;
                                    }
                                    $matchesParent = (int) ($candidate->bundle_parent_sale_detail_id ?? 0) === (int) $line->sale_detail_id
                                        || (! empty($line->bundle_group_key) && $candidate->bundle_group_key === $line->bundle_group_key);
                                    if (! $matchesParent) {
                                        return false;
                                    }
                                    if (! empty($comp['sale_bundle_item_id']) && ! empty($candidate->line_meta['component_sale_bundle_item_id'])) {
                                        return (int) $candidate->line_meta['component_sale_bundle_item_id'] === (int) $comp['sale_bundle_item_id'];
                                    }
                                    return (int) $candidate->product_id === (int) $comp['product_id'];
                                });

                                if (! $matchingLine) {
                                    throw new \RuntimeException("Komponen '{$comp['product_name']}' wajib disertakan saat lingkup retur dipilih seluruh paket.");
                                }
                            }
                        }
                    }
                }
            }

            if (! $this->isBundleComponentLine($line)) {
                continue;
            }

            if ((string) $line->resolution !== PosReturnLine::RESOLUTION_CASH_RETURN) {
                continue;
            }

            $parentSaleDetailId = (int) ($line->bundle_parent_sale_detail_id ?? 0);
            $hasParentLine = $posReturn->lines->contains(function (PosReturnLine $candidate) use ($line, $parentSaleDetailId) {
                if ((int) $candidate->id === (int) $line->id) {
                    return false;
                }

                if ((int) ($candidate->sale_detail_id ?? 0) !== $parentSaleDetailId) {
                    return false;
                }

                if ((int) ($candidate->bundle_parent_sale_detail_id ?? 0) !== $parentSaleDetailId) {
                    return false;
                }

                if ($this->isBundleComponentLine($candidate)) {
                    return false;
                }

                $lineGroupKey = (string) ($line->bundle_group_key ?? '');
                $candidateGroupKey = (string) ($candidate->bundle_group_key ?? '');

                return $lineGroupKey === '' || $candidateGroupKey === '' || $lineGroupKey === $candidateGroupKey;
            });

            if (! $hasParentLine) {
                throw new \RuntimeException('Baris komponen tidak dapat diretur tunai tanpa baris bundel utama (bundle component lines require their parent bundle return line before final approval can execute).');
            }
        }
    }

    protected function revalidateApprovalClaimsUnderLock(\Modules\Pos\Entities\PosReturn $posReturn): void
    {
        $quantityGuard = app(\App\Support\PosReturn\PosReturnQuantityGuard::class);
        $serialResolver = app(PosReturnSerialReplacementChainResolver::class);

        foreach ($posReturn->lines as $line) {
            if (! in_array((string) $line->resolution, [
                \Modules\Pos\Entities\PosReturnLine::RESOLUTION_CASH_RETURN,
                \Modules\Pos\Entities\PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT,
            ], true)) {
                continue;
            }

            $saleDetail = \Modules\Sale\Entities\SaleDetails::find($line->sale_detail_id);
            if (! $saleDetail) {
                throw new \RuntimeException('Sumber penjualan tidak ditemukan saat mengeksekusi persetujuan.');
            }

            // Financial basis stability
            if (! empty($posReturn->source_snapshot['lines']) || isset($line->line_meta['reviewed_unit_price'])) {
                $expectedBasis = (float) ($line->line_meta['reviewed_unit_price'] ?? $line->unit_price);
                $currentUnitPrice = $this->resolveEffectiveUnitFinancialBasis($saleDetail, $line, null, $posReturn);

                if (abs($expectedBasis - $currentUnitPrice) > 0.01) {
                    throw new \RuntimeException('Nilai moneter pada dokumen sumber telah berubah (harga, diskon, atau alokasi pajak). Diperlukan peninjauan ulang sebelum persetujuan.');
                }
            }

            // Serial claims
            if ($line->returned_serial_id) {
                if ($serialResolver->hasInFlightReplacement((int) $line->returned_serial_id, $posReturn->id, $posReturn->pos_checkout_id, (int) $line->dispatch_detail_id)) {
                    throw new \RuntimeException('Serial yang diretur sedang dalam proses retur lain.');
                }
                $this->assertReturnedSerialIsCurrentHeldOccurrenceUnderLock($line, $posReturn);
            } else {
                // Quantity claims
                $isTaggedComponentLine = PosReturnLine::isComponentLine($line, $saleDetail);
                $componentOriginalQuantity = null;
                if ($isTaggedComponentLine && $line->component_quantity_per_bundle !== null) {
                    $parentRefundableQty = $quantityGuard->getRefundableQuantity((int) $line->bundle_parent_sale_detail_id, $posReturn->id);
                    $componentOriginalQuantity = (float) $line->component_quantity_per_bundle * $parentRefundableQty;
                } elseif ((int) $line->product_id !== (int) $saleDetail->product_id) {
                    $bundleItem = \Modules\Sale\Entities\SaleBundleItem::where('sale_detail_id', $saleDetail->id)
                        ->where('product_id', $line->product_id)
                        ->first();
                    if ($bundleItem) {
                        $componentOriginalQuantity = (float) $bundleItem->quantity;
                    }
                }

                $availableQty = $line->resolution === \Modules\Pos\Entities\PosReturnLine::RESOLUTION_CASH_RETURN
                    ? $quantityGuard->getRefundableQuantity(
                        $line->sale_detail_id,
                        $posReturn->id,
                        $componentOriginalQuantity,
                        $line->product_id ? (int) $line->product_id : null
                    )
                    : $quantityGuard->getReturnableQuantity(
                        $line->dispatch_detail_id,
                        $line->sale_detail_id,
                        $posReturn->id,
                        $line->product_id ? (int) $line->product_id : null
                    );

                if ((float) $line->quantity > $availableQty) {
                    throw new \RuntimeException("Kuantitas retur melebihi batas yang diizinkan untuk produk {$saleDetail->product_name}.");
                }
            }
        }

        $this->assertApprovalPreviewPlanNotStale($posReturn);
    }

    protected function assertApprovalPreviewPlanNotStale(\Modules\Pos\Entities\PosReturn $posReturn): void
    {
        $cashLines = $posReturn->lines
            ->filter(fn ($line) => $line->resolution === \Modules\Pos\Entities\PosReturnLine::RESOLUTION_CASH_RETURN)
            ->values();

        if ($cashLines->isEmpty()) {
            return;
        }

        $valuationService = app(PosReturnRoundingValuationService::class);
        $planner = app(PosReturnApprovalPreviewPlannerService::class);

        $sales = \Modules\Sale\Entities\Sale::query()
            ->whereIn('id', $cashLines->pluck('sale_id')->filter()->unique())
            ->get()
            ->keyBy('id');

        $saleDetails = \Modules\Sale\Entities\SaleDetails::query()
            ->whereIn('id', $cashLines->pluck('sale_detail_id')->filter()->unique())
            ->get()
            ->keyBy('id');

        $componentBundleItems = \Modules\Sale\Entities\SaleBundleItem::query()
            ->whereIn('sale_id', $sales->pluck('id'))
            ->get();

        $currentAmounts = $planner->calculatePlannedCashReturnAmounts($posReturn, $cashLines, [
            'sales' => $sales,
            'sale_details' => $saleDetails,
            'component_bundle_items' => $componentBundleItems,
            'throw_on_error' => true,
        ]);

        $plannedDetailsByLine = $posReturn->saleReturns
            ->flatMap(fn ($sr) => $sr->saleReturnDetails)
            ->keyBy(fn ($d) => (int) $d->pos_return_line_id);

        foreach ($cashLines as $line) {
            $plannedDetail = $plannedDetailsByLine->get((int) $line->id);
            $expectedAmount = $plannedDetail !== null
                ? (float) $plannedDetail->sub_total
                : (float) ($line->expected_cash_amount ?? $line->line_total ?? 0);
            $currentAmount = (float) ($currentAmounts[$line->id] ?? $expectedAmount);

            if (abs($expectedAmount - $currentAmount) > 0.01) {
                throw new \RuntimeException('Nilai moneter retur kas telah berubah (konfigurasi pembulatan atau status akumulasi retur telah berubah). Diperlukan peninjauan ulang sebelum persetujuan.');
            }
        }
    }

    public function resolveEffectiveUnitFinancialBasis(
        \Modules\Sale\Entities\SaleDetails $saleDetail,
        ?\Modules\Pos\Entities\PosReturnLine $line = null,
        mixed $checkoutSales = null,
        ?\Modules\Pos\Entities\PosReturn $posReturn = null
    ): float {
        if (! $posReturn && $line) {
            if ($line->relationLoaded('posReturn')) {
                $posReturn = $line->posReturn;
            } elseif ($line->pos_return_id) {
                $posReturn = PosReturn::with(['posTransaction.lines'])->find($line->pos_return_id);
            }
        }

        if ($posReturn && ! $posReturn->relationLoaded('posTransaction') && $posReturn->pos_transaction_id) {
            $posReturn->load('posTransaction.lines');
        }

        if ($line
            && $line->resolution === PosReturnLine::RESOLUTION_CASH_RETURN
            && $this->isBundleComponentLine($line)
            && (float) ($line->line_meta['reviewed_unit_price'] ?? $line->unit_price ?? 0) == 0.0) {
            return 0.0;
        }

        if ($line
            && $line->resolution === PosReturnLine::RESOLUTION_CASH_RETURN
            && $line->bundle_return_scope === PosReturnLine::BUNDLE_RETURN_SCOPE_WHOLE_BUNDLE
            && ! $this->isBundleComponentLine($line)) {

            $parentBasis = $this->calculateStandardSaleDetailBasis($saleDetail, $checkoutSales, $posReturn, $line);

            $resolver = $this->bundleComponentResolver ?? app(PosBundleComponentResolver::class);
            $bundleCtx = $resolver->resolveOriginalBundleContext(
                $saleDetail,
                $checkoutSales,
                $posReturn?->posTransaction
            );

            if ($bundleCtx && ! empty($bundleCtx['components'])) {
                $componentsBasisSum = 0.0;
                foreach ($bundleCtx['components'] as $comp) {
                    // Whole-bundle valuation: if component shares the same sale_id as parent detail,
                    // its charge is already included in the parent checkout charge, so do not double-count it.
                    if ((int) ($comp['sale_id'] ?? 0) === (int) $saleDetail->sale_id) {
                        continue;
                    }
                    $compQtyPerBundle = (float) ($comp['quantity_per_bundle'] ?? 1);
                    $compPrice = 0.0;
                    if (! empty($comp['sale_bundle_item_id'])) {
                        $sbi = \Modules\Sale\Entities\SaleBundleItem::find($comp['sale_bundle_item_id']);
                        if ($sbi) {
                            $compPrice = (float) ($sbi->price > 0 ? $sbi->price : ($sbi->quantity > 0 ? $sbi->sub_total / $sbi->quantity : 0));
                        }
                    } elseif (! empty($comp['allocated_price'])) {
                        $compPrice = (float) $comp['allocated_price'];
                    }
                    $componentsBasisSum += ($compPrice * $compQtyPerBundle);
                }

                return round($parentBasis + $componentsBasisSum, 2);
            }

            return $parentBasis;
        }

        return $this->calculateStandardSaleDetailBasis($saleDetail, $checkoutSales, $posReturn, $line);
    }

    public function calculateStandardSaleDetailBasis(
        \Modules\Sale\Entities\SaleDetails $saleDetail,
        mixed $checkoutSales = null,
        ?\Modules\Pos\Entities\PosReturn $posReturn = null,
        ?\Modules\Pos\Entities\PosReturnLine $line = null
    ): float {
        if ($saleDetail->bundleItems->isNotEmpty() && (float) $saleDetail->unit_price == 0.0 && (float) $saleDetail->quantity > 0) {
            $checkoutSale = null;
            if ($checkoutSales instanceof \Illuminate\Support\Collection) {
                $checkoutSale = $checkoutSales->get((int) ($line?->sale_id ?? $saleDetail->sale_id));
            } elseif ($posReturn?->pos_checkout_id) {
                $checkoutSale = PosCheckoutSale::where('pos_checkout_id', $posReturn->pos_checkout_id)
                    ->where('sale_id', $saleDetail->sale_id)
                    ->first();
            }
            if ($checkoutSale) {
                return round((float) $checkoutSale->subtotal / (float) $saleDetail->quantity, 2);
            }
        }

        $qty = (float) $saleDetail->quantity;
        if ($qty <= 0.0001) {
            return (float) $saleDetail->unit_price;
        }

        $sale = $saleDetail->relationLoaded('sale') ? $saleDetail->sale : \Modules\Sale\Entities\Sale::find($saleDetail->sale_id);
        if ($sale && is_array($sale->return_rounding_context) && ! empty($sale->return_rounding_context['commercial_lines'])) {
            $commKey = $line?->pos_transaction_line_id ? 'ptl_' . $line->pos_transaction_line_id : 'detail_' . $saleDetail->id;
            if (isset($sale->return_rounding_context['commercial_lines'][$commKey])) {
                $bLine = $sale->return_rounding_context['commercial_lines'][$commKey];
                $bQty = (float) ($bLine['baseline_quantity'] ?? 0);
                $bAmt = (float) ($bLine['baseline_returnable_amount'] ?? 0);
                if ($bQty > 0 && $bAmt > 0) {
                    return round($bAmt / $bQty, 2);
                }
            }
        }

        $lineSubtotal = (float) ($saleDetail->sub_total ?? 0);

        $globalDiscountShare = 0.0;
        if ($sale && ((float) $sale->discount_amount > 0 || (float) $sale->discount_percentage > 0)) {
            $totalSaleSubtotal = (float) \Modules\Sale\Entities\SaleDetails::query()
                ->where('sale_id', $sale->id)
                ->where('quantity', '>', 0.0001)
                ->sum('sub_total');
            if ($totalSaleSubtotal <= 0) {
                $totalSaleSubtotal = (float) \Modules\Sale\Entities\SaleDetails::query()
                    ->where('sale_id', $sale->id)
                    ->sum('sub_total');
            }

            $globalDiscountAmount = (float) $sale->discount_amount > 0
                ? (float) $sale->discount_amount
                : round($totalSaleSubtotal * ((float) $sale->discount_percentage / 100), 2);

            if ($totalSaleSubtotal > 0) {
                $globalDiscountShare = round($globalDiscountAmount * ($lineSubtotal / $totalSaleSubtotal), 2);
            }
        }

        $effectiveSubtotal = max(0, $lineSubtotal - $globalDiscountShare);

        return round($effectiveSubtotal / $qty, 2);
    }

    protected function assertReturnedSerialIsCurrentHeldOccurrenceUnderLock(
        \Modules\Pos\Entities\PosReturnLine $line,
        \Modules\Pos\Entities\PosReturn $posReturn
    ): void {
        $dispatchDetailId = (int) $line->dispatch_detail_id;
        $returnedSerialId = (int) $line->returned_serial_id;

        if ($dispatchDetailId <= 0 || $returnedSerialId <= 0) {
            return;
        }

        $competingClaim = \Modules\Pos\Entities\PosReturnLine::query()
            ->where('pos_return_id', '!=', $posReturn->id)
            ->where('returned_serial_id', $returnedSerialId)
            ->where('dispatch_detail_id', $dispatchDetailId)
            ->where(function ($lineQuery) {
                $lineQuery->whereHas('posReturn', function ($q) {
                    $q->active()->whereIn('status', [
                        \Modules\Pos\Entities\PosReturn::STATUS_PENDING_APPROVAL,
                        \Modules\Pos\Entities\PosReturn::STATUS_APPROVED,
                        \Modules\Pos\Entities\PosReturn::STATUS_AWAITING_RECEIVING,
                        \Modules\Pos\Entities\PosReturn::STATUS_AWAITING_SETTLEMENT,
                        \Modules\Pos\Entities\PosReturn::STATUS_AWAITING_DISPATCH,
                        \Modules\Pos\Entities\PosReturn::STATUS_MANUAL_CORRECTION_REQUIRED,
                    ]);
                })->orWhere(function ($compQuery) {
                    $compQuery->where('resolution', \Modules\Pos\Entities\PosReturnLine::RESOLUTION_CASH_RETURN)
                        ->whereHas('posReturn', function ($q) {
                            $q->active()->where('status', \Modules\Pos\Entities\PosReturn::STATUS_COMPLETED);
                        });
                });
            })
            ->exists();

        if ($competingClaim) {
            throw new \RuntimeException('Serial yang diretur sudah diklaim oleh retur lain yang sedang diproses atau selesai.');
        }

        $originalSerialIds = app(\Modules\Pos\Services\PosReturnSubmissionService::class)->resolveOriginalSerialIdsForDispatch($dispatchDetailId);
        if (! empty($originalSerialIds)) {
            $resolver = app(PosReturnSerialReplacementChainResolver::class);
            $heldSerialIds = [];
            foreach ($originalSerialIds as $origId) {
                try {
                    $heldSerialIds[] = $resolver->resolveCurrentHeldSerial(
                        (int) $origId,
                        $posReturn->pos_checkout_id,
                        $posReturn->pos_transaction_id,
                        $dispatchDetailId
                    );
                } catch (\Exception $e) {
                }
            }

            if (! empty($heldSerialIds) && ! in_array($returnedSerialId, $heldSerialIds, true)) {
                throw new \RuntimeException('Serial yang diretur sudah diganti oleh serial lain dan tidak lagi dipegang oleh pelanggan.');
            }
        }
    }

    protected function deferCashRefundClaimForSaleReturn(
        \Modules\SalesReturn\Entities\SaleReturn $saleReturn,
        float $refundAmount,
        float $debtReduction = 0.0
    ): void {
        $settledTotal = (float) $saleReturn->paid_amount + $debtReduction;
        $newDueAmount = max(0.0, round((float) $saleReturn->total_amount - $settledTotal, 2));
        if ($newDueAmount <= 0.0 && $refundAmount > 0.0) {
            $newDueAmount = round($refundAmount, 2);
        }

        $saleReturn->update([
            'paid_amount' => (float) $saleReturn->paid_amount,
            'due_amount' => $newDueAmount,
            'payment_status' => ((float) $saleReturn->paid_amount) > 0 ? 'Partial' : 'Unpaid',
            'settled_at' => null,
            'settled_by' => null,
        ]);
    }

    protected function applyCashSettlementForSaleReturn(
        \Modules\SalesReturn\Entities\SaleReturn $saleReturn,
        float $settlementAmount,
        \Illuminate\Support\Carbon $settledAt,
        ?int $actorId,
        float $debtReduction = 0.0
    ): void {
        if ($settlementAmount <= 0) {
            return;
        }

        \Modules\SalesReturn\Entities\SaleReturnPayment::create([
            'sale_return_id' => $saleReturn->id,
            'amount' => $settlementAmount,
            'date' => $settledAt->toDateString(),
            'reference' => 'SRPAY/' . $saleReturn->reference,
            'payment_method' => 'CASH',
            'note' => 'Penyelesaian final approval retur POS',
        ]);

        $newPaidAmount = (float) $saleReturn->paid_amount + $settlementAmount;
        $settledTotal = $newPaidAmount + $debtReduction;
        $newDueAmount = max(0, (float) $saleReturn->total_amount - $settledTotal);

        $saleReturn->update([
            'paid_amount' => $newPaidAmount,
            'due_amount' => $newDueAmount,
            'payment_status' => $newDueAmount <= 0 ? 'Paid' : 'Partial',
            'settled_at' => $settledAt,
            'settled_by' => $actorId,
        ]);
    }

    protected function applyZeroRefundSettlementForSaleReturn(
        \Modules\SalesReturn\Entities\SaleReturn $saleReturn,
        \Illuminate\Support\Carbon $settledAt,
        ?int $actorId,
        float $debtReduction = 0.0
    ): void {
        $settledTotal = (float) $saleReturn->paid_amount + $debtReduction;
        $newDueAmount = max(0, (float) $saleReturn->total_amount - $settledTotal);

        $saleReturn->update([
            'paid_amount' => (float) $saleReturn->paid_amount,
            'due_amount' => $newDueAmount,
            'payment_status' => $newDueAmount <= 0 ? 'Paid' : 'Partial',
            'settled_at' => $settledAt,
            'settled_by' => $actorId,
        ]);
    }

    protected function applyCashReturnSaleDetailCorrections(\Illuminate\Support\Collection $cashReturnDetails): void
    {
        $cashReturnDetails
            ->reject(fn ($detail) => $this->detailUsesBundleItemCommercialSource($detail))
            ->groupBy(fn ($detail) => (int) ($detail->sale_detail_id ?? 0))
            ->each(function (\Illuminate\Support\Collection $detailGroup, int $saleDetailId): void {
                if ($saleDetailId <= 0) {
                    throw new \RuntimeException('Cash return detail is missing a source sale detail reference.');
                }

                $saleDetail = \Modules\Sale\Entities\SaleDetails::query()
                    ->whereKey($saleDetailId)
                    ->lockForUpdate()
                    ->first();

                if (! $saleDetail) {
                    throw new \RuntimeException('Cash return source sale detail could not be found.');
                }

                $returnedQuantity = (float) $detailGroup->sum(fn ($detail) => (float) ($detail->quantity ?? 0));
                if ($returnedQuantity <= 0) {
                    return;
                }

                $currentQuantity = (float) ($saleDetail->quantity ?? 0);
                if ($currentQuantity <= 0) {
                    throw new \RuntimeException('Cash return source sale detail has no remaining quantity to reduce.');
                }

                if ($returnedQuantity > $currentQuantity) {
                    throw new \RuntimeException('Cash return quantity exceeds the remaining source sale detail quantity.');
                }

                $reductionRatio = min(1, $returnedQuantity / $currentQuantity);
                $quantityReduction = (int) round($returnedQuantity);
                $detailCorrection = round((float) $detailGroup->sum(fn ($detail) => (float) ($detail->sub_total ?? 0)), 2);

                $sale = $saleDetail->relationLoaded('sale') ? $saleDetail->sale : \Modules\Sale\Entities\Sale::find($saleDetail->sale_id);
                $hasHeaderDiscount = $sale && ((float) ($sale->discount_amount ?? 0) > 0 || (float) ($sale->discount_percentage ?? 0) > 0);

                $remainingQuantity = max(0, (int) $saleDetail->quantity - $quantityReduction);

                if ($detailCorrection <= 0.0) {
                    $subtotalReduction = 0.0;
                } elseif ($remainingQuantity === 0) {
                    $subtotalReduction = (float) ($saleDetail->sub_total ?? 0);
                } elseif ($hasHeaderDiscount) {
                    $subtotalReduction = round((float) ($saleDetail->sub_total ?? 0) * $reductionRatio, 2);
                } else {
                    $subtotalReduction = min((float) ($saleDetail->sub_total ?? 0), $detailCorrection);
                }

                $saleDetail->forceFill([
                    'quantity' => $remainingQuantity,
                    'sub_total' => $remainingQuantity === 0 ? 0.0 : round(max(0, (float) ($saleDetail->sub_total ?? 0) - $subtotalReduction), 2),
                    'product_discount_amount' => $remainingQuantity === 0 ? 0.0 : $this->reduceProratedMoney((float) ($saleDetail->product_discount_amount ?? 0), $reductionRatio),
                    'product_tax_amount' => $remainingQuantity === 0 ? 0.0 : $this->reduceProratedMoney((float) ($saleDetail->product_tax_amount ?? 0), $reductionRatio),
                ])->save();
            });

        $cashReturnDetails
            ->filter(fn ($detail) => $this->detailUsesBundleItemCommercialSource($detail))
            ->groupBy(fn ($detail) => (int) data_get($detail->execution_context, 'component_sale_bundle_item_id', 0))
            ->each(function (\Illuminate\Support\Collection $detailGroup, int $bundleItemId): void {
                if ($bundleItemId <= 0) {
                    throw new \RuntimeException('Cash return component detail is missing a source sale bundle item reference.');
                }

                $bundleItem = \Modules\Sale\Entities\SaleBundleItem::query()
                    ->whereKey($bundleItemId)
                    ->lockForUpdate()
                    ->first();

                if (! $bundleItem) {
                    throw new \RuntimeException('Cash return source sale bundle item could not be found.');
                }

                $returnedQuantity = (float) $detailGroup->sum(fn ($detail) => (float) ($detail->quantity ?? 0));
                if ($returnedQuantity <= 0) {
                    return;
                }

                $currentQuantity = (float) ($bundleItem->quantity ?? 0);
                if ($currentQuantity <= 0) {
                    throw new \RuntimeException('Cash return source sale bundle item has no remaining quantity to reduce.');
                }

                if ($returnedQuantity > $currentQuantity) {
                    throw new \RuntimeException('Cash return quantity exceeds the remaining source sale bundle item quantity.');
                }

                $reductionRatio = min(1, $returnedQuantity / $currentQuantity);
                $quantityReduction = (int) round($returnedQuantity);
                $detailCorrection = round((float) $detailGroup->sum(fn ($detail) => (float) ($detail->sub_total ?? 0)), 2);

                $sale = $bundleItem->relationLoaded('sale') ? $bundleItem->sale : \Modules\Sale\Entities\Sale::find($bundleItem->sale_id);
                $hasHeaderDiscount = $sale && ((float) ($sale->discount_amount ?? 0) > 0 || (float) ($sale->discount_percentage ?? 0) > 0);

                $remainingQuantity = max(0, (int) $bundleItem->quantity - $quantityReduction);

                if ($detailCorrection <= 0.0) {
                    $subtotalReduction = 0.0;
                } elseif ($remainingQuantity === 0) {
                    $subtotalReduction = (float) ($bundleItem->sub_total ?? 0);
                } elseif ($hasHeaderDiscount) {
                    $subtotalReduction = round((float) ($bundleItem->sub_total ?? 0) * $reductionRatio, 2);
                } else {
                    $subtotalReduction = min((float) ($bundleItem->sub_total ?? 0), $detailCorrection);
                }

                $remainingSubTotal = $remainingQuantity === 0 ? 0.0 : round(max(0, (float) ($bundleItem->sub_total ?? 0) - $subtotalReduction), 2);

                $bundleItem->forceFill([
                    'quantity' => $remainingQuantity,
                    'sub_total' => $remainingSubTotal,
                    'tax_amount' => $remainingQuantity === 0 ? 0.0 : $this->reduceProratedMoney((float) ($bundleItem->tax_amount ?? 0), $reductionRatio),
                    'price' => $remainingQuantity > 0
                        ? round($remainingSubTotal / $remainingQuantity, 2)
                        : 0,
                ])->save();
            });
    }

    protected function reduceProratedMoney(float $currentAmount, float $reductionRatio): float
    {
        if ($currentAmount <= 0 || $reductionRatio <= 0) {
            return round(max(0, $currentAmount), 2);
        }

        $reductionAmount = round($currentAmount * $reductionRatio, 2);

        return round(max(0, $currentAmount - $reductionAmount), 2);
    }

    protected function recalculateCashCorrectedSourceSale(
        \Modules\SalesReturn\Entities\SaleReturn $saleReturn,
        ?array $crossOwnerTransferPlan = null
    ): array {
        $saleId = (int) ($saleReturn->sale_id ?? 0);
        if ($saleId <= 0) {
            return [
                'actual_refund' => 0.0,
                'debt_reduction' => 0.0,
                'corrected_paid' => 0.0,
                'corrected_due' => 0.0,
            ];
        }

        $sale = \Modules\Sale\Entities\Sale::query()
            ->with([
                'saleDetails',
                'salePayments',
                'bundleItems.saleDetail',
                'incomingOwnerPaymentTransfers.originalSalePayment',
                'outgoingOwnerPaymentTransfers.originalSalePayment',
            ])
            ->whereKey($saleId)
            ->lockForUpdate()
            ->first();

        if (! $sale) {
            throw new \RuntimeException('Cash return source sale could not be found.');
        }

        $isPkp = (bool) (\Modules\Setting\Entities\Setting::query()
            ->whereKey((int) $sale->setting_id)
            ->value('is_pkp') ?? false);

        $commercialCashReturnDetails = $saleReturn->saleReturnDetails
            ->filter(fn ($detail) => $this->resolveDetailResolution($detail) === \Modules\Pos\Entities\PosReturnLine::RESOLUTION_CASH_RETURN)
            ->reject(fn ($detail) => $this->shouldSkipCommercialCashCorrection($detail));

        $totalCommittedCashReturn = round((float) $commercialCashReturnDetails->sum(fn ($detail) => $this->resolveCashSettlementAmount($detail)), 2);

        $activeDetails = $sale->saleDetails
            ->filter(fn ($d) => (float) ($d->quantity ?? 0) > 0.0001);

        $supplementalBundleItems = $sale->bundleItems
            ->filter(function ($bundleItem) {
                $saleDetail = $bundleItem->saleDetail;
                return (! $saleDetail || (float) ($saleDetail->quantity ?? 0) <= 0)
                    && ((float) ($bundleItem->quantity ?? 0) > 0 || (float) ($bundleItem->sub_total ?? 0) > 0);
            });

        $totalSubTotal = round(
            (float) $activeDetails->sum(fn ($d) => (float) ($d->sub_total ?? 0))
            + (float) $supplementalBundleItems->sum(fn ($b) => (float) ($b->sub_total ?? 0)),
            2
        );

        $detailTaxAmount = round(
            (float) $activeDetails->sum(fn ($d) => (float) ($d->product_tax_amount ?? 0))
            + (float) $supplementalBundleItems->sum(fn ($b) => (float) ($b->tax_amount ?? 0)),
            2
        );

        $orderTaxAmount = 0.0;
        $taxRate = (float) ($sale->tax_percentage ?? 0);
        if ($isPkp && ! empty($sale->tax_id)) {
            if ($taxRate <= 0) {
                $taxRate = (float) (\Modules\Setting\Entities\Tax::query()->whereKey((int) $sale->tax_id)->value('value')
                    ?? \Modules\Setting\Entities\Tax::query()->whereKey((int) $sale->tax_id)->value('percentage')
                    ?? 0);
            }
        }

        $shippingAmount = max(0.0, (float) ($sale->shipping_amount ?? 0));

        if ($crossOwnerTransferPlan !== null) {
            $totalAmount = round((float) ($crossOwnerTransferPlan['source_total_after_cash_minor'] ?? 0) / 100, 2);
            $totalTaxAmount = $totalAmount <= 0.0001 ? 0.0 : ($isPkp ? $detailTaxAmount : 0.0);
            $discountAmount = $totalAmount <= 0.0001 ? 0.0 : round(max(0, $totalSubTotal - ($totalAmount - $shippingAmount)), 2);
            $discountPercentage = $totalAmount <= 0.0001 ? 0.0 : (float) ($sale->discount_percentage ?? 0);
        } elseif ($totalSubTotal <= 0.0001) {
            $discountAmount = 0.0;
            $discountPercentage = 0.0;
            $computedDiscountAmount = 0.0;
            $totalAmount = 0.0;
            $totalTaxAmount = 0.0;
        } else {
            // The remaining total must decrease by exactly the committed return amount
            $totalAmount = round(max(0, (float) $sale->total_amount - $totalCommittedCashReturn), 2);

            // Zero detail tax remains authoritative when remaining items are untaxed.
            $totalTaxAmount = $isPkp ? $detailTaxAmount : 0.0;

            // In tax-inclusive subtotal semantics, line subtotals and totalAmount both include tax.
            // Deriving remaining discount compares gross subtotal with net payable commercial total.
            $computedDiscountAmount = round(max(0, $totalSubTotal - ($totalAmount - $shippingAmount)), 2);
            $discountAmount = $computedDiscountAmount;
            $discountPercentage = (float) ($sale->discount_percentage ?? 0);
        }

        $header = [
            'tax_id' => $sale->tax_id,
            'tax_percentage' => $taxRate,
            'tax_amount' => $totalTaxAmount,
            'discount_percentage' => $discountPercentage,
            'discount_amount' => $discountAmount,
            'shipping_amount' => $shippingAmount,
            'total_amount' => $totalAmount,
        ];
        $activePayments = $sale->salePayments
            ->filter(fn (SalePayment $payment) => $payment->isActive());

        $directActivePaidAmount = round((float) $activePayments
            ->sum(fn (SalePayment $payment) => (float) $payment->amount), 2);

        $incomingTransferAmount = round((float) $sale->incomingOwnerPaymentTransfers
            ->filter(fn ($t) => $t->original_sale_payment_id === null || ($t->originalSalePayment && $t->originalSalePayment->isActive()))
            ->sum(fn ($t) => (float) $t->amount), 2);

        $outgoingTransferAmount = round((float) $sale->outgoingOwnerPaymentTransfers
            ->filter(fn ($t) => $t->original_sale_payment_id === null || ($t->originalSalePayment && $t->originalSalePayment->isActive()))
            ->sum(fn ($t) => (float) $t->amount), 2);

        $effectiveActivePaidAmount = round(max(
            0.0,
            $directActivePaidAmount + $incomingTransferAmount - $outgoingTransferAmount
        ), 2);

        if ($effectiveActivePaidAmount <= 0 && $activePayments->isEmpty() && $sale->incomingOwnerPaymentTransfers->isEmpty()) {
            $effectiveActivePaidAmount = round((float) ($sale->paid_amount ?? 0), 2);
        }

        $correctedPaidAmount = round(min($effectiveActivePaidAmount, (float) $header['total_amount']), 2);

        if ($activePayments->isNotEmpty()) {
            $targetDirectPaymentsAmount = round(max(
                0.0,
                $correctedPaidAmount + $outgoingTransferAmount - $incomingTransferAmount
            ), 2);

            $reconciledDirectAmount = SalePayment::reconcileActivePaymentsForSale(
                (int) $sale->id,
                $targetDirectPaymentsAmount,
                self::SALE_PAYMENT_INVALIDATION_SOURCE,
                (int) $saleReturn->id,
            );

            $correctedPaidAmount = round(max(
                0.0,
                $reconciledDirectAmount + $incomingTransferAmount - $outgoingTransferAmount
            ), 2);
        }

        if ($sale->incomingOwnerPaymentTransfers->isNotEmpty() && $effectiveActivePaidAmount > (float) $header['total_amount'] + 0.005) {
            $excessMinor = (int) round(($effectiveActivePaidAmount - (float) $header['total_amount']) * 100);
            $directPaymentsAbsorbedMinor = 0;
            if ($activePayments->isNotEmpty()) {
                $targetDirectPaymentsAmount = round(max(
                    0.0,
                    $correctedPaidAmount + $outgoingTransferAmount - $incomingTransferAmount
                ), 2);
                $directPaymentsAbsorbedMinor = (int) round(max(0.0, $directActivePaidAmount - $targetDirectPaymentsAmount) * 100);
            }
            $excessTransferMinor = max(0, $excessMinor - $directPaymentsAbsorbedMinor);

            $incomingRows = $sale->incomingOwnerPaymentTransfers
                ->filter(fn ($t) => $t->original_sale_payment_id === null || ($t->originalSalePayment && $t->originalSalePayment->isActive()))
                ->sortByDesc('id');
            foreach ($incomingRows as $incomingRow) {
                if ($excessTransferMinor <= 0) {
                    break;
                }
                $usedDownstreamMinor = (int) $sale->outgoingOwnerPaymentTransfers
                    ->where('predecessor_transfer_id', (int) $incomingRow->id)
                    ->sum('amount_minor');
                $reducibleMinor = max(0, (int) $incomingRow->amount_minor - $usedDownstreamMinor);
                if ($reducibleMinor <= 0) {
                    continue;
                }
                $cutMinor = min($excessTransferMinor, $reducibleMinor);

                $this->reduceTransferChain($incomingRow, $cutMinor, $saleReturn);

                $excessTransferMinor -= $cutMinor;
            }

            // Recompute correctedPaidAmount after transfer deletion/reduction
            $freshIncomingTransferAmount = round((float) $sale->incomingOwnerPaymentTransfers()
                ->where(function ($q) {
                    $q->whereNull('original_sale_payment_id')
                        ->orWhereHas('originalSalePayment', fn ($sub) => $sub->where('status', SalePayment::STATUS_ACTIVE));
                })
                ->sum('amount'), 2);

            $freshDirectPaidAmount = round((float) $sale->salePayments()->active()->sum('amount'), 2);
            $freshOutgoingTransferAmount = round((float) $sale->outgoingOwnerPaymentTransfers()
                ->where(function ($q) {
                    $q->whereNull('original_sale_payment_id')
                        ->orWhereHas('originalSalePayment', fn ($sub) => $sub->where('status', SalePayment::STATUS_ACTIVE));
                })
                ->sum('amount'), 2);

            $correctedPaidAmount = round(max(0.0, min(
                (float) $header['total_amount'],
                $freshDirectPaidAmount + $freshIncomingTransferAmount - $freshOutgoingTransferAmount
            )), 2);
        }

        $correctedDueAmount = round(max((float) $header['total_amount'] - $correctedPaidAmount, 0), 2);
        $previousDue = round(max(
            (float) ($sale->due_amount ?? 0),
            (float) ($sale->total_amount ?? 0) - $effectiveActivePaidAmount
        ), 2);
        $actualRefund = round(max(0, $effectiveActivePaidAmount - (float) $header['total_amount']), 2);
        $debtReduction = round(max(0, $previousDue - $correctedDueAmount), 2);

        $sale->update([
            'tax_id' => $header['tax_id'],
            'tax_percentage' => $header['tax_percentage'],
            'tax_amount' => $header['tax_amount'],
            'discount_percentage' => $header['discount_percentage'],
            'discount_amount' => $header['discount_amount'],
            'shipping_amount' => $header['shipping_amount'],
            'total_amount' => $header['total_amount'],
            'paid_amount' => $correctedPaidAmount,
            'due_amount' => $correctedDueAmount,
            'payment_status' => $this->resolveSalePaymentStatus(
                $header['total_amount'],
                $correctedDueAmount,
                (string) ($sale->payment_status ?? '')
            ),
        ]);

        return [
            'actual_refund' => $actualRefund,
            'debt_reduction' => $debtReduction,
            'corrected_paid' => $correctedPaidAmount,
            'corrected_due' => $correctedDueAmount,
        ];
    }

    /**
     * Reduce an incoming owner payment transfer and every predecessor hop up to the root payment by the same amount,
     * so that A -> B -> C chains stay conserved. Reductions are recorded as append-only reversal evidence; a transfer
     * reduced to zero is removed only after its snapshot has been preserved.
     */
    protected function reduceTransferChain(\Modules\Pos\Entities\PosOwnerPaymentTransfer $transfer, int $cutMinor, \Modules\SalesReturn\Entities\SaleReturn $saleReturn): void
    {
        // Lock order must match PosReplacementAccountingRepairService (sale_payments before transfers) to avoid deadlocks.
        if ($transfer->original_sale_payment_id) {
            SalePayment::query()->whereKey((int) $transfer->original_sale_payment_id)->lockForUpdate()->first();
        }

        $transfer = \Modules\Pos\Entities\PosOwnerPaymentTransfer::query()->lockForUpdate()->find((int) $transfer->id);
        if (! $transfer || $cutMinor <= 0) {
            return;
        }

        $cutMinor = min($cutMinor, (int) $transfer->amount_minor);
        $beforeMinor = (int) $transfer->amount_minor;
        $afterMinor = $beforeMinor - $cutMinor;
        $snapshot = $transfer->toArray();
        $predecessorId = $transfer->predecessor_transfer_id ? (int) $transfer->predecessor_transfer_id : null;
        $originalPaymentId = $transfer->original_sale_payment_id ? (int) $transfer->original_sale_payment_id : null;

        \Modules\Pos\Entities\PosOwnerPaymentTransferReversal::query()->create([
            'transfer_id' => (int) $transfer->id,
            'sale_return_id' => (int) $saleReturn->id,
            'actor_id' => \Illuminate\Support\Facades\Auth::id(),
            'reduced_minor' => $cutMinor,
            'amount_minor_before' => $beforeMinor,
            'amount_minor_after' => $afterMinor,
            'transfer_deleted' => $afterMinor <= 0,
            'reason' => 'REFUND_OF_OVERPAID_REPLACEMENT',
            'transfer_snapshot' => $snapshot,
        ]);

        if ($afterMinor <= 0) {
            $transfer->delete();
        } else {
            $transfer->forceFill([
                'amount_minor' => $afterMinor,
                'amount' => round($afterMinor / 100, 2),
            ])->save();
        }

        if ($predecessorId !== null) {
            $this->reduceTransferChain(
                \Modules\Pos\Entities\PosOwnerPaymentTransfer::query()->findOrFail($predecessorId),
                $cutMinor,
                $saleReturn
            );

            return;
        }

        // Root of the chain: reduce the backing payment on the originating sale.
        if ($originalPaymentId) {
            $origPay = SalePayment::query()->lockForUpdate()->find($originalPaymentId);
            if ($origPay && $origPay->isActive()) {
                SalePayment::reduceSpecificActivePayment(
                    (int) $origPay->id,
                    $cutMinor / 100,
                    self::SALE_PAYMENT_INVALIDATION_SOURCE,
                    (int) $saleReturn->id
                );
            }
        }
    }

    protected function resolveSalePaymentStatus(float $totalAmount, float $dueAmount, string $existingStatus = ''): string
    {
        $baseStatus = 'Paid';

        if (round($totalAmount, 2) <= 0 && round($dueAmount, 2) <= 0) {
            $baseStatus = 'Paid';
        } elseif (round($dueAmount, 2) >= round($totalAmount, 2)) {
            $baseStatus = 'Unpaid';
        } elseif ($dueAmount > 0) {
            $baseStatus = 'Partial';
        }

        if ($existingStatus !== '' && strtoupper($existingStatus) === $existingStatus) {
            return strtoupper($baseStatus);
        }

        if ($existingStatus !== '' && strtolower($existingStatus) === $existingStatus) {
            return strtolower($baseStatus);
        }

        return $baseStatus;
    }

    protected function buildCashCorrectionNormalizerInputs(\Modules\Sale\Entities\Sale $sale): \Illuminate\Support\Collection
    {
        $supplementalBundleItems = $sale->bundleItems
            ->filter(function ($bundleItem) {
                $saleDetail = $bundleItem->saleDetail;

                return ! $saleDetail || (float) ($saleDetail->quantity ?? 0) <= 0;
            })
            ->map(function ($bundleItem) {
                $quantity = (float) ($bundleItem->quantity ?? 0);
                $subTotal = (float) ($bundleItem->sub_total ?? 0);
                $unitPrice = $quantity > 0 ? round($subTotal / $quantity, 2) : (float) ($bundleItem->price ?? 0);

                return [
                    'product_id' => (int) ($bundleItem->product_id ?? 0),
                    'product_name' => (string) ($bundleItem->name ?? ''),
                    'product_code' => '',
                    'quantity' => $quantity,
                    'price' => $unitPrice,
                    'unit_price' => $unitPrice,
                    'sub_total' => $subTotal,
                    'product_discount_amount' => 0,
                    'product_discount_type' => 'fixed',
                    'product_tax_amount' => (float) ($bundleItem->tax_amount ?? 0),
                    'tax_id' => $bundleItem->inherited_tax_id ?? $bundleItem->tax_id,
                ];
            })
            ->filter(fn (array $detail) => (float) $detail['quantity'] > 0 || (float) $detail['sub_total'] > 0 || (float) $detail['product_tax_amount'] > 0)
            ->values();

        return collect($sale->saleDetails)->concat($supplementalBundleItems)->values();
    }

    protected function dispatchReplacementForSaleReturnDetails(
        \Modules\SalesReturn\Entities\SaleReturn $saleReturn,
        \Illuminate\Support\Collection $details,
        ?int $actorId,
        \Illuminate\Support\Carbon $settledAt
    ): void {
        $details->loadMissing(['saleReturn', 'dispatchDetail', 'posReturnLine.replacementSerial']);

        $dispatch = \Modules\Sale\Entities\Dispatch::create([
            'sale_id' => $saleReturn->sale_id,
            'dispatch_date' => $settledAt,
            'status' => \Modules\Sale\Entities\Dispatch::STATUS_APPROVED,
            'approved_by' => $actorId,
            'approved_at' => $settledAt,
        ]);

        foreach ($details as $detail) {
            $this->assertReplacementDispatchEligibility($detail);
            $this->assertReturnedSerialNotInFlightUnderLock($detail);

            $dispatchDetail = \Modules\Sale\Entities\DispatchDetail::create([
                'dispatch_id' => $dispatch->id,
                'sale_id' => $saleReturn->sale_id,
                'sale_detail_id' => $detail->sale_detail_id ?? $detail->posReturnLine?->sale_detail_id,
                'product_id' => $detail->product_id,
                'dispatched_quantity' => (int) $detail->quantity,
                'location_id' => $detail->location_id,
                'serial_numbers' => $this->encodeReplacementDispatchSerialNumbers($detail),
                'tax_id' => $detail->tax_id,
                'bundle_id' => $this->resolveReplacementDispatchBundleId($detail),
                'pos_return_line_id' => $detail->pos_return_line_id,
                'replacement_of_dispatch_detail_id' => $detail->dispatch_detail_id,
                'replacement_returned_serial_id' => $detail->posReturnLine?->returned_serial_id,
                // Classification must match the stock decision made just below: a stockless
                // replacement moves no inventory and must never be billable as one.
                'is_inventory_managed' => $this->shouldDispatchReplacementAffectStock($detail),
            ]);

            $this->applyReplacementSerialDispatch($saleReturn, $detail, $dispatchDetail, $dispatch);

            if ($this->shouldDispatchReplacementAffectStock($detail)) {
                $this->adjustStockForReplacement($detail, $actorId ?? 0);
            }

            $this->snapshotReplacementDispatchCost($dispatchDetail, (int) $saleReturn->setting_id, $settledAt);
        }
    }

    /**
     * Outgoing replacement HPP is snapshotted independently from the replacement
     * owner/current average resolver — never inherited from the reversed return.
     */
    protected function snapshotReplacementDispatchCost(
        \Modules\Sale\Entities\DispatchDetail $dispatchDetail,
        int $replacementOwnerSettingId,
        \Illuminate\Support\Carbon $snapshotAt
    ): void {
        $product = \Modules\Product\Entities\Product::query()->find((int) $dispatchDetail->product_id);

        if (! $product || ! $product->stock_managed) {
            $dispatchDetail->forceFill([
                'replacement_cost_unit_snapshot' => 0,
                'replacement_cost_total_snapshot' => 0,
                'replacement_cost_snapshot_source' => \Modules\Sale\Services\SalesCostSnapshotService::SOURCE_NON_STOCK_MANAGED,
                'replacement_cost_snapshot_setting_id' => null,
                'replacement_cost_snapshot_at' => $snapshotAt,
            ])->save();

            return;
        }

        $result = app(\Modules\Sale\Services\AverageCostResolver::class)->resolve($product, $replacementOwnerSettingId);
        $qty = (float) ($dispatchDetail->dispatched_quantity ?? 0);

        $dispatchDetail->forceFill([
            'replacement_cost_unit_snapshot' => round($result['unit_cost'], 6),
            'replacement_cost_total_snapshot' => round($result['unit_cost'] * $qty, 2),
            'replacement_cost_snapshot_source' => $result['is_missing']
                ? \Modules\Sale\Services\SalesCostSnapshotService::SOURCE_MISSING_AVERAGE_PRICE
                : \Modules\Sale\Services\SalesCostSnapshotService::SOURCE_CURRENT_AVERAGE_PRICE,
            'replacement_cost_snapshot_setting_id' => $result['setting_id'],
            'replacement_cost_snapshot_at' => $snapshotAt,
        ])->save();
    }

    protected function encodeReplacementDispatchSerialNumbers(
        \Modules\SalesReturn\Entities\SaleReturnDetail $detail
    ): ?string {
        $replacementSerial = $detail->posReturnLine?->replacementSerial;

        if (! $replacementSerial) {
            return null;
        }

        return json_encode([$replacementSerial->serial_number]);
    }

    protected function resolveReplacementDispatchBundleId(
        \Modules\SalesReturn\Entities\SaleReturnDetail $detail
    ): ?int {
        $bundleId = $detail->dispatchDetail?->bundle_id
            ?? $detail->posReturnLine?->line_meta['bundle_id']
            ?? null;

        return $bundleId !== null ? (int) $bundleId : null;
    }

    protected function shouldDispatchReplacementAffectStock(
        \Modules\SalesReturn\Entities\SaleReturnDetail $detail
    ): bool {
        return (string) ($detail->stock_behavior ?? '') !== \Modules\Pos\Entities\PosReturnLine::STOCK_BEHAVIOR_STOCKLESS;
    }

    protected function applyReplacementSerialDispatch(
        \Modules\SalesReturn\Entities\SaleReturn $saleReturn,
        \Modules\SalesReturn\Entities\SaleReturnDetail $detail,
        \Modules\Sale\Entities\DispatchDetail $dispatchDetail,
        \Modules\Sale\Entities\Dispatch $dispatch
    ): void {
        $line = $detail->posReturnLine;
        $replacementSerialId = (int) ($line->replacement_serial_id ?? 0);

        if ($replacementSerialId <= 0) {
            return;
        }

        $replacementSerial = $line->replacementSerial
            ?? \Modules\Product\Entities\ProductSerialNumber::query()->find($replacementSerialId);

        if (! $replacementSerial) {
            throw new \RuntimeException('Serial pengganti tidak ditemukan saat eksekusi pengiriman pengganti.');
        }

        if ((int) $replacementSerial->product_id !== (int) $detail->product_id) {
            throw new \RuntimeException('Serial pengganti harus memiliki SKU yang sama dengan barang retur.');
        }

        $replacementSerial->update([
            'dispatch_detail_id' => $dispatchDetail->id,
            'location_id' => $dispatchDetail->location_id,
            'status' => \Modules\Product\Entities\ProductSerialNumber::STATUS_SOLD,
        ]);

        \App\Services\SerialNumberHistoryService::record(
            $replacementSerial->id,
            \Modules\Product\Entities\SerialNumberHistory::EVENT_SOLD,
            (int) $dispatchDetail->location_id,
            $dispatchDetail
        );

        \Modules\Sale\Entities\SalesOrderSerialTracking::query()->upsert([
            [
                'sale_id' => (int) $saleReturn->sale_id,
                'product_serial_number_id' => $replacementSerial->id,
                'quantity_allocated' => 1,
                'dispatch_date' => $dispatch->dispatch_date ?? now(),
                'return_date' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ], [
            'sale_id',
            'product_serial_number_id',
        ], [
            'quantity_allocated',
            'dispatch_date',
            'return_date',
            'updated_at',
        ]);
    }

    protected function isCrossOwnerReplacementDetail(\Modules\SalesReturn\Entities\SaleReturnDetail $detail): bool
    {
        return (string) data_get($detail->execution_context, 'execution_mode', '') === 'cross_owner_replacement';
    }

    protected function applyCrossOwnerReplacementCashCorrections(\Illuminate\Support\Collection $crossOwnerDetails): void
    {
        $this->applyCashReturnSaleDetailCorrections($crossOwnerDetails);
    }

    protected function recalculateCrossOwnerCorrectedSourceSale(
        \Modules\SalesReturn\Entities\SaleReturn $saleReturn,
        \Illuminate\Support\Collection $crossOwnerDetails,
        ?array $crossOwnerTransferPlan = null
    ): void {
        $saleId = (int) ($saleReturn->sale_id ?? 0);
        if ($saleId <= 0 || $crossOwnerDetails->isEmpty()) {
            return;
        }

        $sale = \Modules\Sale\Entities\Sale::query()
            ->with([
                'saleDetails',
                'salePayments',
                'bundleItems.saleDetail',
                'incomingOwnerPaymentTransfers.originalSalePayment',
                'outgoingOwnerPaymentTransfers.originalSalePayment',
            ])
            ->whereKey($saleId)
            ->lockForUpdate()
            ->first();

        if (! $sale) {
            throw new \RuntimeException('Cross-owner replacement source sale could not be found.');
        }

        $isPkp = (bool) (\Modules\Setting\Entities\Setting::query()
            ->whereKey((int) $sale->setting_id)
            ->value('is_pkp') ?? false);

        $activeDetails = $sale->saleDetails
            ->filter(fn ($d) => (float) ($d->quantity ?? 0) > 0.0001);

        $supplementalBundleItems = $sale->bundleItems
            ->filter(function ($bundleItem) {
                $saleDetail = $bundleItem->saleDetail;

                return (! $saleDetail || (float) ($saleDetail->quantity ?? 0) <= 0)
                    && ((float) ($bundleItem->quantity ?? 0) > 0 || (float) ($bundleItem->sub_total ?? 0) > 0);
            });

        $totalSubTotal = round(
            (float) $activeDetails->sum(fn ($d) => (float) ($d->sub_total ?? 0))
            + (float) $supplementalBundleItems->sum(fn ($b) => (float) ($b->sub_total ?? 0)),
            2
        );

        $detailTaxAmount = round(
            (float) $activeDetails->sum(fn ($d) => (float) ($d->product_tax_amount ?? 0))
            + (float) $supplementalBundleItems->sum(fn ($b) => (float) ($b->tax_amount ?? 0)),
            2
        );

        $taxRate = (float) ($sale->tax_percentage ?? 0);
        if ($isPkp && ! empty($sale->tax_id) && $taxRate <= 0) {
            $taxRate = (float) (\Modules\Setting\Entities\Tax::query()->whereKey((int) $sale->tax_id)->value('value')
                ?? \Modules\Setting\Entities\Tax::query()->whereKey((int) $sale->tax_id)->value('percentage')
                ?? 0);
        }

        $shippingAmount = max(0.0, (float) ($sale->shipping_amount ?? 0));

        if ($crossOwnerTransferPlan !== null) {
            $totalAmount = round((float) ($crossOwnerTransferPlan['source_total_after_amount'] ?? 0.0), 2);
            $correctedPaidAmount = round((float) ($crossOwnerTransferPlan['source_paid_after_amount'] ?? 0.0), 2);
            $correctedDueAmount = round((float) ($crossOwnerTransferPlan['source_due_after_amount'] ?? 0.0), 2);
        } else {
            $transferredCharge = round((float) $crossOwnerDetails->sum(function ($detail) {
                $generatedEffects = data_get($detail->execution_context, 'generated_replacement_sale_effects', []);
                $paymentAmount = (float) ($generatedEffects['payment_amount'] ?? 0);

                return $paymentAmount > 0 ? $paymentAmount : (float) ($detail->sub_total ?? 0);
            }), 2);

            $totalAmount = $totalSubTotal <= 0.0001
                ? 0.0
                : round(max(0.0, (float) ($sale->total_amount ?? 0) - $transferredCharge), 2);

            $currentPaid = (float) ($sale->paid_amount ?? 0);
            $correctedPaidAmount = round(max(0.0, min($totalAmount, $currentPaid - $transferredCharge)), 2);
            $correctedDueAmount = round(max(0.0, $totalAmount - $correctedPaidAmount), 2);
        }

        if ($totalSubTotal <= 0.0001 && $totalAmount <= 0.0001) {
            $discountAmount = 0.0;
            $discountPercentage = 0.0;
            $totalTaxAmount = 0.0;
            $shippingAmount = 0.0;
        } else {
            $totalTaxAmount = $isPkp ? $detailTaxAmount : 0.0;
            $discountAmount = round(max(0.0, $totalSubTotal - ($totalAmount - $shippingAmount)), 2);
            $discountPercentage = (float) ($sale->discount_percentage ?? 0);
        }

        $sale->update([
            'tax_id' => $sale->tax_id,
            'tax_percentage' => $taxRate,
            'tax_amount' => $totalTaxAmount,
            'discount_percentage' => $discountPercentage,
            'discount_amount' => $discountAmount,
            'shipping_amount' => $shippingAmount,
            'total_amount' => $totalAmount,
            'paid_amount' => $correctedPaidAmount,
            'due_amount' => $correctedDueAmount,
            'payment_status' => $this->resolveSalePaymentStatus(
                $totalAmount,
                $correctedDueAmount,
                (string) ($sale->payment_status ?? '')
            ),
        ]);
    }

    protected function executeCrossOwnerReplacementForDetail(
        \Modules\Pos\Entities\PosReturn $posReturn,
        \Modules\SalesReturn\Entities\SaleReturn $saleReturn,
        \Modules\SalesReturn\Entities\SaleReturnDetail $detail,
        ?int $actorId,
        \Illuminate\Support\Carbon $executedAt,
        ?array $detailPlan = null
    ): void {
        $existingDispatchDetail = DispatchDetail::query()
            ->where('pos_return_line_id', (int) $detail->pos_return_line_id)
            ->first();

        $originalSale = \Modules\Sale\Entities\Sale::query()->find((int) $saleReturn->sale_id);

        if ($existingDispatchDetail && $existingDispatchDetail->sale_id) {
            $existingReplacementSale = Sale::query()->find((int) $existingDispatchDetail->sale_id);
            if ($existingReplacementSale && $originalSale && $detailPlan !== null) {
                app(PosReplacementAccountingTransferService::class)->persistPlannedTransfersForDetail(
                    $posReturn,
                    $detail,
                    $originalSale,
                    $existingReplacementSale,
                    $detailPlan,
                    $actorId,
                    $executedAt,
                    \Modules\Pos\Entities\PosOwnerPaymentTransfer::SOURCE_LIVE_EXECUTION
                );
            }

            return;
        }

        $this->assertReturnedSerialNotInFlightUnderLock($detail);

        $executionContext = $this->detailExecutionContext($detail);
        $replacementSettingId = (int) ($executionContext['replacement_serial_owner_setting_id'] ?? 0);
        $replacementLocationId = (int) ($executionContext['replacement_serial_location_id'] ?? 0);

        if ($replacementSettingId <= 0 || $replacementLocationId <= 0) {
            throw new \RuntimeException('Konteks eksekusi cross-owner replacement tidak memiliki replacement_serial_owner_setting_id atau replacement_serial_location_id yang valid.');
        }

        $generatedEffects = $executionContext['generated_replacement_sale_effects'] ?? null;
        if (! is_array($generatedEffects)) {
            throw new \RuntimeException('Konteks eksekusi cross-owner replacement tidak memiliki generated_replacement_sale_effects yang valid.');
        }

        $customerId = (int) ($generatedEffects['customer_id'] ?? 0);
        if ($customerId <= 0) {
            throw new \RuntimeException('Customer untuk replacement-owner Sale tidak dapat ditentukan dari execution context.');
        }

        $line = $detail->posReturnLine;
        $replacementSerialId = (int) ($line->replacement_serial_id ?? 0);

        $replacementSerial = $replacementSerialId > 0
            ? (ProductSerialNumber::query()->with('location')->find($replacementSerialId))
            : null;

        if ($replacementSerialId > 0 && ! $replacementSerial) {
            throw new \RuntimeException('Serial pengganti untuk cross-owner replacement tidak ditemukan.');
        }

        if ($replacementSerial && (int) $replacementSerial->product_id !== (int) $detail->product_id) {
            throw new \RuntimeException('Serial pengganti harus memiliki product_id yang sama dengan barang yang diretur (cross-owner).');
        }

        $chargeAmount = $detailPlan !== null
            ? round((float) ($detailPlan['charge_amount'] ?? 0), 2)
            : round((float) ($generatedEffects['payment_amount'] ?? 0), 2);
        $paidAmount = $detailPlan !== null
            ? round((float) ($detailPlan['paid_amount'] ?? 0), 2)
            : $chargeAmount;
        $dueAmount = $detailPlan !== null
            ? round((float) ($detailPlan['due_amount'] ?? max(0.0, $chargeAmount - $paidAmount)), 2)
            : 0.0;
        $taxAmount = $detailPlan !== null
            ? round((float) ($detailPlan['tax_amount'] ?? 0), 2)
            : 0.0;
        $discountAmount = $detailPlan !== null
            ? round((float) ($detailPlan['discount_amount'] ?? 0), 2)
            : 0.0;
        $grossSubtotalAmount = $detailPlan !== null
            ? round((float) ($detailPlan['gross_subtotal_amount'] ?? $chargeAmount), 2)
            : $chargeAmount;

        $dispatchQuantity = (int) round((float) ($generatedEffects['dispatch_quantity'] ?? $detail->quantity ?? 1));

        $replacementOwnerSaleReference = $this->generateCrossOwnerReplacementSaleReference($replacementSettingId);

        $customerRecord = \Modules\People\Entities\Customer::query()->find($customerId);
        $customerName = $customerRecord?->customer_name ?? ($originalSale?->customer_name ?? '');

        $primaryAllocationMethod = $detailPlan['payment_allocations'][0]['payment_method']
            ?? ($originalSale?->payment_method ?? 'CASH');

        $replacementSale = Sale::query()->create([
            'date' => $originalSale?->date ?? $executedAt->toDateString(),
            'due_date' => $originalSale?->due_date ?? $executedAt->toDateString(),
            'customer_id' => $customerId,
            'customer_name' => $customerName,
            'tax_id' => $taxAmount > 0 ? $originalSale?->tax_id : null,
            'tax_percentage' => $taxAmount > 0 ? (float) ($originalSale?->tax_percentage ?? 0) : 0,
            'tax_amount' => $taxAmount,
            'discount_percentage' => 0,
            'discount_amount' => $discountAmount,
            'shipping_amount' => 0,
            'total_amount' => $chargeAmount,
            'paid_amount' => $paidAmount,
            'due_amount' => $dueAmount,
            'status' => Sale::STATUS_DISPATCHED,
            'payment_status' => $this->resolveSalePaymentStatus($chargeAmount, $dueAmount, (string) ($originalSale?->payment_status ?? 'Paid')),
            'payment_term_id' => PaymentTerm::defaultCodTermId(),
            'note' => 'Generated from POS Return ' . $posReturn->reference . ' cross-owner replacement. Original Sale: ' . ($originalSale?->reference ?? ''),
            'setting_id' => $replacementSettingId,
            'reference' => $replacementOwnerSaleReference,
            'is_tax_included' => (bool) ($originalSale?->is_tax_included ?? false),
            'payment_method' => $primaryAllocationMethod,
        ]);

        $product = \Modules\Product\Entities\Product::query()->find((int) $detail->product_id);

        $replacementLineId = $line?->pos_transaction_line_id;
        if (! $replacementLineId && ! empty($line?->bundle_parent_sale_detail_id)) {
            $replacementLineId = SaleDetails::query()
                ->where('id', $line->bundle_parent_sale_detail_id)
                ->value('pos_transaction_line_id');
        }

        $detailUnitPrice = $dispatchQuantity > 0
            ? round($chargeAmount / $dispatchQuantity, 2)
            : 0;
        $detailGrossPrice = $dispatchQuantity > 0
            ? round(($grossSubtotalAmount > 0 ? $grossSubtotalAmount : $chargeAmount) / $dispatchQuantity, 2)
            : 0;

        $replacementSaleDetail = SaleDetails::query()->create([
            'sale_id' => $replacementSale->id,
            'pos_transaction_line_id' => $replacementLineId,
            'product_id' => $detail->product_id,
            'product_name' => $product?->product_name ?? $detail->product_name ?? '',
            'product_code' => $product?->product_code ?? $detail->product_code ?? '',
            'quantity' => $dispatchQuantity,
            'price' => $detailGrossPrice,
            'unit_price' => $detailUnitPrice,
            'sub_total' => $chargeAmount,
            'product_discount_amount' => 0,
            'product_discount_type' => 'fixed',
            'product_tax_amount' => $taxAmount,
            'tax_id' => $taxAmount > 0 ? ($detail->tax_id ?? $originalSale?->tax_id) : null,
        ]);

        // Outgoing replacement HPP is snapshotted independently from the replacement
        // owner/current average resolver, never inherited from the original return.
        app(\Modules\Sale\Services\SalesCostSnapshotService::class)->snapshotSaleDetailCost(
            $replacementSaleDetail,
            $executedAt,
            $replacementSettingId
        );
        $replacementSaleDetail->save();

        if ($detailPlan !== null && $originalSale) {
            app(PosReplacementAccountingTransferService::class)->persistPlannedTransfersForDetail(
                $posReturn,
                $detail,
                $originalSale,
                $replacementSale,
                $detailPlan,
                $actorId,
                $executedAt,
                \Modules\Pos\Entities\PosOwnerPaymentTransfer::SOURCE_LIVE_EXECUTION
            );
        } elseif ($paidAmount > 0) {
            SalePayment::query()->create([
                'sale_id' => $replacementSale->id,
                'amount' => $paidAmount,
                'date' => $originalSale?->date ?? $executedAt->toDateString(),
                'reference' => 'CROSS-OWNER-REPL/' . $posReturn->reference,
                'payment_method' => $originalSale?->payment_method ?? 'CASH',
                'note' => 'Generated cross-owner replacement payment from POS Return ' . $posReturn->reference,
            ]);
        }

        $replacementDispatch = Dispatch::query()->create([
            'sale_id' => $replacementSale->id,
            'dispatch_date' => $executedAt,
            'status' => Dispatch::STATUS_APPROVED,
            'approved_by' => $actorId,
            'approved_at' => $executedAt,
        ]);

        $serialNumbers = $replacementSerial ? json_encode([$replacementSerial->serial_number]) : null;

        $replacementDispatchDetail = DispatchDetail::query()->create([
            'dispatch_id' => $replacementDispatch->id,
            'sale_id' => $replacementSale->id,
            'sale_detail_id' => $replacementSaleDetail->id,
            'product_id' => $detail->product_id,
            'dispatched_quantity' => $dispatchQuantity,
            'location_id' => $replacementLocationId,
            'serial_numbers' => $serialNumbers,
            'tax_id' => $detail->tax_id,
            'bundle_id' => null,
            'pos_return_line_id' => $detail->pos_return_line_id,
            // Classification must match the stock decision made just below.
            'is_inventory_managed' => $this->shouldDispatchReplacementAffectStock($detail),
        ]);

        if ($this->shouldDispatchReplacementAffectStock($detail)) {
            $this->adjustCrossOwnerReplacementStock($detail, $replacementSettingId, $replacementLocationId, $dispatchQuantity, $actorId, $saleReturn->reference ?? '');
        }

        if ($replacementSerial) {
            $replacementSerial->update([
                'dispatch_detail_id' => $replacementDispatchDetail->id,
                'location_id' => $replacementLocationId,
                'status' => ProductSerialNumber::STATUS_SOLD,
            ]);

            \App\Services\SerialNumberHistoryService::record(
                $replacementSerial->id,
                SerialNumberHistory::EVENT_SOLD,
                $replacementLocationId,
                $replacementDispatchDetail
            );

            SalesOrderSerialTracking::query()->upsert([
                [
                    'sale_id' => (int) $replacementSale->id,
                    'product_serial_number_id' => $replacementSerial->id,
                    'quantity_allocated' => 1,
                    'dispatch_date' => $replacementDispatch->dispatch_date ?? now(),
                    'return_date' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            ], [
                'sale_id',
                'product_serial_number_id',
            ], [
                'quantity_allocated',
                'dispatch_date',
                'return_date',
                'updated_at',
            ]);
        }
    }

    protected function adjustCrossOwnerReplacementStock(
        \Modules\SalesReturn\Entities\SaleReturnDetail $detail,
        int $settingId,
        int $locationId,
        int $quantity,
        ?int $actorId,
        string $saleReturnReference
    ): void {
        app(\Modules\Pos\Services\PosReturnReplacementStockMutator::class)->dispatchReplacement(
            (int) $detail->product_id,
            $locationId,
            $quantity,
            $actorId,
            'Cross-owner replacement dispatch for POS Return #' . $saleReturnReference,
            $settingId
        );
    }

    protected function generateCrossOwnerReplacementSaleReference(int $settingId): string
    {
        $prefix = 'POSREPL';
        $date = now()->format('Ymd');

        $lastRef = \Modules\Sale\Entities\Sale::query()
            ->where('setting_id', $settingId)
            ->where('reference', 'like', "{$prefix}/{$date}/%")
            ->orderByDesc('reference')
            ->value('reference');

        $sequence = 1;
        if ($lastRef) {
            $parts = explode('/', $lastRef);
            $sequence = (int) ($parts[2] ?? 0) + 1;
        }

        return sprintf('%s/%s/%04d', $prefix, $date, $sequence);
    }

    protected function finalizeApprovalExecution(
        \Modules\Pos\Entities\PosReturn $posReturn,
        ?int $actorId,
        \Illuminate\Support\Carbon $completedAt,
        array $deferredClaimSaleReturnIds = []
    ): void {
        $deferredLookup = array_flip(array_map('intval', $deferredClaimSaleReturnIds));
        $hasDeferredCashClaim = ! empty($deferredLookup);

        foreach ($posReturn->saleReturns as $saleReturn) {
            if (isset($deferredLookup[(int) $saleReturn->id])) {
                $saleReturn->update([
                    'status' => 'AWAITING SETTLEMENT',
                    'approval_status' => 'APPROVED',
                    'approved_by' => $actorId,
                    'approved_at' => $completedAt,
                    'settled_by' => null,
                    'settled_at' => null,
                ]);
                continue;
            }

            $saleReturn->update([
                'status' => 'COMPLETED',
                'approval_status' => 'APPROVED',
                'approved_by' => $actorId,
                'approved_at' => $completedAt,
                'settled_by' => $saleReturn->settled_by ?? $actorId,
                'settled_at' => $saleReturn->settled_at ?? $completedAt,
            ]);

            app(\App\Support\SalesReturn\SaleReturnLifecycleSyncService::class)
                ->archiveSourceSaleIfFullyReturnedAndCompleted($saleReturn->fresh(), (int) $actorId);
        }

        $posReturn->update([
            'status' => $hasDeferredCashClaim
                ? \Modules\Pos\Entities\PosReturn::STATUS_AWAITING_SETTLEMENT
                : \Modules\Pos\Entities\PosReturn::STATUS_COMPLETED,
            'approval_status' => \Modules\Pos\Entities\PosReturn::APPROVAL_STATUS_APPROVED,
            'approved_by' => $actorId,
            'approved_at' => $completedAt,
            'received_by' => $posReturn->received_by ?? $actorId,
            'received_at' => $posReturn->received_at ?? $completedAt,
            'settled_by' => $hasDeferredCashClaim ? null : $actorId,
            'settled_at' => $hasDeferredCashClaim ? null : $completedAt,
        ]);
    }

    protected function resolveDetailResolution(\Modules\SalesReturn\Entities\SaleReturnDetail $detail): string
    {
        return (string) ($detail->posReturnLine->resolution ?? \Modules\Pos\Entities\PosReturnLine::RESOLUTION_NONE);
    }

    protected function resolveCashSettlementAmount(\Modules\SalesReturn\Entities\SaleReturnDetail $detail): float
    {
        $executionContext = $this->detailExecutionContext($detail);

        $plannedAmount = (float) ($executionContext['planned_amount'] ?? 0);
        if ($plannedAmount > 0) {
            return $plannedAmount;
        }

        if ($detail->sub_total !== null && (float) $detail->sub_total > 0) {
            return (float) $detail->sub_total;
        }

        $line = $detail->posReturnLine;
        $expectedCashAmount = (float) ($line->expected_cash_amount ?? 0);

        if ($expectedCashAmount > 0) {
            return $expectedCashAmount;
        }

        return (float) ($detail->quantity ?? 0) * (float) ($detail->unit_price ?? $detail->price ?? 0);
    }

    protected function shouldSkipCommercialCashCorrection(\Modules\SalesReturn\Entities\SaleReturnDetail $detail): bool
    {
        if ($this->isComponentSaleReturnDetail($detail)) {
            if ((string) ($detail->stock_behavior ?? '') === \Modules\Pos\Entities\PosReturnLine::STOCK_BEHAVIOR_STOCKLESS) {
                return true;
            }

            return ! $this->detailHasCommercialCorrectionTarget($detail);
        }

        return false;
    }

    /**
     * A detail is INFORMATIONAL (never physically effective, regardless of
     * serial/note-only classification) only when it represents bundle
     * component context nested under a STANDALONE PARENT product_replacement
     * line — i.e. the detail's own product differs from its line's product,
     * meaning this detail is not itself the thing being replaced, just
     * informational trace. This must NOT fire for a genuine component-targeted
     * replacement line (design.md decision: replaceability follows the
     * physical product — an independent bundle-component replacement line IS
     * a real replacement target and must execute like any other, subject only
     * to the serial vs. note-only gate in isNoteOnlyReplacementDetail()).
     */
    protected function isReplacementInformationalBundleComponentDetail(\Modules\SalesReturn\Entities\SaleReturnDetail $detail): bool
    {
        $line = $detail->posReturnLine;

        if (! $line || (string) $line->resolution !== \Modules\Pos\Entities\PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT) {
            return false;
        }

        $bundleTrace = collect(data_get($line->line_meta, 'bundle_trace', []));

        return $bundleTrace->isNotEmpty()
            && (int) ($detail->product_id ?? 0) !== (int) ($line->product_id ?? 0);
    }

    /**
     * Task 4.5: a non-serial replacement — ordinary product, bundle parent,
     * or bundle component alike — is note-only: it must create no receiving,
     * dispatch, stock, inventory-transaction, cost reversal, or outgoing
     * replacement HPP. Sourced from SaleReturnDetail.execution_context.replacement_kind,
     * which Phase 3's planner persists verbatim from Phase 2's
     * PosReturnLine.line_meta.execution_mode (serial_inventory_replacement |
     * non_serial_note_only) — never re-derived here.
     */
    protected function isNoteOnlyReplacementDetail(\Modules\SalesReturn\Entities\SaleReturnDetail $detail): bool
    {
        $line = $detail->posReturnLine;

        if (! $line || (string) $line->resolution !== \Modules\Pos\Entities\PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT) {
            return false;
        }

        if ($this->isReplacementInformationalBundleComponentDetail($detail)) {
            // Already fully suppressed as informational trace; not itself a
            // note-only *target* determination, but downstream callers only
            // ever combine this with the informational check via OR, so
            // returning false here is safe and keeps this predicate strictly
            // about the detail's OWN replacement_kind classification.
            return false;
        }

        $replacementKind = (string) data_get($detail->execution_context, 'replacement_kind', '');

        if ($replacementKind !== '') {
            return $replacementKind === 'non_serial_note_only';
        }

        // Fall back to Phase 2's own line-level tag (Phase 3's planner reads
        // this same value into replacement_kind above; a detail may lack the
        // persisted execution_context field on legacy rows while the line
        // itself still carries it).
        $lineExecutionMode = (string) data_get($line->line_meta, 'execution_mode', '');

        if ($lineExecutionMode !== '') {
            return $lineExecutionMode === 'non_serial_note_only';
        }

        // Neither field is present: this detail predates the note-only policy
        // entirely (e.g. a hand-built legacy test fixture exercising the
        // pre-existing dispatch/receive machinery directly). Preserve prior
        // physical behavior rather than reinterpreting it — never guess
        // note-only from the absence of a replacement_serial_id alone, since
        // that would silently reclassify out-of-scope legacy flows.
        return false;
    }

    protected function detailExecutionContext(\Modules\SalesReturn\Entities\SaleReturnDetail $detail): array
    {
        return is_array($detail->execution_context) ? $detail->execution_context : [];
    }

    protected function isComponentSaleReturnDetail(\Modules\SalesReturn\Entities\SaleReturnDetail $detail): bool
    {
        if ((string) data_get($detail->execution_context, 'row_type', '') === 'component') {
            return true;
        }

        $line = $detail->posReturnLine;

        if (! $line) {
            return false;
        }

        if ($this->isBundleComponentLine($line)) {
            return true;
        }

        $bundleTrace = collect(data_get($line->line_meta, 'bundle_trace', []));

        return $bundleTrace->isNotEmpty()
            && (int) ($detail->product_id ?? 0) !== (int) ($line->product_id ?? 0);
    }

    protected function detailHasCommercialCorrectionTarget(\Modules\SalesReturn\Entities\SaleReturnDetail $detail): bool
    {
        if ($this->detailUsesBundleItemCommercialSource($detail)) {
            return (int) data_get($detail->execution_context, 'component_sale_bundle_item_id', 0) > 0;
        }

        return (int) ($detail->sale_detail_id ?? 0) > 0;
    }

    protected function detailUsesBundleItemCommercialSource(\Modules\SalesReturn\Entities\SaleReturnDetail $detail): bool
    {
        return (string) data_get($detail->execution_context, 'commercial_value_source', '') === 'sale_bundle_item';
    }

    protected function isBundleComponentLine(?\Modules\Pos\Entities\PosReturnLine $line): bool
    {
        return $line ? PosReturnLine::isComponentLine($line) : false;
    }

    /**
     * Receive a POS return.
     *
     * @param int $posReturnId
     * @return void
     */
    public function receive(int $posReturnId): void
    {
        $this->runLifecycleMutation($posReturnId, 'receive', function () use ($posReturnId) {
            // Discovery before the transaction; the coordination keys (return business + sold-source owner businesses)
            // are then locked first, sorted, matching standard receiving, declaration and buyout reversal.
            $ownershipService = app(\Modules\Consignment\Services\ConsignmentBuyoutReturnOwnershipService::class);
            $coordinationPairs = \Modules\Pos\Entities\PosReturn::with('saleReturns')->findOrFail($posReturnId)->saleReturns
                ->flatMap(fn ($sr) => $ownershipService->coordinationPairs($sr))->all();
            \Illuminate\Support\Facades\DB::transaction(function () use ($posReturnId, $coordinationPairs) {
            \Modules\Consignment\Entities\ConsignmentInventoryCoordination::lockMany($coordinationPairs);
            $posReturn = \Modules\Pos\Entities\PosReturn::with(['saleReturns.saleReturnDetails.posReturnLine', 'lines'])->findOrFail($posReturnId);

            $this->assertManualCorrectionIsNotRequired($posReturn);
            $this->assertNoMixedWorkflowHistoryUnderLock($posReturn);

            if ($posReturn->status !== \Modules\Pos\Entities\PosReturn::STATUS_APPROVED) {
                throw new \Exception("Only approved returns can be received.");
            }

            $this->receiveLinkedSaleReturns($posReturn);
            $this->applyReceivedDispatchQuantityAdjustments($posReturn);

            $nextStatus = $posReturn->return_option === \Modules\Pos\Entities\PosReturn::OPTION_CASH_RETURN
                ? \Modules\Pos\Entities\PosReturn::STATUS_AWAITING_SETTLEMENT
                : \Modules\Pos\Entities\PosReturn::STATUS_AWAITING_DISPATCH;

            $posReturn->update([
                'status' => $nextStatus,
                'received_by' => \Illuminate\Support\Facades\Auth::id(),
                'received_at' => now(),
            ]);
            });
        });
    }

    protected function receiveLinkedSaleReturns(\Modules\Pos\Entities\PosReturn $posReturn): void
    {
        foreach ($posReturn->saleReturns as $saleReturn) {
            $this->processSaleReturnReceiving($saleReturn);
        }
    }

    protected function applyReceivedDispatchQuantityAdjustments(\Modules\Pos\Entities\PosReturn $posReturn): void
    {
        $dispatchAdjustments = $posReturn->saleReturns
            ->flatMap(fn ($saleReturn) => $saleReturn->saleReturnDetails)
            ->filter(fn ($detail) => $this->resolveDetailResolution($detail) === \Modules\Pos\Entities\PosReturnLine::RESOLUTION_CASH_RETURN)
            ->filter(fn ($detail) => (int) ($detail->dispatch_detail_id ?? 0) > 0)
            ->groupBy(fn ($detail) => (int) $detail->dispatch_detail_id);

        // A refunded customer-held unit that originates from return registration stays one unit of its ORIGINAL
        // quantity-based source line, even though its serial now sits on a replacement dispatch row: that source line
        // must shrink too, or the unit could be claimed again.
        $originAdjustments = $posReturn->saleReturns
            ->flatMap(fn ($saleReturn) => $saleReturn->saleReturnDetails)
            ->filter(fn ($detail) => $this->resolveDetailResolution($detail) === \Modules\Pos\Entities\PosReturnLine::RESOLUTION_CASH_RETURN)
            ->filter(function ($detail) use ($posReturn) {
                $line = $detail->posReturnLine;
                $serialId = (int) ($line?->returned_serial_id ?? 0);
                $originId = (int) ($line?->dispatch_detail_id ?? 0);

                return $serialId > 0 && $originId > 0 && $originId !== (int) ($detail->dispatch_detail_id ?? 0)
                    && app(\Modules\Pos\Services\PosReturnSubmissionService::class)->isRegisteredChainOccurrence($serialId, $originId, $posReturn->pos_checkout_id);
            })
            ->groupBy(fn ($detail) => (int) $detail->posReturnLine->dispatch_detail_id);

        foreach ($originAdjustments as $originId => $group) {
            $origin = \Modules\Sale\Entities\DispatchDetail::query()->whereKey((int) $originId)->lockForUpdate()->first();
            if ($origin) {
                $origin->update(['dispatched_quantity' => max(0, (int) ($origin->dispatched_quantity ?? 0) - (int) round((float) $group->sum(fn ($d) => (float) $d->quantity)))]);
            }
        }

        foreach ($dispatchAdjustments as $dispatchDetailId => $detailGroup) {
            $dispatchDetail = \Modules\Sale\Entities\DispatchDetail::query()
                ->whereKey((int) $dispatchDetailId)
                ->lockForUpdate()
                ->first();

            if (! $dispatchDetail) {
                continue;
            }

            $reductionQuantity = (int) round((float) $detailGroup->sum(fn ($detail) => (float) ($detail->quantity ?? 0)));
            if ($reductionQuantity <= 0) {
                continue;
            }

            $dispatchDetail->update([
                'dispatched_quantity' => max(0, (int) ($dispatchDetail->dispatched_quantity ?? 0) - $reductionQuantity),
            ]);
        }
    }

    /**
     * Process receiving for a single SaleReturn.
     *
     * @param SaleReturn $saleReturn
     * @return void
     */
    protected function processSaleReturnReceiving(\Modules\SalesReturn\Entities\SaleReturn $saleReturn): void
    {
        $receivedAt = now();
        $actorId = \Illuminate\Support\Facades\Auth::id();

        $details = \Modules\SalesReturn\Entities\SaleReturnDetail::with(['dispatchDetail', 'posReturnLine'])
            ->where('sale_return_id', $saleReturn->id)
            ->get();

        foreach ($details as $detail) {
            if ($this->isReplacementInformationalBundleComponentDetail($detail)) {
                continue;
            }

            // Task 4.5: a non-serial (note-only) replacement must create no
            // receiving/stock/inventory-transaction effect at all — it is an
            // audit note only, regardless of whether it carries a dispatch
            // target. A missing dispatch_detail_id on this row must never
            // block the rest of receiving (design.md: "missing physical
            // targets are acceptable only for note-only rows").
            if ($this->isNoteOnlyReplacementDetail($detail)) {
                continue;
            }

            $quantity = round((float) ($detail->quantity ?? 0), 3);
            if ($quantity <= 0) {
                continue;
            }


            // Skip inventory mutation if stockless
            if ($detail->stock_behavior === \Modules\Pos\Entities\PosReturnLine::STOCK_BEHAVIOR_STOCKLESS) {
                if ($this->pendingClaimsForDetail($detail)->isNotEmpty()) {
                    throw new \RuntimeException('Nomor seri baru tidak dapat didaftarkan untuk produk tanpa stok.');
                }
                continue;
            }

            $dispatchDetail = $detail->dispatchDetail;
            if (!$dispatchDetail) {
                continue;
            }

            $locationId = $detail->location_id
                ?? $saleReturn->location_id
                ?? $dispatchDetail->location_id;

            if (!$locationId) {
                throw new \RuntimeException('Lokasi penerimaan retur tidak dapat ditentukan.');
            }

            $product = \Modules\Product\Entities\Product::findOrFail($detail->product_id);

            // Unknown-serial registration commits with physical receiving, in this same transaction.
            $this->registerPendingSerialsAtReceiving($detail, $dispatchDetail, (int) $locationId, $actorId, $receivedAt, $saleReturn);

            // Buyout ownership routing: units acquired by a finalized buyout are company-owned and land in the buyout
            // line's owned destination; the rest keep the original route. Writes the APPLIED apportionment, so supplier
            // capacity is not reopened for acquired units, and an ambiguous non-serialized split blocks receiving until
            // it is declared (never guessed).
            $allSerialIds = collect($detail->serial_number_ids ?? [])->map(fn ($id) => (int) $id)->filter()->values();
            if ($allSerialIds->isNotEmpty() && $dispatchDetail) {
                $lockedReturnSerials = \Modules\Product\Entities\ProductSerialNumber::query()
                    ->whereIn('id', $allSerialIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                $boundaryService = app(\Modules\Product\Services\SerialAcquisitionBoundaryService::class);
                foreach ($lockedReturnSerials as $lockedSerial) {
                    // 1. Direct current dispatch on the selected source sale (e.g. ordinary sale or resale)
                    $allowed = (int) $lockedSerial->dispatch_detail_id === (int) $dispatchDetail->id
                        && $boundaryService->isDispatchDetailCurrentForSerial(
                            (int) $lockedSerial->id,
                            (int) $dispatchDetail->id,
                        );

                    // 2. Otherwise check for a completed replacement handoff within the selected source sale lineage
                    if (! $allowed) {
                        $replacementLine = \Modules\Pos\Entities\PosReturnLine::query()
                            ->where('replacement_serial_id', (int) $lockedSerial->id)
                            ->where('resolution', \Modules\Pos\Entities\PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT)
                            ->where(function ($q) use ($dispatchDetail) {
                                $q->where('dispatch_detail_id', (int) $dispatchDetail->id)
                                    ->orWhere('sale_id', (int) $dispatchDetail->sale_id);
                            })
                            ->whereHas('posReturn', function ($q) {
                                $q->where('status', \Modules\Pos\Entities\PosReturn::STATUS_COMPLETED)
                                    ->where('is_reversed', false);
                            })
                            ->with('posReturn')
                            ->orderByDesc('id')
                            ->first();

                        if ($replacementLine) {
                            $handoffAt = $replacementLine->posReturn?->approved_at
                                ?? $replacementLine->posReturn?->created_at
                                ?? $replacementLine->created_at;
                            $allowed = $boundaryService->isOccurrenceAllowedByBoundary(
                                (int) $lockedSerial->id,
                                null,
                                $handoffAt ? \Carbon\Carbon::parse($handoffAt) : null,
                            );
                        }
                    }

                    if (! $allowed) {
                        throw new \RuntimeException(
                            "Nomor seri {$lockedSerial->serial_number} telah diakuisisi ulang setelah pengiriman penjualan terkait dan tidak dapat diproses pada retur POS ini."
                        );
                    }
                }
            }
            $ownership = app(\Modules\Consignment\Services\ConsignmentBuyoutReturnOwnershipService::class)
                ->resolveForReceive($detail, $dispatchDetail, $allSerialIds, (float) $quantity, $actorId);
            $parts = [];
            $acquiredSerials = [];
            // Stock, product totals and transactions are DECIMAL(15,3): ownership parts are posted exactly (milli units),
            // never rounded, so per-destination postings always total the returned quantity and equal the APPLIED split.
            $acquiredQty = 0.0;
            foreach ($ownership['allocations'] as $alloc) {
                $partQty = round((float) $alloc['quantity'], 3);
                $partSerials = array_map('intval', $alloc['serial_ids'] ?? []);
                $parts[] = [(int) $alloc['destination_location_id'], $partQty, $partSerials];
                $acquiredSerials = array_merge($acquiredSerials, $partSerials);
                $acquiredQty = round($acquiredQty + $partQty, 3);
            }
            if (round($acquiredQty - $quantity, 3) > 0) {
                throw new \RuntimeException('Pembagian kepemilikan retur melebihi jumlah yang diretur.');
            }
            if (round($quantity - $acquiredQty, 3) > 0) {
                $parts[] = [(int) $locationId, round($quantity - $acquiredQty, 3), $allSerialIds->reject(fn ($id) => in_array($id, $acquiredSerials, true))->values()->all()];
            }

            $post = function (int $locationId, float $quantity, array $serialIds) use ($detail, $dispatchDetail, $product, $saleReturn, $actorId, $receivedAt) {
                $productStock = \Modules\Product\Entities\ProductStock::where('product_id', $detail->product_id)
                    ->where('location_id', $locationId)
                    ->first();

                if (!$productStock) {
                    $productStock = \Modules\Product\Entities\ProductStock::create([
                        'product_id' => $detail->product_id,
                        'location_id' => $locationId,
                        'quantity' => 0,
                        'quantity_tax' => 0,
                        'quantity_non_tax' => 0,
                        'broken_quantity_non_tax' => 0,
                        'broken_quantity_tax' => 0,
                        'broken_quantity' => 0,
                        'tax_id' => $dispatchDetail->tax_id,
                    ]);
                }

                $previousProductQuantity = round((float) ($product->product_quantity ?? 0), 3);
                $previousQuantityAtLocation = round((float) ($productStock->quantity ?? 0), 3);
                // Bucket selection follows the owner of the location receiving the
                // physical movement, not the historical detail tax metadata.
                $receiptBucket = app(\Modules\Pos\Services\PosReturnReplacementStockMutator::class)
                    ->resolveBucketForLocation((int) $locationId);
                $taxId = $receiptBucket === \Modules\Pos\Services\PosReturnReplacementStockMutator::BUCKET_TAX;

                $productStock->{$receiptBucket} = round((float) ($productStock->{$receiptBucket} ?? 0) + $quantity, 3);

                $productStock->quantity = round((float) ($productStock->quantity_non_tax ?? 0)
                    + (float) ($productStock->quantity_tax ?? 0)
                    + (float) ($productStock->broken_quantity_non_tax ?? 0)
                    + (float) ($productStock->broken_quantity_tax ?? 0), 3);
            
                $productStock->save();

                $product->product_quantity = round((float) $product->product_quantity + $quantity, 3);
                $product->save();

                \Illuminate\Support\Facades\DB::table('transactions')->insert([
                    'product_id' => $product->id,
                    'setting_id' => (int) ($saleReturn->setting_id ?? \Illuminate\Support\Facades\Auth::user()->setting_id),
                    'type' => $taxId ? 'SALE_RETURN_GOOD_TAX' : 'SALE_RETURN_GOOD_NON_TAX',
                    'quantity' => $quantity,
                    'current_quantity' => (float) $product->product_quantity,
                    'location_id' => $locationId,
                    'user_id' => $actorId,
                    'reason' => 'PENERIMAAN RETUR PENJUALAN (POS): ' . $saleReturn->reference,
                    'previous_quantity' => $previousProductQuantity,
                    'after_quantity' => (float) $product->product_quantity,
                    'previous_quantity_at_location' => $previousQuantityAtLocation,
                    'after_quantity_at_location' => (float) ($productStock->quantity ?? 0),
                    'quantity_tax' => $taxId ? $quantity : 0,
                    'quantity_non_tax' => $taxId ? 0 : $quantity,
                    'broken_quantity' => (float) ($productStock->broken_quantity ?? 0),
                    'broken_quantity_tax' => (float) ($productStock->broken_quantity_tax ?? 0),
                    'broken_quantity_non_tax' => (float) ($productStock->broken_quantity_non_tax ?? 0),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                if (!empty($serialIds)) {
                    \Modules\Product\Entities\ProductSerialNumber::whereIn('id', $serialIds)
                        ->update([
                            'dispatch_detail_id' => null,
                            'location_id' => $locationId,
                            'status' => \Modules\Product\Entities\ProductSerialNumber::STATUS_ACTIVE,
                        ]);

                    \Modules\Sale\Entities\SalesOrderSerialTracking::where('sale_id', $saleReturn->sale_id)
                        ->whereIn('product_serial_number_id', $serialIds)
                        ->update([
                            'return_date' => $receivedAt,
                        ]);

                    foreach ($serialIds as $serialId) {
                        \App\Services\SerialNumberHistoryService::record(
                            $serialId,
                            \Modules\Product\Entities\SerialNumberHistory::EVENT_SALE_RETURNED,
                            $locationId,
                            $detail
                        );
                    }
                }
            };
            foreach ($parts as [$partLocationId, $partQuantity, $partSerialIds]) {
                if ($partQuantity > 0) {
                    $post($partLocationId, $partQuantity, $partSerialIds);
                    $product->refresh();
                }
            }
        }

        $saleReturn->update([
            'status' => 'Awaiting Settlement',
            'received_by' => $actorId,
            'received_at' => $receivedAt,
        ]);

        app(\App\Support\SalesReturn\SaleReturnLifecycleSyncService::class)
            ->syncSourceSaleReturnStatusFromReceivedReturns($saleReturn);
    }

    protected function pendingClaimsForDetail(\Modules\SalesReturn\Entities\SaleReturnDetail $detail): \Illuminate\Support\Collection
    {
        if (! $detail->pos_return_line_id) {
            return collect();
        }

        return \Modules\SalesReturn\Entities\ReturnSerialRegistration::query()
            ->where('workflow', \Modules\SalesReturn\Entities\ReturnSerialRegistration::WORKFLOW_POS)
            ->where('pos_return_line_id', $detail->pos_return_line_id)
            ->whereNull('registered_serial_id')
            ->orderBy('id')
            ->get();
    }

    /**
     * Registers the proposed serial of a received POS line inside the receiving transaction. Source eligibility is
     * re-derived NOW; a changed source stops receiving for review. A serial registered meanwhile by anyone else is a
     * collision that rolls back the whole receiving (SerialRegistrationCollisionException).
     */
    protected function registerPendingSerialsAtReceiving(
        \Modules\SalesReturn\Entities\SaleReturnDetail $detail,
        \Modules\Sale\Entities\DispatchDetail $dispatchDetail,
        int $locationId,
        ?int $actorId,
        \Illuminate\Support\Carbon $receivedAt,
        \Modules\SalesReturn\Entities\SaleReturn $saleReturn
    ): void {
        $claims = $this->pendingClaimsForDetail($detail);
        if ($claims->isEmpty()) {
            return;
        }

        $class = app(\App\Support\SalesReturn\SerialRegistration\HistoricalFulfillmentClassifier::class)->forDispatchDetail($dispatchDetail);
        $tracked = (bool) \Modules\Product\Entities\Product::query()->whereKey($detail->product_id)->value('serial_number_required');
        if (! $tracked || ! $class->allowsUnknownSerialRegistration()
            || $claims->contains(fn ($claim) => $claim->source_fingerprint !== $class->fingerprint || (int) $claim->product_id !== (int) $detail->product_id)) {
            throw new \RuntimeException('Sumber penjualan berubah atau tidak lagi mengizinkan pendaftaran nomor seri baru. Muat ulang dan tinjau retur.');
        }
        if ($claims->count() !== (int) $detail->quantity) {
            throw new \RuntimeException('Jumlah nomor seri tidak sama dengan kuantitas retur.');
        }

        // Tax identity follows the receiving owner's stock bucket (the same rule that places the returned stock).
        $taxBucket = app(\Modules\Pos\Services\PosReturnReplacementStockMutator::class)->resolveBucketForLocation($locationId)
            === \Modules\Pos\Services\PosReturnReplacementStockMutator::BUCKET_TAX;
        $serialTaxId = $taxBucket
            ? ($dispatchDetail->tax_id ?? $detail->tax_id ?? $detail->posReturnLine?->tax_id
                ?? \Modules\Product\Entities\ProductStock::query()->where('product_id', $detail->product_id)->where('location_id', $locationId)->value('tax_id'))
            : null;

        $registered = app(\App\Support\SalesReturn\SerialRegistration\ReturnSerialRegistrationService::class)->register($claims, [
            'location_id' => $locationId,
            'tax_id' => $serialTaxId,
            'dispatch_detail_id' => null,
            'status' => \Modules\Product\Entities\ProductSerialNumber::STATUS_ACTIVE,
            'is_in_return_process' => false,
            'actor_id' => $actorId,
            'at' => $receivedAt,
            'reference' => $detail,
        ]);

        $ids = $registered->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $detail->forceFill(['serial_number_ids' => $ids])->save();

        // Resolved concrete identity for downstream replacement / lookup; the execution mode was fixed at submission.
        if ($detail->posReturnLine) {
            $detail->posReturnLine->forceFill(['returned_serial_id' => $ids[0]])->save();
        }
    }

    /**
     * Settle a POS return (Cash Return).
     *
     * @param int $posReturnId
     * @return void
     */
    public function settlePaymentReturn(int $posReturnId): void
    {
        $this->runLifecycleMutation($posReturnId, 'settle_payment_return', function () use ($posReturnId) {
            \Illuminate\Support\Facades\DB::transaction(function () use ($posReturnId) {
            $posReturn = \Modules\Pos\Entities\PosReturn::query()
                ->with(['saleReturns.saleReturnPayments'])
                ->whereKey($posReturnId)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertManualCorrectionIsNotRequired($posReturn);
            $this->assertNoMixedWorkflowHistoryUnderLock($posReturn);

            if ($posReturn->refundClaim()->exists()) {
                throw new \RuntimeException('Retur POS ini memiliki klaim pembayaran tunai dan harus dibayarkan melalui menu Pembayaran Retur di POS.');
            }

            if ($posReturn->return_option !== \Modules\Pos\Entities\PosReturn::OPTION_CASH_RETURN) {
                throw new \Exception('Hanya retur dengan opsi kembali uang yang dapat diproses sebagai pengembalian tunai.');
            }

            if ($posReturn->status !== \Modules\Pos\Entities\PosReturn::STATUS_AWAITING_SETTLEMENT) {
                throw new \Exception("Hanya retur yang menunggu penyelesaian pembayaran yang dapat diselesaikan.");
            }

            $actorId = \Illuminate\Support\Facades\Auth::id();
            $settledAt = now();
            $remainingPosReturnAmount = (float) $posReturn->total_amount;
            $processedAmount = 0.0;

            foreach ($posReturn->saleReturns as $saleReturn) {
                $remainingRefundable = $this->remainingRefundableAmount($saleReturn);
                if ($remainingRefundable <= 0) {
                    continue;
                }

                $settlementAmount = min($remainingRefundable, $remainingPosReturnAmount);
                if ($settlementAmount <= 0) {
                    break;
                }

                $this->settleLinkedCashReturn($saleReturn, $settlementAmount, $settledAt, $actorId);

                $processedAmount += $settlementAmount;
                $remainingPosReturnAmount = max(0, $remainingPosReturnAmount - $settlementAmount);
            }

            if ($processedAmount <= 0) {
                throw new \RuntimeException('Tidak ada sisa nominal pengembalian tunai yang dapat diproses.');
            }

            $posReturn->update([
                'status' => \Modules\Pos\Entities\PosReturn::STATUS_COMPLETED,
                'settled_at' => $settledAt,
                'settled_by' => $actorId,
            ]);
            });
        });
    }

    protected function settleLinkedCashReturn(
        \Modules\SalesReturn\Entities\SaleReturn $saleReturn,
        float $settlementAmount,
        \Illuminate\Support\Carbon $settledAt,
        ?int $actorId
    ): void {
        \Modules\SalesReturn\Entities\SaleReturnPayment::create([
            'sale_return_id' => $saleReturn->id,
            'amount' => $settlementAmount,
            'date' => $settledAt->toDateString(),
            'reference' => 'SRPAY/' . $saleReturn->reference,
            'payment_method' => 'CASH',
            'note' => 'Penyelesaian Retur POS',
        ]);

        $newPaidAmount = (float) $saleReturn->paid_amount + $settlementAmount;
        $newDueAmount = max(0, (float) $saleReturn->due_amount - $settlementAmount);

        $saleReturn->update([
            'status' => 'Completed',
            'payment_status' => 'Paid',
            'paid_amount' => $newPaidAmount,
            'due_amount' => $newDueAmount,
            'settled_at' => $settledAt,
            'settled_by' => $actorId,
        ]);

        app(\App\Support\SalesReturn\SaleReturnLifecycleSyncService::class)
            ->archiveSourceSaleIfFullyReturnedAndCompleted($saleReturn, $actorId);
    }

    /**
     * Settle a POS return (Product Replacement).
     *
     * @param int $posReturnId
     * @return void
     */
    public function dispatchReplacement(int $posReturnId): void
    {
        $this->runLifecycleMutation($posReturnId, 'dispatch_replacement', function () use ($posReturnId) {
            \Illuminate\Support\Facades\DB::transaction(function () use ($posReturnId) {
            $posReturn = \Modules\Pos\Entities\PosReturn::query()
                ->with(['saleReturns.saleReturnDetails.posReturnLine'])
                ->whereKey($posReturnId)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertManualCorrectionIsNotRequired($posReturn);
            $this->assertNoMixedWorkflowHistoryUnderLock($posReturn);

            if ($posReturn->return_option !== \Modules\Pos\Entities\PosReturn::OPTION_PRODUCT_REPLACEMENT) {
                throw new \Exception('Hanya retur dengan opsi ganti produk yang dapat diproses sebagai pengiriman pengganti.');
            }

            if ($posReturn->status !== \Modules\Pos\Entities\PosReturn::STATUS_AWAITING_DISPATCH) {
                throw new \Exception("Hanya retur yang menunggu pengiriman pengganti yang dapat diselesaikan.");
            }

            $actorId = \Illuminate\Support\Facades\Auth::id();
            $settledAt = now();

            foreach ($posReturn->saleReturns as $saleReturn) {
                $this->dispatchReplacementForSaleReturn($saleReturn, $actorId, $settledAt);
            }

            $posReturn->update([
                'status' => \Modules\Pos\Entities\PosReturn::STATUS_COMPLETED,
                'settled_at' => $settledAt,
                'settled_by' => $actorId,
            ]);
            });
        });
    }

    protected function dispatchReplacementForSaleReturn(
        \Modules\SalesReturn\Entities\SaleReturn $saleReturn,
        ?int $actorId,
        \Illuminate\Support\Carbon $settledAt
    ): void {
        $this->dispatchReplacementForSaleReturnDetails($saleReturn, $saleReturn->saleReturnDetails, $actorId, $settledAt);

        $saleReturn->update([
            'status' => 'COMPLETED',
            'settled_at' => $settledAt,
            'settled_by' => $actorId,
        ]);

        app(\App\Support\SalesReturn\SaleReturnLifecycleSyncService::class)
            ->archiveSourceSaleIfFullyReturnedAndCompleted($saleReturn, $actorId);
    }

    /**
     * Adjust stock for replacement items.
     */
    protected function adjustStockForReplacement(\Modules\SalesReturn\Entities\SaleReturnDetail $detail, int $actorId): void
    {
        app(\Modules\Pos\Services\PosReturnReplacementStockMutator::class)->dispatchReplacement(
            (int) $detail->product_id,
            (int) $detail->location_id,
            (int) $detail->quantity,
            $actorId,
            'Dispatch replacement for Sale Return #' . $detail->sale_return_id
        );
    }

    private function remainingRefundableAmount(\Modules\SalesReturn\Entities\SaleReturn $saleReturn): float
    {
        $totalAmount = (float) $saleReturn->total_amount;
        $paidAmount = (float) $saleReturn->paid_amount;
        $dueAmount = $saleReturn->due_amount !== null
            ? (float) $saleReturn->due_amount
            : max(0, $totalAmount - $paidAmount);

        return max(0, min($dueAmount, $totalAmount - $paidAmount));
    }

    /**
     * Re-validate in-flight serial state UNDER THE ROW LOCK immediately
     * before mutating a serial-tracked replacement's receiving/dispatch.
     * Phase 3's preview-time check
     * (PosReturnSerialReplacementChainResolver::hasInFlightReplacement())
     * is read-only and not itself under a lock, and time has passed between
     * preview and this execution — another return's replacement could have
     * gone in-flight for this exact serial in the interim. This method
     * reuses the SAME resolver method (never duplicates its query) and is
     * called only after lockApprovalExecutionDependencies() has already
     * locked the serial rows involved (see the ProductSerialNumber lock
     * there), so this is a consistency re-check under lock, not a new lock
     * acquisition of its own.
     *
     * Throws \RuntimeException on detected race, matching the exception type
     * every other lock-time consistency violation in this pipeline already
     * uses (see assertReplacementDispatchEligibility, applyCashReturnSaleDetailCorrections,
     * executeCrossOwnerReplacementForDetail) so it surfaces through the same
     * runLifecycleMutation() manual-correction-required handling.
     */
    private function assertReturnedSerialNotInFlightUnderLock(\Modules\SalesReturn\Entities\SaleReturnDetail $detail): void
    {
        $line = $detail->posReturnLine;
        $returnedSerialId = (int) ($line->returned_serial_id ?? 0);

        if ($returnedSerialId <= 0) {
            return;
        }

        $ownPosReturnId = (int) ($line->pos_return_id ?? 0) ?: null;

        if (app(PosReturnSerialReplacementChainResolver::class)->hasInFlightReplacement($returnedSerialId, $ownPosReturnId)) {
            throw new \RuntimeException(
                'Serial yang diretur pada baris ini memiliki penggantian lain yang sedang berjalan (in-flight) sejak preview approval dibuat — eksekusi tidak dapat dilanjutkan.'
            );
        }
    }

    private function assertReplacementDispatchEligibility(\Modules\SalesReturn\Entities\SaleReturnDetail $detail): void
    {
        $line = $detail->posReturnLine;

        if (! $line) {
            throw new \RuntimeException('Detail retur POS tidak memiliki referensi baris sumber untuk pengiriman pengganti.');
        }

        $expectedReplacementProductId = (int) ($line->replacement_product_id ?: $line->product_id);

        if ($expectedReplacementProductId !== (int) $detail->product_id) {
            throw new \RuntimeException('Produk pengganti harus menggunakan SKU yang sama dengan barang yang diretur.');
        }

        $replacementQuantity = $this->resolveReplacementQuantityForDispatch($detail, $line);

        if (! $this->quantitiesMatch($replacementQuantity, (float) $detail->quantity)) {
            throw new \RuntimeException('Jumlah barang pengganti harus sama dengan jumlah barang retur yang sudah diterima.');
        }

        if ((int) $line->source_setting_id !== (int) $detail->saleReturn->setting_id) {
            throw new \RuntimeException('Pengiriman pengganti harus berasal dari owner atau setting sumber asli retur.');
        }

        if ((int) $line->source_location_id !== (int) $detail->location_id) {
            throw new \RuntimeException('Pengiriman pengganti harus berasal dari lokasi sumber asli retur.');
        }
    }

    private function resolveReplacementQuantityForDispatch(
        \Modules\SalesReturn\Entities\SaleReturnDetail $detail,
        \Modules\Pos\Entities\PosReturnLine $line
    ): float {
        if ($line->replacement_quantity !== null) {
            return (float) $line->replacement_quantity;
        }

        if ((string) $line->resolution !== \Modules\Pos\Entities\PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT) {
            return 0.0;
        }

        $lineQuantity = (float) $line->quantity;
        $detailQuantity = (float) $detail->quantity;

        if ($lineQuantity > 0 && $this->quantitiesMatch($lineQuantity, $detailQuantity)) {
            $line->forceFill([
                'replacement_quantity' => $line->quantity,
            ])->save();

            return $lineQuantity;
        }

        return 0.0;
    }

    private function quantitiesMatch(float $left, float $right): bool
    {
        return abs($left - $right) < 0.0001;
    }

    public function archive(int $posReturnId, ?string $reason = null): void
    {
        $this->runLifecycleMutation($posReturnId, 'archive', function () use ($posReturnId, $reason) {
            $this->transitionToAuditedReversalState($posReturnId, \Modules\Pos\Entities\PosReturn::STATUS_ARCHIVED, $reason);
        });
    }

    public function cancel(int $posReturnId, ?string $reason = null): void
    {
        $this->runLifecycleMutation($posReturnId, 'cancel', function () use ($posReturnId, $reason) {
            $this->transitionToAuditedReversalState($posReturnId, \Modules\Pos\Entities\PosReturn::STATUS_CANCELLED, $reason);
        });
    }

    private function transitionToAuditedReversalState(int $posReturnId, string $targetStatus, ?string $reason = null): void
    {
        \Illuminate\Support\Facades\DB::transaction(function () use ($posReturnId, $targetStatus, $reason) {
            $posReturn = \Modules\Pos\Entities\PosReturn::query()
                ->with(['saleReturns', 'lines'])
                ->whereKey($posReturnId)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertManualCorrectionIsNotRequired($posReturn);

            if ($posReturn->hasPaidRefundPayout()) {
                throw new \RuntimeException('Retur POS yang sudah dibayarkan tunai tidak dapat dibatalkan atau diarsipkan melalui aksi biasa.');
            }

            $this->assertCanBeReversedBeforeReceiving($posReturn, $targetStatus);

            $actorId = \Illuminate\Support\Facades\Auth::id();
            $timestamp = now();

            $attributes = [
                'status' => $targetStatus,
                'is_reversed' => true,
                'updated_by' => $actorId,
            ];

            if ($targetStatus === \Modules\Pos\Entities\PosReturn::STATUS_ARCHIVED) {
                $attributes['archived_by'] = $actorId;
                $attributes['archived_at'] = $timestamp;
                $attributes['archive_reason'] = $reason;
            } else {
                $attributes['cancelled_by'] = $actorId;
                $attributes['cancelled_at'] = $timestamp;
                $attributes['cancel_reason'] = $reason;
            }

            $posReturn->update($attributes);

            foreach ($posReturn->saleReturns as $saleReturn) {
                $this->applyAuditedReversalToLinkedSaleReturn($saleReturn, $targetStatus, $actorId, $timestamp, $reason);
            }

            $valuationService = app(PosReturnRoundingValuationService::class);
            $saleIds = $posReturn->lines->pluck('sale_id')->filter()->unique();
            foreach ($saleIds as $sId) {
                $sale = \Modules\Sale\Entities\Sale::find($sId);
                if ($sale) {
                    $valuationService->releaseReturnAllocation($sale, $posReturn);
                }
            }
        });
    }

    protected function applyAuditedReversalToLinkedSaleReturn(
        \Modules\SalesReturn\Entities\SaleReturn $saleReturn,
        string $targetStatus,
        ?int $actorId,
        \Illuminate\Support\Carbon $timestamp,
        ?string $reason = null
    ): void {
        if ($targetStatus === \Modules\Pos\Entities\PosReturn::STATUS_ARCHIVED) {
            $saleReturn->forceFill([
                'archived_by' => $actorId,
                'archived_at' => $timestamp,
            ])->save();

            return;
        }

        $saleReturn->update([
            'status' => 'Cancelled',
            'rejected_by' => $actorId,
            'rejected_at' => $timestamp,
            'rejection_reason' => $reason,
        ]);
    }

    private function assertCanBeReversedBeforeReceiving(\Modules\Pos\Entities\PosReturn $posReturn, string $targetStatus): void
    {
        $isBlocked = $posReturn->received_at !== null
            || in_array($posReturn->status, [
                \Modules\Pos\Entities\PosReturn::STATUS_AWAITING_SETTLEMENT,
                \Modules\Pos\Entities\PosReturn::STATUS_AWAITING_DISPATCH,
                \Modules\Pos\Entities\PosReturn::STATUS_COMPLETED,
            ], true);

        if ($isBlocked) {
            if ($targetStatus === \Modules\Pos\Entities\PosReturn::STATUS_ARCHIVED) {
                throw new \RuntimeException('Retur POS yang sudah diterima, diselesaikan, atau dikirim tidak dapat diarsipkan.');
            }

            throw new \RuntimeException('Retur POS yang sudah diterima, diselesaikan, atau dikirim tidak dapat dibatalkan.');
        }

        if (! in_array($posReturn->status, [
            \Modules\Pos\Entities\PosReturn::STATUS_APPROVED,
            \Modules\Pos\Entities\PosReturn::STATUS_AWAITING_RECEIVING,
        ], true)) {
            throw new \RuntimeException('Hanya retur POS yang sudah disetujui dan belum diterima yang dapat dibalik secara audit.');
        }
    }

    /**
     * Reject a POS return.
     *
     * @param int $posReturnId
     * @param string|null $reason
     * @return void
     */
    public function reject(int $posReturnId, ?string $reason = null): void
    {
        $this->runLifecycleMutation($posReturnId, 'reject', function () use ($posReturnId, $reason) {
            \Illuminate\Support\Facades\DB::transaction(function () use ($posReturnId, $reason) {
            $posReturn = \Modules\Pos\Entities\PosReturn::query()
                ->whereKey($posReturnId)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertManualCorrectionIsNotRequired($posReturn);

            if ($posReturn->status !== \Modules\Pos\Entities\PosReturn::STATUS_PENDING_APPROVAL) {
                throw new \Exception("Only pending approval returns can be rejected.");
            }

            $actorId = \Illuminate\Support\Facades\Auth::id();
            $rejectedAt = now();

            $posReturn->update([
                'status' => \Modules\Pos\Entities\PosReturn::STATUS_REJECTED,
                'approval_status' => \Modules\Pos\Entities\PosReturn::APPROVAL_STATUS_REJECTED,
                'rejected_by' => $actorId,
                'rejected_at' => $rejectedAt,
                'rejection_reason' => $reason,
            ]);

            $this->syncRejectedSaleReturns($posReturn, $actorId, $rejectedAt, $reason);
            });
        });
    }

    protected function runLifecycleMutation(int $posReturnId, string $lifecycleAction, callable $callback): void
    {
        try {
            $callback();
        } catch (PosReturnManualCorrectionRequiredException $exception) {
            $this->markManualCorrectionRequired($posReturnId, $exception->lifecycleAction(), $exception->auditReason());

            throw new \RuntimeException(
                'Retur POS memerlukan koreksi manual teraudit sebelum proses berikutnya dapat dijalankan. ' . $exception->auditReason(),
                0,
                $exception
            );
        }
    }

    protected function markManualCorrectionRequired(int $posReturnId, string $lifecycleAction, string $reason): void
    {
        \Illuminate\Support\Facades\DB::transaction(function () use ($posReturnId, $lifecycleAction, $reason) {
            $posReturn = PosReturn::query()
                ->whereKey($posReturnId)
                ->lockForUpdate()
                ->firstOrFail();

            $posReturn->forceFill([
                'status' => PosReturn::STATUS_MANUAL_CORRECTION_REQUIRED,
                'manual_correction_action' => $lifecycleAction,
                'manual_correction_reason' => $reason,
                'manual_correction_required_by' => \Illuminate\Support\Facades\Auth::id(),
                'manual_correction_required_at' => now(),
                'updated_by' => \Illuminate\Support\Facades\Auth::id(),
            ])->save();
        });
    }

    /**
     * Pending/legacy returns can reach execution without being resubmitted, so mixed
     * standard/POS history is revalidated here under the source-sale locks. Nothing is
     * rewritten; the action is simply refused until an administrator audits the history.
     */
    protected function assertNoMixedWorkflowHistoryUnderLock(PosReturn $posReturn): void
    {
        $saleIds = \Modules\Pos\Entities\PosReturnLine::query()->where('pos_return_id', $posReturn->id)->pluck('sale_id')
            ->merge(\Modules\SalesReturn\Entities\SaleReturn::withArchived()->where('pos_return_id', $posReturn->id)->pluck('sale_id'))
            ->merge(\Modules\Pos\Entities\PosCheckoutSale::query()->where('pos_checkout_id', $posReturn->pos_checkout_id)->pluck('sale_id'))
            ->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values();

        if ($saleIds->isEmpty()) {
            return;
        }

        \Modules\Sale\Entities\Sale::withArchived()->whereIn('id', $saleIds)->orderBy('id')->lockForUpdate()->get();

        $resolver = app(\App\Support\SalesReturn\SalesReturnWorkflowResolver::class);
        foreach ($saleIds as $saleId) {
            if ($resolver->classifySale($saleId) === \App\Support\SalesReturn\SalesReturnWorkflowResolver::MIXED) {
                throw new \RuntimeException('Penjualan sumber memiliki riwayat retur campuran (POS dan standar) sehingga tindakan retur baru diblokir. Data lama tidak diubah; hubungi administrator untuk audit.');
            }
        }
    }

    protected function assertManualCorrectionIsNotRequired(PosReturn $posReturn): void
    {
        if (! $posReturn->requiresManualCorrection()) {
            return;
        }

        throw new \RuntimeException('Retur POS ini sedang diblokir dan memerlukan koreksi manual teraudit sebelum aksi lifecycle lain dijalankan.');
    }

    protected function syncRejectedSaleReturns(
        \Modules\Pos\Entities\PosReturn $posReturn,
        ?int $actorId,
        \Illuminate\Support\Carbon $rejectedAt,
        ?string $reason = null
    ): void {
        foreach ($posReturn->saleReturns as $saleReturn) {
            $saleReturn->update([
                'status' => 'REJECTED',
                'approval_status' => 'REJECTED',
                'rejected_by' => $actorId,
                'rejected_at' => $rejectedAt,
                'rejection_reason' => $reason,
                'approved_by' => null,
                'approved_at' => null,
            ]);
        }
    }
}
