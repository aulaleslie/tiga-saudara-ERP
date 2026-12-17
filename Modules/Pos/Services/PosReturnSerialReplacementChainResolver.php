<?php

namespace Modules\Pos\Services;

use Modules\Pos\Entities\PosReturn;
use Modules\Pos\Entities\PosReturnLine;
use Modules\Product\Entities\ProductSerialNumber;
use Modules\Sale\Entities\DispatchDetail;

/**
 * Shared chain-resolution/in-flight-detection algorithm for a serial's
 * product_replacement lineage.
 *
 * Extracted from PosReturnSubmissionService::resolveCurrentHeldSerial() so
 * both draft submission (Phase 2) and approval preview planning (Phase 3)
 * agree exactly on which statuses count as "in-flight" (blocks) versus
 * "completed" (the replacement has actually happened, so the chain
 * advances) versus irrelevant (draft/pending/rejected/cancelled — never a
 * link at all, since those never dispatched a replacement).
 *
 * A replacement PosReturnLine only represents a real, physically-executed
 * hand-off once its own PosReturn has reached STATUS_COMPLETED — that is
 * the point PosReturnLifecycleService::dispatchReplacement() (or the
 * same-owner synchronous dispatch path) has actually run and the customer
 * is physically holding the replacement unit. Any other consuming status
 * (STATUS_APPROVED, STATUS_AWAITING_RECEIVING, STATUS_AWAITING_SETTLEMENT,
 * STATUS_AWAITING_DISPATCH, STATUS_MANUAL_CORRECTION_REQUIRED) means the
 * current serial is itself mid-replacement and must block rather than be
 * treated as resolved.
 */
class PosReturnSerialReplacementChainResolver
{
    /**
     * Walk a serial's product_replacement lineage forward to the current
     * held/leaf serial id by causal occurrence and checkout lineage.
     *
     * @throws \Exception with a message containing the literal string
     *         "component_replacement_in_flight" if any hop in the chain has
     *         an in-flight (approved but not yet STATUS_COMPLETED)
     *         replacement.
     * @throws \Exception if repeated events or ambiguous lineage are detected.
     */
    public function resolveCurrentHeldSerial(
        int $originalSerialId,
        ?int $posCheckoutId = null,
        ?int $posTransactionId = null,
        ?int $dispatchDetailId = null
    ): int {
        $context = $this->resolveCurrentFulfillmentContext(
            $originalSerialId,
            $posCheckoutId,
            $posTransactionId,
            $dispatchDetailId,
            null,
            false
        );

        return (int) $context['serial_id'];
    }

    /**
     * Walk a serial's completed, non-reversed product_replacement lineage forward
     * and return the proven current fulfillment context (held serial, effective
     * sale, sale detail, dispatch detail, owner setting, and location) while
     * preserving original provenance.
     *
     * @return array{
     *     serial_id: int,
     *     original_serial_id: int,
     *     original_dispatch_detail_id: ?int,
     *     dispatch_detail_id: ?int,
     *     dispatch_detail: ?DispatchDetail,
     *     sale_id: ?int,
     *     sale_detail_id: ?int,
     *     setting_id: ?int,
     *     location_id: ?int,
     *     hop_count: int,
     *     last_return_line_id: ?int,
     *     history_line_ids: array<int, int>,
     *     has_proven_replacement_dispatch: bool
     * }
     *
     * @throws \Exception on in-flight replacement, repeated/ambiguous lineage,
     *         acquisition boundary violation, or missing/unrelated replacement dispatch.
     */
    public function resolveCurrentFulfillmentContext(
        int $originalSerialId,
        ?int $posCheckoutId = null,
        ?int $posTransactionId = null,
        ?int $originalDispatchDetailId = null,
        ?int $ignorePosReturnId = null,
        bool $requireReplacementDispatch = true
    ): array {
        $current = $originalSerialId;
        $currentDispatchDetailId = ($originalDispatchDetailId !== null && $originalDispatchDetailId > 0)
            ? $originalDispatchDetailId
            : null;
        $currentDispatchDetail = $currentDispatchDetailId
            ? DispatchDetail::with(['sale', 'location'])->find($currentDispatchDetailId)
            : null;

        $visitedLineIds = [];
        $historyLineIds = [];
        $currentLine = null;
        $hopCount = 0;
        $hasProvenReplacementDispatch = false;

        while (true) {
            if ($this->hasInFlightReplacement($current, $ignorePosReturnId, $posCheckoutId, $currentDispatchDetailId)) {
                throw new \Exception(
                    "component_replacement_in_flight: Komponen bertipe serial memiliki penggantian yang belum selesai (belum dikirim ke pelanggan) — retur seluruh paket bundel tidak dapat diproses sampai penggantian tersebut selesai."
                );
            }

            if ($originalDispatchDetailId !== null
                && $originalDispatchDetailId > 0
                && $originalDispatchDetailId !== $currentDispatchDetailId
                && $this->hasInFlightReplacement($current, $ignorePosReturnId, $posCheckoutId, $originalDispatchDetailId)
            ) {
                throw new \Exception(
                    "component_replacement_in_flight: Komponen bertipe serial memiliki penggantian yang belum selesai (belum dikirim ke pelanggan) — retur seluruh paket bundel tidak dapat diproses sampai penggantian tersebut selesai."
                );
            }

            $nextLine = $this->nextCompletedReplacementLine(
                $current,
                array_keys($visitedLineIds),
                $posCheckoutId,
                $posTransactionId,
                $currentLine,
                $currentDispatchDetailId,
                $originalDispatchDetailId
            );

            if (! $nextLine) {
                break;
            }

            if (isset($visitedLineIds[$nextLine->id])) {
                throw new \Exception(
                    "repeated_event_detected: Terdeteksi perulangan event penggantian serial pada baris retur #{$nextLine->id}."
                );
            }

            $nextSerialId = (int) $nextLine->replacement_serial_id;
            if ($nextSerialId <= 0) {
                throw new \Exception(
                    "ambiguous_lineage: Serial pengganti tidak valid atau tidak ditemukan pada baris retur #{$nextLine->id}."
                );
            }

            if ($nextSerialId === $current) {
                throw new \Exception(
                    "ambiguous_lineage: Serial pengganti tidak boleh sama dengan serial yang diretur pada baris retur #{$nextLine->id}."
                );
            }

            $occurrenceAt = $nextLine->posReturn?->approved_at ?? $nextLine->posReturn?->created_at ?? $nextLine->created_at;
            $lineDispatchDetailId = $nextLine->dispatch_detail_id ? (int) $nextLine->dispatch_detail_id : $currentDispatchDetailId;
            if (! app(\Modules\Product\Services\SerialAcquisitionBoundaryService::class)->isOccurrenceAllowedByBoundary(
                $nextSerialId,
                $lineDispatchDetailId,
                $occurrenceAt ? \Carbon\Carbon::parse($occurrenceAt) : null,
            )) {
                throw new \Exception(
                    "acquisition_boundary_crossed: Serial pengganti #{$nextSerialId} telah diakuisisi ulang setelah transaksi retur #{$nextLine->pos_return_id}."
                );
            }

            $replacementDispatches = DispatchDetail::with(['sale', 'location'])
                ->where('pos_return_line_id', $nextLine->id)
                ->get();

            if ($replacementDispatches->count() > 1) {
                throw new \Exception(
                    "ambiguous_lineage: Ditemukan lebih dari satu dispatch detail pengganti untuk baris retur #{$nextLine->id}."
                );
            }

            $replacementDispatch = $replacementDispatches->first();
            if ($replacementDispatch) {
                if ((int) $replacementDispatch->sale_id <= 0
                    || ((int) $nextLine->product_id > 0 && (int) $replacementDispatch->product_id !== (int) $nextLine->product_id)
                ) {
                    throw new \Exception(
                        "unrelated_replacement_dispatch: Dispatch detail pengganti #{$replacementDispatch->id} tidak cocok dengan produk atau sale baris retur #{$nextLine->id}."
                    );
                }

                $nextSerial = ProductSerialNumber::find($nextSerialId);
                if ($nextSerial && ! empty($replacementDispatch->serial_numbers)) {
                    $dispatchedSerialStrings = $this->extractSerialNumberStrings($replacementDispatch->serial_numbers);
                    if (! empty($dispatchedSerialStrings)
                        && ! in_array((string) $nextSerial->serial_number, $dispatchedSerialStrings, true)
                    ) {
                        throw new \Exception(
                            "unrelated_replacement_dispatch: Dispatch detail pengganti #{$replacementDispatch->id} tidak mencatat serial pengganti #{$nextSerialId}."
                        );
                    }
                }

                $currentDispatchDetail = $replacementDispatch;
                $currentDispatchDetailId = (int) $replacementDispatch->id;
                $hasProvenReplacementDispatch = true;
            } elseif ($requireReplacementDispatch) {
                throw new \Exception(
                    "missing_replacement_dispatch: Dispatch detail pengganti tidak ditemukan untuk baris retur #{$nextLine->id}."
                );
            }

            $visitedLineIds[$nextLine->id] = true;
            $historyLineIds[] = (int) $nextLine->id;
            $currentLine = $nextLine;
            $current = $nextSerialId;
            $hopCount++;
        }

        $effectiveSaleId = $currentDispatchDetail?->sale_id ? (int) $currentDispatchDetail->sale_id : null;
        $effectiveSaleDetailId = $currentDispatchDetail?->sale_detail_id ? (int) $currentDispatchDetail->sale_detail_id : null;
        $effectiveLocationId = $currentDispatchDetail?->location_id ? (int) $currentDispatchDetail->location_id : null;
        $effectiveSettingId = $currentDispatchDetail?->sale?->setting_id
            ? (int) $currentDispatchDetail->sale->setting_id
            : ($currentDispatchDetail?->location?->setting_id ? (int) $currentDispatchDetail->location->setting_id : null);

        return [
            'serial_id' => $current,
            'original_serial_id' => $originalSerialId,
            'original_dispatch_detail_id' => $originalDispatchDetailId,
            'dispatch_detail_id' => $currentDispatchDetail ? (int) $currentDispatchDetail->id : $currentDispatchDetailId,
            'dispatch_detail' => $currentDispatchDetail,
            'sale_id' => $effectiveSaleId,
            'sale_detail_id' => $effectiveSaleDetailId,
            'setting_id' => $effectiveSettingId,
            'location_id' => $effectiveLocationId,
            'hop_count' => $hopCount,
            'last_return_line_id' => $currentLine?->id ? (int) $currentLine->id : null,
            'history_line_ids' => $historyLineIds,
            'has_proven_replacement_dispatch' => $hasProvenReplacementDispatch,
        ];
    }

    /**
     * Resolve the proven current fulfillment context for a specific returned serial
     * starting from a source dispatch detail (either the original checkout dispatch
     * or an already-updated replacement dispatch).
     *
     * Returns null when the returned serial is not currently held under the given
     * dispatch lineage, or throws if lineage is ambiguous/in-flight/corrupted.
     */
    public function resolveProvenContextForReturnedSerial(
        int $returnedSerialId,
        int $sourceDispatchDetailId,
        ?int $posCheckoutId = null,
        ?int $posTransactionId = null,
        ?int $ignorePosReturnId = null,
        bool $requireReplacementDispatch = true
    ): ?array {
        if ($returnedSerialId <= 0 || $sourceDispatchDetailId <= 0) {
            return null;
        }

        $originalSerialIds = app(PosReturnSubmissionService::class)
            ->resolveOriginalSerialIdsForDispatch($sourceDispatchDetailId);

        if (empty($originalSerialIds)) {
            return null;
        }

        $matches = [];
        $errors = [];
        foreach ($originalSerialIds as $origId) {
            try {
                $context = $this->resolveCurrentFulfillmentContext(
                    (int) $origId,
                    $posCheckoutId,
                    $posTransactionId,
                    $sourceDispatchDetailId,
                    $ignorePosReturnId,
                    $requireReplacementDispatch
                );

                if ((int) $context['serial_id'] === $returnedSerialId) {
                    $matches[] = $context;
                }
            } catch (\Throwable $e) {
                $errors[(int) $origId] = $e;
            }
        }

        if (count($matches) > 1) {
            throw new \Exception(
                "ambiguous_lineage: Serial #{$returnedSerialId} cocok dengan lebih dari satu lineage pada dispatch detail #{$sourceDispatchDetailId}."
            );
        }

        if (count($matches) === 1) {
            return $matches[0];
        }

        // No unaffected root resolved to the selected serial. If any root failed
        // (e.g., in-flight replacement or corrupted lineage on the selected unit's chain),
        // propagate that error rather than silently returning null.
        if (! empty($errors)) {
            if (isset($errors[$returnedSerialId])) {
                throw $errors[$returnedSerialId];
            }
            throw reset($errors);
        }

        return null;
    }

    /**
     * Read-only check: does the given serial currently have an in-flight
     * (approved but not yet STATUS_COMPLETED) product_replacement pending
     * against it? Does not throw — callers decide how to surface this
     * (submission throws, preview planning emits an actionable blocker).
     */
    public function hasInFlightReplacement(
        int $serialId,
        ?int $ignorePosReturnId = null,
        ?int $posCheckoutId = null,
        ?int $dispatchDetailId = null
    ): bool {
        $query = PosReturnLine::where('returned_serial_id', $serialId)
            ->where('resolution', PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT)
            ->whereHas('posReturn', function ($q) use ($posCheckoutId) {
                $q->consumesReturnQuantity()
                    ->where('status', '!=', PosReturn::STATUS_COMPLETED);
                if ($posCheckoutId !== null) {
                    $q->where('pos_checkout_id', $posCheckoutId);
                }
            });

        if ($ignorePosReturnId !== null) {
            $query->where('pos_return_id', '!=', $ignorePosReturnId);
        }

        if ($dispatchDetailId !== null && $dispatchDetailId > 0) {
            $query->where(function ($q) use ($dispatchDetailId) {
                $q->where('dispatch_detail_id', $dispatchDetailId)
                    ->orWhereNull('dispatch_detail_id');
            });
        }

        return $query->exists();
    }

    private function nextCompletedReplacementLine(
        int $serialId,
        array $excludeLineIds = [],
        ?int $posCheckoutId = null,
        ?int $posTransactionId = null,
        ?PosReturnLine $afterLine = null,
        ?int $dispatchDetailId = null,
        ?int $originalDispatchDetailId = null
    ): ?PosReturnLine {
        $baseQuery = function (?int $targetDispatchId, bool $allowNullDispatch) use (
            $serialId,
            $excludeLineIds,
            $posCheckoutId,
            $posTransactionId,
            $afterLine
        ) {
            $query = PosReturnLine::query()
                ->select('pos_return_lines.*')
                ->join('pos_returns', 'pos_return_lines.pos_return_id', '=', 'pos_returns.id')
                ->where('pos_return_lines.returned_serial_id', $serialId)
                ->where('pos_return_lines.resolution', PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT)
                ->where('pos_returns.status', PosReturn::STATUS_COMPLETED)
                ->where('pos_returns.is_reversed', false);

            if (! empty($excludeLineIds)) {
                $query->whereNotIn('pos_return_lines.id', $excludeLineIds);
            }

            if ($targetDispatchId !== null && $targetDispatchId > 0) {
                $query->where(function ($q) use ($targetDispatchId, $allowNullDispatch) {
                    $q->where('pos_return_lines.dispatch_detail_id', $targetDispatchId);
                    if ($allowNullDispatch) {
                        $q->orWhereNull('pos_return_lines.dispatch_detail_id');
                    }
                });
            }

            if ($posCheckoutId !== null) {
                $query->where('pos_returns.pos_checkout_id', $posCheckoutId);
            } elseif ($posTransactionId !== null) {
                $query->where('pos_returns.pos_transaction_id', $posTransactionId);
            }

            if ($afterLine !== null) {
                $afterTimestamp = $afterLine->posReturn?->approved_at ?? $afterLine->posReturn?->created_at ?? $afterLine->created_at;
                $afterReturnId = (int) $afterLine->pos_return_id;
                $afterLineId = (int) $afterLine->id;

                $query->where(function ($q) use ($afterTimestamp, $afterReturnId, $afterLineId) {
                    $q->whereRaw('COALESCE(pos_returns.approved_at, pos_returns.created_at) > ?', [$afterTimestamp])
                        ->orWhere(function ($sub) use ($afterTimestamp, $afterReturnId, $afterLineId) {
                            $sub->whereRaw('COALESCE(pos_returns.approved_at, pos_returns.created_at) = ?', [$afterTimestamp])
                                ->where(function ($sub2) use ($afterReturnId, $afterLineId) {
                                    $sub2->where('pos_returns.id', '>', $afterReturnId)
                                        ->orWhere(function ($sub3) use ($afterReturnId, $afterLineId) {
                                            $sub3->where('pos_returns.id', '=', $afterReturnId)
                                                ->where('pos_return_lines.id', '>', $afterLineId);
                                        });
                                });
                        });
                });
            }

            return $query->orderByRaw('COALESCE(pos_returns.approved_at, pos_returns.created_at) ASC')
                ->orderBy('pos_returns.id', 'ASC')
                ->orderBy('pos_return_lines.id', 'ASC');
        };

        $candidates = $baseQuery($dispatchDetailId, true)->get();

        if ($candidates->isEmpty()
            && $originalDispatchDetailId !== null
            && $originalDispatchDetailId > 0
            && $originalDispatchDetailId !== $dispatchDetailId
        ) {
            $candidates = $baseQuery($originalDispatchDetailId, false)->get();
        }

        if ($candidates->isEmpty()) {
            return null;
        }

        if ($dispatchDetailId !== null && $dispatchDetailId > 0 && $candidates->count() > 1) {
            $sameDispatchCandidates = $candidates->filter(
                fn (PosReturnLine $candidate) => (int) ($candidate->dispatch_detail_id ?? 0) === $dispatchDetailId
            );
            if ($sameDispatchCandidates->count() > 1) {
                throw new \Exception(
                    "ambiguous_lineage: Ditemukan lebih dari satu retur penggantian selesai untuk serial #{$serialId} pada dispatch detail #{$dispatchDetailId}."
                );
            }
        }

        return $candidates->first();
    }

    /**
     * @param  mixed  $rawSerialNumbers
     * @return array<int, string>
     */
    private function extractSerialNumberStrings($rawSerialNumbers): array
    {
        if (empty($rawSerialNumbers)) {
            return [];
        }

        $decoded = is_array($rawSerialNumbers)
            ? $rawSerialNumbers
            : (json_decode((string) $rawSerialNumbers, true) ?: explode(',', (string) $rawSerialNumbers));

        $result = [];
        foreach ((array) $decoded as $entry) {
            if (is_array($entry) && isset($entry['serial_number'])) {
                $val = trim((string) $entry['serial_number']);
                if ($val !== '') {
                    $result[] = $val;
                }
            } elseif (is_string($entry) || is_numeric($entry)) {
                $val = trim((string) $entry);
                if ($val !== '') {
                    $result[] = $val;
                }
            }
        }

        return $result;
    }
}
