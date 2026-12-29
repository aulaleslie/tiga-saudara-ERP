<?php

namespace Modules\Purchase\Services;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use InvalidArgumentException;
use Modules\Purchase\Services\DTOs\PurchaseLinePricingResult;

/**
 * Purchase-specific decimal-safe monetary calculation boundary.
 *
 * Pricing intent semantics:
 * - `automatic`: forward calculation from unit price, quantity, discount, and tax mode
 *   (default for newly added rows or legacy payloads without explicit manual intent).
 * - `manual_unit_price`: forward calculation where the user explicitly committed a unit
 *   price; dependent subtotal, tax, DPP, and canonical price are derived from it.
 * - `manual_line_total`: reverse calculation where the user explicitly committed the
 *   final row total (after line discount, including tax, before document discount/shipping).
 *   The exact committed total (rounded once to 2 decimals) is authoritative; entered unit
 *   price is back-solved and rounded to 2 decimals, canonical price is derived from that
 *   entered price to 6 decimals, and DPP + tax are allocated to sum to the exact total.
 *
 * No-op and precision semantics:
 * - Entered unit prices keep 2 decimals; canonical base-unit prices keep 6 decimals.
 * - Non-divisible manual totals (e.g., total 100,000 for qty 3 -> entered price 33,333.33,
 *   subtotal 100,000.00) remain authoritative across save, reload, and same-value
 *   confirmations. Subsequent genuine quantity/discount/tax/unit edits recalculate forward
 *   using the established entered-price semantics.
 * - Purchase totals are always exact to 2 decimals without Sales/POS increment rounding.
 */
class PurchaseLinePricingCalculator
{
    public const INTENT_AUTOMATIC = 'automatic';
    public const INTENT_MANUAL_UNIT_PRICE = 'manual_unit_price';
    public const INTENT_MANUAL_LINE_TOTAL = 'manual_line_total';

    public const VALID_INTENTS = [
        self::INTENT_AUTOMATIC,
        self::INTENT_MANUAL_UNIT_PRICE,
        self::INTENT_MANUAL_LINE_TOTAL,
    ];

    /** Fits decimal(15,6): 9 integer digits + 6 fractional digits. */
    public const MAX_UNIT_PRICE = '999999999.99';

    /** Fits decimal(15,2): 13 integer digits + 2 fractional digits. */
    public const MAX_LINE_TOTAL = '9999999999999.99';

    private const INTERNAL_SCALE = 12;

    /**
     * Dispatch to forward (unit price) or reverse (manual line total) calculation.
     *
     * @throws InvalidArgumentException
     */
    public function calculate(
        string $pricingIntent,
        float|int|string $enteredQuantity,
        float|int|string $conversionFactor = '1',
        float|int|string|null $enteredUnitPrice = null,
        float|int|string|null $manualLineTotal = null,
        string $discountType = 'fixed',
        float|int|string $enteredDiscountInput = '0',
        float|int|string $taxRatePercent = '0',
        bool $isTaxIncluded = false,
        bool $isDiscountCapped = false,
        float|int|string|null $exactCanonicalUnitPrice = null
    ): PurchaseLinePricingResult {
        $normalizedIntent = strtolower(trim($pricingIntent));

        if ($normalizedIntent === self::INTENT_MANUAL_LINE_TOTAL) {
            if ($manualLineTotal === null) {
                throw new InvalidArgumentException('Total baris wajib diisi untuk mode total manual.');
            }

            return $this->calculateFromLineTotal(
                enteredQuantity: $enteredQuantity,
                manualLineTotal: $manualLineTotal,
                conversionFactor: $conversionFactor,
                discountType: $discountType,
                enteredDiscountInput: $enteredDiscountInput,
                taxRatePercent: $taxRatePercent,
                isTaxIncluded: $isTaxIncluded,
            );
        }

        if (! in_array($normalizedIntent, [self::INTENT_AUTOMATIC, self::INTENT_MANUAL_UNIT_PRICE], true)) {
            $normalizedIntent = self::INTENT_MANUAL_UNIT_PRICE;
        }

        if ($enteredUnitPrice === null) {
            throw new InvalidArgumentException('Harga satuan wajib diisi.');
        }

        return $this->calculateFromUnitPrice(
            enteredQuantity: $enteredQuantity,
            enteredUnitPrice: $enteredUnitPrice,
            conversionFactor: $conversionFactor,
            discountType: $discountType,
            enteredDiscountInput: $enteredDiscountInput,
            taxRatePercent: $taxRatePercent,
            isTaxIncluded: $isTaxIncluded,
            pricingSource: $normalizedIntent,
            isDiscountCapped: $isDiscountCapped,
            exactCanonicalUnitPrice: $exactCanonicalUnitPrice,
        );
    }

    /**
     * Forward calculation: entered unit price -> subtotal, DPP, tax, canonical price & discount.
     *
     * @throws InvalidArgumentException
     */
    public function calculateFromUnitPrice(
        float|int|string $enteredQuantity,
        float|int|string $enteredUnitPrice,
        float|int|string $conversionFactor = '1',
        string $discountType = 'fixed',
        float|int|string $enteredDiscountInput = '0',
        float|int|string $taxRatePercent = '0',
        bool $isTaxIncluded = false,
        string $pricingSource = self::INTENT_MANUAL_UNIT_PRICE,
        bool $isDiscountCapped = false,
        float|int|string|null $exactCanonicalUnitPrice = null
    ): PurchaseLinePricingResult {
        $qtyBd = $this->parsePositiveDecimal($enteredQuantity, 'Kuantitas', 3);
        $factorBd = $this->parsePositiveDecimal($conversionFactor, 'Faktor konversi', 6);
        $canonicalQtyBd = $qtyBd->multipliedBy($factorBd)->toScale(3, RoundingMode::HALF_UP);

        $exactEnteredPriceBd = $this->parseNonNegativeDecimal($enteredUnitPrice, 'Harga satuan', self::MAX_UNIT_PRICE);
        $storedEnteredPriceBd = $exactEnteredPriceBd->toScale(2, RoundingMode::HALF_UP);

        if ($exactCanonicalUnitPrice !== null && $exactCanonicalUnitPrice !== '') {
            $canonicalPriceBd = $this->parseNonNegativeDecimal($exactCanonicalUnitPrice, 'Harga satuan kanonik', self::MAX_UNIT_PRICE)
                ->toScale(6, RoundingMode::HALF_UP);
        } else {
            $canonicalPriceBd = $exactEnteredPriceBd->dividedBy($factorBd, 6, RoundingMode::HALF_UP);
        }

        $discType = $this->normalizeDiscountType($discountType);
        $rawDiscountBd = $this->parseNonNegativeDecimal($enteredDiscountInput, 'Diskon', self::MAX_UNIT_PRICE);
        $zero = BigDecimal::zero();
        $hundred = BigDecimal::of('100');
        $capped = $isDiscountCapped;

        if ($discType === 'percentage') {
            if ($rawDiscountBd->compareTo($hundred) >= 0) {
                $pctBd = $hundred;
                $capped = true;
            } else {
                $pctBd = $rawDiscountBd->toScale(2, RoundingMode::HALF_UP);
            }
            $enteredDiscountInputBd = $pctBd;
            $enteredDiscountExactBd = $exactEnteredPriceBd
                ->multipliedBy($pctBd)
                ->dividedBy($hundred, self::INTERNAL_SCALE, RoundingMode::HALF_UP);
            $enteredDiscountCurrencyBd = $enteredDiscountExactBd->toScale(2, RoundingMode::HALF_UP);
            $canonicalDiscountExactBd = $canonicalPriceBd
                ->multipliedBy($pctBd)
                ->dividedBy($hundred, self::INTERNAL_SCALE, RoundingMode::HALF_UP);
            $canonicalDiscountAmountBd = $canonicalDiscountExactBd->toScale(2, RoundingMode::HALF_UP);
        } else {
            if ($capped || ($exactEnteredPriceBd->compareTo($zero) >= 0 && $rawDiscountBd->compareTo($exactEnteredPriceBd) >= 0 && $rawDiscountBd->compareTo($zero) > 0)) {
                $enteredDiscountExactBd = $exactEnteredPriceBd;
                $enteredDiscountInputBd = $storedEnteredPriceBd;
                $enteredDiscountCurrencyBd = $storedEnteredPriceBd;
                $canonicalDiscountExactBd = $canonicalPriceBd;
                $canonicalDiscountAmountBd = $canonicalPriceBd->toScale(2, RoundingMode::HALF_UP);
                $capped = $exactEnteredPriceBd->compareTo($zero) > 0;
            } elseif ($rawDiscountBd->compareTo($zero) <= 0) {
                $enteredDiscountExactBd = $zero;
                $enteredDiscountInputBd = $zero;
                $enteredDiscountCurrencyBd = $zero;
                $canonicalDiscountExactBd = $zero;
                $canonicalDiscountAmountBd = $zero;
                $capped = false;
            } else {
                $enteredDiscountExactBd = $rawDiscountBd;
                $enteredDiscountInputBd = $rawDiscountBd->toScale(2, RoundingMode::HALF_UP);
                $enteredDiscountCurrencyBd = $enteredDiscountInputBd;
                $canonicalDiscountExactBd = $rawDiscountBd->dividedBy($factorBd, self::INTERNAL_SCALE, RoundingMode::HALF_UP);
                if ($canonicalDiscountExactBd->compareTo($canonicalPriceBd) > 0) {
                    $canonicalDiscountExactBd = $canonicalPriceBd;
                }
                $canonicalDiscountAmountBd = $canonicalDiscountExactBd->toScale(2, RoundingMode::HALF_UP);
                $capped = false;
            }
        }

        $netEnteredPriceBd = $exactEnteredPriceBd->minus($enteredDiscountExactBd);
        if ($netEnteredPriceBd->compareTo($zero) < 0) {
            $netEnteredPriceBd = $zero;
        }

        $taxRatePercentBd = $this->parseNonNegativeDecimal($taxRatePercent, 'Tarif pajak', '100');
        $taxMultiplierBd = BigDecimal::one()->plus(
            $taxRatePercentBd->dividedBy($hundred, self::INTERNAL_SCALE, RoundingMode::HALF_UP)
        );

        $lineNetBd = $netEnteredPriceBd->multipliedBy($qtyBd);

        if ($isTaxIncluded || $taxRatePercentBd->compareTo($zero) <= 0) {
            $subTotalBd = $lineNetBd->toScale(2, RoundingMode::HALF_UP);
        } else {
            $subTotalBd = $lineNetBd->multipliedBy($taxMultiplierBd)->toScale(2, RoundingMode::HALF_UP);
        }

        $allocated = $this->allocateTax($subTotalBd, $taxRatePercentBd);

        return new PurchaseLinePricingResult(
            pricingSource: $pricingSource,
            enteredQuantity: $qtyBd->toFloat(),
            canonicalQuantity: $canonicalQtyBd->toFloat(),
            conversionFactor: $factorBd->toFloat(),
            enteredUnitPrice: $storedEnteredPriceBd->toFloat(),
            exactEnteredUnitPrice: $exactEnteredPriceBd->toFloat(),
            canonicalUnitPrice: $canonicalPriceBd->toFloat(),
            discountType: $discType,
            enteredDiscountInput: $enteredDiscountInputBd->toFloat(),
            enteredDiscountCurrency: $enteredDiscountCurrencyBd->toFloat(),
            canonicalDiscountAmount: $canonicalDiscountAmountBd->toFloat(),
            exactCanonicalDiscountAmount: $canonicalDiscountExactBd->toFloat(),
            isDiscountCapped: $capped,
            subTotal: $allocated['sub_total']->toFloat(),
            subTotalBeforeTax: $allocated['sub_total_before_tax']->toFloat(),
            productTaxAmount: $allocated['product_tax_amount']->toFloat(),
        );
    }

    /**
     * Reverse calculation: committed final row total -> derived entered/canonical unit price,
     * discount snapshots, and tax allocation that sum to the exact committed total.
     *
     * @throws InvalidArgumentException
     */
    public function calculateFromLineTotal(
        float|int|string $enteredQuantity,
        float|int|string $manualLineTotal,
        float|int|string $conversionFactor = '1',
        string $discountType = 'fixed',
        float|int|string $enteredDiscountInput = '0',
        float|int|string $taxRatePercent = '0',
        bool $isTaxIncluded = false
    ): PurchaseLinePricingResult {
        $qtyBd = $this->parsePositiveDecimal($enteredQuantity, 'Kuantitas', 3);
        $factorBd = $this->parsePositiveDecimal($conversionFactor, 'Faktor konversi', 6);
        $canonicalQtyBd = $qtyBd->multipliedBy($factorBd)->toScale(3, RoundingMode::HALF_UP);

        $committedTotalBd = $this->parseNonNegativeDecimal($manualLineTotal, 'Total baris', self::MAX_LINE_TOTAL)
            ->toScale(2, RoundingMode::HALF_UP);

        $zero = BigDecimal::zero();
        $hundred = BigDecimal::of('100');
        $taxRatePercentBd = $this->parseNonNegativeDecimal($taxRatePercent, 'Tarif pajak', '100');
        $taxMultiplierBd = BigDecimal::one()->plus(
            $taxRatePercentBd->dividedBy($hundred, self::INTERNAL_SCALE, RoundingMode::HALF_UP)
        );

        // Net effective price per entered unit (after discount, before exclusive tax).
        if ($isTaxIncluded || $taxRatePercentBd->compareTo($zero) <= 0) {
            $effectivePriceBd = $committedTotalBd->dividedBy($qtyBd, self::INTERNAL_SCALE, RoundingMode::HALF_UP);
        } else {
            $effectivePriceBd = $committedTotalBd
                ->dividedBy($taxMultiplierBd, self::INTERNAL_SCALE, RoundingMode::HALF_UP)
                ->dividedBy($qtyBd, self::INTERNAL_SCALE, RoundingMode::HALF_UP);
        }

        $discType = $this->normalizeDiscountType($discountType);
        $rawDiscountBd = $this->parseNonNegativeDecimal($enteredDiscountInput, 'Diskon', self::MAX_UNIT_PRICE);
        $capped = false;

        if ($discType === 'percentage') {
            if ($rawDiscountBd->compareTo($hundred) >= 0) {
                if ($committedTotalBd->compareTo($zero) > 0) {
                    throw new InvalidArgumentException('Total baris lebih dari 0 tidak dimungkinkan dengan diskon 100%.');
                }
                $enteredDiscountInputBd = $hundred;
                $storedEnteredPriceBd = $zero->toScale(2, RoundingMode::HALF_UP);
                $enteredDiscountCurrencyBd = $zero->toScale(2, RoundingMode::HALF_UP);
                $capped = true;
            } else {
                $pctBd = $rawDiscountBd->toScale(2, RoundingMode::HALF_UP);
                $complementBd = BigDecimal::one()->minus(
                    $pctBd->dividedBy($hundred, self::INTERNAL_SCALE, RoundingMode::HALF_UP)
                );
                $rawEnteredPriceBd = $effectivePriceBd->dividedBy($complementBd, self::INTERNAL_SCALE, RoundingMode::HALF_UP);
                $storedEnteredPriceBd = $rawEnteredPriceBd->toScale(2, RoundingMode::HALF_UP);
                $enteredDiscountInputBd = $pctBd;
                $enteredDiscountCurrencyBd = $storedEnteredPriceBd
                    ->multipliedBy($pctBd)
                    ->dividedBy($hundred, 2, RoundingMode::HALF_UP);
            }

            if ($storedEnteredPriceBd->compareTo(BigDecimal::of(self::MAX_UNIT_PRICE)) > 0) {
                throw new InvalidArgumentException('Harga satuan hasil perhitungan melebihi batas maksimum.');
            }

            $canonicalPriceBd = $storedEnteredPriceBd->dividedBy($factorBd, 6, RoundingMode::HALF_UP);
            $canonicalDiscountExactBd = $canonicalPriceBd
                ->multipliedBy($enteredDiscountInputBd)
                ->dividedBy($hundred, self::INTERNAL_SCALE, RoundingMode::HALF_UP);
            $canonicalDiscountAmountBd = $canonicalDiscountExactBd->toScale(2, RoundingMode::HALF_UP);
        } else {
            $fixedDiscountBd = $rawDiscountBd->toScale(2, RoundingMode::HALF_UP);
            $rawEnteredPriceBd = $effectivePriceBd->plus($fixedDiscountBd);
            $storedEnteredPriceBd = $rawEnteredPriceBd->toScale(2, RoundingMode::HALF_UP);

            if ($storedEnteredPriceBd->compareTo(BigDecimal::of(self::MAX_UNIT_PRICE)) > 0) {
                throw new InvalidArgumentException('Harga satuan hasil perhitungan melebihi batas maksimum.');
            }

            $enteredDiscountInputBd = $fixedDiscountBd;
            $enteredDiscountCurrencyBd = $fixedDiscountBd->compareTo($storedEnteredPriceBd) > 0
                ? $storedEnteredPriceBd
                : $fixedDiscountBd;
            $capped = $committedTotalBd->compareTo($zero) === 0
                && $fixedDiscountBd->compareTo($zero) > 0
                && $fixedDiscountBd->compareTo($storedEnteredPriceBd) >= 0;

            $canonicalPriceBd = $storedEnteredPriceBd->dividedBy($factorBd, 6, RoundingMode::HALF_UP);
            $canonicalDiscountExactBd = $enteredDiscountCurrencyBd->dividedBy($factorBd, self::INTERNAL_SCALE, RoundingMode::HALF_UP);
            if ($canonicalDiscountExactBd->compareTo($canonicalPriceBd) > 0) {
                $canonicalDiscountExactBd = $canonicalPriceBd;
            }
            $canonicalDiscountAmountBd = $canonicalDiscountExactBd->toScale(2, RoundingMode::HALF_UP);
        }

        $allocated = $this->allocateTax($committedTotalBd, $taxRatePercentBd);

        return new PurchaseLinePricingResult(
            pricingSource: self::INTENT_MANUAL_LINE_TOTAL,
            enteredQuantity: $qtyBd->toFloat(),
            canonicalQuantity: $canonicalQtyBd->toFloat(),
            conversionFactor: $factorBd->toFloat(),
            enteredUnitPrice: $storedEnteredPriceBd->toFloat(),
            exactEnteredUnitPrice: $storedEnteredPriceBd->toFloat(),
            canonicalUnitPrice: $canonicalPriceBd->toFloat(),
            discountType: $discType,
            enteredDiscountInput: $enteredDiscountInputBd->toFloat(),
            enteredDiscountCurrency: $enteredDiscountCurrencyBd->toFloat(),
            canonicalDiscountAmount: $canonicalDiscountAmountBd->toFloat(),
            exactCanonicalDiscountAmount: $canonicalDiscountExactBd->toFloat(),
            isDiscountCapped: $capped,
            subTotal: $allocated['sub_total']->toFloat(),
            subTotalBeforeTax: $allocated['sub_total_before_tax']->toFloat(),
            productTaxAmount: $allocated['product_tax_amount']->toFloat(),
        );
    }

    /**
     * Allocate DPP (sub_total_before_tax) and tax from an authoritative final total.
     * Always guarantees `sub_total_before_tax + product_tax_amount === sub_total`.
     *
     * @return array{sub_total: BigDecimal, sub_total_before_tax: BigDecimal, product_tax_amount: BigDecimal}
     */
    public function allocateTax(BigDecimal $committedTotal, BigDecimal $taxRatePercent): array
    {
        $total = $committedTotal->toScale(2, RoundingMode::HALF_UP);
        $zero = BigDecimal::zero()->toScale(2, RoundingMode::HALF_UP);

        if ($taxRatePercent->compareTo(BigDecimal::zero()) <= 0 || $total->compareTo(BigDecimal::zero()) <= 0) {
            return [
                'sub_total' => $total,
                'sub_total_before_tax' => $total,
                'product_tax_amount' => $zero,
            ];
        }

        $taxMultiplier = BigDecimal::one()->plus(
            $taxRatePercent->dividedBy(BigDecimal::of('100'), self::INTERNAL_SCALE, RoundingMode::HALF_UP)
        );
        $dpp = $total->dividedBy($taxMultiplier, 2, RoundingMode::HALF_UP);
        $tax = $total->minus($dpp)->toScale(2, RoundingMode::HALF_UP);

        return [
            'sub_total' => $total,
            'sub_total_before_tax' => $dpp,
            'product_tax_amount' => $tax,
        ];
    }

    /**
     * Parse a raw user or payload number string (supporting standard decimals and
     * Indonesian localized currency formatting such as `2.185.000` and `2.185.000,50`).
     *
     * Returns null for blank, non-finite, or malformed inputs.
     */
    public function parseLocalizedNumber(mixed $raw, bool $treatThreeDigitDotAsThousands = true): ?string
    {
        if ($raw === null) {
            return null;
        }

        if (is_int($raw)) {
            return (string) $raw;
        }

        if (is_float($raw)) {
            if (! is_finite($raw)) {
                return null;
            }
            $formatted = rtrim(rtrim(sprintf('%.12F', $raw), '0'), '.');

            return $formatted === '-0' ? '0' : $formatted;
        }

        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        // Reject scientific notation, letters, currency symbols, or spaces inside numbers.
        if (! preg_match('/^-?[\d.,]+$/', $trimmed)) {
            return null;
        }

        $negative = str_starts_with($trimmed, '-');
        $unsigned = $negative ? substr($trimmed, 1) : $trimmed;
        if ($unsigned === '' || str_starts_with($unsigned, '.') || str_starts_with($unsigned, ',') || str_ends_with($unsigned, '.') || str_ends_with($unsigned, ',')) {
            return null;
        }

        $commaCount = substr_count($unsigned, ',');
        $dotCount = substr_count($unsigned, '.');

        if ($commaCount > 1) {
            return null;
        }

        if ($commaCount === 1) {
            [$intPart, $decPart] = explode(',', $unsigned, 2);
            if ($dotCount > 0) {
                if (! preg_match('/^\d{1,3}(\.\d{3})+$/', $intPart)) {
                    return null;
                }
                $intPart = str_replace('.', '', $intPart);
            } elseif (! ctype_digit($intPart)) {
                return null;
            }
            if (! ctype_digit($decPart)) {
                return null;
            }
            $normalized = $intPart . '.' . $decPart;
        } elseif ($dotCount > 1) {
            if (! preg_match('/^\d{1,3}(\.\d{3})+$/', $unsigned)) {
                return null;
            }
            $normalized = str_replace('.', '', $unsigned);
        } elseif ($dotCount === 1) {
            [$intPart, $decPart] = explode('.', $unsigned, 2);
            if (! ctype_digit($intPart) || ! ctype_digit($decPart)) {
                return null;
            }
            if (
                $treatThreeDigitDotAsThousands
                && strlen($decPart) === 3
                && strlen($intPart) >= 1
                && strlen($intPart) <= 3
                && $intPart !== '0'
                && ! str_starts_with($intPart, '0')
            ) {
                $normalized = $intPart . $decPart;
            } else {
                $normalized = $intPart . '.' . $decPart;
            }
        } else {
            if (! ctype_digit($unsigned)) {
                return null;
            }
            $normalized = $unsigned;
        }

        return ($negative ? '-' : '') . $normalized;
    }

    /**
     * Parse and validate a non-negative bounded amount.
     *
     * @throws InvalidArgumentException
     */
    public function parseNonNegativeDecimal(
        mixed $raw,
        string $fieldLabel,
        string $maxValue,
        bool $treatThreeDigitDotAsThousands = false
    ): BigDecimal {
        $normalized = $this->parseLocalizedNumber($raw, $treatThreeDigitDotAsThousands);
        if ($normalized === null) {
            throw new InvalidArgumentException("{$fieldLabel} harus berupa angka yang valid.");
        }

        try {
            $decimal = BigDecimal::of($normalized);
        } catch (MathException) {
            throw new InvalidArgumentException("{$fieldLabel} harus berupa angka yang valid.");
        }

        if ($decimal->compareTo(BigDecimal::zero()) < 0) {
            throw new InvalidArgumentException("{$fieldLabel} tidak boleh negatif.");
        }

        if ($decimal->compareTo(BigDecimal::of($maxValue)) > 0) {
            throw new InvalidArgumentException("{$fieldLabel} melebihi batas maksimum yang diizinkan.");
        }

        return $decimal;
    }

    /**
     * Parse and validate a positive decimal (e.g. quantity or conversion factor).
     *
     * @throws InvalidArgumentException
     */
    private function parsePositiveDecimal(mixed $raw, string $fieldLabel, int $maxScale): BigDecimal
    {
        $normalized = $this->parseLocalizedNumber($raw, false);
        if ($normalized === null) {
            throw new InvalidArgumentException("{$fieldLabel} harus berupa angka yang valid.");
        }

        try {
            $decimal = BigDecimal::of($normalized);
        } catch (MathException) {
            throw new InvalidArgumentException("{$fieldLabel} harus berupa angka yang valid.");
        }

        if ($decimal->compareTo(BigDecimal::zero()) <= 0) {
            throw new InvalidArgumentException("{$fieldLabel} harus lebih besar dari nol.");
        }

        return $decimal->toScale($maxScale, RoundingMode::HALF_UP);
    }

    private function normalizeDiscountType(string $discountType): string
    {
        $type = strtolower(trim($discountType));

        return $type === 'percentage' ? 'percentage' : 'fixed';
    }
}
