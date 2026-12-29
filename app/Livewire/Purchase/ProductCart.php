<?php

namespace App\Livewire\Purchase;

use Gloudemans\Shoppingcart\Facades\Cart;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Component;
use Modules\Product\Entities\Product;
use Modules\Product\Entities\ProductPrice;
use Modules\Product\Entities\ProductUnitConversion;
use Modules\Purchase\Services\DTOs\PurchaseLinePricingResult;
use Modules\Purchase\Services\PurchaseLinePricingCalculator;
use Modules\Purchase\Services\PurchaseNormalizer;
use Modules\Setting\Entities\Setting;
use Modules\Setting\Entities\Tax;
use Modules\Setting\Entities\Unit;

class ProductCart extends Component
{
    public const CART_LINE_ID_OPTION = 'cart_line_id';
    public const SESSION_REVISION_PREFIX = 'purchase_cart_revision.';

    public $listeners = ['productSelected', 'discountModalRefresh', 'taxCreated' => 'handleTaxCreated', 'document-business-context-changed' => 'handleBusinessContextChanged'];

    public $cart_instance;
    public int $cartRevision = 0;
    public array $invalidFields = [];
    /** Maps superseded Gloudemans rowIds to their immutable cart_line_id (never product_id). */
    public array $rowIdAliases = [];
    public $global_discount;
    public $global_tax;
    public $global_tax_id;
    public $shipping;
    public $quantity;
    public $check_quantity;
    public $discount_type;
    public $item_discount;
    public $unit_price;
    public $line_total;
    public $data;
    /** True once the document is received: quantity and row membership are locked. */
    public bool $monetaryOnly = false;
    public $quantityBreakdowns = [];
    public $product;
    public $selected_unit = [];
    public $available_units = [];

    public $taxes; // Collection of available taxes
    public $setting_id; // Current setting ID
    public ?int $selectedSettingId = null; // Selected business setting ID (from parent)
    public $product_tax = []; // Array to store selected tax IDs for each product

    public $is_tax_included = true;

    public $global_discount_type = 'percentage';
    public bool $isPkp = false;

    protected $rules = [
        'unit_price.*' => 'required|numeric|min:0', // Unit price per row.
        'quantity.*' => 'required|numeric|min:0.001', // Quantity must be at least 0.001.
        'item_discount.*' => 'nullable|numeric|min:0', // Discounts are optional and non-negative.
        'global_discount' => 'nullable|numeric|min:0|max:100',
        'shipping' => 'nullable|numeric|min:0', // Shipping is optional and non-negative.
    ];

    private function perfLog(string $message, array $context = []): void
    {
        if (! config('performance.livewire_hotpath_debug')) {
            return;
        }

        Log::info($message, $context);
    }

    public function mount($cartInstance, $data = null, ?int $selectedSettingId = null, bool $isDuplicate = false): void
    {
        $this->cart_instance = $cartInstance;
        $cart_items = Cart::instance($this->cart_instance)->content();
        $this->perfLog('mount() called at: ' . round(microtime(true) * 1000), [
            'cart_instance' => $cartInstance,
            'cart_items' => $cart_items,
        ]);
        $this->cart_instance = $cartInstance;
        $this->selectedSettingId = $selectedSettingId ?? (int) session('setting_id');
        $this->setting_id = $this->selectedSettingId;
        $this->isPkp = (bool) (Setting::query()->whereKey((int) $this->setting_id)->value('is_pkp') ?? false);
        $this->taxes = $this->loadTaxes();
        $this->perfLog('validated', [
            'data' => $data,
        ]);

        if (! $this->isPkp) {
            $this->is_tax_included = false;
        }

        // Ensure every existing cart item has an immutable cart_line_id BEFORE any
        // mount-time reconciliation mutates options-derived Gloudemans rowIds.
        foreach (Cart::instance($this->cart_instance)->content()->values() as $cart_item) {
            $this->ensureCartLineIdentity($cart_item);
        }

        // Always publish the cart's initial tax state so the parent form persists the same value.
        $this->dispatch('taxIncludedUpdated', (bool) $this->is_tax_included);
        $this->reconcileNonPkpPurchaseCartState();
        $this->reconcileMissingPkpTaxesInCart();

        $cart_items = Cart::instance($this->cart_instance)->content();

        if ($data) {
            $this->data = $data;
            $this->monetaryOnly = ! $isDuplicate && $data instanceof \Modules\Purchase\Entities\Purchase
                && $data->resolveEditMode() === \Modules\Purchase\Entities\Purchase::EDIT_MODE_MONETARY_ONLY;

            if ($data->discount_percentage > 0) {
                $this->global_discount_type = 'percentage';
                $this->global_discount = $data->discount_percentage;
            } else if ($data->discount_amount > 0) {
                $this->global_discount_type = 'fixed';
                $this->global_discount = $data->discount_amount;
            } else {
                $this->global_discount = 0;
            }

            $this->shipping = $data->shipping_amount;
            $this->is_tax_included = (bool) $data->is_tax_included;

            foreach ($cart_items as $cart_item) {
                $cart_item = $this->ensureCartLineIdentity($cart_item);
                $cart_item = $this->ensureCanonicalUnitPricePopulated($cart_item);
                $this->initializeCartItemAttributes($cart_item);
            }
            $this->dispatch('globalDiscountTypeUpdated', $this->global_discount_type);
            $this->dispatch('globalDiscountUpdated', $this->global_discount);
            $this->dispatch('shippingUpdated', $this->shipping);
        } else {
            $this->global_discount = 0;
            $this->shipping = 0.00;
            $this->check_quantity = [];
            $this->quantity = [];
            $this->unit_price = [];
            $this->line_total = [];
            $this->discount_type = [];
            $this->item_discount = [];
            $this->product_tax = [];

            // If there are existing cart items (e.g., from session), initialize their attributes
            foreach ($cart_items as $cart_item) {
                $cart_item = $this->ensureCartLineIdentity($cart_item);
                $cart_item = $this->ensureCanonicalUnitPricePopulated($cart_item);
                $this->initializeCartItemAttributes($cart_item);
            }
        }

        $this->cartRevision = $this->currentCartRevision();
    }

    private function pricingCalculator(): PurchaseLinePricingCalculator
    {
        return app(PurchaseLinePricingCalculator::class);
    }

    public static function revisionSessionKey(string $cartInstance = 'purchase'): string
    {
        return self::SESSION_REVISION_PREFIX . ($cartInstance ?: 'purchase');
    }

    public function currentCartRevision(): int
    {
        $key = self::revisionSessionKey((string) $this->cart_instance);
        if (! session()->has($key)) {
            session()->put($key, 1);
        }

        return (int) session()->get($key, 1);
    }

    private function bumpCartRevision(): int
    {
        $next = $this->currentCartRevision() + 1;
        session()->put(self::revisionSessionKey((string) $this->cart_instance), $next);
        $this->cartRevision = $next;

        return $next;
    }

    private function ensureCartLineIdentity($cart_item)
    {
        $existingId = data_get($cart_item->options, self::CART_LINE_ID_OPTION);
        if (is_string($existingId) && $existingId !== '') {
            return $cart_item;
        }

        $oldRowId = $cart_item->rowId;
        $lineId = (string) Str::uuid();
        $updated = Cart::instance($this->cart_instance)->update($oldRowId, [
            'options' => array_merge($cart_item->options->toArray(), [
                self::CART_LINE_ID_OPTION => $lineId,
            ]),
        ]);
        $this->rowIdAliases[$oldRowId] = $lineId;
        $this->migrateRowKeys($oldRowId, $updated->rowId);

        return $updated;
    }

    /**
     * Resolve a cart line unambiguously by current rowId, immutable cart_line_id,
     * or a tracked alias for that exact line's pre-mutation rowId.
     * Never falls back to product_id so a stale event cannot mutate a sibling line
     * of the same product (e.g. BOX vs PCS).
     */
    private function resolveCartItem(string $identifier, ?int $expectedRevision = null)
    {
        if ($expectedRevision !== null && $expectedRevision !== $this->currentCartRevision()) {
            return null;
        }

        $content = Cart::instance($this->cart_instance)->content();
        $byRowId = $content->get($identifier);
        if ($byRowId) {
            return $byRowId;
        }

        $targetLineId = $this->rowIdAliases[$identifier] ?? $identifier;

        return $content->first(
            static fn ($item): bool => (string) data_get($item->options, self::CART_LINE_ID_OPTION) === $targetLineId
        );
    }

    private function resolveTaxRatePercent(?int $taxId): float
    {
        if ($this->cart_instance === 'purchase' && ! $this->isPkp) {
            return 0.0;
        }

        if (! $taxId) {
            return 0.0;
        }

        $tax = $this->taxes?->find($taxId) ?? Tax::query()->find($taxId);

        return $tax ? (float) $tax->value : 0.0;
    }

    /**
     * Centralized application of a normalized PurchaseLinePricingResult to a cart item
     * and Livewire row-keyed state.
     */
    private function applyPricingResult(
        $cartItem,
        PurchaseLinePricingResult $result,
        array $extraOptions = [],
        bool $explicitEdit = true,
        bool $recalcFlag = false,
        ?float $breakdownQty = null
    ) {
        $oldRowId = $cartItem->rowId;
        $lineId = (string) (data_get($cartItem->options, self::CART_LINE_ID_OPTION) ?: Str::uuid());

        $mergedOptions = array_merge($cartItem->options->toArray(), [
            self::CART_LINE_ID_OPTION => $lineId,
            'unit_price' => $result->exactEnteredUnitPrice,
            'entered_unit_price' => $result->exactEnteredUnitPrice,
            'canonical_unit_price' => $result->canonicalUnitPrice,
            'entered_quantity' => $result->enteredQuantity,
            'product_discount' => $result->enteredDiscountCurrency,
            'product_discount_input' => $result->enteredDiscountInput,
            'entered_product_discount_amount' => $result->enteredDiscountInput,
            'product_discount_type' => $result->discountType,
            'is_discount_capped' => $result->isDiscountCapped,
            'sub_total' => $result->subTotal,
            'sub_total_before_tax' => $result->subTotalBeforeTax,
            'product_tax_amount' => $result->productTaxAmount,
            'pricing_source' => $result->pricingSource,
            'manual_line_total' => $result->pricingSource === PurchaseLinePricingCalculator::INTENT_MANUAL_LINE_TOTAL
                ? $result->subTotal
                : null,
            PurchaseNormalizer::EXPLICIT_EDIT_FLAG => $explicitEdit,
            \App\Support\RowTotalRoundingCalculator::RECALC_FLAG => $recalcFlag,
        ], $extraOptions);

        $updatedCartItem = Cart::instance($this->cart_instance)->update($oldRowId, [
            'qty' => $result->enteredQuantity,
            'price' => $result->enteredUnitPrice,
            'unit_price' => $result->enteredUnitPrice,
            'options' => $mergedOptions,
        ]);

        $newRowId = $updatedCartItem->rowId;
        $this->migrateRowKeys($oldRowId, $newRowId);

        $this->quantity[$newRowId] = $result->enteredQuantity;
        $this->unit_price[$newRowId] = $result->enteredUnitPrice;
        $this->line_total[$newRowId] = $result->subTotal;
        $this->discount_type[$newRowId] = $result->discountType;
        $this->item_discount[$newRowId] = $result->enteredDiscountInput;
        $this->quantityBreakdowns[$newRowId] = $this->calculateConversionBreakdown(
            (int) $updatedCartItem->id,
            $breakdownQty ?? $result->canonicalQuantity
        );

        unset($this->invalidFields[$lineId]);
        $this->resetErrorBag([
            "unit_price.{$oldRowId}",
            "unit_price.{$newRowId}",
            "line_total.{$oldRowId}",
            "line_total.{$newRowId}",
        ]);

        $this->bumpCartRevision();

        return $updatedCartItem;
    }

    private function getAvailableUnitsForCartItem($cart_item): array
    {
        $productId = (int) $cart_item->id;
        $productModel = Product::with(['baseUnit', 'unit', 'conversions.unit'])->find($productId);
        $units = [];

        if ($productModel) {
            $baseUnitId = (int) ($productModel->base_unit_id ?? $productModel->unit_id);
            $baseUnitName = $productModel->baseUnit?->name ?? $productModel->unit?->name ?? 'PCS';

            $units[] = [
                'id' => 'base_' . $baseUnitId,
                'unit_id' => $baseUnitId,
                'product_unit_conversion_id' => null,
                'name' => $baseUnitName,
                'factor' => 1.0,
            ];

            // Use centralized eligibility filter for new selections
            $settingId = (int) ($this->selectedSettingId ?: session('setting_id'));
            $eligible = $productModel->eligiblePurchaseConversions($settingId);
            foreach ($eligible as $conv) {
                $uName = $conv->unit?->name ?? 'UNIT';
                $units[] = [
                    'id' => 'conv_' . $conv->id,
                    'unit_id' => (int) $conv->unit_id,
                    'product_unit_conversion_id' => (int) $conv->id,
                    'name' => $uName,
                    'factor' => (float) $conv->conversion_factor,
                ];
            }
        }

        // Historical Snapshot Fallback for existing cart item
        $options = $cart_item->options;
        $selectedConvId = $options->product_unit_conversion_id ?? null;
        $unitId = $options->purchase_unit_id ?? null;

        if ($selectedConvId) {
            $optionId = 'conv_' . $selectedConvId;
            if (! collect($units)->firstWhere('id', $optionId)) {
                $units[] = [
                    'id' => $optionId,
                    'unit_id' => (int) ($unitId ?? 0),
                    'product_unit_conversion_id' => (int) $selectedConvId,
                    'name' => (string) ($options->unit_name ?? 'UNIT'),
                    'factor' => (float) ($options->conversion_factor ?? 1.0),
                ];
            }
        } elseif ($unitId && (int) $unitId !== (int) ($units[0]['unit_id'] ?? 0)) {
            $optionId = 'base_' . $unitId;
            if (! collect($units)->firstWhere('id', $optionId)) {
                $units[] = [
                    'id' => $optionId,
                    'unit_id' => (int) $unitId,
                    'product_unit_conversion_id' => null,
                    'name' => (string) ($options->unit_name ?? 'UNIT'),
                    'factor' => (float) ($options->conversion_factor ?? 1.0),
                ];
            }
        }

        return $units;
    }

    private function ensureCanonicalUnitPricePopulated($cart_item)
    {
        $canonicalPrice = $cart_item->options->canonical_unit_price ?? null;
        if (is_numeric($canonicalPrice) && (float) $canonicalPrice > 0) {
            return $cart_item;
        }

        $factor = (float) ($cart_item->options->conversion_factor ?? 1.0);
        if ($factor <= 0) {
            $factor = 1.0;
        }

        $enteredPrice = (float) ($cart_item->price ?? 0);
        if ($enteredPrice > 0) {
            $oldRowId = $cart_item->rowId;
            $canonicalBasePrice = round($enteredPrice / $factor, 6);
            $updated = Cart::instance($this->cart_instance)->update($oldRowId, [
                'options' => array_merge($cart_item->options->toArray(), [
                    'canonical_unit_price' => $canonicalBasePrice,
                ]),
            ]);
            $this->migrateRowKeys($oldRowId, $updated->rowId);

            return $updated;
        }

        return $cart_item;
    }

    private function migrateRowKeys(string $oldRowId, string $newRowId): void
    {
        if ($oldRowId === $newRowId) {
            return;
        }

        $item = Cart::instance($this->cart_instance)->content()->get($newRowId);
        $lineId = $item ? (string) data_get($item->options, self::CART_LINE_ID_OPTION, '') : '';
        if ($lineId !== '') {
            $this->rowIdAliases[$oldRowId] = $lineId;
        }

        foreach ([
            'check_quantity',
            'quantity',
            'unit_price',
            'line_total',
            'discount_type',
            'item_discount',
            'product_tax',
            'selected_unit',
            'available_units',
            'quantityBreakdowns',
        ] as $prop) {
            if (isset($this->{$prop}[$oldRowId])) {
                $this->{$prop}[$newRowId] = $this->{$prop}[$oldRowId];
                unset($this->{$prop}[$oldRowId]);
            }
        }
    }

    private function initializeCartItemAttributes($cart_item): void
    {
        $cartKey = $cart_item->rowId;
        $productId = (int) $cart_item->id;

        $this->check_quantity[$cartKey] = data_get($cart_item->options, 'stock') ?? 0;
        $this->quantity[$cartKey] = $cart_item->qty ?? 0;
        $this->unit_price[$cartKey] = $cart_item->price ?? 0;
        $this->line_total[$cartKey] = data_get($cart_item->options, 'sub_total') ?? 0;
        $discountType = data_get($cart_item->options, 'product_discount_type') ?? 'fixed';
        $this->discount_type[$cartKey] = $discountType;

        $storedDiscountInput = data_get($cart_item->options, 'product_discount_input');
        if (is_numeric($storedDiscountInput)) {
            $displayDiscount = (float) $storedDiscountInput;
        } elseif ($discountType === 'percentage') {
            $price = (float) ($cart_item->price ?? 0);
            $storedAmount = (float) (data_get($cart_item->options, 'product_discount') ?? 0);
            $displayDiscount = $price > 0 ? ($storedAmount / $price) * 100 : 0;
        } else {
            $displayDiscount = (float) (data_get($cart_item->options, 'product_discount') ?? 0);
        }

        $this->item_discount[$cartKey] = round(max(0, $displayDiscount), 2);
        $this->product_tax[$cartKey] = data_get($cart_item->options, 'product_tax');

        $units = $this->getAvailableUnitsForCartItem($cart_item);
        $this->available_units[$cartKey] = $units;

        $selectedConvId = data_get($cart_item->options, 'product_unit_conversion_id');
        if ($selectedConvId) {
            $this->selected_unit[$cartKey] = 'conv_' . $selectedConvId;
        } else {
            $unitId = data_get($cart_item->options, 'purchase_unit_id');
            if ($unitId) {
                $found = collect($units)->firstWhere('unit_id', (int) $unitId);
                $this->selected_unit[$cartKey] = $found['id'] ?? ('base_' . $unitId);
            } else {
                $baseUnitOption = collect($units)->firstWhere('is_base', true) ?? collect($units)->firstWhere('product_unit_conversion_id', null) ?? collect($units)->first();
                $this->selected_unit[$cartKey] = $baseUnitOption['id'] ?? 'base_1';
            }
        }

        $this->quantityBreakdowns[$cartKey] = $this->calculateConversionBreakdown($productId, (float) $cart_item->qty);
        $this->dispatch('globalDiscountTypeUpdated', $this->global_discount_type);
    }

    private function calculateConversionBreakdown(int $productId, $quantity): string
    {
        $quantity = (float) $quantity;
        if ($quantity < 1) {
            return '';
        }

        $productModel = Product::with('baseUnit', 'unit')->find($productId);
        $baseUnitId   = $productModel?->base_unit_id;
        $baseUnitName = $productModel?->baseUnit?->name
            ?? $productModel?->unit?->name
            ?? 'pc';

        // 1) get all conversions for this product, biggest first
        $conversions = ProductUnitConversion::with(['unit', 'baseUnit'])
            ->where('product_id', $productId)
            ->orderByDesc('conversion_factor')
            ->get();

        // If no conversions, just return the quantity in base unit
        if ($conversions->isEmpty()) {
            return \App\Support\QuantityFormatter::formatCanonicalQuantity($quantity) . " {$baseUnitName}(s)";
        }

        $parts = [];
        $remaining = $quantity;

        foreach ($conversions as $conv) {
            $factor = (int) $conv->conversion_factor;
            if ($factor < 1) {
                continue;
            }
            $count = (int) ($remaining / $factor);
            if ($count > 0) {
                // assume you have a relation to Unit for the name:
                $unitName = optional($conv->unit)->name ?? "unit";
                $parts[] = "{$count} {$unitName}(s)";
                $remaining -= $count * $factor;
            }
        }

        // 2) whatever is left is in the base unit:
        if ($remaining > 0.0001) {
            // you can grab the base unit name however your schema defines it:
            $fallbackBaseUnitId = $conversions->first()->base_unit_id ?? $baseUnitId;
            $baseName = optional(Unit::find($fallbackBaseUnitId))->name ?? $baseUnitName;
            $remainingFormatted = \App\Support\QuantityFormatter::formatCanonicalQuantity($remaining);
            $parts[]  = "{$remainingFormatted} {$baseName}(s)";
        }

        return implode(', ', $parts);
    }

    public function handleTaxCreated($id, $name, $value, $product_id = null): void
    {
        $this->taxes = $this->loadTaxes(); // Refresh the taxes list

        if ($product_id) {
            $cartItem = Cart::instance($this->cart_instance)->content()->get($product_id);
            if ($cartItem) {
                $this->updateTax($cartItem->rowId, $cartItem->id, $id);
            }
        }
    }

    public function handleBusinessContextChanged(?int $settingId): void
    {
        if ($settingId === null) {
            $this->selectedSettingId = (int) session('setting_id');
        } else {
            $this->selectedSettingId = $settingId;
        }
        $this->rehydrateTaxContextForBusinessChange();
    }

    public function updatedSelectedSettingId(): void
    {
        $this->rehydrateTaxContextForBusinessChange();
    }

    private function rehydrateTaxContextForBusinessChange(): void
    {
        $previousPkpState = $this->isPkp;
        $this->setting_id = $this->selectedSettingId;
        $this->isPkp = (bool) (Setting::query()->whereKey((int) $this->setting_id)->value('is_pkp') ?? false);
        $this->taxes = $this->loadTaxes();

        $cart = Cart::instance($this->cart_instance);
        $cartItems = $cart->content();
        if ($cartItems->isEmpty()) {
            return;
        }

        // If business changed from PKP to non-PKP, remove tax data
        if ($previousPkpState && !$this->isPkp) {
            foreach ($cartItems as $item) {
                $oldRowId = $item->rowId;
                $newOptions = $item->options->toArray();
                unset($newOptions['product_tax']);
                $newOptions['product_tax_amount'] = 0.0;
                $newOptions['sub_total'] = $newOptions['sub_total_before_tax'] ?? $newOptions['sub_total'];
                $updated = $cart->update($oldRowId, ['options' => $newOptions]);
                $this->migrateRowKeys($oldRowId, $updated->rowId);
                $this->product_tax[$updated->rowId] = null;
                $this->line_total[$updated->rowId] = $newOptions['sub_total'];
            }
            $this->bumpCartRevision();
        }
        // If business changed from non-PKP to PKP, reload taxes and leave tax selection empty unless default exists
        elseif (!$previousPkpState && $this->isPkp) {
            foreach ($cartItems as $item) {
                $oldRowId = $item->rowId;
                $newOptions = $item->options->toArray();
                // Leave tax empty initially, will be required before save
                $newOptions['product_tax'] = null;
                $newOptions['product_tax_amount'] = 0.0;
                $newOptions['sub_total'] = $newOptions['sub_total_before_tax'] ?? $newOptions['sub_total'];
                $updated = $cart->update($oldRowId, ['options' => $newOptions]);
                $this->migrateRowKeys($oldRowId, $updated->rowId);
                $this->product_tax[$updated->rowId] = null;
                $this->line_total[$updated->rowId] = $newOptions['sub_total'];
            }
            $this->bumpCartRevision();
        }
    }

    private function loadTaxes()
    {
        return Tax::query()
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();
    }

    private function normalizeTaxId(mixed $taxId): ?int
    {
        if ($taxId === null || $taxId === '' || blank($taxId)) {
            return null;
        }

        return is_numeric($taxId) ? (int) $taxId : null;
    }

    private function resolvePersistedProductTax($cartItem): ?int
    {
        $storedTaxId = $this->normalizeTaxId($cartItem->options->get('product_tax'));
        if ($storedTaxId !== null) {
            return $storedTaxId;
        }

        return $this->normalizeTaxId($this->product_tax[$cartItem->rowId] ?? null);
    }

    private function syncProductTaxState($cartItem, mixed $taxId = null): ?int
    {
        $resolvedTaxId = $this->normalizeTaxId($taxId);
        if ($resolvedTaxId === null) {
            $resolvedTaxId = $this->resolvePersistedProductTax($cartItem);
        }

        $this->product_tax[$cartItem->rowId] = $resolvedTaxId;

        return $resolvedTaxId;
    }

    private function reconcileMissingPkpTaxesInCart(): void
    {
        if ($this->cart_instance !== 'purchase' || ! $this->isPkp) {
            return;
        }

        $cart = Cart::instance($this->cart_instance);
        $cartItems = $cart->content();

        foreach ($cartItems as $cartItem) {
            $existingTaxId = $cartItem->options->get('product_tax');
            if ($existingTaxId !== null && $existingTaxId !== '') {
                continue;
            }

            $productId = (int) $cartItem->id;
            $resolvedTaxId = $this->resolvePreferredPkpAutoTaxId($productId);
            if (! $resolvedTaxId) {
                continue;
            }

            $this->product_tax[$cartItem->rowId] = $resolvedTaxId;

            $discountAmount = (float) ($cartItem->options->product_discount ?? 0);
            $calculated = $this->calculateSubtotalAndTax(
                $cartItem->price,
                $cartItem->qty,
                $discountAmount,
                $resolvedTaxId
            );

            $oldRowId = $cartItem->rowId;
            $updatedItem = $cart->update($oldRowId, [
                'options' => array_merge($cartItem->options->toArray(), [
                    'product_tax' => $resolvedTaxId,
                    'sub_total' => $calculated['sub_total'],
                    'sub_total_before_tax' => $calculated['sub_total_before_tax'],
                    'product_tax_amount' => $calculated['product_tax_amount'],
                    \App\Support\RowTotalRoundingCalculator::RECALC_FLAG => true,
                ]),
            ]);
            $this->migrateRowKeys($oldRowId, $updatedItem->rowId);
        }
    }

    private function reconcileNonPkpPurchaseCartState(): void
    {
        if ($this->cart_instance !== 'purchase' || $this->isPkp) {
            return;
        }

        $cart = Cart::instance($this->cart_instance);

        foreach ($cart->content() as $cartItem) {
            // Hydrated persisted detail rows must not be mutated or flagged for
            // recalculation on mount: opening an existing Purchase is a read, not
            // an explicit repricing event.
            $isHydratedPersistedRow = ! empty(data_get($cartItem->options, \Modules\Purchase\Services\PurchaseMonetaryEditService::DETAIL_ID_OPTION))
                && ! (bool) data_get($cartItem->options, \App\Support\RowTotalRoundingCalculator::RECALC_FLAG, false)
                && ! (bool) data_get($cartItem->options, PurchaseNormalizer::EXPLICIT_EDIT_FLAG, false);

            if ($isHydratedPersistedRow) {
                $this->line_total[$cartItem->rowId] = (float) ($cartItem->options->sub_total ?? 0);
                continue;
            }

            $normalizedUnitPrice = $this->resolveNonPkpUnitPrice($cartItem);
            $discountAmount = (float) ($cartItem->options->product_discount ?? 0);
            $calculated = $this->calculateSubtotalAndTax(
                $normalizedUnitPrice,
                $cartItem->qty,
                $discountAmount,
                null
            );

            // This runs on mount, not as a user edit. A row hydrated from a stored
            // document already carries an authoritative total; recomputing it from a
            // rounded unit price would drift it (1460000 -> 1216.67 * 1200 = 1460004).
            // Only strip tax and normalize the display price for such rows.
            $storedTotal = $this->resolveAuthoritativeNonPkpTotal($cartItem);
            $subTotal = $storedTotal ?? $calculated['sub_total'];
            $subTotalBeforeTax = $storedTotal ?? $calculated['sub_total_before_tax'];

            $oldRowId = $cartItem->rowId;
            $updatedItem = $cart->update($oldRowId, [
                'price' => $normalizedUnitPrice,
                'options' => array_merge($cartItem->options->toArray(), [
                    'unit_price' => $normalizedUnitPrice,
                    'product_tax' => null,
                    'sub_total' => $subTotal,
                    'sub_total_before_tax' => $subTotalBeforeTax,
                    'product_tax_amount' => 0,
                    \App\Support\RowTotalRoundingCalculator::RECALC_FLAG => true,
                ]),
            ]);

            $this->migrateRowKeys($oldRowId, $updatedItem->rowId);
            $this->line_total[$updatedItem->rowId] = $subTotal;
            $this->product_tax[$updatedItem->rowId] = null;
        }
    }

    /**
     * Return the row's already-authoritative non-PKP total, or null when the row has
     * no consistent stored total and should be recalculated normally.
     */
    private function resolveAuthoritativeNonPkpTotal($cartItem): ?float
    {
        $subTotal = $cartItem->options->sub_total ?? null;
        $subTotalBeforeTax = $cartItem->options->sub_total_before_tax ?? null;

        if (! is_numeric($subTotal) || ! is_numeric($subTotalBeforeTax)) {
            return null;
        }

        // Non-PKP invariant: sub_total == sub_total_before_tax and tax == 0.
        if (round((float) $subTotal, 2) !== round((float) $subTotalBeforeTax, 2)) {
            return null;
        }

        return round((float) $subTotal, 2);
    }

    private function resolveNonPkpUnitPrice($cartItem): float
    {
        $quantity = ($this->cart_instance === 'purchase') ? max(0.001, (float) $cartItem->qty) : max(1, (int) $cartItem->qty);
        $subTotalBeforeTax = (float) ($cartItem->options->sub_total_before_tax ?? $cartItem->options->sub_total ?? ($cartItem->price * $quantity));
        $discountAmount = (float) ($cartItem->options->product_discount ?? 0);

        return round(($subTotalBeforeTax / $quantity) + $discountAmount, 2);
    }

    private function resolveDefaultTaxId(): ?int
    {
        $defaultTax = $this->taxes->firstWhere('is_default', true);

        if ($defaultTax) {
            return (int) $defaultTax->id;
        }

        return null;
    }

    private function resolveProductPurchaseTaxIdForProduct(int $productId, ?array $productPayload = null): ?int
    {
        if ($productId <= 0) {
            return null;
        }

        $productPriceTaxId = ProductPrice::query()
            ->forProduct($productId)
            ->forSetting((int) $this->setting_id)
            ->value('purchase_tax_id');

        if ($productPriceTaxId) {
            return (int) $productPriceTaxId;
        }

        $payloadTaxId = $productPayload['purchase_tax_id'] ?? $productPayload['product_tax'] ?? null;

        return $payloadTaxId ? (int) $payloadTaxId : null;
    }

    private function resolvePreferredPkpAutoTaxId(?int $productId = null, ?array $productPayload = null): ?int
    {
        if ($this->cart_instance !== 'purchase' || ! $this->isPkp) {
            return null;
        }

        $defaultTaxId = $this->resolveDefaultTaxId();
        if ($defaultTaxId) {
            return $defaultTaxId;
        }

        if ($productId) {
            $productTaxId = $this->resolveProductPurchaseTaxIdForProduct($productId, $productPayload);
            if ($productTaxId) {
                return $productTaxId;
            }
        }

        return null;
    }

    public function render(): Factory|Application|View|\Illuminate\Contracts\Foundation\Application
    {
        $cart_items = Cart::instance($this->cart_instance)->content();

        $this->perfLog('render() called at: ' . round(microtime(true) * 1000), [
            'cart_instance' => $this->cart_instance,
            'cart_items' => $cart_items,
        ]);
        // Initialize totals
        $grand_total_before_tax = 0;
        $product_tax_amount = 0;
        $total_sub_total = 0;

        foreach ($cart_items as $item) {
            $grand_total_before_tax += $item->options->sub_total_before_tax ?? 0;
            $sub_total = $item->options->sub_total ?? 0;
            $sub_total_before_tax = $item->options->sub_total_before_tax ?? 0;

            // Calculate the tax amount for the item
            $product_tax_amount += $sub_total - $sub_total_before_tax;
            $total_sub_total += $sub_total;
        }

        $raw = $this->global_discount;
        $this->global_discount = is_numeric($raw) ? (float) $raw : 0;

        // Calculate global discount amount
        if ($this->global_discount_type == 'percentage') {
            $global_discount_amount = $total_sub_total * ($this->global_discount/100);
        } else {
            $global_discount_amount = $this->global_discount;
        }

        // Apply discount and shipping to calculate grand total
        $grand_total = ($total_sub_total - $global_discount_amount) + (float) $this->shipping;

        // Log the final totals for debugging
        $this->perfLog('Final totals calculated', [
            'grand_total' => $grand_total,
            'total_sub_total' => $total_sub_total,
            'global_discount' => $this->global_discount,
            'global_discount_amount' => $global_discount_amount,
            'shipping' => $this->shipping,
        ]);

        return view('livewire.purchase.product-cart', [
            'cart_items' => $cart_items,
            'grand_total' => $grand_total,
            'taxes' => $this->taxes,
            'product_tax_total' => $product_tax_amount,
            'grand_total_before_tax' => $grand_total_before_tax,
            'total_sub_total' => $total_sub_total,
            'global_discount_amount' => $global_discount_amount,
        ]);
    }

    public function productSelected($product): void
    {
        $cart = Cart::instance($this->cart_instance);

        // Guard against adding the same product+unit combination twice.
        // Allow different units of the same product; differ by purchase_unit_id/product_unit_conversion_id.
        $productId = (int) ($product['id'] ?? 0);
        $purchaseUnitId = (int) ($product['purchase_unit_id'] ?? 1);
        $conversionId = $product['product_unit_conversion_id'] ?? null;

        foreach ($cart->content() as $item) {
            $sameProduct = (int) $item->id === $productId;
            $sameUnit = (int) (data_get($item->options, 'purchase_unit_id') ?? 1) === $purchaseUnitId;
            $sameConversion = data_get($item->options, 'product_unit_conversion_id') === $conversionId;

            if ($sameProduct && $sameUnit && $sameConversion) {
                session()->flash('flash_message', 'Produk sudah dimasukkan!');
                return;
            }
        }

        $this->product = $product;

        $calc = $this->calculate($product);
        $defaultTaxId = $this->resolvePreferredPkpAutoTaxId((int) ($product['id'] ?? 0), $product);
        $taxCalculation = $this->calculateSubtotalAndTax(
            $calc['price'],
            1,
            0,
            $defaultTaxId
        );

        $cartItem = $cart->add([
            'id'     => $product['id'],
            'name'   => $product['product_name'],
            'qty'    => 1,
            'price'  => $calc['price'],   // unit price (may already include tax depending on flag)
            'weight' => 1,
            'options' => [
                self::CART_LINE_ID_OPTION => (string) Str::uuid(),
                'product_discount'        => 0.00,
                'product_discount_input'  => 0.00,
                'product_discount_type'   => 'fixed',
                'sub_total'               => $taxCalculation['sub_total'],
                'sub_total_before_tax'    => $taxCalculation['sub_total_before_tax'],
                'product_tax_amount'              => $taxCalculation['product_tax_amount'],
                'code'                    => $product['product_code'],
                'stock'                   => $product['product_quantity'],
                'unit'                    => $product['product_unit'],
                'last_purchase_price'     => $calc['last_purchase_price'],
                'average_purchase_price'  => $calc['average_purchase_price'],
                'product_tax'             => $defaultTaxId, // default per-product tax if any
                'unit_price'              => $calc['unit_price'],
                'canonical_unit_price'    => $calc['price'],
                'entered_unit_price'      => $calc['price'],
                'pricing_source'          => 'automatic',
                // Newly added automatic row: the backend must price it.
                \App\Support\RowTotalRoundingCalculator::RECALC_FLAG => true,
            ],
        ]);

        $this->initializeCartItemAttributes($cartItem);
        $this->bumpCartRevision();
    }

    public function removeItem($row_id): void
    {
        $cart_item = $this->resolveCartItem((string) $row_id);
        if (! $cart_item) {
            return;
        }
        $rowId = $cart_item->rowId;
        $lineId = (string) data_get($cart_item->options, self::CART_LINE_ID_OPTION, '');
        Cart::instance($this->cart_instance)->remove($rowId);
        unset($this->check_quantity[$rowId]);
        unset($this->quantity[$rowId]);
        unset($this->unit_price[$rowId]);
        unset($this->line_total[$rowId]);
        unset($this->discount_type[$rowId]);
        unset($this->item_discount[$rowId]);
        unset($this->product_tax[$rowId]);
        unset($this->selected_unit[$rowId]);
        unset($this->available_units[$rowId]);
        unset($this->quantityBreakdowns[$rowId]);
        if ($lineId !== '') {
            unset($this->invalidFields[$lineId]);
        }
        $this->bumpCartRevision();
    }

    public function updatedGlobalTax(): void
    {
        // Recalculate when global tax changes
        // Ensure that the new global tax is applied
        $this->recalculateCart();
    }

    public function updatedGlobalDiscount(): void
    {

        $this->recalculateCart();
    }

    private function resolveExactUnitPrice($cartItem): float
    {
        $factor = (float) ($cartItem->options->conversion_factor ?? 1.0);
        if ($factor <= 0) {
            $factor = 1.0;
        }

        $enteredUnitPrice = $cartItem->options->entered_unit_price ?? null;
        $canonicalUnitPrice = $cartItem->options->canonical_unit_price ?? null;

        if (is_numeric($canonicalUnitPrice) && (float) $canonicalUnitPrice > 0) {
            $fromCanonical = (float) $canonicalUnitPrice * $factor;
            if (! is_numeric($enteredUnitPrice) || (float) $enteredUnitPrice <= 0 || abs($fromCanonical - (float) $enteredUnitPrice) < 0.01) {
                return $fromCanonical;
            }
        }

        if (is_numeric($enteredUnitPrice) && (float) $enteredUnitPrice > 0) {
            return (float) $enteredUnitPrice;
        }

        return (float) $cartItem->price;
    }

    public function updateQuantityDirect($row_id, $product_id, $value): void
    {
        $this->updateQuantity($row_id, $product_id, $value);
    }

    public function updateQuantity($row_id, $product_id, $newQty = null, ?int $expectedRevision = null): void
    {
        $cart_item = $this->resolveCartItem((string) $row_id, $expectedRevision);
        if (! $cart_item) {
            return;
        }
        $row_id = $cart_item->rowId;

        if ($newQty !== null) {
            $parsedQty = $this->pricingCalculator()->parseLocalizedNumber($newQty, false);
            $this->quantity[$row_id] = max(0.001, $parsedQty !== null ? (float) $parsedQty : (float) $cart_item->qty);
        }

        $qty = max(0.001, round((float) ($this->quantity[$row_id] ?? $cart_item->qty), 3));

        // Max quantity check. Only outbound carts are limited by stock on hand: a
        // Purchase orders new inventory, so it must be able to exceed current stock
        // (a zero-stock product could otherwise never be purchased at all).
        if (in_array($this->cart_instance, ['sale', 'purchase_return'], true)) {
            $checkQty = $this->check_quantity[$row_id] ?? null;
            if ($checkQty !== null && $qty > $checkQty) {
                $this->quantity[$row_id] = $checkQty;
                $qty = $checkQty;
                session()->flash('message', 'Jumlah kuantitas tidak boleh melebihi stok yang tersedia!');
            }
        }

        $pricingSource = strtolower((string) ($cart_item->options->pricing_source ?? PurchaseLinePricingCalculator::INTENT_AUTOMATIC));
        $isSameQuantity = round($qty, 3) === round((float) $cart_item->qty, 3);

        // Same-value quantity confirmation on a manual_line_total row is a no-op:
        // preserve the exact committed total (e.g. 100000 for qty 3 with price 33333.33).
        if ($pricingSource === PurchaseLinePricingCalculator::INTENT_MANUAL_LINE_TOTAL && $isSameQuantity) {
            $this->quantity[$row_id] = (float) $cart_item->qty;
            $this->line_total[$row_id] = (float) ($cart_item->options->sub_total ?? 0);
            $this->recalculateCart();
            return;
        }

        $factor = (float) ($cart_item->options->conversion_factor ?? 1.0);
        if ($factor <= 0) {
            $factor = 1.0;
        }

        if ($pricingSource === PurchaseLinePricingCalculator::INTENT_MANUAL_LINE_TOTAL) {
            // Actual quantity change after manual_line_total: preserve the established
            // 2-decimal entered unit price and calculate the new total forward.
            $exactUnitPrice = round((float) ($this->unit_price[$row_id] ?? $cart_item->price), 2);
            $canonicalUnitPrice = null;
            $nextPricingSource = PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE;
        } else {
            $exactUnitPrice = $this->resolveExactUnitPrice($cart_item);
            $canonicalUnitPrice = is_numeric($cart_item->options->canonical_unit_price ?? null) && (float) $cart_item->options->canonical_unit_price > 0
                ? (float) $cart_item->options->canonical_unit_price
                : null;
            $nextPricingSource = $pricingSource === PurchaseLinePricingCalculator::INTENT_AUTOMATIC
                ? PurchaseLinePricingCalculator::INTENT_AUTOMATIC
                : PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE;
        }

        $discType = strtolower((string) ($cart_item->options->product_discount_type ?? $this->discount_type[$row_id] ?? 'fixed'));
        $discountInput = (float) (
            $cart_item->options->product_discount_input
            ?? $cart_item->options->entered_product_discount_amount
            ?? $this->item_discount[$row_id]
            ?? $cart_item->options->product_discount
            ?? 0
        );
        $taxId = $this->syncProductTaxState($cart_item);
        $taxRatePercent = $this->resolveTaxRatePercent($taxId);

        $result = $this->pricingCalculator()->calculateFromUnitPrice(
            enteredQuantity: $qty,
            enteredUnitPrice: $exactUnitPrice,
            conversionFactor: $factor,
            discountType: $discType,
            enteredDiscountInput: $discountInput,
            taxRatePercent: $taxRatePercent,
            isTaxIncluded: $this->isPkp && (bool) $this->is_tax_included,
            pricingSource: $nextPricingSource,
            isDiscountCapped: (bool) ($cart_item->options->is_discount_capped ?? false),
            exactCanonicalUnitPrice: $canonicalUnitPrice,
        );

        $this->applyPricingResult(
            cartItem: $cart_item,
            result: $result,
            explicitEdit: true,
            recalcFlag: true,
            breakdownQty: $qty,
        );
        $this->recalculateCart();
    }

    /**
     * Calculate subtotal and tax for a cart item.
     *
     * @param float $price Per unit price
     * @param int $qty Quantity
     * @param float $discount Per unit discount
     * @param int|null $tax_id Tax ID
     * @return array
     */
    private function calculateSubtotalAndTax($price, $qty, $discount = 0, $tax_id = null, string $pricingSource = 'automatic')
    {
        // Validate inputs
        $price = max(0, (float) $price);
        $qty = ($this->cart_instance === 'purchase') ? max(0.001, round((float) $qty, 3)) : max(1, (int) $qty);
        $discount = max(0.0, (float) $discount);
        $tax_id = ($this->cart_instance === 'purchase' && ! $this->isPkp) ? null : $tax_id;

        $effective_price = max(0.0, $price - $discount);

        // Initialize variables
        $subtotal_before_tax = 0;
        $tax_amount = 0;

        if ($this->is_tax_included) {
            // Case: Tax is included in the price
            if ($tax_id) {
                $tax = $this->taxes->find($tax_id);
                if ($tax) {
                    // Calculate price excluding tax
                    $price_ex_tax = $effective_price / (1 + $tax->value / 100);
                    $tax_amount_per_unit = $effective_price - $price_ex_tax;
                    $tax_amount = $tax_amount_per_unit * $qty;
                    $subtotal_before_tax = $price_ex_tax * $qty;
                } else {
                    // No tax applied, discount only
                    $subtotal_before_tax = $effective_price * $qty;
                }
            } else {
                // No tax applied
                $subtotal_before_tax = $effective_price * $qty;
            }
        } else {
            // Case: Tax is not included in the price
            $subtotal_before_tax = $effective_price * $qty;

            if ($tax_id) {
                $tax = $this->taxes->find($tax_id);
                if ($tax) {
                    // Calculate tax on subtotal before tax
                    $tax_amount = $subtotal_before_tax * ($tax->value / 100);
                } else {
                }
            }
        }

        $raw_subtotal = round($subtotal_before_tax + $tax_amount, 2);

        // Purchase row totals are exact: unlike Sales and POS, no configured
        // `row_total_rounding_increment` is applied here. Ordinary two-decimal
        // currency precision still applies, and the tax back-solving that
        // previously reconciled an increment-adjusted total is unnecessary
        // because the total is no longer moved off its computed value.
        $rounded_subtotal = $raw_subtotal;

        // Return recalculated values
        $roundedSubtotalBeforeTax = round($subtotal_before_tax, 2);
        return [
            'sub_total' => $rounded_subtotal, // Total with tax
            'tax_amount' => $tax_amount,
            'product_tax_amount' => $tax_amount,                      // Tax amount
            'sub_total_before_tax' => $roundedSubtotalBeforeTax,    // Total without tax
            'subtotal_before_tax' => $roundedSubtotalBeforeTax,
        ];
    }

    private function allocateTaxFromAuthoritativeTotal(float $committedTotal, ?int $taxId): array
    {
        $committedTotal = round($committedTotal, 2);

        $taxRate = 0;
        if ($taxId) {
            $tax = $this->taxes->find($taxId);
            if ($tax) {
                $taxRate = $tax->value / 100;
            }
        }

        if (!$taxId || $taxRate == 0) {
            return [
                'sub_total' => $committedTotal,
                'sub_total_before_tax' => $committedTotal,
                'product_tax_amount' => 0.0,
            ];
        }

        if ($this->is_tax_included) {
            $subtotal_before_tax = round($committedTotal / (1 + $taxRate), 2);
            $product_tax_amount = $committedTotal - $subtotal_before_tax;
        } else {
            $subtotal_before_tax = round($committedTotal / (1 + $taxRate), 2);
            $product_tax_amount = $committedTotal - $subtotal_before_tax;
        }

        return [
            'sub_total' => $committedTotal,
            'sub_total_before_tax' => $subtotal_before_tax,
            'product_tax_amount' => $product_tax_amount,
        ];
    }

    public function updatedDiscountType($value, $name)
    {
        $this->item_discount[$name] = 0;
    }

    public function discountModalRefresh($product_id, $row_id)
    {
        $this->updateQuantity($row_id, $product_id);
    }

    public function setDiscountType($row_id, $product_id, $discount_type): void
    {
        $this->discount_type[$row_id] = $discount_type;
        $this->setProductDiscount($row_id, $product_id);
    }

    public function setProductDiscount($row_id, $product_id, ?int $expectedRevision = null): void
    {
        $cart_item = $this->resolveCartItem((string) $row_id, $expectedRevision);
        if (! $cart_item) {
            return;
        }
        $row_id = $cart_item->rowId;

        $exactUnitPrice = $this->resolveExactUnitPrice($cart_item);
        $factor = (float) ($cart_item->options->conversion_factor ?? 1.0);
        if ($factor <= 0) {
            $factor = 1.0;
        }
        $quantity = (float) $cart_item->qty;

        $raw_discount_input = $this->item_discount[$row_id] ?? 0;
        $parsedDiscount = $this->pricingCalculator()->parseLocalizedNumber($raw_discount_input, true);
        $sanitized_discount_input = $parsedDiscount !== null ? (float) $parsedDiscount : 0.0;

        $discType = strtolower((string) ($this->discount_type[$row_id] ?? 'fixed'));
        $isDiscountCapped = false;

        if ($discType === 'percentage') {
            if ($sanitized_discount_input > 100) {
                $sanitized_discount_input = 100.0;
                $isDiscountCapped = true;
                session()->flash('message', 'Diskon tidak boleh lebih dari 100%');
            } elseif ($sanitized_discount_input < 0) {
                $sanitized_discount_input = 0.0;
                session()->flash('message', 'Diskon tidak boleh kurang dari 0%');
            } else {
                $sanitized_discount_input = round($sanitized_discount_input, 2);
                $isDiscountCapped = $sanitized_discount_input >= 100.0;
            }
        } else {
            if ($sanitized_discount_input > $exactUnitPrice) {
                $sanitized_discount_input = $exactUnitPrice;
                $isDiscountCapped = $exactUnitPrice > 0;
                session()->flash('message', 'Diskon tidak boleh melebihi harga satuan');
            } elseif ($sanitized_discount_input < 0) {
                $sanitized_discount_input = 0.0;
                session()->flash('message', 'Diskon tidak boleh kurang dari 0');
            } else {
                $sanitized_discount_input = round($sanitized_discount_input, 2);
            }
        }

        $pricingSource = strtolower((string) ($cart_item->options->pricing_source ?? PurchaseLinePricingCalculator::INTENT_AUTOMATIC));
        $nextPricingSource = $pricingSource === PurchaseLinePricingCalculator::INTENT_AUTOMATIC
            ? PurchaseLinePricingCalculator::INTENT_AUTOMATIC
            : PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE;

        $taxId = $this->syncProductTaxState($cart_item);
        $taxRatePercent = $this->resolveTaxRatePercent($taxId);
        $canonicalUnitPrice = is_numeric($cart_item->options->canonical_unit_price ?? null) && (float) $cart_item->options->canonical_unit_price > 0
            ? (float) $cart_item->options->canonical_unit_price
            : null;

        $result = $this->pricingCalculator()->calculateFromUnitPrice(
            enteredQuantity: $quantity,
            enteredUnitPrice: $exactUnitPrice,
            conversionFactor: $factor,
            discountType: $discType,
            enteredDiscountInput: $sanitized_discount_input,
            taxRatePercent: $taxRatePercent,
            isTaxIncluded: $this->isPkp && (bool) $this->is_tax_included,
            pricingSource: $nextPricingSource,
            isDiscountCapped: $isDiscountCapped,
            exactCanonicalUnitPrice: $canonicalUnitPrice,
        );

        $updatedCartItem = $this->applyPricingResult(
            cartItem: $cart_item,
            result: $result,
            explicitEdit: true,
            recalcFlag: true,
        );

        $this->recalculateCart();
        session()->flash('discount_message' . $updatedCartItem->rowId, 'Diskon berhasil diterapkan!');
    }

    public function updatePrice($row_id, $product_id, mixed $explicitValue = null, ?int $expectedRevision = null): bool
    {
        $cart_item = $this->resolveCartItem((string) $row_id, $expectedRevision);
        if (! $cart_item) {
            return false;
        }
        $row_id = $cart_item->rowId;
        $lineId = (string) (data_get($cart_item->options, self::CART_LINE_ID_OPTION) ?: $row_id);

        $rawPrice = $explicitValue !== null
            ? $explicitValue
            : ($this->unit_price[$row_id] ?? null);

        if ($explicitValue !== null) {
            $this->unit_price[$row_id] = $explicitValue;
        }

        try {
            $validatedPrice = $this->pricingCalculator()->parseNonNegativeDecimal(
                $rawPrice,
                'Harga satuan',
                PurchaseLinePricingCalculator::MAX_UNIT_PRICE,
                treatThreeDigitDotAsThousands: true,
            );
        } catch (InvalidArgumentException $e) {
            // Retain invalid pending input visibly; do not mutate cart values.
            $this->invalidFields[$lineId] = [
                'field' => 'unit_price',
                'message' => $e->getMessage(),
            ];
            $this->addError("unit_price.{$row_id}", $e->getMessage());
            session()->flash('message', $e->getMessage());
            return false;
        }

        $factor = (float) ($cart_item->options->conversion_factor ?? 1.0);
        if ($factor <= 0) {
            $factor = 1.0;
        }

        $raw_discount_input = $this->item_discount[$row_id]
            ?? $cart_item->options->product_discount_input
            ?? $cart_item->options->entered_product_discount_amount
            ?? $cart_item->options->product_discount
            ?? 0;
        $parsedDiscount = $this->pricingCalculator()->parseLocalizedNumber($raw_discount_input, true);
        $sanitized_discount_input = $parsedDiscount !== null ? max(0.0, (float) $parsedDiscount) : 0.0;
        $discType = strtolower((string) ($this->discount_type[$row_id] ?? $cart_item->options->product_discount_type ?? 'fixed'));

        $taxId = $this->syncProductTaxState($cart_item);
        $taxRatePercent = $this->resolveTaxRatePercent($taxId);

        $result = $this->pricingCalculator()->calculateFromUnitPrice(
            enteredQuantity: (float) $cart_item->qty,
            enteredUnitPrice: (string) $validatedPrice,
            conversionFactor: $factor,
            discountType: $discType,
            enteredDiscountInput: $sanitized_discount_input,
            taxRatePercent: $taxRatePercent,
            isTaxIncluded: $this->isPkp && (bool) $this->is_tax_included,
            pricingSource: PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE,
        );

        $this->applyPricingResult(
            cartItem: $cart_item,
            result: $result,
            explicitEdit: true,
            recalcFlag: false,
        );

        $this->recalculateCart();
        return true;
    }

    public function updateLineTotal($row_id, $product_id, mixed $explicitValue = null, ?int $expectedRevision = null): bool
    {
        $cart_item = $this->resolveCartItem((string) $row_id, $expectedRevision);
        if (! $cart_item) {
            return false;
        }
        $row_id = $cart_item->rowId;
        $lineId = (string) (data_get($cart_item->options, self::CART_LINE_ID_OPTION) ?: $row_id);

        $rawLineTotal = $explicitValue !== null
            ? $explicitValue
            : ($this->line_total[$row_id] ?? null);

        if ($explicitValue !== null) {
            $this->line_total[$row_id] = $explicitValue;
        }

        try {
            $validatedTotal = $this->pricingCalculator()->parseNonNegativeDecimal(
                $rawLineTotal,
                'Total baris',
                PurchaseLinePricingCalculator::MAX_LINE_TOTAL,
                treatThreeDigitDotAsThousands: true,
            );

            $qty = ($this->cart_instance === 'purchase')
                ? max(0.001, round((float) $cart_item->qty, 3))
                : max(1, (int) $cart_item->qty);

            $factor = (float) ($cart_item->options->conversion_factor ?? 1.0);
            if ($factor <= 0) {
                $factor = 1.0;
            }

            $taxId = $this->syncProductTaxState($cart_item);
            $taxRatePercent = $this->resolveTaxRatePercent($taxId);

            $discountType = strtolower((string) ($this->discount_type[$row_id] ?? $cart_item->options->product_discount_type ?? 'fixed'));
            $rawDiscount = $this->item_discount[$row_id]
                ?? $cart_item->options->product_discount_input
                ?? $cart_item->options->entered_product_discount_amount
                ?? $cart_item->options->product_discount
                ?? 0;
            $parsedDiscount = $this->pricingCalculator()->parseLocalizedNumber($rawDiscount, true);
            $discountInput = $parsedDiscount !== null ? max(0.0, (float) $parsedDiscount) : 0.0;

            $result = $this->pricingCalculator()->calculateFromLineTotal(
                enteredQuantity: $qty,
                manualLineTotal: (string) $validatedTotal,
                conversionFactor: $factor,
                discountType: $discountType,
                enteredDiscountInput: $discountInput,
                taxRatePercent: $taxRatePercent,
                isTaxIncluded: $this->isPkp && (bool) $this->is_tax_included,
            );
        } catch (InvalidArgumentException $e) {
            // Retain invalid pending input visibly; do not mutate cart values.
            $this->invalidFields[$lineId] = [
                'field' => 'line_total',
                'message' => $e->getMessage(),
            ];
            $this->addError("line_total.{$row_id}", $e->getMessage());
            session()->flash('message', $e->getMessage());
            return false;
        }

        $this->applyPricingResult(
            cartItem: $cart_item,
            result: $result,
            explicitEdit: true,
            recalcFlag: false,
        );

        $this->recalculateCart();
        return true;
    }

    /**
     * Commit pending unit_price / line_total edits in user-edit order before the
     * parent form submits. Returns validation status and the current cart revision
     * so the parent Save call can verify no stale cart state is persisted.
     *
     * @param  array<int, array{lineId?: string, rowId?: string, productId?: int|string, field?: string, value?: mixed}>  $pendingEdits
     * @return array{ok: bool, revision: int, errors: array<string, mixed>}
     */
    public function commitPendingEdits(array $pendingEdits = []): array
    {
        $allValid = true;

        foreach ($pendingEdits as $edit) {
            if (! is_array($edit)) {
                continue;
            }

            $identifier = (string) ($edit['lineId'] ?? $edit['rowId'] ?? '');
            $productId = (int) ($edit['productId'] ?? 0);
            $field = (string) ($edit['field'] ?? '');
            $value = $edit['value'] ?? null;

            if ($identifier === '') {
                continue;
            }

            if ($field === 'unit_price') {
                if (! $this->updatePrice($identifier, $productId, $value)) {
                    $allValid = false;
                }
            } elseif ($field === 'line_total') {
                if (! $this->updateLineTotal($identifier, $productId, $value)) {
                    $allValid = false;
                }
            }
        }

        return [
            'ok' => $allValid && empty($this->invalidFields),
            'revision' => $this->currentCartRevision(),
            'errors' => $this->invalidFields,
        ];
    }

    public function calculate(array $product, $new_price = null): array
    {
        $productId = (int) ($product['id'] ?? 0);

        $pp = ProductPrice::query()
            ->forProduct($productId)
            ->forSetting((int) $this->setting_id)
            ->with('purchaseTax')
            ->first();

        $unitPrice   = $new_price ?? ($pp?->last_purchase_price ?? ($product['last_purchase_price'] ?? 0));
        $avgPurchase = $pp?->average_purchase_price ?? ($product['average_purchase_price'] ?? null);
        $purchaseTaxId = $this->resolvePreferredPkpAutoTaxId($productId, $product);

        // Qty=1 when adding the first time; use your existing calculator
        $calc = $this->calculateSubtotalAndTax(
            $unitPrice,
            1,                // qty
            0,                // per-unit discount on add
            $purchaseTaxId    // default purchase tax if present
        );

        return [
            'price'                   => (float) $unitPrice,
            'unit_price'              => (float) $unitPrice,
            'last_purchase_price'     => (float) $unitPrice,
            'average_purchase_price'  => $avgPurchase,
            'product_tax'             => $purchaseTaxId,                 // may be null
            'sub_total'               => $calc['sub_total'],
            'sub_total_before_tax'    => $calc['sub_total_before_tax'],
            'product_tax_amount'              => $calc['product_tax_amount'],
        ];
    }

    public function updateCartOptions($row_id, $product_id, $cart_item, $discount_amount): void
    {
        Cart::instance($this->cart_instance)->update($row_id, ['options' => [
            'sub_total'             => $cart_item->price * $cart_item->qty,
            'code'                  => $cart_item->options->code,
            'stock'                 => $cart_item->options->stock,
            'unit'                  => $cart_item->options->unit,
            'product_tax'           => $cart_item->options->product_tax,
            'unit_price'            => $cart_item->options->unit_price,
            'product_discount'      => $discount_amount,
            'product_discount_input'=> $this->item_discount[$row_id] ?? $discount_amount,
            'product_discount_type' => $this->discount_type[$row_id] ?? 'fixed',
            'last_purchase_price'   => $cart_item->options->last_purchase_price, // Preserve
            'average_purchase_price'=> $cart_item->options->average_purchase_price, // Preserve
        ]]);
    }

    public function recalculateCart()
    {
        foreach (Cart::instance($this->cart_instance)->content() as $item) {
            $lineId = (string) data_get($item->options, self::CART_LINE_ID_OPTION, '');
            if ($lineId !== '' && ($this->invalidFields[$lineId]['field'] ?? null) === 'line_total') {
                continue;
            }
            $this->line_total[$item->rowId] = $item->options->sub_total;
        }

        // Trigger a re-render to update totals
        $this->render();
    }

    public function updatedShipping()
    {
        $this->dispatch('shippingUpdated', $this->shipping);
    }

    public function updateTax($row_id, $product_id, $selectedTaxId = null, ?int $expectedRevision = null)
    {
        $cart_item = $this->resolveCartItem((string) $row_id, $expectedRevision);
        if (! $cart_item) {
            return;
        }
        $row_id = $cart_item->rowId;

        // Normalize the explicit selected value so this handler does not depend on deferred state.
        $tax_id = $this->normalizeTaxId($selectedTaxId);
        $this->product_tax[$row_id] = $tax_id;

        $exactUnitPrice = $this->resolveExactUnitPrice($cart_item);
        $factor = (float) ($cart_item->options->conversion_factor ?? 1.0);
        if ($factor <= 0) {
            $factor = 1.0;
        }
        $pricingSource = strtolower((string) ($cart_item->options->pricing_source ?? PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE));
        $nextPricingSource = $pricingSource === PurchaseLinePricingCalculator::INTENT_AUTOMATIC
            ? PurchaseLinePricingCalculator::INTENT_AUTOMATIC
            : PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE;

        $discType = strtolower((string) ($cart_item->options->product_discount_type ?? $this->discount_type[$row_id] ?? 'fixed'));
        $discountInput = (float) (
            $cart_item->options->product_discount_input
            ?? $cart_item->options->entered_product_discount_amount
            ?? $this->item_discount[$row_id]
            ?? $cart_item->options->product_discount
            ?? 0
        );
        $canonicalUnitPrice = is_numeric($cart_item->options->canonical_unit_price ?? null) && (float) $cart_item->options->canonical_unit_price > 0
            ? (float) $cart_item->options->canonical_unit_price
            : null;

        $result = $this->pricingCalculator()->calculateFromUnitPrice(
            enteredQuantity: (float) $cart_item->qty,
            enteredUnitPrice: $exactUnitPrice,
            conversionFactor: $factor,
            discountType: $discType,
            enteredDiscountInput: $discountInput,
            taxRatePercent: $this->resolveTaxRatePercent($tax_id),
            isTaxIncluded: $this->isPkp && (bool) $this->is_tax_included,
            pricingSource: $nextPricingSource,
            isDiscountCapped: (bool) ($cart_item->options->is_discount_capped ?? false),
            exactCanonicalUnitPrice: $canonicalUnitPrice,
        );

        $updatedCartItem = $this->applyPricingResult(
            cartItem: $cart_item,
            result: $result,
            extraOptions: ['product_tax' => $tax_id],
            explicitEdit: true,
            recalcFlag: true,
        );
        $this->product_tax[$updatedCartItem->rowId] = $tax_id;
        $this->recalculateCart();
    }

    public function handleTaxIncluded()
    {
        $cart_items = Cart::instance($this->cart_instance)->content()->values();

        $this->dispatch('taxIncludedUpdated', (bool) $this->is_tax_included);

        foreach ($cart_items as $cart_item) {
            $row_id = $cart_item->rowId;
            $exactUnitPrice = $this->resolveExactUnitPrice($cart_item);
            $factor = (float) ($cart_item->options->conversion_factor ?? 1.0);
            if ($factor <= 0) {
                $factor = 1.0;
            }
            $tax_id = $this->syncProductTaxState($cart_item);
            $pricingSource = strtolower((string) ($cart_item->options->pricing_source ?? PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE));
            $nextPricingSource = $pricingSource === PurchaseLinePricingCalculator::INTENT_AUTOMATIC
                ? PurchaseLinePricingCalculator::INTENT_AUTOMATIC
                : PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE;

            $discType = strtolower((string) ($cart_item->options->product_discount_type ?? $this->discount_type[$row_id] ?? 'fixed'));
            $discountInput = (float) (
                $cart_item->options->product_discount_input
                ?? $cart_item->options->entered_product_discount_amount
                ?? $this->item_discount[$row_id]
                ?? $cart_item->options->product_discount
                ?? 0
            );
            $canonicalUnitPrice = is_numeric($cart_item->options->canonical_unit_price ?? null) && (float) $cart_item->options->canonical_unit_price > 0
                ? (float) $cart_item->options->canonical_unit_price
                : null;

            $result = $this->pricingCalculator()->calculateFromUnitPrice(
                enteredQuantity: (float) $cart_item->qty,
                enteredUnitPrice: $exactUnitPrice,
                conversionFactor: $factor,
                discountType: $discType,
                enteredDiscountInput: $discountInput,
                taxRatePercent: $this->resolveTaxRatePercent($tax_id),
                isTaxIncluded: $this->isPkp && (bool) $this->is_tax_included,
                pricingSource: $nextPricingSource,
                isDiscountCapped: (bool) ($cart_item->options->is_discount_capped ?? false),
                exactCanonicalUnitPrice: $canonicalUnitPrice,
            );

            $updatedCartItem = $this->applyPricingResult(
                cartItem: $cart_item,
                result: $result,
                extraOptions: ['product_tax' => $tax_id],
                explicitEdit: true,
                recalcFlag: true,
            );
            $this->product_tax[$updatedCartItem->rowId] = $tax_id;
        }

        // Recalculate cart totals
        $this->recalculateCart();
    }

    public function setGlobalDiscountType($type): void
    {
        $this->global_discount_type = $type;
        $this->dispatch('globalDiscountTypeUpdated', $this->global_discount_type);
        $this->updateGlobalDiscount(); // Ensure recalculation happens
    }

    public function updateGlobalDiscount(): void
    {
        $raw = $this->global_discount;
        $this->global_discount = is_numeric($raw) ? (float) $raw : 0;

        $total_sub_total = 0;
        $cart_items = Cart::instance($this->cart_instance)->content();

        foreach ($cart_items as $item) {
            $total_sub_total += $item->options->sub_total ?? 0;
        }

        if ($this->global_discount_type === 'percentage') {
            if ($this->global_discount > 100) {
                $this->global_discount = 100;
                session()->flash('message', 'Diskon global tidak boleh lebih dari 100%');
            } elseif ($this->global_discount < 0) {
                $this->global_discount = 0;
                session()->flash('message', 'Diskon global tidak boleh kurang dari 0%');
            }
        } else { // fixed
            if ($this->global_discount > $total_sub_total) {
                $this->global_discount = $total_sub_total;
                session()->flash('message', 'Diskon global tidak boleh melebihi total setelah pajak!');
            } elseif ($this->global_discount < 0) {
                $this->global_discount = 0;
                session()->flash('message', 'Diskon global tidak boleh kurang dari 0!');
            }
        }
        $this->dispatch('globalDiscountUpdated', $this->global_discount);
        $this->recalculateCart();
    }

    public function updateUnit(string $rowId, string $unitKey, ?int $expectedRevision = null): void
    {
        if ($this->monetaryOnly) {
            return;
        }

        $cart_item = $this->resolveCartItem($rowId, $expectedRevision);
        if (! $cart_item) {
            return;
        }
        $rowId = $cart_item->rowId;

        $units = $this->available_units[$rowId] ?? [];
        if (empty($units)) {
            $units = $this->getAvailableUnitsForCartItem($cart_item);
            $this->available_units[$rowId] = $units;
        }

        $selectedOption = collect($units)->firstWhere('id', $unitKey);
        if (! $selectedOption) {
            return;
        }

        // If selecting a conversion, enforce that it is purchase-enabled in the acting business
        if (!empty($selectedOption['product_unit_conversion_id'])) {
            $settingId = (int) ($this->selectedSettingId ?: session('setting_id'));
            if ($settingId > 0) {
                $convModel = ProductUnitConversion::with('prices')->find($selectedOption['product_unit_conversion_id']);
                if ($convModel && !$convModel->isPurchaseEnabledForSetting($settingId)) {
                    session()->flash('message', 'Unit konversi dinonaktifkan untuk pembelian di bisnis ini.');
                    return;
                }
            }
        }

        $oldFactorBd = \Brick\Math\BigDecimal::of((string) (data_get($cart_item->options, 'conversion_factor') ?? 1.0));
        if ($oldFactorBd->compareTo(\Brick\Math\BigDecimal::of('0')) <= 0) {
            $oldFactorBd = \Brick\Math\BigDecimal::of('1');
        }

        $newFactorBd = \Brick\Math\BigDecimal::of((string) ($selectedOption['factor'] ?? 1.0));
        if ($newFactorBd->compareTo(\Brick\Math\BigDecimal::of('0')) <= 0) {
            $newFactorBd = \Brick\Math\BigDecimal::of('1');
        }

        $currentQtyFloat = (float) ($this->quantity[$rowId] ?? $cart_item->qty);
        $currentPriceFloat = (float) ($cart_item->options->entered_unit_price ?? $this->unit_price[$rowId] ?? $cart_item->price);

        $enteredQtyBd = \Brick\Math\BigDecimal::of((string) $currentQtyFloat);
        $enteredPriceBd = \Brick\Math\BigDecimal::of((string) $currentPriceFloat);

        // Unit switch rule: entered quantity is unchanged; canonical quantity = entered × new factor
        $newQtyBd = $enteredQtyBd;
        $canonicalQtyBd = $enteredQtyBd->multipliedBy($newFactorBd);

        // Validate entered quantity scale (max 3 decimal places)
        if ($enteredQtyBd->stripTrailingZeros()->getScale() > 3) {
            session()->flash('message', 'Jumlah kuantitas tidak dapat digunakan dengan skala yang diterima.');
            $selectedConvId = data_get($cart_item->options, 'product_unit_conversion_id');
            $unitId = data_get($cart_item->options, 'purchase_unit_id');
            $this->selected_unit[$rowId] = $selectedConvId ? 'conv_' . $selectedConvId : ('base_' . ($unitId ?? 1));
            return;
        }

        // Reject unsupported canonical quantity precision (scale > 3)
        if ($canonicalQtyBd->stripTrailingZeros()->getScale() > 3) {
            session()->flash('message', 'Jumlah kuantitas (' . $canonicalQtyBd->toFloat() . ') tidak dapat dikonversi ke satuan ' . $selectedOption['name'] . ' tanpa melebihi batas 3 angka di belakang koma.');
            $selectedConvId = data_get($cart_item->options, 'product_unit_conversion_id');
            $unitId = data_get($cart_item->options, 'purchase_unit_id');
            $this->selected_unit[$rowId] = $selectedConvId ? 'conv_' . $selectedConvId : ('base_' . ($unitId ?? 1));
            return;
        }

        $newQty = $newQtyBd->toFloat();

        $oldFactorFloat = $oldFactorBd->toFloat();
        $newFactorFloat = $newFactorBd->toFloat();

        // Price rule: canonical base price is unchanged; entered price scales to new factor
        // canonicalBasePrice = enteredPrice ÷ oldFactor
        // newEnteredPrice = canonicalBasePrice × newFactor
        try {
            $canonicalPriceOpt = data_get($cart_item->options, 'canonical_unit_price');
            if (is_numeric($canonicalPriceOpt) && (float) $canonicalPriceOpt > 0) {
                $canonicalBaseUnitPriceBd = \Brick\Math\BigDecimal::of((string) $canonicalPriceOpt);
            } else {
                $canonicalBaseUnitPriceBd = $enteredPriceBd->dividedBy($oldFactorBd, 6, \Brick\Math\RoundingMode::HALF_UP);
            }
            $newUnitPriceBd = $canonicalBaseUnitPriceBd->multipliedBy($newFactorBd);
        } catch (\Exception $e) {
            session()->flash('message', 'Harga satuan tidak dapat dikonversi ke satuan yang dipilih.');
            $selectedConvId = data_get($cart_item->options, 'product_unit_conversion_id');
            $unitId = data_get($cart_item->options, 'purchase_unit_id');
            $this->selected_unit[$rowId] = $selectedConvId ? 'conv_' . $selectedConvId : ('base_' . ($unitId ?? 1));
            return;
        }

        $canonicalBaseUnitPrice = $canonicalBaseUnitPriceBd->toFloat();
        $newUnitPriceExact = $newUnitPriceBd->toFloat();
        $newPriceDisplay = round($newUnitPriceExact, 2);

        $discType = data_get($cart_item->options, 'product_discount_type') ?? $this->discount_type[$rowId] ?? 'fixed';
        $isDiscountCapped = (bool) data_get($cart_item->options, 'is_discount_capped', false);
        $appliedDiscountAmount = (float) (data_get($cart_item->options, 'product_discount') ?? data_get($cart_item->options, 'entered_product_discount_amount') ?? $this->item_discount[$rowId] ?? 0);

        if ($discType === 'percentage') {
            // Percentage discount is unit-independent; carry it unchanged and recompute the amount
            $enteredDiscountInput = (float) ($this->item_discount[$rowId] ?? data_get($cart_item->options, 'product_discount_input') ?? data_get($cart_item->options, 'entered_product_discount_amount') ?? 0);
            if ($isDiscountCapped || $enteredDiscountInput >= 100) {
                $newDiscountInput = 100.0;
                $newDiscountAmount = $newUnitPriceExact;
                $isDiscountCapped = true;
            } else {
                $newDiscountInput = max(0.0, $enteredDiscountInput);
                $newDiscountAmount = $newUnitPriceExact * ($newDiscountInput / 100);
            }
        } else {
            // Fixed discount rule: canonical discount is unchanged; entered discount scales
            // canonicalDiscount = enteredDiscount ÷ oldFactor
            // newEnteredDiscount = canonicalDiscount × newFactor
            // If the discount was previously capped at the unit price, preserve the exact cap at the new unit price.
            if ($isDiscountCapped || ($currentPriceFloat > 0 && $appliedDiscountAmount >= $currentPriceFloat)) {
                $newDiscountAmount = $newUnitPriceExact;
                $newDiscountInput = $newUnitPriceExact;
                $isDiscountCapped = true;
            } else {
                try {
                    $appliedDiscountBd = \Brick\Math\BigDecimal::of((string) $appliedDiscountAmount);
                    $canonicalDiscountBd = $appliedDiscountBd->dividedBy($oldFactorBd, 6, \Brick\Math\RoundingMode::HALF_UP);
                    $newDiscountBd = $canonicalDiscountBd->multipliedBy($newFactorBd);
                    $newDiscountAmount = $newDiscountBd->toFloat();
                    $newDiscountInput = $newDiscountAmount;
                } catch (\Exception $e) {
                    $newDiscountAmount = ($appliedDiscountAmount / $oldFactorFloat) * $newFactorFloat;
                    $newDiscountInput = $newDiscountAmount;
                }

                if ($newDiscountAmount >= $newUnitPriceExact) {
                    $newDiscountAmount = $newUnitPriceExact;
                    $newDiscountInput = $newUnitPriceExact;
                    $isDiscountCapped = true;
                }
            }
        }

        $productModel = Product::with('baseUnit')->find($cart_item->id);
        $baseUnitName = $productModel?->baseUnit?->name ?? 'PCS';

        $taxId = $this->syncProductTaxState($cart_item);
        $result = $this->pricingCalculator()->calculateFromUnitPrice(
            enteredQuantity: $newQty,
            enteredUnitPrice: $newUnitPriceExact,
            conversionFactor: $newFactorFloat,
            discountType: $discType,
            enteredDiscountInput: $newDiscountInput,
            taxRatePercent: $this->resolveTaxRatePercent($taxId),
            isTaxIncluded: $this->isPkp && (bool) $this->is_tax_included,
            pricingSource: PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE,
            isDiscountCapped: $isDiscountCapped,
            exactCanonicalUnitPrice: $canonicalBaseUnitPrice,
        );

        $updatedCartItem = $this->applyPricingResult(
            cartItem: $cart_item,
            result: $result,
            extraOptions: [
                'purchase_unit_id' => $selectedOption['unit_id'],
                'product_unit_conversion_id' => $selectedOption['product_unit_conversion_id'],
                'conversion_factor' => $newFactorFloat,
                'unit_name' => $selectedOption['name'],
                'base_unit_name' => $baseUnitName,
                'product_tax' => $taxId,
                'product_discount' => $newDiscountAmount,
            ],
            explicitEdit: true,
            recalcFlag: true,
            breakdownQty: $canonicalQtyBd->toFloat(),
        );

        $newRowId = $updatedCartItem->rowId;
        $this->selected_unit[$newRowId] = $unitKey;
        $this->available_units[$newRowId] = $units;
        $this->product_tax[$newRowId] = $taxId;
        $this->recalculateCart();
    }
}
