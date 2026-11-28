<?php

namespace Modules\Product\Services;

use Modules\Product\Entities\ProductSerialNumber;

class ReceivingSerialNumberValidationService
{
    public function __construct(
        private readonly ?SerialClaimBlockerService $blockerService = null,
    ) {
    }

    /**
     * Validate a serial number for purchase or consignment receiving.
     * Reconciles policy across AJAX endpoints and backend services.
     */
    public function validateForReceiving(int $productId, string $rawSerialNumber): array
    {
        $serialNumber = trim($rawSerialNumber);

        if ($serialNumber === '') {
            return [
                'valid' => false,
                'message' => 'Nomor seri tidak boleh kosong.',
            ];
        }

        $serial = ProductSerialNumber::where('product_id', $productId)
            ->where('serial_number', $serialNumber)
            ->first();

        if ($serial) {
            return $this->validateExistingSerial($serial, $serialNumber);
        }

        return [
            'valid' => true,
            'serial_number' => $serialNumber,
        ];
    }

    /**
     * Validate an already-loaded (e.g. locked) ProductSerialNumber record for reuse
     * during receiving submission or approval.
     */
    public function validateExistingSerial(ProductSerialNumber $serial, ?string $rawSerialNumber = null): array
    {
        $serialNumber = $rawSerialNumber !== null ? trim($rawSerialNumber) : $serial->serial_number;

        if ($serial->is_in_return_process || $serial->status === ProductSerialNumber::STATUS_RETURN_IN_PROCESS) {
            return [
                'valid' => false,
                'message' => 'Serial number sedang dalam proses retur.',
            ];
        }

        if ($serial->is_broken) {
            return [
                'valid' => false,
                'message' => 'Serial number rusak (broken).',
            ];
        }

        $blocker = ($this->blockerService ?? app(SerialClaimBlockerService::class))->findBlocker($serial, lock: false);
        if ($blocker !== null) {
            return [
                'valid' => false,
                'message' => $blocker['message'],
                'blocker_type' => $blocker['type'],
                'document_reference' => $blocker['document_reference'],
            ];
        }

        if ($serial->status === ProductSerialNumber::STATUS_RECEIVING_CANCELLED) {
            return [
                'valid' => true,
                'serial_number' => $serialNumber,
                'info_message' => 'Serial number ini berasal dari penerimaan yang dibatalkan dan akan digunakan kembali.',
            ];
        }

        if (in_array($serial->status, [ProductSerialNumber::STATUS_RETURNED, ProductSerialNumber::STATUS_SOLD], true)) {
            return [
                'valid' => true,
                'serial_number' => $serialNumber,
                'info_message' => 'Serial number ini adalah hasil retur/terjual dan akan digunakan kembali.',
            ];
        }

        return [
            'valid' => false,
            'message' => "Serial number sudah ada untuk produk ini (Status: {$serial->status}).",
        ];
    }
}
