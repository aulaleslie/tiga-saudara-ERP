<?php

namespace Modules\Product\Services;

use Illuminate\Support\Facades\DB;
use Modules\Pos\Entities\PosReturn;
use Modules\Product\Entities\ProductSerialNumber;

class SerialClaimBlockerService
{
    /**
     * Check for any unresolved return claim, reservation, active transfer/consignment claim,
     * or held custody blocking reacquisition or repair of the given serial.
     *
     * Lock order (when $lock = true and inside a transaction):
     *   1. sale_return_custodies
     *   2. transfer_active_serial_claims
     *   3. consignment_active_serial_claims
     *   4. sale_returns / sale_return_details (standard)
     *   5. pos_returns / pos_return_lines
     *
     * @return array{type: string, document_reference: ?string, message: string}|null
     */
    public function findBlocker(ProductSerialNumber $serial, bool $lock = false): ?array
    {
        $useLock = $lock && DB::transactionLevel() > 0;
        $serialId = (int) $serial->getKey();
        $serialText = (string) $serial->serial_number;

        // 1. Held sale-return custody
        $custodyQuery = DB::table('sale_return_custodies as src')
            ->leftJoin('sale_returns as sr', 'sr.id', '=', 'src.sale_return_id')
            ->where('src.product_serial_number_id', $serialId)
            ->whereRaw('src.quantity_received - src.quantity_released - src.quantity_dispatched > 0')
            ->select(['src.id', 'src.sale_return_id', 'sr.reference']);

        if ($useLock) {
            $custodyQuery->lockForUpdate();
        }

        $heldCustody = $custodyQuery->first();
        if ($heldCustody) {
            $ref = $heldCustody->reference ?: "SR#{$heldCustody->sale_return_id}";

            return [
                'type' => 'sale_return_custody',
                'document_reference' => $ref,
                'message' => "Serial number {$serialText} sedang ditahan dalam custody retur penjualan ({$ref}).",
            ];
        }

        // 2. Active transfer claim
        $transferQuery = DB::table('transfer_active_serial_claims as tasc')
            ->where('tasc.product_serial_number_id', $serialId)
            ->select(['tasc.id', 'tasc.transfer_movement_id']);

        if ($useLock) {
            $transferQuery->lockForUpdate();
        }

        $transferClaim = $transferQuery->first();
        if ($transferClaim) {
            $ref = "TRF#{$transferClaim->transfer_movement_id}";

            return [
                'type' => 'transfer_claim',
                'document_reference' => $ref,
                'message' => "Serial number {$serialText} sedang diklaim oleh transfer stok ({$ref}).",
            ];
        }

        // 3. Active consignment claim
        $consignmentQuery = DB::table('consignment_active_serial_claims as casc')
            ->where('casc.product_serial_number_id', $serialId)
            ->select(['casc.id', 'casc.owner_type', 'casc.consignment_billing_confirmation_id', 'casc.consignment_buyout_id']);

        if ($useLock) {
            $consignmentQuery->lockForUpdate();
        }

        $consignmentClaim = $consignmentQuery->first();
        if ($consignmentClaim) {
            $ref = $consignmentClaim->consignment_buyout_id
                ? "CONSIGNMENT-BUYOUT#{$consignmentClaim->consignment_buyout_id}"
                : "CONSIGNMENT-CONFIRMATION#{$consignmentClaim->consignment_billing_confirmation_id}";

            return [
                'type' => 'consignment_claim',
                'document_reference' => $ref,
                'message' => "Serial number {$serialText} sedang diklaim oleh dokumen konsinyasi ({$ref}).",
            ];
        }

        // 4. Unresolved standard Sales Return claims
        $standardQuery = DB::table('sale_return_details as srd')
            ->join('sale_returns as sr', 'sr.id', '=', 'srd.sale_return_id')
            ->whereNull('sr.pos_return_id')
            ->whereNull('sr.archived_at')
            ->where('srd.product_id', (int) $serial->product_id)
            ->whereRaw("LOWER(COALESCE(sr.approval_status, '')) != ?", ['rejected'])
            ->whereRaw("LOWER(COALESCE(sr.status, '')) NOT IN ('rejected', 'cancelled', 'completed')")
            ->select(['sr.id as sale_return_id', 'sr.reference', 'srd.serial_number_ids']);

        if ($useLock) {
            $standardQuery->lockForUpdate();
        }

        foreach ($standardQuery->get() as $row) {
            $ids = $this->decodeSerialIds($row->serial_number_ids);
            if (in_array($serialId, $ids, true)) {
                $ref = $row->reference ?: "SR#{$row->sale_return_id}";

                return [
                    'type' => 'standard_sale_return_claim',
                    'document_reference' => $ref,
                    'message' => "Serial number {$serialText} masih memiliki klaim retur penjualan yang belum selesai ({$ref}).",
                ];
            }
        }

        // 5. Unresolved POS Return claims
        $terminalPosStatuses = [
            PosReturn::STATUS_REJECTED,
            PosReturn::STATUS_CANCELLED,
            PosReturn::STATUS_COMPLETED,
            PosReturn::STATUS_ARCHIVED,
        ];

        $posQuery = DB::table('pos_return_lines as prl')
            ->join('pos_returns as pr', 'pr.id', '=', 'prl.pos_return_id')
            ->whereNull('pr.deleted_at')
            ->where('pr.is_reversed', false)
            ->whereNotIn('pr.status', $terminalPosStatuses)
            ->where(function ($q) use ($serialId, $serial) {
                $q->where('prl.product_id', (int) $serial->product_id)
                    ->orWhere('prl.returned_serial_id', $serialId)
                    ->orWhere('prl.replacement_serial_id', $serialId);
            })
            ->select([
                'pr.id as pos_return_id',
                'pr.reference',
                'prl.serial_number_ids',
                'prl.returned_serial_id',
                'prl.replacement_serial_id',
            ]);

        if ($useLock) {
            $posQuery->lockForUpdate();
        }

        foreach ($posQuery->get() as $row) {
            $ids = $this->decodeSerialIds($row->serial_number_ids);
            if (
                (int) ($row->returned_serial_id ?? 0) === $serialId
                || (int) ($row->replacement_serial_id ?? 0) === $serialId
                || in_array($serialId, $ids, true)
            ) {
                $ref = $row->reference ?: "POSR#{$row->pos_return_id}";

                return [
                    'type' => 'pos_return_claim',
                    'document_reference' => $ref,
                    'message' => "Serial number {$serialText} masih memiliki klaim retur POS yang belum selesai ({$ref}).",
                ];
            }
        }

        // 6. Purchase return in-process marker
        if ($serial->is_in_return_process || $serial->status === ProductSerialNumber::STATUS_RETURN_IN_PROCESS) {
            $ref = null;
            if ($serial->purchase_return_id) {
                $prRef = DB::table('purchase_returns')
                    ->where('id', (int) $serial->purchase_return_id)
                    ->value('reference');
                $ref = $prRef ?: "PR#{$serial->purchase_return_id}";
            }

            $suffix = $ref ? " ({$ref})" : '';

            return [
                'type' => 'return_in_process',
                'document_reference' => $ref,
                'message' => "Serial number {$serialText} sedang dalam proses retur{$suffix}.",
            ];
        }

        return null;
    }

    /**
     * @return array<int, int>
     */
    private function decodeSerialIds(mixed $raw): array
    {
        if (is_array($raw)) {
            return array_values(array_filter(array_map('intval', $raw)));
        }

        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return [];
        }

        return array_values(array_filter(array_map('intval', $decoded)));
    }
}
