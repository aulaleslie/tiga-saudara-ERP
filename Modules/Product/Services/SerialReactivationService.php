<?php

namespace Modules\Product\Services;

use Modules\Product\Entities\ProductSerialNumber;
use Modules\Product\Exceptions\SerialReactivationBlockedException;

class SerialReactivationService
{
    public function __construct(
        private readonly SerialClaimBlockerService $blockerService,
    ) {
    }

    /**
     * Validate and atomically reactivate an already-locked ProductSerialNumber inside the caller's
     * database transaction. Always clears obsolete operational dispatch linkage (`dispatch_detail_id`)
     * while preserving historical dispatch snapshots, SOLD histories, and receiving associations.
     *
     * @param  array<string, mixed>  $attributes  Workflow-specific attributes (location_id, tax_id, etc.)
     * @param  array{allowed_statuses?: array<int, string>, allow_broken?: bool}  $options
     */
    public function reactivate(
        ProductSerialNumber $lockedSerial,
        array $attributes,
        array $options = [],
    ): ProductSerialNumber {
        $allowedStatuses = $options['allowed_statuses'] ?? [
            ProductSerialNumber::STATUS_SOLD,
            ProductSerialNumber::STATUS_RETURNED,
            ProductSerialNumber::STATUS_RECEIVING_CANCELLED,
        ];
        $allowBroken = (bool) ($options['allow_broken'] ?? false);
        $serialText = (string) $lockedSerial->serial_number;

        if ($lockedSerial->is_in_return_process || $lockedSerial->status === ProductSerialNumber::STATUS_RETURN_IN_PROCESS) {
            $blocker = $this->blockerService->findBlocker($lockedSerial, lock: true);

            throw new SerialReactivationBlockedException(
                $blocker['message'] ?? "Serial number {$serialText} sedang dalam proses retur.",
                $blocker['type'] ?? 'return_in_process',
                $blocker['document_reference'] ?? null,
            );
        }

        if (! $allowBroken && $lockedSerial->is_broken) {
            throw new SerialReactivationBlockedException(
                "Serial number {$serialText} rusak (broken).",
                'broken',
            );
        }

        $status = strtoupper((string) $lockedSerial->status);
        if (! in_array($status, $allowedStatuses, true)) {
            throw new SerialReactivationBlockedException(
                "Serial number {$serialText} sudah ada untuk produk ini (Status: {$status}).",
                'invalid_status',
            );
        }

        $blocker = $this->blockerService->findBlocker($lockedSerial, lock: true);
        if ($blocker !== null) {
            throw new SerialReactivationBlockedException(
                $blocker['message'],
                $blocker['type'],
                $blocker['document_reference'],
            );
        }

        $payload = array_merge([
            'status' => ProductSerialNumber::STATUS_ACTIVE,
            'dispatch_detail_id' => null,
            'purchase_return_id' => null,
            'is_in_return_process' => false,
        ], $attributes, [
            'dispatch_detail_id' => null,
        ]);

        $lockedSerial->update($payload);

        return $lockedSerial;
    }
}
