<?php

namespace Modules\Purchase\Services\DTOs;

/**
 * Immutable normalized monetary result for a single Purchase line.
 *
 * Precision contract (matching purchase-manual-line-total-authority and UOM specs):
 * - enteredUnitPrice: 2-decimal stored/displayed price per entered unit.
 * - exactEnteredUnitPrice: high-precision entered price retained for repeating
 *   conversion prices (e.g. 100,000 / 3) during unit round-trips.
 * - canonicalUnitPrice: 6-decimal base-unit cost stored in `unit_price` and `price`.
 * - enteredDiscountInput: 2-decimal user-entered discount (currency per entered unit
 *   for fixed discounts, percentage 0..100 for percentage discounts).
 * - enteredDiscountCurrency: 2-decimal currency discount per entered unit.
 * - canonicalDiscountAmount: 2-decimal currency discount per base unit stored in
 *   `product_discount_amount`.
 * - subTotal, subTotalBeforeTax, productTaxAmount: 2-decimal currency amounts
 *   satisfying `subTotalBeforeTax + productTaxAmount === subTotal`.
 */
final class PurchaseLinePricingResult
{
    public function __construct(
        public readonly string $pricingSource,
        public readonly float $enteredQuantity,
        public readonly float $canonicalQuantity,
        public readonly float $conversionFactor,
        public readonly float $enteredUnitPrice,
        public readonly float $exactEnteredUnitPrice,
        public readonly float $canonicalUnitPrice,
        public readonly string $discountType,
        public readonly float $enteredDiscountInput,
        public readonly float $enteredDiscountCurrency,
        public readonly float $canonicalDiscountAmount,
        public readonly float $exactCanonicalDiscountAmount,
        public readonly bool $isDiscountCapped,
        public readonly float $subTotal,
        public readonly float $subTotalBeforeTax,
        public readonly float $productTaxAmount,
    ) {
    }

    /**
     * Format values for PurchaseDetail / PurchaseNormalizer persistence.
     *
     * @return array<string, mixed>
     */
    public function toPersistenceArray(): array
    {
        return [
            'pricing_source' => $this->pricingSource,
            'entered_quantity' => number_format($this->enteredQuantity, 3, '.', ''),
            'quantity' => number_format($this->canonicalQuantity, 3, '.', ''),
            'conversion_factor' => number_format($this->conversionFactor, 6, '.', ''),
            'entered_unit_price' => number_format($this->enteredUnitPrice, 2, '.', ''),
            'unit_price' => number_format($this->canonicalUnitPrice, 6, '.', ''),
            'price' => round($this->canonicalUnitPrice, 6),
            'product_discount_type' => $this->discountType,
            'entered_product_discount_amount' => number_format($this->enteredDiscountInput, 2, '.', ''),
            'product_discount_amount' => round($this->canonicalDiscountAmount, 2),
            'sub_total' => round($this->subTotal, 2),
            'sub_total_before_tax' => round($this->subTotalBeforeTax, 2),
            'product_tax_amount' => round($this->productTaxAmount, 2),
        ];
    }
}
