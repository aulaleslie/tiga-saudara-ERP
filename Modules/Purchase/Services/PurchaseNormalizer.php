<?php

namespace Modules\Purchase\Services;

use Illuminate\Support\Collection;

class PurchaseNormalizer
{
    /**
     * @param  iterable<int, mixed>  $detailInputs
     * @return array{
     *     header: array<string, mixed>,
     *     details: array<int, array<string, mixed>>,
     *     computed_discount_amount: float
     * }
     */
    /** Transient cart-option flag set only when an explicit monetary edit occurred. */
    public const EXPLICIT_EDIT_FLAG = 'pricing_explicitly_edited';

    /** @var array<int, float> Tax rates by id, memoized per normalize() call. */
    private array $taxRateCache = [];

    private ?float $defaultTaxRate = null;

    private ?PurchaseLinePricingCalculator $pricingCalculator = null;

    private function pricingCalculator(): PurchaseLinePricingCalculator
    {
        return $this->pricingCalculator ??= app(PurchaseLinePricingCalculator::class);
    }

    public function normalize(
        array $header,
        iterable $detailInputs,
        bool $isPkp,
        ?int $settingId = null,
        mixed $existingPurchaseOrDetails = null
    ): array {
        $details = [];

        $trustedDetailsMap = [];
        if ($existingPurchaseOrDetails instanceof \Modules\Purchase\Entities\Purchase) {
            $existingPurchaseOrDetails->loadMissing('purchaseDetails');
            foreach ($existingPurchaseOrDetails->purchaseDetails as $d) {
                $trustedDetailsMap[(int) $d->id] = $d;
            }
        } elseif ($existingPurchaseOrDetails instanceof Collection) {
            foreach ($existingPurchaseOrDetails as $d) {
                $id = is_object($d) ? ($d->id ?? null) : ($d['id'] ?? null);
                if ($id) {
                    $trustedDetailsMap[(int) $id] = $d;
                }
            }
        } elseif (is_array($existingPurchaseOrDetails)) {
            foreach ($existingPurchaseOrDetails as $d) {
                $id = is_object($d) ? ($d->id ?? null) : ($d['id'] ?? null);
                if ($id) {
                    $trustedDetailsMap[(int) $id] = $d;
                }
            }
        }

        // Whether the submitted prices already contain tax. Without this the
        // automatic branch would re-apply the tax rate to a tax-inclusive price.
        $isTaxIncluded = (bool) ($header['is_tax_included'] ?? false);

        $this->taxRateCache = [];
        $this->defaultTaxRate = null;

        foreach ($detailInputs as $detailInput) {
            $details[] = $this->normalizeDetail(
                $detailInput,
                $isPkp,
                $settingId,
                $isTaxIncluded,
                $trustedDetailsMap
            );
        }

        $totalSubTotal = array_sum(array_map(
            static fn (array $detail): float => (float) $detail['sub_total'],
            $details
        ));
        $taxAmount = array_sum(array_map(
            static fn (array $detail): float => (float) $detail['product_tax_amount'],
            $details
        ));

        $discountPercentage = $this->toFloat($header['discount_percentage'] ?? 0);
        $discountAmount = $this->toFloat($header['discount_amount'] ?? 0);
        $shippingAmount = $this->toFloat($header['shipping_amount'] ?? $header['shipping'] ?? 0);
        $paidAmount = $this->toFloat($header['paid_amount'] ?? 0);

        $computedDiscountAmount = $discountPercentage > 0
            ? $this->roundMoney($totalSubTotal * ($discountPercentage / 100))
            : $this->roundMoney($discountAmount);

        $totalAmount = $this->roundMoney($totalSubTotal - $computedDiscountAmount + $shippingAmount);
        $dueAmount = $this->roundMoney(max($totalAmount - $paidAmount, 0));

        $hasPreservedHistoricalTax = ! $isPkp && $taxAmount > 0.0 && collect($details)->contains(
            static fn (array $detail): bool => ! empty($detail['_unchanged_historical']) && (float) ($detail['product_tax_amount'] ?? 0) > 0.0
        );

        $normalizedHeader = [
            'tax_id' => $isPkp ? $this->normalizeNullableInt($header['tax_id'] ?? null) : null,
            'tax_percentage' => $isPkp ? $this->toFloat($header['tax_percentage'] ?? 0) : 0.0,
            'tax_amount' => ($isPkp || $hasPreservedHistoricalTax) ? $this->roundMoney($taxAmount) : 0.0,
            'discount_percentage' => $discountPercentage,
            'discount_amount' => $discountAmount,
            'shipping_amount' => $this->roundMoney($shippingAmount),
            'total_amount' => $totalAmount,
            'due_amount' => $dueAmount,
        ];

        return [
            'header' => $normalizedHeader,
            'details' => $details,
            'computed_discount_amount' => $computedDiscountAmount,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeDetail(
        mixed $detailInput,
        bool $isPkp,
        ?int $settingId = null,
        bool $isTaxIncluded = false,
        array $trustedDetailsMap = []
    ): array {
        $options = $this->extractOptions($detailInput);
        $quantity = $this->normalizeQuantity($detailInput, $options);
        $unitPrice = data_get($detailInput, 'price') !== null || data_get($detailInput, 'unit_price') !== null
            ? $this->toFloat(data_get($detailInput, 'unit_price', data_get($detailInput, 'price')))
            : (array_key_exists('unit_price', $options)
                ? $this->toFloat($options['unit_price'])
                : 0.0);
        $price = $this->toFloat(data_get($detailInput, 'price', $unitPrice));
        $discountAmount = $this->toFloat($options['product_discount'] ?? data_get($detailInput, 'discount') ?? data_get($detailInput, 'product_discount_amount'));
        $pricingSource = strtolower(trim((string) ($options['pricing_source'] ?? data_get($detailInput, 'pricing_source') ?? 'manual')));

        $recalcRequired = (bool) (
            $options[\App\Support\RowTotalRoundingCalculator::RECALC_FLAG]
                ?? data_get($detailInput, \App\Support\RowTotalRoundingCalculator::RECALC_FLAG)
                ?? false
        );
        $explicitlyEdited = (bool) (
            $options[self::EXPLICIT_EDIT_FLAG]
                ?? data_get($detailInput, self::EXPLICIT_EDIT_FLAG)
                ?? false
        );

        $productId = (int) (data_get($detailInput, 'id') ?? data_get($detailInput, 'product_id') ?? 0);
        $convId = data_get($detailInput, 'product_unit_conversion_id') ?? data_get($detailInput, 'options.product_unit_conversion_id');
        $unitId = data_get($detailInput, 'purchase_unit_id') ?? data_get($detailInput, 'options.purchase_unit_id');

        $detailId = data_get($detailInput, 'options.purchase_detail_id')
            ?? data_get($detailInput, 'options.' . \Modules\Purchase\Services\PurchaseMonetaryEditService::DETAIL_ID_OPTION)
            ?? data_get($detailInput, 'purchase_detail_id');
        $existingDetail = ($detailId && isset($trustedDetailsMap[(int) $detailId]))
            ? $trustedDetailsMap[(int) $detailId]
            : null;

        // An unchanged historical row retains its full persisted monetary representation,
        // including pre-existing mismatches or high-precision snapshots, without silent repair.
        if (
            $existingDetail !== null
            && ! $recalcRequired
            && ! $explicitlyEdited
            && $this->isUnchangedHistoricalRow($existingDetail, $detailInput, $options, $productId, $convId, $unitId, $isPkp)
        ) {
            return $this->buildUnchangedHistoricalDetail($existingDetail, $isPkp);
        }

        $effectiveIsTaxIncluded = $isPkp && $isTaxIncluded;
        $rawTaxOption = $options['product_tax'] ?? data_get($detailInput, 'options.product_tax') ?? data_get($detailInput, 'tax_id') ?? data_get($detailInput, 'product_tax');
        $normalizedTaxId = $isPkp
            ? $this->normalizeNullableInt($rawTaxOption)
            : null;
        $taxRate = $this->resolveTaxRate($normalizedTaxId, $isPkp);
        $taxRatePercent = $taxRate * 100.0;

        $uomSnapshot = [];
        $enteredQuantity = $quantity;
        $conversionFactor = 1.0;
        $exactCanonicalPriceFromConversion = null;

        if ($productId > 0) {
            $product = \Modules\Product\Entities\Product::find($productId);
            if ($product) {
                $snapshotData = [];
                if ($existingDetail !== null) {
                    $existingProductId = is_object($existingDetail) ? (int) $existingDetail->product_id : (int) ($existingDetail['product_id'] ?? 0);

                    if ($existingProductId === $productId) {
                        $storedConvId = is_object($existingDetail) ? $existingDetail->product_unit_conversion_id : ($existingDetail['product_unit_conversion_id'] ?? null);
                        $storedUnitId = is_object($existingDetail) ? $existingDetail->purchase_unit_id : ($existingDetail['purchase_unit_id'] ?? null);

                        $storedConvId = $storedConvId ? (int) $storedConvId : null;
                        $storedUnitId = $storedUnitId ? (int) $storedUnitId : null;

                        $parsedConvId = $convId ? (int) $convId : null;
                        $parsedUnitId = $unitId ? (int) $unitId : null;

                        $convUnchanged = ($parsedConvId === null || $parsedConvId === $storedConvId);
                        $unitUnchanged = ($parsedUnitId === null || $parsedUnitId === $storedUnitId);

                        if ($convUnchanged && $unitUnchanged) {
                            $snapshotData = [
                                'is_unchanged_historical' => true,
                                'purchase_unit_id' => is_object($existingDetail) ? $existingDetail->purchase_unit_id : ($existingDetail['purchase_unit_id'] ?? null),
                                'product_unit_conversion_id' => is_object($existingDetail) ? $existingDetail->product_unit_conversion_id : ($existingDetail['product_unit_conversion_id'] ?? null),
                                'conversion_factor' => is_object($existingDetail) ? $existingDetail->effective_conversion_factor : ($existingDetail['conversion_factor'] ?? 1.0),
                                'unit_name' => is_object($existingDetail) ? $existingDetail->effective_unit_name : ($existingDetail['unit_name'] ?? 'UNIT'),
                                'base_unit_name' => is_object($existingDetail) ? $existingDetail->effective_base_unit_name : ($existingDetail['base_unit_name'] ?? 'UNIT'),
                            ];

                            // Only preserve historical unit_price precision when the row was NOT
                            // explicitly repriced; an explicit price/total edit replaces the old
                            // monetary snapshot and must bypass stale-price preservation.
                            if (! $explicitlyEdited && $pricingSource !== PurchaseLinePricingCalculator::INTENT_MANUAL_LINE_TOTAL) {
                                $snapshotData['unit_price'] = is_object($existingDetail) ? $existingDetail->unit_price : ($existingDetail['unit_price'] ?? null);
                                $snapshotData['entered_unit_price'] = is_object($existingDetail) ? $existingDetail->effective_entered_unit_price : ($existingDetail['entered_unit_price'] ?? null);
                            }
                        }
                    }
                }

                $rawQty = data_get($detailInput, 'entered_quantity')
                    ?? data_get($detailInput, 'qty')
                    ?? data_get($detailInput, 'quantity')
                    ?? $quantity;

                $rawPrice = data_get($detailInput, 'entered_unit_price')
                    ?? ($options['entered_unit_price'] ?? null)
                    ?? (data_get($detailInput, 'price') !== null || data_get($detailInput, 'unit_price') !== null
                        ? data_get($detailInput, 'unit_price', data_get($detailInput, 'price'))
                        : (array_key_exists('unit_price', $options)
                            ? $options['unit_price']
                            : null));

                $conversionService = app(\Modules\Purchase\Services\PurchaseUomConversionService::class);
                $convResult = $conversionService->convert(
                    $product,
                    $rawQty,
                    $rawPrice !== null ? (float) $rawPrice : null,
                    $convId ? (int) $convId : null,
                    $unitId ? (int) $unitId : null,
                    $snapshotData,
                    $settingId ? (int) $settingId : null
                );

                $quantity = $convResult->canonicalQuantity;
                $enteredQuantity = $convResult->enteredQuantity;
                $conversionFactor = (float) $convResult->conversionFactor;

                // Canonical (base-unit) cost is established solely from the entered price
                // and the server-loaded, validated conversion factor -- or, for an
                // unchanged existing line, from the stored PurchaseDetail via
                // $snapshotData.
                if ($convResult->normalizedUnitPrice !== null) {
                    $unitPrice = $convResult->normalizedUnitPrice;
                    $price = $convResult->normalizedUnitPrice;
                    $exactCanonicalPriceFromConversion = $convResult->normalizedUnitPrice;
                }

                $uomSnapshot = $convResult->toArray();
                $uomSnapshot['unit_price'] = number_format($unitPrice, 6, '.', '');

                $discountSemantics = $this->resolveDiscountSemantics(
                    $detailInput,
                    $options,
                    $unitPrice,
                    $conversionFactor
                );

                $discountType = $discountSemantics['discount_type'];
                $discountAmount = $discountSemantics['canonical_discount'];
                $rawDiscountInput = $discountSemantics['entered_discount'];

                $uomSnapshot['entered_product_discount_amount'] = number_format($rawDiscountInput, 2, '.', '');
            }
        }

        if (empty($uomSnapshot)) {
            $discountSemantics = $this->resolveDiscountSemantics(
                $detailInput,
                $options,
                $unitPrice,
                1.0
            );

            $discountType = $discountSemantics['discount_type'];
            $discountAmount = $discountSemantics['canonical_discount'];
            $rawDiscountInput = $discountSemantics['entered_discount'];

            $uomSnapshot = [
                'purchase_unit_id' => $unitId ? (int) $unitId : null,
                'product_unit_conversion_id' => $convId ? (int) $convId : null,
                'quantity' => number_format($quantity, 3, '.', ''),
                'entered_quantity' => number_format($enteredQuantity, 3, '.', ''),
                'unit_price' => number_format($unitPrice, 6, '.', ''),
                'entered_unit_price' => number_format($unitPrice, 2, '.', ''),
                'entered_product_discount_amount' => number_format($rawDiscountInput, 2, '.', ''),
                'conversion_factor' => '1.000000',
                'unit_name' => 'UNIT',
                'base_unit_name' => 'UNIT',
            ];
        }

        $isDiscountCapped = ! empty($options['is_discount_capped'])
            || (bool) data_get($detailInput, 'is_discount_capped');

        // Explicit manual_line_total intent: committed total is authoritative; derive
        // entered price, canonical price, discount snapshots, DPP, and tax together.
        if ($pricingSource === PurchaseLinePricingCalculator::INTENT_MANUAL_LINE_TOTAL) {
            $manualTotal = data_get($detailInput, 'manual_line_total')
                ?? ($options['manual_line_total'] ?? null)
                ?? ($options['sub_total'] ?? null)
                ?? data_get($detailInput, 'sub_total');

            if ($manualTotal === null) {
                $manualTotal = $this->resolveIncomingSubTotal($detailInput, $options, $price, $quantity, $discountAmount);
            }

            $calcResult = $this->pricingCalculator()->calculateFromLineTotal(
                enteredQuantity: $enteredQuantity > 0 ? $enteredQuantity : max(0.001, $quantity),
                manualLineTotal: (float) $manualTotal,
                conversionFactor: $conversionFactor,
                discountType: $discountType,
                enteredDiscountInput: $rawDiscountInput,
                taxRatePercent: $taxRatePercent,
                isTaxIncluded: $effectiveIsTaxIncluded,
            );

            $uomSnapshot['entered_unit_price'] = number_format($calcResult->enteredUnitPrice, 2, '.', '');
            $uomSnapshot['unit_price'] = number_format($calcResult->canonicalUnitPrice, 6, '.', '');
            $uomSnapshot['entered_product_discount_amount'] = number_format($calcResult->enteredDiscountInput, 2, '.', '');

            return array_merge([
                'product_id' => $productId,
                'product_name' => (string) (data_get($detailInput, 'name') ?? data_get($detailInput, 'product_name') ?? ''),
                'product_code' => (string) ($options['code'] ?? data_get($detailInput, 'product_code') ?? ''),
                'quantity' => $quantity,
                'unit_price' => $calcResult->canonicalUnitPrice,
                'price' => $calcResult->canonicalUnitPrice,
                'product_discount_type' => $calcResult->discountType,
                'product_discount_amount' => $calcResult->canonicalDiscountAmount,
                'sub_total' => $calcResult->subTotal,
                'product_tax_amount' => $isPkp ? $calcResult->productTaxAmount : 0.0,
                'tax_id' => $normalizedTaxId,
                'sub_total_before_tax' => $calcResult->subTotalBeforeTax,
                'pricing_source' => PurchaseLinePricingCalculator::INTENT_MANUAL_LINE_TOTAL,
            ], $uomSnapshot);
        }

        // Explicit manual_unit_price intent: entered unit price is authoritative;
        // always derive subtotal, DPP, tax, and canonical price, ignoring any
        // contradictory supplied subtotal.
        if ($pricingSource === PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE) {
            $authoritativeEnteredPrice = data_get($detailInput, 'entered_unit_price')
                ?? ($options['entered_unit_price'] ?? null)
                ?? (data_get($detailInput, 'price') !== null || data_get($detailInput, 'unit_price') !== null
                    ? data_get($detailInput, 'unit_price', data_get($detailInput, 'price'))
                    : ($options['unit_price'] ?? $unitPrice));

            $calcResult = $this->pricingCalculator()->calculateFromUnitPrice(
                enteredQuantity: $enteredQuantity > 0 ? $enteredQuantity : max(0.001, $quantity),
                enteredUnitPrice: (float) $authoritativeEnteredPrice,
                conversionFactor: $conversionFactor,
                discountType: $discountType,
                enteredDiscountInput: $rawDiscountInput,
                taxRatePercent: $taxRatePercent,
                isTaxIncluded: $effectiveIsTaxIncluded,
                pricingSource: PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE,
                isDiscountCapped: $isDiscountCapped,
                exactCanonicalUnitPrice: $exactCanonicalPriceFromConversion,
            );

            $uomSnapshot['entered_unit_price'] = number_format($calcResult->enteredUnitPrice, 2, '.', '');
            $uomSnapshot['unit_price'] = number_format($calcResult->canonicalUnitPrice, 6, '.', '');
            $uomSnapshot['entered_product_discount_amount'] = number_format($calcResult->enteredDiscountInput, 2, '.', '');

            return array_merge([
                'product_id' => $productId,
                'product_name' => (string) (data_get($detailInput, 'name') ?? data_get($detailInput, 'product_name') ?? ''),
                'product_code' => (string) ($options['code'] ?? data_get($detailInput, 'product_code') ?? ''),
                'quantity' => $quantity,
                'unit_price' => $calcResult->canonicalUnitPrice,
                'price' => $calcResult->canonicalUnitPrice,
                'product_discount_type' => $calcResult->discountType,
                'product_discount_amount' => $calcResult->canonicalDiscountAmount,
                'sub_total' => $calcResult->subTotal,
                'product_tax_amount' => $isPkp ? $calcResult->productTaxAmount : 0.0,
                'tax_id' => $normalizedTaxId,
                'sub_total_before_tax' => $calcResult->subTotalBeforeTax,
                'pricing_source' => PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE,
            ], $uomSnapshot);
        }

        if ($settingId && $pricingSource === PurchaseLinePricingCalculator::INTENT_AUTOMATIC) {
            $suppliedSubTotal = array_key_exists('sub_total', $options)
                ? $this->toFloat($options['sub_total'])
                : (data_get($detailInput, 'sub_total') !== null ? $this->toFloat(data_get($detailInput, 'sub_total')) : null);

            if (! $recalcRequired && ! $explicitlyEdited && $suppliedSubTotal !== null) {
                $roundedSubTotal = $this->roundMoney($suppliedSubTotal);
                if ($taxRate > 0 && $roundedSubTotal > 0) {
                    $allocated = $this->pricingCalculator()->allocateTax(
                        \Brick\Math\BigDecimal::of((string) $roundedSubTotal),
                        \Brick\Math\BigDecimal::of((string) $taxRatePercent)
                    );
                    $incomingTaxAmount = $allocated['product_tax_amount']->toFloat();
                    $subTotalBeforeTax = $allocated['sub_total_before_tax']->toFloat();
                } else {
                    $incomingTaxAmount = 0.0;
                    $subTotalBeforeTax = $roundedSubTotal;
                }
                $incomingSubTotal = $roundedSubTotal;
            } else {
                $authoritativeEnteredPrice = data_get($detailInput, 'entered_unit_price')
                    ?? ($options['entered_unit_price'] ?? null)
                    ?? (data_get($detailInput, 'price') !== null || data_get($detailInput, 'unit_price') !== null
                        ? data_get($detailInput, 'unit_price', data_get($detailInput, 'price'))
                        : ($options['unit_price'] ?? $unitPrice));

                $calcResult = $this->pricingCalculator()->calculateFromUnitPrice(
                    enteredQuantity: $enteredQuantity > 0 ? $enteredQuantity : max(0.001, $quantity),
                    enteredUnitPrice: (float) $authoritativeEnteredPrice,
                    conversionFactor: $conversionFactor,
                    discountType: $discountType,
                    enteredDiscountInput: $rawDiscountInput,
                    taxRatePercent: $taxRatePercent,
                    isTaxIncluded: $effectiveIsTaxIncluded,
                    pricingSource: PurchaseLinePricingCalculator::INTENT_AUTOMATIC,
                    isDiscountCapped: $isDiscountCapped,
                    exactCanonicalUnitPrice: $exactCanonicalPriceFromConversion,
                );

                $incomingSubTotal = $calcResult->subTotal;
                $subTotalBeforeTax = $calcResult->subTotalBeforeTax;
                $incomingTaxAmount = $calcResult->productTaxAmount;
                $unitPrice = $calcResult->canonicalUnitPrice;
                $price = $calcResult->canonicalUnitPrice;
                $discountAmount = $calcResult->canonicalDiscountAmount;
                $uomSnapshot['entered_unit_price'] = number_format($calcResult->enteredUnitPrice, 2, '.', '');
                $uomSnapshot['unit_price'] = number_format($calcResult->canonicalUnitPrice, 6, '.', '');
                $uomSnapshot['entered_product_discount_amount'] = number_format($calcResult->enteredDiscountInput, 2, '.', '');
            }
        } else {
            $incomingSubTotal = $this->resolveIncomingSubTotal($detailInput, $options, $price, $quantity, $discountAmount);
            $incomingTaxAmount = $this->resolveIncomingTaxAmount($detailInput, $options, $incomingSubTotal);
            $subTotalBeforeTax = $this->resolveSubTotalBeforeTax($detailInput, $options, $incomingSubTotal, $incomingTaxAmount, $price, $quantity, $discountAmount);
        }

        $normalizedTaxAmount = $isPkp ? $this->roundMoney($incomingTaxAmount) : 0.0;
        // A non-PKP business stores no tax, so the authoritative row total there is
        // the tax-stripped DPP rather than the tax-inclusive amount.
        $normalizedSubTotal = $isPkp
            ? $this->roundMoney($incomingSubTotal)
            : $this->roundMoney($subTotalBeforeTax);

        return array_merge([
            'product_id' => $productId,
            'product_name' => (string) (data_get($detailInput, 'name') ?? data_get($detailInput, 'product_name') ?? ''),
            'product_code' => (string) ($options['code'] ?? data_get($detailInput, 'product_code') ?? ''),
            'quantity' => $quantity,
            // Both columns are decimal(15,6) and hold the same canonical base-unit
            // price. Rounding to 2 here would leave `price` disagreeing with the
            // 6-decimal `unit_price` the snapshot merges in below.
            'unit_price' => $this->roundCanonicalPrice($unitPrice),
            'price' => $this->roundCanonicalPrice($price),
            'product_discount_type' => $discountType,
            'product_discount_amount' => $this->roundMoney($discountAmount),
            'sub_total' => $normalizedSubTotal,
            'product_tax_amount' => $normalizedTaxAmount,
            'tax_id' => $normalizedTaxId,
            'sub_total_before_tax' => $this->roundMoney($subTotalBeforeTax),
            'pricing_source' => $pricingSource,
        ], $uomSnapshot);
    }

    /**
     * Determine whether a submitted detail row matches its persisted baseline without
     * any explicit monetary, quantity, UOM, discount, or tax change.
     */
    private function isUnchangedHistoricalRow(
        mixed $existingDetail,
        mixed $detailInput,
        array $options,
        int $productId,
        mixed $convId,
        mixed $unitId,
        bool $isPkp
    ): bool {
        $existingProductId = is_object($existingDetail)
            ? (int) $existingDetail->product_id
            : (int) ($existingDetail['product_id'] ?? 0);
        if ($existingProductId !== $productId) {
            return false;
        }

        $storedConvId = is_object($existingDetail)
            ? ($existingDetail->product_unit_conversion_id ? (int) $existingDetail->product_unit_conversion_id : null)
            : (! empty($existingDetail['product_unit_conversion_id']) ? (int) $existingDetail['product_unit_conversion_id'] : null);
        $storedUnitId = is_object($existingDetail)
            ? ($existingDetail->purchase_unit_id ? (int) $existingDetail->purchase_unit_id : null)
            : (! empty($existingDetail['purchase_unit_id']) ? (int) $existingDetail['purchase_unit_id'] : null);

        $parsedConvId = $convId ? (int) $convId : null;
        $parsedUnitId = $unitId ? (int) $unitId : null;
        if ($parsedConvId !== $storedConvId || ($parsedUnitId !== null && $parsedUnitId !== $storedUnitId)) {
            return false;
        }

        $storedEnteredQty = (float) (is_object($existingDetail)
            ? $existingDetail->effective_entered_quantity
            : ($existingDetail['entered_quantity'] ?? $existingDetail['quantity'] ?? 0));
        $storedCanonicalQty = (float) (is_object($existingDetail)
            ? $existingDetail->quantity
            : ($existingDetail['quantity'] ?? 0));
        $submittedQty = (float) (data_get($detailInput, 'entered_quantity')
            ?? ($options['entered_quantity'] ?? null)
            ?? data_get($detailInput, 'qty')
            ?? data_get($detailInput, 'quantity')
            ?? 0);
        if (round($submittedQty, 3) !== round($storedEnteredQty, 3) && round($submittedQty, 3) !== round($storedCanonicalQty, 3)) {
            return false;
        }

        $storedEnteredPrice = (float) (is_object($existingDetail)
            ? $existingDetail->effective_entered_unit_price
            : ($existingDetail['entered_unit_price'] ?? $existingDetail['unit_price'] ?? 0));
        $storedCanonicalPrice = (float) (is_object($existingDetail)
            ? $existingDetail->unit_price
            : ($existingDetail['unit_price'] ?? 0));
        $submittedPriceRaw = data_get($detailInput, 'entered_unit_price')
            ?? ($options['entered_unit_price'] ?? null)
            ?? data_get($detailInput, 'price')
            ?? data_get($detailInput, 'unit_price')
            ?? ($options['unit_price'] ?? null);
        if ($submittedPriceRaw !== null && is_numeric($submittedPriceRaw)) {
            $submittedPrice = (float) $submittedPriceRaw;
            $matchesEntered = abs($submittedPrice - $storedEnteredPrice) < 0.005;
            $matchesCanonical = abs($submittedPrice - $storedCanonicalPrice) < 0.000001;
            if (! $matchesEntered && ! $matchesCanonical) {
                return false;
            }
        }

        $storedSubTotal = round((float) (is_object($existingDetail)
            ? $existingDetail->sub_total
            : ($existingDetail['sub_total'] ?? 0)), 2);
        $submittedSubTotalRaw = $options['sub_total'] ?? data_get($detailInput, 'sub_total');
        if ($submittedSubTotalRaw !== null && is_numeric($submittedSubTotalRaw)) {
            if (round((float) $submittedSubTotalRaw, 2) !== $storedSubTotal) {
                return false;
            }
        }

        $storedTaxId = is_object($existingDetail)
            ? ($existingDetail->tax_id ? (int) $existingDetail->tax_id : null)
            : (! empty($existingDetail['tax_id']) ? (int) $existingDetail['tax_id'] : null);
        $submittedTaxId = $this->normalizeNullableInt($options['product_tax'] ?? data_get($detailInput, 'tax_id'));
        if ($submittedTaxId !== $storedTaxId) {
            return false;
        }

        $storedTaxAmount = round((float) (is_object($existingDetail)
            ? ($existingDetail->product_tax_amount ?? 0)
            : ($existingDetail['product_tax_amount'] ?? 0)), 2);
        $submittedTaxAmountRaw = $options['product_tax_amount'] ?? data_get($detailInput, 'product_tax_amount');
        if ($submittedTaxAmountRaw !== null && is_numeric($submittedTaxAmountRaw)) {
            if (round((float) $submittedTaxAmountRaw, 2) !== $storedTaxAmount) {
                return false;
            }
        }

        $storedDiscountType = strtolower((string) (is_object($existingDetail)
            ? ($existingDetail->product_discount_type ?? 'fixed')
            : ($existingDetail['product_discount_type'] ?? 'fixed')));
        $submittedDiscountType = strtolower((string) (
            $options['product_discount_type']
            ?? data_get($detailInput, 'discount_type')
            ?? data_get($detailInput, 'product_discount_type')
            ?? $storedDiscountType
        ));
        if ($submittedDiscountType !== $storedDiscountType) {
            return false;
        }

        $storedEnteredDiscount = is_object($existingDetail) && method_exists($existingDetail, 'resolveEnteredDiscountInput')
            ? round((float) $existingDetail->resolveEnteredDiscountInput(), 2)
            : round((float) ($existingDetail['entered_product_discount_amount'] ?? $existingDetail['product_discount_amount'] ?? 0), 2);
        $submittedDiscountRaw = data_get($detailInput, 'entered_product_discount_amount')
            ?? ($options['entered_product_discount_amount'] ?? null)
            ?? ($options['product_discount_input'] ?? null)
            ?? ($options['product_discount'] ?? null)
            ?? data_get($detailInput, 'discount');
        if ($submittedDiscountRaw !== null && is_numeric($submittedDiscountRaw)) {
            $storedCanonicalDiscount = round((float) (is_object($existingDetail)
                ? ($existingDetail->product_discount_amount ?? 0)
                : ($existingDetail['product_discount_amount'] ?? 0)), 2);
            $submittedDiscount = round((float) $submittedDiscountRaw, 2);
            if ($submittedDiscount !== $storedEnteredDiscount && $submittedDiscount !== $storedCanonicalDiscount) {
                return false;
            }
        }

        $storedPricingSource = strtolower((string) (is_object($existingDetail)
            ? ($existingDetail->pricing_source ?? 'manual')
            : ($existingDetail['pricing_source'] ?? 'manual')));
        $submittedPricingSource = strtolower((string) ($options['pricing_source'] ?? data_get($detailInput, 'pricing_source') ?? $storedPricingSource));
        if ($submittedPricingSource !== $storedPricingSource) {
            return false;
        }

        return true;
    }

    /**
     * Build the normalized output for an unchanged historical PurchaseDetail without
     * rewriting pre-existing mismatches, null snapshots, stored tax/totals, or
     * high-precision snapshots.
     *
     * @return array<string, mixed>
     */
    private function buildUnchangedHistoricalDetail(mixed $existingDetail, bool $isPkp): array
    {
        $storedSubTotal = round((float) (is_object($existingDetail) ? $existingDetail->sub_total : ($existingDetail['sub_total'] ?? 0)), 2);
        $storedTax = round((float) (is_object($existingDetail) ? ($existingDetail->product_tax_amount ?? 0) : ($existingDetail['product_tax_amount'] ?? 0)), 2);
        $subTotalBeforeTax = round($storedSubTotal - $storedTax, 2);

        $storedTaxId = is_object($existingDetail)
            ? ($existingDetail->tax_id ? (int) $existingDetail->tax_id : null)
            : (! empty($existingDetail['tax_id']) ? (int) $existingDetail['tax_id'] : null);

        $rawEnteredQty = is_object($existingDetail) ? $existingDetail->entered_quantity : ($existingDetail['entered_quantity'] ?? null);
        $canonicalQty = (float) (is_object($existingDetail) ? $existingDetail->quantity : ($existingDetail['quantity'] ?? 0));
        $rawEnteredUnitPrice = is_object($existingDetail) ? $existingDetail->entered_unit_price : ($existingDetail['entered_unit_price'] ?? null);
        $rawEnteredDiscount = is_object($existingDetail) ? $existingDetail->entered_product_discount_amount : ($existingDetail['entered_product_discount_amount'] ?? null);
        $canonicalUnitPrice = (float) (is_object($existingDetail) ? $existingDetail->unit_price : ($existingDetail['unit_price'] ?? 0));
        $canonicalPrice = (float) (is_object($existingDetail) ? $existingDetail->price : ($existingDetail['price'] ?? $canonicalUnitPrice));
        $conversionFactor = (float) (is_object($existingDetail) ? $existingDetail->effective_conversion_factor : ($existingDetail['conversion_factor'] ?? 1.0));

        return [
            '_unchanged_historical' => true,
            'product_id' => (int) (is_object($existingDetail) ? $existingDetail->product_id : ($existingDetail['product_id'] ?? 0)),
            'product_name' => (string) (is_object($existingDetail) ? $existingDetail->product_name : ($existingDetail['product_name'] ?? '')),
            'product_code' => (string) (is_object($existingDetail) ? $existingDetail->product_code : ($existingDetail['product_code'] ?? '')),
            'quantity' => number_format($canonicalQty, 3, '.', ''),
            'entered_quantity' => $rawEnteredQty !== null ? number_format((float) $rawEnteredQty, 3, '.', '') : null,
            'unit_price' => number_format($canonicalUnitPrice, 6, '.', ''),
            'price' => $this->roundCanonicalPrice($canonicalPrice),
            'entered_unit_price' => $rawEnteredUnitPrice !== null ? number_format((float) $rawEnteredUnitPrice, 2, '.', '') : null,
            'product_discount_type' => strtolower((string) (is_object($existingDetail) ? ($existingDetail->product_discount_type ?? 'fixed') : ($existingDetail['product_discount_type'] ?? 'fixed'))),
            'product_discount_amount' => $this->roundMoney((float) (is_object($existingDetail) ? ($existingDetail->product_discount_amount ?? 0) : ($existingDetail['product_discount_amount'] ?? 0))),
            'entered_product_discount_amount' => $rawEnteredDiscount !== null ? number_format((float) $rawEnteredDiscount, 2, '.', '') : null,
            'sub_total' => $storedSubTotal,
            'product_tax_amount' => $storedTax,
            'tax_id' => $storedTaxId,
            'sub_total_before_tax' => $subTotalBeforeTax,
            'pricing_source' => strtolower((string) (is_object($existingDetail) ? ($existingDetail->pricing_source ?? 'manual') : ($existingDetail['pricing_source'] ?? 'manual'))),
            'purchase_unit_id' => is_object($existingDetail) ? ($existingDetail->purchase_unit_id ? (int) $existingDetail->purchase_unit_id : null) : (! empty($existingDetail['purchase_unit_id']) ? (int) $existingDetail['purchase_unit_id'] : null),
            'product_unit_conversion_id' => is_object($existingDetail) ? ($existingDetail->product_unit_conversion_id ? (int) $existingDetail->product_unit_conversion_id : null) : (! empty($existingDetail['product_unit_conversion_id']) ? (int) $existingDetail['product_unit_conversion_id'] : null),
            'conversion_factor' => number_format($conversionFactor, 6, '.', ''),
            'unit_name' => (string) (is_object($existingDetail) ? $existingDetail->effective_unit_name : ($existingDetail['unit_name'] ?? 'UNIT')),
            'base_unit_name' => (string) (is_object($existingDetail) ? $existingDetail->effective_base_unit_name : ($existingDetail['base_unit_name'] ?? 'UNIT')),
        ];
    }

    /**
     * Resolve a tax rate as a fraction, memoized for the current normalize() call
     * so a many-line document does not issue one Tax query per row.
     */
    private function resolveTaxRate(?int $taxId, bool $isPkp): float
    {
        if ($taxId) {
            if (! array_key_exists($taxId, $this->taxRateCache)) {
                $value = \Modules\Setting\Entities\Tax::query()->whereKey($taxId)->value('value');
                $this->taxRateCache[$taxId] = $value !== null ? (float) $value / 100 : 0.0;
            }

            return $this->taxRateCache[$taxId];
        }

        if (! $isPkp) {
            return 0.0;
        }

        if ($this->defaultTaxRate === null) {
            $defaultTaxVal = \Modules\Setting\Entities\Tax::query()->where('is_default', true)->value('value');
            $this->defaultTaxRate = $defaultTaxVal !== null ? (float) $defaultTaxVal / 100 : 0.0;
        }

        return $this->defaultTaxRate;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractOptions(mixed $detailInput): array
    {
        $options = data_get($detailInput, 'options', []);

        if ($options instanceof Collection) {
            return $options->all();
        }

        if (is_object($options) && method_exists($options, 'toArray')) {
            return $options->toArray();
        }

        return is_array($options) ? $options : [];
    }

    private function normalizeQuantity(mixed $detailInput, array $options): float
    {
        $quantity = data_get($detailInput, 'qty');

        if ($quantity === null) {
            $quantity = data_get($detailInput, 'quantity', $options['quantity'] ?? 0);
        }

        return max(0.0, round((float) $quantity, 3));
    }

    private function resolveIncomingSubTotal(mixed $detailInput, array $options, float $price, float $quantity, float $discountAmount): float
    {
        $pricingSource = (string) ($options['pricing_source'] ?? data_get($detailInput, 'pricing_source') ?? 'manual');

        if ($pricingSource !== 'automatic' && array_key_exists('sub_total', $options)) {
            return $this->toFloat($options['sub_total']);
        }

        if ($pricingSource !== 'automatic' && data_get($detailInput, 'sub_total') !== null) {
            return $this->toFloat(data_get($detailInput, 'sub_total'));
        }

        $effectivePrice = data_get($detailInput, 'price') !== null || data_get($detailInput, 'unit_price') !== null
            ? $price
            : (array_key_exists('unit_price', $options) ? $this->toFloat($options['unit_price']) : $price);
        return $this->roundMoney(max($effectivePrice - $discountAmount, 0) * $quantity);
    }

    private function resolveIncomingTaxAmount(mixed $detailInput, array $options, float $incomingSubTotal): float
    {
        $pricingSource = (string) ($options['pricing_source'] ?? data_get($detailInput, 'pricing_source') ?? 'manual');

        if ($pricingSource !== 'automatic' && array_key_exists('product_tax_amount', $options)) {
            return $this->toFloat($options['product_tax_amount']);
        }

        if ($pricingSource !== 'automatic' && data_get($detailInput, 'product_tax_amount') !== null) {
            return $this->toFloat(data_get($detailInput, 'product_tax_amount'));
        }

        if ($pricingSource !== 'automatic' && array_key_exists('sub_total_before_tax', $options)) {
            return $this->roundMoney($incomingSubTotal - $this->toFloat($options['sub_total_before_tax']));
        }

        return 0.0;
    }

    private function resolveSubTotalBeforeTax(
        mixed $detailInput,
        array $options,
        float $incomingSubTotal,
        float $incomingTaxAmount,
        float $price,
        float $quantity,
        float $discountAmount
    ): float {
        $pricingSource = (string) ($options['pricing_source'] ?? data_get($detailInput, 'pricing_source') ?? 'manual');

        if ($pricingSource !== 'automatic' && array_key_exists('sub_total_before_tax', $options)) {
            return $this->toFloat($options['sub_total_before_tax']);
        }

        if ($pricingSource !== 'automatic' && data_get($detailInput, 'sub_total_before_tax') !== null) {
            return $this->toFloat(data_get($detailInput, 'sub_total_before_tax'));
        }

        if ($incomingTaxAmount > 0) {
            return $this->roundMoney($incomingSubTotal - $incomingTaxAmount);
        }

        return $this->roundMoney(max($price - $discountAmount, 0) * $quantity);
    }

    private function toFloat(mixed $value): float
    {
        if ($value === null || $value === '') {
            return 0.0;
        }

        return (float) $value;
    }

    private function normalizeNullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_numeric($value) ? (int) $value : null;
    }

    private function roundMoney(float $value): float
    {
        return round($value, 2);
    }

    /**
     * Canonical base-unit prices keep 6 decimals: dividing an entered price by a
     * conversion factor frequently repeats (100,000 / 3), and truncating to 2 here
     * would lose the precision the decimal(15,6) price columns exist to hold.
     */
    private function roundCanonicalPrice(float $value): float
    {
        return round($value, 6);
    }

    /**
     * Resolve discount semantics for detail normalization:
     * - Fixed currency discounts and percentage inputs are normalized per entered unit into canonical base currency.
     * - Respects explicit zero across request and cart options.
     * - If legacy snapshot is absent, derives entered unit values from canonical discount and authoritative factor.
     *
     * @return array{discount_type: string, entered_discount: float, canonical_discount: float}
     */
    private function resolveDiscountSemantics(
        mixed $detailInput,
        array $options,
        float $canonicalUnitPrice,
        float $conversionFactor
    ): array {
        $discountType = strtolower((string) (
            $options['product_discount_type']
            ?? data_get($detailInput, 'discount_type')
            ?? data_get($detailInput, 'product_discount_type')
            ?? 'fixed'
        ));

        if ($conversionFactor <= 0) {
            $conversionFactor = 1.0;
        }

        $enteredUnitDiscount = null;

        // 1. Check explicit entered discount input candidates
        $candidates = [
            data_get($detailInput, 'entered_product_discount_amount'),
            $options['entered_product_discount_amount'] ?? null,
            $options['product_discount_input'] ?? null,
            data_get($detailInput, 'product_discount_input'),
            data_get($detailInput, 'discount'),
        ];

        foreach ($candidates as $cand) {
            if ($cand !== null && $cand !== '' && is_numeric($cand)) {
                $enteredUnitDiscount = (float) $cand;
                break;
            }
        }

        if ($discountType === 'percentage') {
            if ($enteredUnitDiscount !== null) {
                $percentage = $enteredUnitDiscount;
                $canonicalDiscount = $canonicalUnitPrice * ($percentage / 100);
            } else {
                // Fallback: compatibility from currency amount or canonical discount
                $currencyDiscount = null;
                $compatCandidates = [
                    $options['product_discount'] ?? null,
                    data_get($detailInput, 'discount'),
                    data_get($detailInput, 'product_discount_amount'),
                ];
                foreach ($compatCandidates as $cand) {
                    if ($cand !== null && $cand !== '' && is_numeric($cand)) {
                        $currencyDiscount = (float) $cand;
                        break;
                    }
                }

                if ($currencyDiscount !== null && $canonicalUnitPrice > 0) {
                    $enteredUnitPrice = $canonicalUnitPrice * $conversionFactor;
                    if (isset($options['product_discount']) && (float) $options['product_discount'] === (float) $currencyDiscount && $enteredUnitPrice > 0) {
                        $percentage = ($currencyDiscount / $enteredUnitPrice) * 100;
                    } else {
                        $percentage = ($currencyDiscount / $canonicalUnitPrice) * 100;
                    }
                    $canonicalDiscount = $canonicalUnitPrice * ($percentage / 100);
                } else {
                    $percentage = 0.0;
                    $canonicalDiscount = 0.0;
                }
            }

            return [
                'discount_type' => 'percentage',
                'entered_discount' => $percentage,
                'canonical_discount' => $canonicalDiscount,
            ];
        }

        // Fixed discount
        $maxEnteredDiscount = max(0.0, $canonicalUnitPrice * $conversionFactor);

        $isExplicitlyCapped = !empty($options['is_discount_capped'])
            || (bool) data_get($detailInput, 'is_discount_capped');

        if ($enteredUnitDiscount !== null) {
            if ($enteredUnitDiscount <= 0.0) {
                $enteredUnitDiscount = 0.0;
                $canonicalDiscount = 0.0;
            } elseif ($isExplicitlyCapped || $enteredUnitDiscount >= $maxEnteredDiscount) {
                $enteredUnitDiscount = $maxEnteredDiscount;
                $canonicalDiscount = $canonicalUnitPrice;
            } else {
                $canonicalDiscount = $enteredUnitDiscount / $conversionFactor;
            }
        } else {
            // Check fallback candidates
            if (isset($options['product_discount']) && is_numeric($options['product_discount'])) {
                // In cart options, product_discount is currency per entered unit
                $enteredUnitDiscount = (float) $options['product_discount'];
                if ($enteredUnitDiscount <= 0.0) {
                    $enteredUnitDiscount = 0.0;
                    $canonicalDiscount = 0.0;
                } elseif ($isExplicitlyCapped || $enteredUnitDiscount >= $maxEnteredDiscount) {
                    $enteredUnitDiscount = $maxEnteredDiscount;
                    $canonicalDiscount = $canonicalUnitPrice;
                } else {
                    $canonicalDiscount = $enteredUnitDiscount / $conversionFactor;
                }
            } elseif (data_get($detailInput, 'discount') !== null && is_numeric(data_get($detailInput, 'discount'))) {
                $enteredUnitDiscount = (float) data_get($detailInput, 'discount');
                if ($enteredUnitDiscount <= 0.0) {
                    $enteredUnitDiscount = 0.0;
                    $canonicalDiscount = 0.0;
                } elseif ($isExplicitlyCapped || $enteredUnitDiscount >= $maxEnteredDiscount) {
                    $enteredUnitDiscount = $maxEnteredDiscount;
                    $canonicalDiscount = $canonicalUnitPrice;
                } else {
                    $canonicalDiscount = $enteredUnitDiscount / $conversionFactor;
                }
            } elseif (data_get($detailInput, 'product_discount_amount') !== null && is_numeric(data_get($detailInput, 'product_discount_amount'))) {
                // Legacy canonical snapshot without entered snapshot: canonical discount is authoritative
                $canonicalDiscount = (float) data_get($detailInput, 'product_discount_amount');
                $enteredUnitDiscount = $canonicalDiscount * $conversionFactor;
            } else {
                $enteredUnitDiscount = 0.0;
                $canonicalDiscount = 0.0;
            }
        }

        // Cap fixed discount at entered and canonical unit price
        $enteredUnitDiscount = min($maxEnteredDiscount, max(0.0, $enteredUnitDiscount));
        $canonicalDiscount = min($canonicalUnitPrice, max(0.0, $canonicalDiscount));

        return [
            'discount_type' => 'fixed',
            'entered_discount' => $enteredUnitDiscount,
            'canonical_discount' => $canonicalDiscount,
        ];
    }
}
