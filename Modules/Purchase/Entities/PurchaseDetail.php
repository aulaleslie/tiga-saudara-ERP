<?php

namespace Modules\Purchase\Entities;

use App\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Product\Entities\Product;
use Modules\Setting\Entities\Tax;

class PurchaseDetail extends BaseModel
{
    protected $fillable = [
        'purchase_id',
        'product_id',
        'purchase_unit_id',
        'product_unit_conversion_id',
        'quantity',
        'entered_quantity',
        'tax_id',
        'unit_price',
        'entered_unit_price',
        'entered_product_discount_amount',
        'conversion_factor',
        'unit_name',
        'base_unit_name',
        'product_discount_type',
        'sub_total',
        'product_discount_amount',
        'product_name',
        'product_code',
        'price',
        'product_tax_amount',
        'pricing_source',
    ];

    protected $casts = [
        // Quantity is decimal to support fractional, weight-based units (e.g. 23.7 KG).
        'quantity' => 'decimal:3',
        'entered_quantity' => 'decimal:3',
        'unit_price' => 'decimal:6',
        'price' => 'decimal:6',
        'entered_unit_price' => 'decimal:2',
        'entered_product_discount_amount' => 'decimal:2',
        'conversion_factor' => 'decimal:6',
        'pricing_source' => 'string',
    ];

    /**
     * BaseModel uppercases every string attribute on write. pricing_source is a
     * lowercase sentinel compared case-sensitively by the pricing/rounding code,
     * so it must be stored verbatim.
     */
    public function setPricingSourceAttribute($value): void
    {
        $this->attributes['pricing_source'] = $value !== null ? strtolower((string) $value) : null;
    }

    protected $with = ['product', 'tax'];

    /** Detail fields the standard monetary editor may write (see PurchaseMonetaryEditService). */
    public const MONETARY_FIELDS = [
        'unit_price',
        'price',
        'entered_unit_price',
        'product_discount_type',
        'product_discount_amount',
        'entered_product_discount_amount',
        'sub_total',
        'product_tax_amount',
        'tax_id',
        'pricing_source',
        'updated_at',
    ];

    protected static function boot()
    {
        parent::boot();

        // Defence in depth behind the controller/service guards: commercial detail rows of a
        // consignment-billing Purchase are derived from approved consignment allocations and
        // must not be mutated by any unguarded service or direct Eloquent write. Creation is
        // permitted so the conversion service can build the detail rows in the first place.
        static::updating(function (PurchaseDetail $detail) {
            // The authorized standard monetary editor may reprice existing rows in place; identity, product,
            // quantity and unit fields remain immutable even inside that scope.
            if (Purchase::inMonetaryEditScope($detail->getOriginal('purchase_id') !== null ? (int) $detail->getOriginal('purchase_id') : null)) {
                $forbidden = array_diff(array_keys($detail->getDirty()), self::MONETARY_FIELDS);
                if ($forbidden === []) {
                    return;
                }
            }
            $detail->assertMutableSource('updated');
        });

        static::deleting(function (PurchaseDetail $detail) {
            $detail->assertMutableSource('deleted');
        });
    }

    /**
     * @throws \Modules\Purchase\Exceptions\PurchaseSourceOperationNotAllowedException
     */
    protected function assertMutableSource(string $operation): void
    {
        if (!$this->purchase_id) {
            return;
        }

        // Resolve via a direct query rather than $this->purchase: the relation is not
        // guaranteed to be loaded here, and lazy-loading it would trip strict-mode
        // lazy-loading violations in callers that never needed the relation.
        $purchase = $this->relationLoaded('purchase')
            ? $this->getRelation('purchase')
            : Purchase::withArchived()->select(['id', 'reference', 'source_type'])->find($this->purchase_id);

        if ($purchase && $purchase->isConsignmentFinancial()) {
            throw new \Modules\Purchase\Exceptions\PurchaseSourceOperationNotAllowedException(
                "Purchase detail #{$this->id} cannot be {$operation}: it belongs to consignment-billing Purchase #{$purchase->id} ({$purchase->reference}), whose commercial evidence is immutable."
            );
        }
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id', 'id');
    }

    /**
     * Resolved display name: current linked product name first, then the
     * persisted snapshot. Falls back to null if neither is available, letting
     * the view boundary apply its own unknown-product label.
     */
    public function getDisplayProductNameAttribute(): ?string
    {
        $currentName = $this->product?->product_name;

        if (filled($currentName)) {
            return $currentName;
        }

        return filled($this->product_name) ? $this->product_name : null;
    }

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class, 'purchase_id', 'id');
    }

    public function getPriceAttribute($value): float|int
    {
        return $value;
    }

    public function getUnitPriceAttribute($value) {
        return $value;
    }

    public function getSubTotalAttribute($value) {
        return $value;
    }

    public function getProductDiscountAmountAttribute($value) {
        return $value;
    }

    public function getProductTaxAmountAttribute($value) {
        return $value;
    }

    public function tax(): BelongsTo
    {
        return $this->belongsTo(Tax::class, 'tax_id', 'id');
    }

    /**
     * Relationship with ReceivedNoteDetail
     * A PurchaseDetail can have multiple ReceivedNoteDetails.
     */
    public function receivedNoteDetails(): HasMany
    {
        return $this->hasMany(ReceivedNoteDetail::class, 'po_detail_id');
    }

    /**
     * UOM normalization lines that reference this purchase detail.
     */
    public function uomNormalizationLines(): HasMany
    {
        return $this->hasMany(UomNormalizationLine::class, 'purchase_detail_id');
    }

    public function purchaseUnit(): BelongsTo
    {
        return $this->belongsTo(\Modules\Setting\Entities\Unit::class, 'purchase_unit_id');
    }

    public function productUnitConversion(): BelongsTo
    {
        return $this->belongsTo(\Modules\Product\Entities\ProductUnitConversion::class, 'product_unit_conversion_id');
    }

    public function getEffectiveEnteredQuantityAttribute(): string|float
    {
        return $this->entered_quantity !== null ? $this->entered_quantity : $this->quantity;
    }

    public function getEffectiveEnteredUnitPriceAttribute(): string|float
    {
        return $this->entered_unit_price !== null ? $this->entered_unit_price : $this->unit_price;
    }

    public function getEffectiveEnteredProductDiscountAmountAttribute(): string|float
    {
        return $this->entered_product_discount_amount !== null ? $this->entered_product_discount_amount : $this->product_discount_amount;
    }

    public function isPercentageDiscount(): bool
    {
        return strtolower((string) ($this->product_discount_type ?? 'fixed')) === 'percentage';
    }

    /**
     * Resolve the entered discount input (fixed currency amount per entered unit, or percentage).
     * Respects explicit zero snapshots, derives from canonical discount when legacy snapshot is null.
     */
    public function resolveEnteredDiscountInput(): float
    {
        $discountType = strtolower((string) ($this->product_discount_type ?? 'fixed'));

        if ($this->entered_product_discount_amount !== null) {
            return (float) $this->entered_product_discount_amount;
        }

        if ($discountType === 'percentage') {
            $canonicalPrice = (float) ($this->price > 0 ? $this->price : $this->unit_price);
            return $canonicalPrice > 0 ? ((float) $this->product_discount_amount / $canonicalPrice) * 100 : 0.0;
        }

        $factor = (float) $this->effective_conversion_factor;
        if ($factor <= 0) {
            $factor = 1.0;
        }

        return (float) $this->product_discount_amount * $factor;
    }

    /**
     * Resolve the currency discount per entered unit.
     */
    public function resolveEnteredCurrencyDiscount(): float
    {
        $discountType = strtolower((string) ($this->product_discount_type ?? 'fixed'));
        $input = $this->resolveEnteredDiscountInput();

        if ($discountType === 'percentage') {
            $enteredPrice = (float) $this->effective_entered_unit_price;
            return round($enteredPrice * (min(100, max(0, $input)) / 100), 2);
        }

        return round($input, 2);
    }

    /**
     * Resolve the canonical currency discount per base unit.
     */
    public function resolveCanonicalCurrencyDiscount(): float
    {
        return round((float) ($this->product_discount_amount ?? 0), 2);
    }

    public function getEffectiveConversionFactorAttribute(): string|float
    {
        return $this->conversion_factor !== null ? $this->conversion_factor : '1.000000';
    }

    public function getEffectiveUnitNameAttribute(): string
    {
        if ($this->unit_name) {
            return $this->unit_name;
        }

        if ($this->purchase_unit_id) {
            $unit = $this->relationLoaded('purchaseUnit')
                ? $this->purchaseUnit
                : \Modules\Setting\Entities\Unit::find($this->purchase_unit_id);
            if ($unit) {
                return $unit->name;
            }
        }

        return $this->effective_base_unit_name;
    }

    public function getEffectiveBaseUnitNameAttribute(): string
    {
        if ($this->base_unit_name) {
            return $this->base_unit_name;
        }

        if ($this->product) {
            if ($this->product->relationLoaded('baseUnit') && $this->product->baseUnit) {
                return $this->product->baseUnit->name;
            }
            if ($this->product->relationLoaded('unit') && $this->product->unit) {
                return $this->product->unit->name;
            }
            if ($this->product->base_unit_id) {
                $unit = \Modules\Setting\Entities\Unit::find($this->product->base_unit_id);
                if ($unit) {
                    return $unit->name;
                }
            }
            if ($this->product->unit_id) {
                $unit = \Modules\Setting\Entities\Unit::find($this->product->unit_id);
                if ($unit) {
                    return $unit->name;
                }
            }
        }

        return 'UNIT';
    }

    public function consignmentLineages(): HasMany
    {
        return $this->hasMany(\Modules\Consignment\Entities\ConsignmentPurchaseDetailLineage::class, 'purchase_detail_id');
    }

    /**
     * Groups this detail's consignment lineage rows by source receival/receiving identity
     * for display: summed billed quantity and unique serial numbers per source. Grouped by
     * internal source IDs (not displayed strings) so missing or duplicate references cannot
     * merge unrelated sources. Each group's `receival_reference` / `receiving_reference` is
     * null when unresolved, letting the view render an explicit unavailable label rather than
     * a database ID.
     */
    public function getConsignmentProvenanceGroupsAttribute(): \Illuminate\Support\Collection
    {
        $groups = [];

        foreach ($this->consignmentLineages as $lineage) {
            $receivingDetail = $lineage->receivingDetail;
            $receiving = $receivingDetail?->receiving;
            $receival = $receiving?->receival;
            $receiptAllocation = $lineage->receiptAllocation;

            $receivalReference = $receiptAllocation?->receival_reference ?: $receival?->reference;
            $receivingReference = $receiptAllocation?->receiving_reference ?: $receiving?->receiving_number;

            $receivalKey = $receival?->id ?? ($receivingDetail ? 'legacy-receiving-' . $receivingDetail->id : 'unresolved-' . $lineage->id);
            $receivingKey = $receiving?->id ?? ($receivingDetail ? 'legacy-detail-' . $receivingDetail->id : 'unresolved-' . $lineage->id);
            $groupKey = $receivalKey . '|' . $receivingKey;

            if (!isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'receival_reference' => $receivalReference ?: null,
                    'receiving_reference' => $receivingReference ?: null,
                    'quantity' => '0',
                    'serial_numbers' => [],
                ];
            }

            $groups[$groupKey]['quantity'] = bcadd($groups[$groupKey]['quantity'], (string) $lineage->billed_base_quantity, 3);

            $serialNumber = $lineage->serializedAllocation?->productSerialNumber?->serial_number;
            if ($lineage->consignment_serialized_allocation_id) {
                $groups[$groupKey]['serial_numbers'][$serialNumber ?: '__unavailable__'] = $serialNumber ?: null;
            }
        }

        return collect(array_values($groups))->map(function (array $group) {
            $group['serial_numbers'] = array_values($group['serial_numbers']);
            return $group;
        });
    }
}
