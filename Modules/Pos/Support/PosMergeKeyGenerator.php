<?php

namespace Modules\Pos\Support;

class PosMergeKeyGenerator
{
    /**
     * Build merge key for line deduplication.
     */
    public static function build(
        int $productId,
        float $unitPrice,
        ?int $taxId,
        int|string|null $conversionId = null,
        ?int $bundleId = null,
        ?string $tier = null,
        string $priceSource = 'BASE'
    ): string {
        $taxIdStr = $taxId ?? 'null';
        $conversionIdStr = $conversionId ?? 'null';
        $bundleIdStr = $bundleId ?? 'null';
        $tierStr = $tier ?? 'null';

        if ($priceSource === 'PACKED') {
            return "{$productId}:PACKED:{$taxIdStr}:{$tierStr}:{$bundleIdStr}:{$conversionIdStr}";
        }

        return "{$productId}:" . round($unitPrice, 2) . ":{$taxIdStr}:{$conversionIdStr}:{$bundleIdStr}";
    }

    /**
     * Resolve the effective conversion identity for a PACKED line's merge key.
     *
     * @param  array<string, mixed>|null  $pricingBasis
     */
    public static function resolvePackedConversionIdentity(
        ?array $pricingBasis,
        ?int $lineConversionId = null,
        ?int $legacyLineId = null
    ): int|string {
        $basisConversionId = (int) ($pricingBasis['conversion_id'] ?? 0);
        if ($basisConversionId > 0) {
            return $basisConversionId;
        }

        if ($lineConversionId !== null && $lineConversionId > 0) {
            return $lineConversionId;
        }

        return $legacyLineId !== null && $legacyLineId > 0
            ? 'legacy:' . $legacyLineId
            : 'legacy';
    }
}
