<?php

namespace Modules\Pos\Services;

use DomainException;

class PosActionContextService
{
    /**
     * @param  array<string, mixed>  $cart
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    public function buildQtyReduceContext(array $cart, int $lineId, array $line, int $requestedQty): array
    {
        $fromQty = (int) ($line['qty'] ?? 0);
        if ($requestedQty < 1 || $requestedQty >= $fromQty) {
            throw new DomainException('Kuantitas yang diminta harus lebih kecil dari kuantitas saat ini dan minimal 1.');
        }

        $snapshot = $this->qtyReduceSnapshot($cart, $lineId, $line);

        return [
            'qty' => $requestedQty,
            'from_qty' => $fromQty,
            'context_version' => 1,
            'context_snapshot' => $snapshot,
            'context_hash' => $this->hashSnapshot($snapshot),
        ];
    }

    /**
     * @param  array<string, mixed>  $requestPayload
     * @param  array<string, mixed>  $cart
     * @param  array<string, mixed>  $line
     */
    public function validateQtyReduceContext(
        array $requestPayload,
        array $cart,
        int $lineId,
        array $line,
        int $requestedQty,
        ?\Modules\Pos\Entities\PosActionApprovalRequest $request = null
    ): void {
        $approvedToQty = $requestPayload['qty']
            ?? $requestPayload['to_qty']
            ?? $requestPayload['new_qty']
            ?? $requestPayload['requested_qty']
            ?? null;

        if ($approvedToQty === null || ! is_numeric($approvedToQty) || (int) $approvedToQty !== $requestedQty) {
            throw new DomainException('APPROVAL_VALUE_MISMATCH');
        }

        $expectedHash = $requestPayload['context_hash'] ?? null;
        if (! is_string($expectedHash) || $expectedHash === '') {
            $this->invalidateRequestOnDrift($request);
            throw new DomainException('APPROVAL_CONTEXT_DRIFT');
        }

        $currentSnapshot = $this->qtyReduceSnapshot($cart, $lineId, $line);
        if (! hash_equals($expectedHash, $this->hashSnapshot($currentSnapshot))) {
            $this->invalidateRequestOnDrift($request);
            throw new DomainException('APPROVAL_CONTEXT_DRIFT');
        }
    }

    /**
     * @param  array<string, mixed>  $cart
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    public function buildLineRemoveContext(array $cart, int $lineId, array $line): array
    {
        $snapshot = $this->lineRemoveSnapshot($cart, $lineId, $line);

        return [
            'context_version' => 1,
            'context_snapshot' => $snapshot,
            'context_hash' => $this->hashSnapshot($snapshot),
        ];
    }

    /**
     * @param  array<string, mixed>  $requestPayload
     * @param  array<string, mixed>  $cart
     * @param  array<string, mixed>  $line
     */
    public function validateLineRemoveContext(
        array $requestPayload,
        array $cart,
        int $lineId,
        array $line,
        ?\Modules\Pos\Entities\PosActionApprovalRequest $request = null
    ): void {
        $expectedHash = $requestPayload['context_hash'] ?? null;
        if (! is_string($expectedHash) || $expectedHash === '') {
            $this->invalidateRequestOnDrift($request);
            throw new DomainException('APPROVAL_CONTEXT_DRIFT');
        }

        $currentSnapshot = $this->lineRemoveSnapshot($cart, $lineId, $line);
        if (! hash_equals($expectedHash, $this->hashSnapshot($currentSnapshot))) {
            $this->invalidateRequestOnDrift($request);
            throw new DomainException('APPROVAL_CONTEXT_DRIFT');
        }
    }

    /**
     * @param  array<string, mixed>  $cart
     * @return array<string, mixed>
     */
    public function buildCartClearContext(array $cart): array
    {
        $snapshot = $this->cartClearSnapshot($cart);

        return [
            'context_version' => 1,
            'context_snapshot' => $snapshot,
            'context_hash' => $this->hashSnapshot($snapshot),
        ];
    }

    /**
     * @param  array<string, mixed>  $requestPayload
     * @param  array<string, mixed>  $cart
     */
    public function validateCartClearContext(
        array $requestPayload,
        array $cart,
        ?\Modules\Pos\Entities\PosActionApprovalRequest $request = null
    ): void {
        $expectedHash = $requestPayload['context_hash'] ?? null;
        if (! is_string($expectedHash) || $expectedHash === '') {
            $this->invalidateRequestOnDrift($request);
            throw new DomainException('APPROVAL_CONTEXT_DRIFT');
        }

        $currentSnapshot = $this->cartClearSnapshot($cart);
        if (! hash_equals($expectedHash, $this->hashSnapshot($currentSnapshot))) {
            $this->invalidateRequestOnDrift($request);
            throw new DomainException('APPROVAL_CONTEXT_DRIFT');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function buildTransactionCancelContext(\Modules\Pos\Entities\PosTransaction $transaction): array
    {
        $snapshot = $this->transactionCancelSnapshot($transaction);

        return [
            'context_version' => 1,
            'context_snapshot' => $snapshot,
            'context_hash' => $this->hashSnapshot($snapshot),
        ];
    }

    /**
     * @param  array<string, mixed>  $requestPayload
     */
    public function validateTransactionCancelContext(
        array $requestPayload,
        \Modules\Pos\Entities\PosTransaction $transaction,
        ?\Modules\Pos\Entities\PosActionApprovalRequest $request = null
    ): void {
        $expectedHash = $requestPayload['context_hash'] ?? null;
        if (! is_string($expectedHash) || $expectedHash === '') {
            $this->invalidateRequestOnDrift($request);
            throw new DomainException('APPROVAL_CONTEXT_DRIFT');
        }

        $currentSnapshot = $this->transactionCancelSnapshot($transaction);
        if (! hash_equals($expectedHash, $this->hashSnapshot($currentSnapshot))) {
            $this->invalidateRequestOnDrift($request);
            throw new DomainException('APPROVAL_CONTEXT_DRIFT');
        }
    }

    /**
     * @param  array<string, mixed>  $cartSnapshot
     * @param  array<string, mixed>  $paymentState
     * @return array<string, mixed>
     */
    public function buildDebtCheckoutContext(
        array $cartSnapshot,
        ?int $paymentTermId = null,
        array $paymentState = []
    ): array {
        $customerId = $this->extractCustomerId($cartSnapshot);
        $snapshot = $this->debtCheckoutSnapshot($cartSnapshot, $customerId, $paymentTermId, $paymentState);

        return [
            'context_version' => 1,
            'context_snapshot' => $snapshot,
            'context_hash' => $this->hashSnapshot($snapshot),
        ];
    }

    /**
     * @param  array<string, mixed>  $requestPayload
     * @param  array<string, mixed>  $cartSnapshot
     * @param  array<string, mixed>  $paymentState
     */
    public function validateDebtCheckoutContext(
        array $requestPayload,
        array $cartSnapshot,
        ?int $resolvedCustomerId,
        ?int $paymentTermId = null,
        array $paymentState = [],
        ?\Modules\Pos\Entities\PosActionApprovalRequest $request = null
    ): void {
        $expectedHash = $requestPayload['context_hash'] ?? null;
        if (! is_string($expectedHash) || $expectedHash === '') {
            $this->invalidateRequestOnDrift($request);
            throw new DomainException('APPROVAL_CONTEXT_DRIFT');
        }

        $savedSnapshot = is_array($requestPayload['context_snapshot'] ?? null) ? $requestPayload['context_snapshot'] : [];
        $boundTermId = isset($savedSnapshot['payment_term_id']) ? (int) $savedSnapshot['payment_term_id'] : null;
        $compareTermId = $boundTermId !== null ? $paymentTermId : null;

        $currentSnapshot = $this->debtCheckoutSnapshot($cartSnapshot, $resolvedCustomerId, $compareTermId, $paymentState);
        if (! hash_equals($expectedHash, $this->hashSnapshot($currentSnapshot))) {
            $this->invalidateRequestOnDrift($request);
            throw new DomainException('APPROVAL_CONTEXT_DRIFT');
        }
    }

    public function invalidateRequestOnDrift(?\Modules\Pos\Entities\PosActionApprovalRequest $request): void
    {
        if ($request === null) {
            return;
        }

        \Modules\Pos\Entities\PosActionApprovalRequest::query()
            ->whereKey($request->id)
            ->where('status', \Modules\Pos\Entities\PosActionApprovalRequest::STATUS_APPROVED)
            ->update([
                'status' => \Modules\Pos\Entities\PosActionApprovalRequest::STATUS_EXPIRED,
                'updated_at' => now(),
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function transactionCancelSnapshot(\Modules\Pos\Entities\PosTransaction $transaction): array
    {
        return [
            'transaction_id' => (int) $transaction->id,
            'setting_id' => (int) $transaction->setting_id,
            'status' => (string) $transaction->status,
            'updated_at' => $transaction->updated_at ? $transaction->updated_at->toIso8601String() : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $cartSnapshot
     * @param  array<string, mixed>  $paymentState
     * @return array<string, mixed>
     */
    private function debtCheckoutSnapshot(
        array $cartSnapshot,
        ?int $customerId,
        ?int $paymentTermId,
        array $paymentState = []
    ): array {
        $totals = is_array($cartSnapshot['totals'] ?? null) ? $cartSnapshot['totals'] : [];
        $normalizedPayments = $this->normalizePaymentLines($paymentState['payments'] ?? []);
        $amountPaidMinor = ! empty($normalizedPayments)
            ? array_sum(array_column($normalizedPayments, 'amount_minor'))
            : (int) round(((float) ($paymentState['amount_paid'] ?? 0)) * 100);

        return [
            'grand_total_minor' => (int) round(((float) ($totals['grand_total'] ?? 0)) * 100),
            'subtotal_minor' => (int) round(((float) ($totals['subtotal'] ?? 0)) * 100),
            'discount_total_minor' => (int) round(((float) ($totals['discount_total'] ?? 0)) * 100),
            'tax_total_minor' => (int) round(((float) ($totals['tax_total'] ?? 0)) * 100),
            'customer_id' => ($customerId !== null && $customerId > 0) ? $customerId : null,
            'active_transaction_id' => isset($cartSnapshot['active_transaction_id']) ? (int) $cartSnapshot['active_transaction_id'] : null,
            'payment_term_id' => ($paymentTermId !== null && $paymentTermId > 0) ? $paymentTermId : null,
            'amount_paid_minor' => $amountPaidMinor,
            'payment_lines' => $normalizedPayments,
            'staged_payments' => $this->normalizeStagedPayments($cartSnapshot['staged_payments'] ?? ($paymentState['staged_payments'] ?? [])),
        ];
    }

    /**
     * @param  array<string, mixed>  $cartSnapshot
     */
    private function extractCustomerId(array $cartSnapshot): ?int
    {
        $customerId = $cartSnapshot['customer']['resolved_customer_id']
            ?? $cartSnapshot['customer']['id']
            ?? $cartSnapshot['selected_customer_id']
            ?? $cartSnapshot['customer_id']
            ?? null;

        return ($customerId !== null && (int) $customerId > 0) ? (int) $customerId : null;
    }

    /**
     * @param  array<string, mixed>  $cart
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function qtyReduceSnapshot(array $cart, int $lineId, array $line): array
    {
        return [
            'line_id' => $lineId,
            'product_id' => (int) ($line['product_id'] ?? 0),
            'uom_id' => isset($line['uom_id']) ? (int) $line['uom_id'] : null,
            'from_qty' => (int) ($line['qty'] ?? 0),
            'assigned_serials' => $this->normalizeSerials($line['assigned_serials'] ?? []),
            'active_transaction_id' => isset($cart['active_transaction_id']) ? (int) $cart['active_transaction_id'] : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $cart
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function lineRemoveSnapshot(array $cart, int $lineId, array $line): array
    {
        return array_merge($this->lineDetailSnapshot($lineId, $line), [
            'active_transaction_id' => isset($cart['active_transaction_id']) ? (int) $cart['active_transaction_id'] : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $cart
     * @return array<string, mixed>
     */
    private function cartClearSnapshot(array $cart): array
    {
        $lines = [];
        $rawLines = is_array($cart['lines'] ?? null) ? $cart['lines'] : [];
        ksort($rawLines);

        foreach ($rawLines as $lineId => $line) {
            if (! is_array($line)) {
                continue;
            }
            $lines[] = $this->lineDetailSnapshot((int) $lineId, $line);
        }

        return [
            'active_transaction_id' => isset($cart['active_transaction_id']) ? (int) $cart['active_transaction_id'] : null,
            'customer_id' => $this->extractCustomerId($cart),
            'discount_type' => (string) ($cart['bill_discount_type'] ?? $cart['discount_type'] ?? 'fixed'),
            'discount_value_minor' => (int) round(((float) ($cart['bill_discount_value'] ?? $cart['discount_value'] ?? 0)) * 100),
            'tax_id' => isset($cart['tax_id']) ? (int) $cart['tax_id'] : null,
            'tax_mode' => $cart['tax_mode'] ?? null,
            'staged_payments' => $this->normalizeStagedPayments($cart['staged_payments'] ?? []),
            'lines' => $lines,
        ];
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function lineDetailSnapshot(int $lineId, array $line): array
    {
        $bundleComponents = [];
        $rawComponents = $line['bundle_components'] ?? $line['bundle_items'] ?? [];
        if (is_array($rawComponents)) {
            foreach ($rawComponents as $comp) {
                if (! is_array($comp)) {
                    continue;
                }
                $bundleComponents[] = [
                    'product_id' => (int) ($comp['product_id'] ?? 0),
                    'qty' => (int) ($comp['qty'] ?? $comp['quantity'] ?? 0),
                    'assigned_serials' => $this->normalizeSerials($comp['assigned_serials'] ?? []),
                ];
            }
        }

        return [
            'line_id' => $lineId,
            'product_id' => (int) ($line['product_id'] ?? 0),
            'uom_id' => isset($line['uom_id']) ? (int) $line['uom_id'] : null,
            'qty' => (int) ($line['qty'] ?? 0),
            'unit_price_minor' => (int) round(((float) ($line['unit_price'] ?? 0)) * 100),
            'line_discount_type' => (string) ($line['line_discount_type'] ?? 'fixed'),
            'line_discount_value_minor' => (int) round(((float) ($line['line_discount_value'] ?? 0)) * 100),
            'tax_id' => isset($line['tax_id']) ? (int) $line['tax_id'] : null,
            'is_taxable' => isset($line['is_taxable']) ? (bool) $line['is_taxable'] : null,
            'tax_mode' => $line['tax_mode'] ?? null,
            'tax_rate' => isset($line['tax_rate']) ? (float) $line['tax_rate'] : null,
            'bundle_id' => isset($line['bundle_id']) ? (int) $line['bundle_id'] : null,
            'bundle_key' => $line['bundle_key'] ?? null,
            'bundle_parent_line_id' => isset($line['bundle_parent_line_id']) ? (int) $line['bundle_parent_line_id'] : null,
            'is_bundle' => (bool) ($line['is_bundle'] ?? false),
            'is_bundle_component' => (bool) ($line['is_bundle_component'] ?? false),
            'bundle_components' => $bundleComponents,
            'assigned_serials' => $this->normalizeSerials($line['assigned_serials'] ?? []),
        ];
    }

    /**
     * @param  mixed  $payments
     * @return array<int, array<string, mixed>>
     */
    private function normalizePaymentLines(mixed $payments): array
    {
        if (! is_array($payments)) {
            return [];
        }

        $normalized = [];
        foreach ($payments as $p) {
            if (! is_array($p)) {
                continue;
            }
            $amountMinor = isset($p['amount_minor_units'])
                ? (int) $p['amount_minor_units']
                : (int) round(((float) ($p['amount'] ?? $p['amount_paid'] ?? 0)) * 100);
            if ($amountMinor <= 0) {
                continue;
            }
            $methodId = $p['payment_method_id'] ?? $p['method_id'] ?? null;
            $normalized[] = [
                'payment_method_id' => $methodId !== null ? (int) $methodId : null,
                'amount_minor' => $amountMinor,
            ];
        }

        usort($normalized, static fn (array $a, array $b): int => [$a['payment_method_id'], $a['amount_minor']] <=> [$b['payment_method_id'], $b['amount_minor']]);

        return $normalized;
    }

    /**
     * @param  mixed  $stagedPayments
     * @return array<int, array<string, mixed>>
     */
    private function normalizeStagedPayments(mixed $stagedPayments): array
    {
        if (! is_array($stagedPayments)) {
            return [];
        }

        $normalized = [];
        foreach ($stagedPayments as $sp) {
            if (! is_array($sp)) {
                continue;
            }
            $normalized[] = [
                'id' => isset($sp['id']) ? (int) $sp['id'] : null,
                'payment_method_id' => isset($sp['payment_method_id']) ? (int) $sp['payment_method_id'] : null,
                'amount_minor' => (int) round(((float) ($sp['amount'] ?? 0)) * 100),
                'status' => (string) ($sp['status'] ?? ''),
            ];
        }

        usort($normalized, static fn (array $a, array $b): int => [$a['id'], $a['payment_method_id'], $a['amount_minor']] <=> [$b['id'], $b['payment_method_id'], $b['amount_minor']]);

        return $normalized;
    }

    /**
     * @param  mixed  $serials
     * @return array<int, string>
     */
    private function normalizeSerials(mixed $serials): array
    {
        if (! is_array($serials)) {
            return [];
        }

        $normalized = [];
        foreach ($serials as $item) {
            if (is_array($item)) {
                $val = $item['serial_number'] ?? $item['serial'] ?? $item['id'] ?? json_encode($item);
                $normalized[] = (string) $val;
            } else {
                $normalized[] = (string) $item;
            }
        }

        sort($normalized);

        return array_values($normalized);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function hashSnapshot(array $snapshot): string
    {
        return hash('sha256', (string) json_encode($snapshot));
    }
}
