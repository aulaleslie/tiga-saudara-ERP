<?php

namespace Modules\Product\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Consignment\Entities\ConsignmentReceivingDetail;
use Modules\Product\Entities\ProductSerialNumber;
use Modules\Product\Entities\SerialDispatchLinkRepairAudit;
use Modules\Product\Entities\SerialNumberHistory;
use Modules\Purchase\Entities\ReceivedNoteDetail;
use Modules\Sale\Entities\DispatchDetail;

class SerialDispatchLinkRepairService
{
    public function __construct(
        private readonly SerialClaimBlockerService $blockerService,
        private readonly SerialAcquisitionBoundaryService $boundaryService,
    ) {
    }

    /**
     * Evaluate whether a serial has a proven obsolete current dispatch link that can be safely cleared.
     *
     * @return array<string, mixed>
     */
    public function evaluate(ProductSerialNumber $serial, bool $lock = false): array
    {
        $base = [
            'eligible' => false,
            'skip_reason' => null,
            'serial_id' => (int) $serial->getKey(),
            'serial_number' => (string) $serial->serial_number,
            'product_id' => (int) $serial->product_id,
            'old_dispatch_detail_id' => $serial->dispatch_detail_id ? (int) $serial->dispatch_detail_id : null,
            'supporting_source_type' => null,
            'supporting_source_id' => null,
            'supporting_history_id' => null,
            'before_snapshot' => $this->snapshot($serial),
        ];

        if (strtoupper((string) $serial->status) !== ProductSerialNumber::STATUS_ACTIVE) {
            return array_merge($base, ['skip_reason' => 'not_active']);
        }

        if (! $serial->dispatch_detail_id) {
            return array_merge($base, ['skip_reason' => 'no_dispatch_link']);
        }

        if ($serial->is_broken) {
            return array_merge($base, ['skip_reason' => 'broken_serial']);
        }

        if ($serial->is_in_return_process) {
            return array_merge($base, ['skip_reason' => 'in_return_process']);
        }

        $blocker = $this->blockerService->findBlocker($serial, $lock);
        if ($blocker !== null) {
            return array_merge($base, [
                'skip_reason' => 'blocked:' . $blocker['type'] . ($blocker['document_reference'] ? "({$blocker['document_reference']})" : ''),
            ]);
        }

        $dispatchDetailId = (int) $serial->dispatch_detail_id;
        $dispatchDetail = DB::table('dispatch_details')->where('id', $dispatchDetailId)->first();
        if (! $dispatchDetail) {
            return array_merge($base, ['skip_reason' => 'missing_dispatch_record']);
        }

        $hasSoldHistory = SerialNumberHistory::query()
            ->where('product_serial_number_id', (int) $serial->getKey())
            ->where('event_type', SerialNumberHistory::EVENT_SOLD)
            ->where('reference_type', DispatchDetail::class)
            ->where('reference_id', $dispatchDetailId)
            ->exists();

        $rawDispatchSerials = $dispatchDetail->serial_numbers ?? null;
        $dispatchSerialTexts = is_string($rawDispatchSerials)
            ? (json_decode($rawDispatchSerials, true) ?: [])
            : (is_array($rawDispatchSerials) ? $rawDispatchSerials : []);
        $inDispatchSnapshot = in_array(
            ProductSerialNumber::normalize((string) $serial->serial_number),
            array_map(fn ($s) => ProductSerialNumber::normalize((string) $s), $dispatchSerialTexts),
            true
        );

        if (! $hasSoldHistory && ! $inDispatchSnapshot) {
            return array_merge($base, ['skip_reason' => 'missing_dispatch_evidence']);
        }

        // Positive proof required: linked dispatch MUST be affirmatively proven to precede acquisition
        $proof = $this->boundaryService->isDispatchProvenBeforeAcquisition((int) $serial->getKey(), $dispatchDetailId);
        $boundary = $proof['boundary'];
        if ($boundary !== null) {
            $base['supporting_source_type'] = $boundary['source_type'];
            $base['supporting_source_id'] = $boundary['source_id'];
            $base['supporting_history_id'] = $boundary['history_id'];
        }

        if (! $proof['proven']) {
            return array_merge($base, ['skip_reason' => $proof['reason'] ?? 'ambiguous_acquisition_ordering']);
        }

        // Verify current location and tax classification match the supporting acquisition
        if (! $this->matchesAcquisitionClassification($serial, $boundary)) {
            return array_merge($base, ['skip_reason' => 'classification_mismatch']);
        }

        // Verify no later invalidating movement after the supporting acquisition (both history-backed and legacy)
        $invalidatingEvents = [
            SerialNumberHistory::EVENT_SOLD,
            SerialNumberHistory::EVENT_LOCATION_TRANSFER,
            SerialNumberHistory::EVENT_MARKED_BROKEN,
            SerialNumberHistory::EVENT_STOCK_OPNAME_MISSING,
            SerialNumberHistory::EVENT_PURCHASE_RETURNED,
            SerialNumberHistory::EVENT_PURCHASE_RECEIVING_CANCELLED,
            SerialNumberHistory::EVENT_CONSIGNMENT_REVERSED,
        ];

        if ($boundary['history_id'] !== null) {
            $laterInvalidating = SerialNumberHistory::query()
                ->where('product_serial_number_id', (int) $serial->getKey())
                ->where('id', '>', $boundary['history_id'])
                ->whereIn('event_type', $invalidatingEvents)
                ->exists();

            if ($laterInvalidating) {
                return array_merge($base, ['skip_reason' => 'later_invalidating_movement']);
            }
        } else {
            if ($boundary['occurred_at'] === null) {
                return array_merge($base, ['skip_reason' => 'missing_acquisition_timestamp']);
            }

            $laterInvalidating = SerialNumberHistory::query()
                ->where('product_serial_number_id', (int) $serial->getKey())
                ->whereIn('event_type', $invalidatingEvents)
                ->where(function ($q) use ($boundary) {
                    $q->whereNull('created_at')
                        ->orWhere('created_at', '>=', $boundary['occurred_at']);
                })
                ->exists();

            if ($laterInvalidating) {
                return array_merge($base, ['skip_reason' => 'later_invalidating_movement']);
            }
        }

        return array_merge($base, ['eligible' => true]);
    }

    /**
     * Atomically revalidate under lock, clear only `dispatch_detail_id`, and persist an audit row.
     * Never mutates stock quantities, financial records, or appends synthetic RECEIVED history.
     *
     * @return array{status: string, audit_id?: int, evaluation: array<string, mixed>}
     */
    public function repair(int $serialId, User $actor, string $reason): array
    {
        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new \InvalidArgumentException('A non-empty reason is required to apply a dispatch-link repair.');
        }

        return DB::transaction(function () use ($serialId, $actor, $trimmedReason) {
            $lockedSerial = ProductSerialNumber::query()
                ->whereKey($serialId)
                ->lockForUpdate()
                ->first();

            if (! $lockedSerial) {
                return [
                    'status' => 'skipped',
                    'evaluation' => [
                        'eligible' => false,
                        'skip_reason' => 'serial_not_found',
                        'serial_id' => $serialId,
                    ],
                ];
            }

            $evaluation = $this->evaluate($lockedSerial, lock: true);
            if (! $evaluation['eligible']) {
                return [
                    'status' => 'skipped',
                    'evaluation' => $evaluation,
                ];
            }

            $oldDispatchDetailId = (int) $lockedSerial->dispatch_detail_id;
            $lockedSerial->update([
                'dispatch_detail_id' => null,
            ]);
            $lockedSerial->refresh();

            $audit = SerialDispatchLinkRepairAudit::create([
                'product_serial_number_id' => (int) $lockedSerial->getKey(),
                'serial_number' => (string) $lockedSerial->serial_number,
                'old_dispatch_detail_id' => $oldDispatchDetailId,
                'new_dispatch_detail_id' => null,
                'supporting_source_type' => (string) $evaluation['supporting_source_type'],
                'supporting_source_id' => (int) $evaluation['supporting_source_id'],
                'supporting_history_id' => $evaluation['supporting_history_id'],
                'before_snapshot' => $evaluation['before_snapshot'],
                'after_snapshot' => $this->snapshot($lockedSerial),
                'actor_id' => (int) $actor->getKey(),
                'actor_identifier' => (string) ($actor->email ?: "user#{$actor->getKey()}"),
                'reason' => $trimmedReason,
                'repaired_at' => now(),
            ]);

            return [
                'status' => 'repaired',
                'audit_id' => (int) $audit->getKey(),
                'evaluation' => $evaluation,
            ];
        });
    }

    /**
     * @param  array{source_type: string, source_id: int}  $boundary
     */
    private function matchesAcquisitionClassification(ProductSerialNumber $serial, array $boundary): bool
    {
        if ($boundary['source_type'] === ReceivedNoteDetail::class) {
            $row = DB::table('received_note_details as rnd')
                ->join('received_notes as rn', 'rn.id', '=', 'rnd.received_note_id')
                ->join('purchase_details as pd', 'pd.id', '=', 'rnd.po_detail_id')
                ->where('rnd.id', $boundary['source_id'])
                ->first(['rn.location_id', 'pd.tax_id', 'pd.product_id']);

            if (! $row) {
                return false;
            }

            return (int) $row->product_id === (int) $serial->product_id
                && (int) $row->location_id === (int) $serial->location_id
                && (int) ($row->tax_id ?? 0) === (int) ($serial->tax_id ?? 0);
        }

        if ($boundary['source_type'] === ConsignmentReceivingDetail::class) {
            $row = DB::table('consignment_receiving_details as crd')
                ->join('consignment_receivings as cr', 'cr.id', '=', 'crd.consignment_receiving_id')
                ->where('crd.id', $boundary['source_id'])
                ->first(['cr.location_id', 'crd.tax_id', 'crd.product_id']);

            if (! $row) {
                return false;
            }

            return (int) $row->product_id === (int) $serial->product_id
                && (int) $row->location_id === (int) $serial->location_id
                && (int) ($row->tax_id ?? 0) === (int) ($serial->tax_id ?? 0);
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(ProductSerialNumber $serial): array
    {
        return [
            'id' => (int) $serial->getKey(),
            'product_id' => (int) $serial->product_id,
            'serial_number' => (string) $serial->serial_number,
            'status' => strtoupper((string) $serial->status),
            'location_id' => $serial->location_id ? (int) $serial->location_id : null,
            'tax_id' => $serial->tax_id ? (int) $serial->tax_id : null,
            'dispatch_detail_id' => $serial->dispatch_detail_id ? (int) $serial->dispatch_detail_id : null,
            'is_broken' => (bool) $serial->is_broken,
            'is_in_return_process' => (bool) $serial->is_in_return_process,
            'purchase_return_id' => $serial->purchase_return_id ? (int) $serial->purchase_return_id : null,
        ];
    }
}
