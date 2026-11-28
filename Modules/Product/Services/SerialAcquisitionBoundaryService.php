<?php

namespace Modules\Product\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Consignment\Entities\ConsignmentReceivingDetail;
use Modules\Product\Entities\SerialNumberHistory;
use Modules\Purchase\Entities\ReceivedNoteDetail;
use Modules\PurchasesReturn\Entities\PurchaseReturnItemSettlement;
use Modules\Sale\Entities\DispatchDetail;

class SerialAcquisitionBoundaryService
{
    /**
     * Resolve the latest legitimate acquisition boundary for a serial by reconciling
     * ALL supported acquisition evidence (histories + approved purchase/consignment pivots).
     *
     * Boundaries are established by:
     * - Approved purchase receiving (EVENT_RECEIVED -> ReceivedNoteDetail, or approved pivot)
     * - Approved consignment receiving (EVENT_RECEIVED -> ConsignmentReceivingDetail, or approved pivot)
     * - Purchase-return replacement receiving for a separately reacquired replacement serial
     *   (EVENT_REPAIR_RECEIVED -> PurchaseReturnItemSettlement where product_serial_number_id != serialId)
     *
     * Same-unit repair/release does NOT establish a new acquisition boundary.
     *
     * @return array{history_id: ?int, occurred_at: ?Carbon, source_type: string, source_id: int, ambiguous: bool}|null
     */
    public function latestAcquisitionBoundary(int $serialId): ?array
    {
        $candidates = [];

        // 1. Collect approved history-backed acquisitions
        $histories = SerialNumberHistory::query()
            ->where('product_serial_number_id', $serialId)
            ->whereIn('event_type', [
                SerialNumberHistory::EVENT_RECEIVED,
                SerialNumberHistory::EVENT_REPAIR_RECEIVED,
            ])
            ->orderByDesc('id')
            ->get();

        foreach ($histories as $history) {
            if ($history->event_type === SerialNumberHistory::EVENT_RECEIVED) {
                if ($history->reference_type === ReceivedNoteDetail::class && $history->reference_id) {
                    if ($this->isApprovedReceivedNoteDetail((int) $history->reference_id)) {
                        $this->addCandidate($candidates, [
                            'history_id' => (int) $history->id,
                            'occurred_at' => $history->created_at ? Carbon::parse($history->created_at) : null,
                            'source_type' => ReceivedNoteDetail::class,
                            'source_id' => (int) $history->reference_id,
                            'ambiguous' => false,
                        ]);
                    }
                } elseif ($history->reference_type === ConsignmentReceivingDetail::class && $history->reference_id) {
                    if ($this->isApprovedConsignmentReceivingDetail((int) $history->reference_id)) {
                        $this->addCandidate($candidates, [
                            'history_id' => (int) $history->id,
                            'occurred_at' => $history->created_at ? Carbon::parse($history->created_at) : null,
                            'source_type' => ConsignmentReceivingDetail::class,
                            'source_id' => (int) $history->reference_id,
                            'ambiguous' => false,
                        ]);
                    }
                }
            } elseif (
                $history->event_type === SerialNumberHistory::EVENT_REPAIR_RECEIVED
                && $history->reference_type === PurchaseReturnItemSettlement::class
                && $history->reference_id
            ) {
                $settlement = DB::table('purchase_return_item_settlements')
                    ->where('id', (int) $history->reference_id)
                    ->first(['id', 'product_serial_number_id', 'replacement_serial_number_id']);

                if (
                    $settlement
                    && (int) ($settlement->replacement_serial_number_id ?? 0) === $serialId
                    && (int) ($settlement->product_serial_number_id ?? 0) !== $serialId
                ) {
                    $this->addCandidate($candidates, [
                        'history_id' => (int) $history->id,
                        'occurred_at' => $history->created_at ? Carbon::parse($history->created_at) : null,
                        'source_type' => PurchaseReturnItemSettlement::class,
                        'source_id' => (int) $history->reference_id,
                        'ambiguous' => false,
                    ]);
                }
            }
        }

        // 2. Collect approved purchase receiving pivots (including legacy rows without history)
        $rnPivots = DB::table('received_note_detail_serial_numbers as p')
            ->join('received_note_details as rnd', 'rnd.id', '=', 'p.received_note_detail_id')
            ->join('received_notes as rn', 'rn.id', '=', 'rnd.received_note_id')
            ->where('p.product_serial_number_id', $serialId)
            ->whereRaw("UPPER(COALESCE(rn.status, '')) = ?", ['APPROVED'])
            ->get(['p.received_note_detail_id', 'p.source_history_id', 'p.linked_at', 'rn.approved_at', 'rn.created_at']);

        foreach ($rnPivots as $pivot) {
            $ts = $pivot->linked_at ?? $pivot->approved_at ?? $pivot->created_at;
            $this->addCandidate($candidates, [
                'history_id' => $pivot->source_history_id ? (int) $pivot->source_history_id : null,
                'occurred_at' => $ts ? Carbon::parse($ts) : null,
                'source_type' => ReceivedNoteDetail::class,
                'source_id' => (int) $pivot->received_note_detail_id,
                'ambiguous' => false,
            ]);
        }

        // 3. Collect approved consignment receiving pivots (including legacy rows without history)
        $crPivots = DB::table('consignment_receiving_detail_serial_numbers as p')
            ->join('consignment_receiving_details as crd', 'crd.id', '=', 'p.consignment_receiving_detail_id')
            ->join('consignment_receivings as cr', 'cr.id', '=', 'crd.consignment_receiving_id')
            ->where('p.product_serial_number_id', $serialId)
            ->whereRaw("UPPER(COALESCE(cr.status, '')) = ?", ['APPROVED'])
            ->get(['p.consignment_receiving_detail_id', 'p.source_history_id', 'p.linked_at', 'cr.approved_at', 'cr.created_at']);

        foreach ($crPivots as $pivot) {
            $ts = $pivot->linked_at ?? $pivot->approved_at ?? $pivot->created_at;
            $this->addCandidate($candidates, [
                'history_id' => $pivot->source_history_id ? (int) $pivot->source_history_id : null,
                'occurred_at' => $ts ? Carbon::parse($ts) : null,
                'source_type' => ConsignmentReceivingDetail::class,
                'source_id' => (int) $pivot->consignment_receiving_detail_id,
                'ambiguous' => false,
            ]);
        }

        if ($candidates === []) {
            return null;
        }

        $list = array_values($candidates);
        if (count($list) === 1) {
            return $list[0];
        }

        // If every candidate has a history_id in serial_number_histories, order strictly by history_id DESC
        $allHaveHistory = ! in_array(null, array_column($list, 'history_id'), true);
        if ($allHaveHistory) {
            usort($list, fn (array $a, array $b) => $b['history_id'] <=> $a['history_id']);

            return $list[0];
        }

        // Mixed history/legacy-pivot candidates: reconcile by occurred_at timestamp.
        // If any candidate lacks a timestamp or the top two distinct candidates tie, mark ambiguous.
        foreach ($list as $item) {
            if ($item['occurred_at'] === null) {
                $item['ambiguous'] = true;

                return $item;
            }
        }

        usort($list, function (array $a, array $b) {
            $cmp = $b['occurred_at']->getTimestamp() <=> $a['occurred_at']->getTimestamp();
            if ($cmp !== 0) {
                return $cmp;
            }
            if ($a['history_id'] !== null && $b['history_id'] !== null) {
                return $b['history_id'] <=> $a['history_id'];
            }

            return 0;
        });

        $top = $list[0];
        $second = $list[1];
        if (
            $top['occurred_at']->equalTo($second['occurred_at'])
            && ($top['history_id'] === null || $second['history_id'] === null)
        ) {
            $top['ambiguous'] = true;
        }

        return $top;
    }

    /**
     * Check whether a customer-held occurrence (identified by dispatch_detail_id and/or timestamp/history)
     * belongs to the serial's current acquisition (i.e. did NOT precede a later legitimate acquisition).
     *
     * Never compares IDs across different tables. Ambiguous timestamps fail closed (false).
     */
    public function isOccurrenceAllowedByBoundary(
        int $serialId,
        ?int $dispatchDetailId = null,
        ?Carbon $occurrenceAt = null,
        ?int $occurrenceHistoryId = null,
    ): bool {
        $boundary = $this->latestAcquisitionBoundary($serialId);
        if ($boundary === null) {
            return true;
        }

        if ($boundary['ambiguous']) {
            return false;
        }

        // 1. Direct same-table causal comparison on serial_number_histories
        if ($occurrenceHistoryId !== null && $boundary['history_id'] !== null) {
            return $occurrenceHistoryId > $boundary['history_id'];
        }

        // 2. Resolve SOLD history for the dispatch detail on this serial
        if ($dispatchDetailId !== null && $dispatchDetailId > 0) {
            $soldHistory = SerialNumberHistory::query()
                ->where('product_serial_number_id', $serialId)
                ->where('event_type', SerialNumberHistory::EVENT_SOLD)
                ->where('reference_type', DispatchDetail::class)
                ->where('reference_id', $dispatchDetailId)
                ->orderByDesc('id')
                ->first(['id', 'created_at']);

            if ($soldHistory) {
                if ($boundary['history_id'] !== null) {
                    return (int) $soldHistory->id > $boundary['history_id'];
                }

                if ($soldHistory->created_at && $boundary['occurred_at']) {
                    return Carbon::parse($soldHistory->created_at)->gt($boundary['occurred_at']);
                }

                return false;
            }

            if ($occurrenceAt === null) {
                $ddCreatedAt = DB::table('dispatch_details')
                    ->where('id', $dispatchDetailId)
                    ->value('created_at');
                if ($ddCreatedAt) {
                    $occurrenceAt = Carbon::parse($ddCreatedAt);
                }
            }
        }

        // 3. Conservative timestamp comparison (fail closed on missing or equal timestamps)
        if ($occurrenceAt !== null && $boundary['occurred_at'] !== null) {
            return $occurrenceAt->gt($boundary['occurred_at']);
        }

        return false;
    }

    /**
     * Positive proof for repair: returns proven=true ONLY when evidence affirmatively proves
     * the linked dispatch occurred strictly BEFORE the latest non-ambiguous acquisition boundary.
     * Missing or equal timestamps return proven=false (never treated as obsolete).
     *
     * @return array{proven: bool, reason: ?string, boundary: ?array}
     */
    public function isDispatchProvenBeforeAcquisition(int $serialId, int $dispatchDetailId): array
    {
        $boundary = $this->latestAcquisitionBoundary($serialId);
        if ($boundary === null) {
            return ['proven' => false, 'reason' => 'missing_acquisition_provenance', 'boundary' => null];
        }

        if ($boundary['ambiguous']) {
            return ['proven' => false, 'reason' => 'ambiguous_acquisition_boundary', 'boundary' => $boundary];
        }

        $soldHistory = SerialNumberHistory::query()
            ->where('product_serial_number_id', $serialId)
            ->where('event_type', SerialNumberHistory::EVENT_SOLD)
            ->where('reference_type', DispatchDetail::class)
            ->where('reference_id', $dispatchDetailId)
            ->orderByDesc('id')
            ->first(['id', 'created_at']);

        // 1. Same-table causal history proof
        if ($soldHistory && $boundary['history_id'] !== null) {
            if ((int) $soldHistory->id < $boundary['history_id']) {
                return ['proven' => true, 'reason' => null, 'boundary' => $boundary];
            }

            return ['proven' => false, 'reason' => 'dispatch_not_before_acquisition', 'boundary' => $boundary];
        }

        // 2. Timestamp proof (must be strictly less; missing or equal fails closed)
        $soldAt = null;
        if ($soldHistory && $soldHistory->created_at) {
            $soldAt = Carbon::parse($soldHistory->created_at);
        } else {
            $ddCreatedAt = DB::table('dispatch_details')
                ->where('id', $dispatchDetailId)
                ->value('created_at');
            if ($ddCreatedAt) {
                $soldAt = Carbon::parse($ddCreatedAt);
            }
        }

        if ($soldAt === null || $boundary['occurred_at'] === null) {
            return ['proven' => false, 'reason' => 'ambiguous_timestamp_evidence', 'boundary' => $boundary];
        }

        if ($soldAt->lt($boundary['occurred_at'])) {
            return ['proven' => true, 'reason' => null, 'boundary' => $boundary];
        }

        if ($soldAt->equalTo($boundary['occurred_at'])) {
            return ['proven' => false, 'reason' => 'ambiguous_equal_timestamps', 'boundary' => $boundary];
        }

        return ['proven' => false, 'reason' => 'dispatch_not_before_acquisition', 'boundary' => $boundary];
    }

    public function isDispatchDetailCurrentForSerial(int $serialId, int $dispatchDetailId): bool
    {
        return $this->isOccurrenceAllowedByBoundary($serialId, $dispatchDetailId);
    }

    /**
     * @param  array<string, array<string, mixed>>  $candidates
     * @param  array<string, mixed>  $candidate
     */
    private function addCandidate(array &$candidates, array $candidate): void
    {
        $key = $candidate['source_type'] . ':' . $candidate['source_id'];
        if (! isset($candidates[$key])) {
            $candidates[$key] = $candidate;

            return;
        }

        // Merge: keep the highest history_id and earliest non-null occurred_at if missing
        $existing = $candidates[$key];
        if ($existing['history_id'] === null && $candidate['history_id'] !== null) {
            $candidates[$key]['history_id'] = $candidate['history_id'];
        } elseif ($existing['history_id'] !== null && $candidate['history_id'] !== null && $candidate['history_id'] > $existing['history_id']) {
            $candidates[$key]['history_id'] = $candidate['history_id'];
        }

        if ($existing['occurred_at'] === null && $candidate['occurred_at'] !== null) {
            $candidates[$key]['occurred_at'] = $candidate['occurred_at'];
        }
    }

    private function isApprovedReceivedNoteDetail(int $receivedNoteDetailId): bool
    {
        return DB::table('received_note_details as rnd')
            ->join('received_notes as rn', 'rn.id', '=', 'rnd.received_note_id')
            ->where('rnd.id', $receivedNoteDetailId)
            ->whereRaw("UPPER(COALESCE(rn.status, '')) = ?", ['APPROVED'])
            ->exists();
    }

    private function isApprovedConsignmentReceivingDetail(int $consignmentReceivingDetailId): bool
    {
        return DB::table('consignment_receiving_details as crd')
            ->join('consignment_receivings as cr', 'cr.id', '=', 'crd.consignment_receiving_id')
            ->where('crd.id', $consignmentReceivingDetailId)
            ->whereRaw("UPPER(COALESCE(cr.status, '')) = ?", ['APPROVED'])
            ->exists();
    }
}
