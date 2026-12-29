<?php

namespace App\Livewire\Purchase;
use App\Services\EffectiveDocumentBusinessResolver;
use App\Services\DocumentReferenceService;
use App\Services\MonetaryEdit\MonetaryEditException;
use Carbon\Carbon;
use Gloudemans\Shoppingcart\Facades\Cart;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Modules\People\Entities\Supplier;
use Modules\Purchase\Entities\PaymentTerm;
use Modules\Purchase\Entities\Purchase;
use Modules\Purchase\Livewire\PaymentTermSearchDropdown;
use Modules\Purchase\Services\PurchaseMonetaryEditService;
use Modules\Purchase\Services\PurchaseNormalizer;
use Modules\Setting\Entities\Setting;
use Modules\Setting\Entities\Tax;
use Throwable;

class EditForm extends Component
{
    public $purchaseId;
    public $reference;
    public $supplier_id;
    public $supplier_purchase_number;
    public $tax_ref_no;
    public $date;
    public $due_date;
    public $payment_term;
    public $note;
    public $purchase;
    public $editMode;

    #[Locked]
    public bool $isGlobal = false;

    public array $tags = [];

    public $listeners = [
        'tagsUpdated' => 'handleTagsUpdated',
        'shippingUpdated' => 'handleShippingUpdated',
        'globalDiscountUpdated' => 'handleGlobalDiscountUpdated',
        'globalDiscountTypeUpdated' => 'handleGlobalDiscountTypeUpdated',
        'taxIncludedUpdated' => 'handleTaxIncludedUpdated',
        'supplierCreated' => 'handleSupplierCreated',
        'supplierSelected' => 'handleSupplierSelected',
        'payment-term-changed' => 'handlePaymentTermChanged',
    ];

    public $shipping = 0;
    public $global_discount = 0;
    public string $global_discount_type = 'percentage';
    public $is_tax_included = false;
    public bool $isPkp = false;
    public ?int $selectedSettingId = null;
    public bool $dueDateIsManual = false;
    public bool $suppressAutoDueDate = false;
    public int $dueDateRenderVersion = 0;

    public function mount($purchaseId, bool $isGlobal = false): void
    {
        $this->isGlobal = $isGlobal;
        $this->purchaseId = $purchaseId;
        $this->purchase = Purchase::with('purchaseDetails')->findOrFail($purchaseId);
        $this->selectedSettingId = $this->purchase->setting_id;
        $this->isPkp = $this->isPkpEnabled();

        if ($this->isGlobal) {
            abort_unless(
                auth()->user()->can('purchasePayments.global.access') &&
                auth()->user()->can('purchases.update') &&
                auth()->user()->can('purchases.received.monetary.edit'),
                403
            );
            $editMode = Purchase::EDIT_MODE_MONETARY_ONLY;
        } else {
            $editMode = $this->purchase->resolveEditMode();
            if ($editMode === Purchase::EDIT_MODE_NONE) {
                abort(403, 'Anda tidak memiliki akses untuk mengubah pembelian ini pada status saat ini.');
            }
        }
        $this->editMode = $editMode;

        $this->reference = $this->purchase->reference;
        $this->supplier_id = $this->purchase->supplier_id;
        $this->supplier_purchase_number = $this->purchase->supplier_purchase_number;
        $this->tax_ref_no = $this->purchase->tax_ref_no;
        $this->date = $this->purchase->date;
        $this->due_date = $this->purchase->due_date;
        $this->payment_term = $this->purchase->payment_term_id;
        $this->dueDateIsManual = $this->isCustomPaymentTerm($this->payment_term ? (int) $this->payment_term : null);
        $this->note = $this->purchase->note;
        $this->shipping = $this->purchase->shipping_amount ?? 0;
        $this->is_tax_included = $this->isPkp ? (bool) $this->purchase->is_tax_included : false;
        if (! $this->isPkp) {
            $this->tax_ref_no = null;
        }
        if ($this->purchase->discount_percentage > 0) {
            $this->global_discount_type = 'percentage';
            $this->global_discount = $this->purchase->discount_percentage;
        } elseif ($this->purchase->discount_amount > 0) {
            $this->global_discount_type = 'fixed';
            $this->global_discount = $this->purchase->discount_amount;
        } else {
            $this->global_discount_type = 'percentage';
            $this->global_discount = 0;
        }

        $this->tags = $this->purchase->tags->pluck('name')->toArray();
        $this->restoreCart();

        // Ensure the payment term dropdown UI matches the loaded payment term
        if ($this->payment_term) {
            $this->dispatch('setPaymentTerm', $this->payment_term)
                ->to(PaymentTermSearchDropdown::class);
        } else {
            $this->dispatch('setPaymentTerm', null)
                ->to(PaymentTermSearchDropdown::class);
        }
    }

    public function handleTagsUpdated(array $tags): void
    {
        $this->tags = $tags;
    }

    #[\Livewire\Attributes\On('business-selector-changed')]
    public function handleBusinessSelectorChanged(?int $settingId): void
    {
        if ($settingId === null || $settingId === $this->purchase->setting_id) {
            $this->selectedSettingId = $this->purchase->setting_id;
        } else {
            // Can only change business if draft
            if ($this->purchase->status !== Purchase::STATUS_DRAFTED) {
                return;
            }
            $this->selectedSettingId = $settingId;
        }
        $this->rehydrateTaxContext();
        // Dispatch context change to child components
        $this->dispatch('document-business-context-changed', $this->selectedSettingId);
    }

    public function updatedSelectedSettingId(): void
    {
        if ($this->purchase->status !== Purchase::STATUS_DRAFTED && $this->selectedSettingId !== $this->purchase->setting_id) {
            // Revert if trying to change business on non-draft
            $this->selectedSettingId = $this->purchase->setting_id;
            return;
        }
        $this->rehydrateTaxContext();
        // Dispatch context change to child components
        $this->dispatch('document-business-context-changed', $this->selectedSettingId);
    }

    private function rehydrateTaxContext(): void
    {
        $previousPkpState = $this->isPkp;
        $this->isPkp = $this->isPkpEnabled();

        $cart = Cart::instance('purchase');
        $cartItems = $cart->content();
        if ($cartItems->isEmpty()) {
            return;
        }

        // If business changed from PKP to non-PKP, remove tax data
        if ($previousPkpState && !$this->isPkp) {
            foreach ($cartItems as $item) {
                $newOptions = $item->options;
                unset($newOptions['product_tax']);
                $newOptions['product_tax_amount'] = 0.0;
                $newOptions['sub_total'] = $newOptions['sub_total_before_tax'] ?? $newOptions['sub_total'];
                $cart->update($item->rowId, ['options' => $newOptions]);
            }
        }
    }

    private function syncPaymentTermAndDueDate(?int $paymentTermId, bool $syncDropdown = false): void
    {
        $this->applyPaymentTermSelection($paymentTermId, $syncDropdown);
    }

    private function resolveDefaultPaymentTermId(): ?int
    {
        return PaymentTerm::defaultCodTermId();
    }

    private function bumpDueDateRenderVersion(): void
    {
        $this->dueDateRenderVersion++;
    }

    private function isPkpEnabled(): bool
    {
        $settingId = $this->selectedSettingId ?? (int) session('setting_id');
        if ($settingId <= 0) {
            return false;
        }

        return (bool) (Setting::query()->whereKey($settingId)->value('is_pkp') ?? false);
    }

    private function purchaseSubmitDebugEnabled(): bool
    {
        return (bool) config('performance.purchase_submit_debug');
    }

    private function purchaseSubmitDebug(string $event, array $context = []): void
    {
        if (! $this->purchaseSubmitDebugEnabled()) {
            return;
        }

        Log::info($event, $this->purchaseSubmitBaseContext($context));
    }

    private function purchaseSubmitInfo(string $event, array $context = []): void
    {
        if (! $this->purchaseSubmitDebugEnabled()) {
            return;
        }

        Log::info($event, $this->purchaseSubmitBaseContext($context));
    }

    private function purchaseSubmitWarning(string $event, array $context = []): void
    {
        Log::warning($event, $this->purchaseSubmitBaseContext($context));
    }

    private function purchaseSubmitBaseContext(array $extra = []): array
    {
        $cart = Cart::instance('purchase');
        $cartItems = $cart->content();

        return array_merge([
            'flow' => 'purchase.edit',
            'user_id' => auth()->id(),
            'setting_id' => session('setting_id'),
            'component' => static::class,
            'purchase_id' => $this->purchaseId,
            'supplier_id_state' => $this->supplier_id,
            'payment_term_state' => $this->payment_term,
            'date' => $this->date,
            'due_date' => $this->due_date,
            'due_date_is_manual' => $this->dueDateIsManual,
            'is_pkp' => $this->isPkpEnabled(),
            'cart_count' => (int) $cart->count(),
            'cart_total_sub_total' => (float) $cartItems->sum(fn ($item) => (float) ($item->options['sub_total'] ?? 0)),
            'transaction_level' => DB::transactionLevel(),
            'has_note' => filled($this->note),
            'note_length' => is_string($this->note) ? strlen($this->note) : 0,
            'has_tax_ref_no' => filled($this->tax_ref_no),
            'has_supplier_purchase_number' => filled($this->supplier_purchase_number),
            'tag_count' => count($this->tags),
        ], $extra);
    }

    private function flattenValidationErrors(ValidationException $e): array
    {
        $flattened = [];

        foreach ($e->errors() as $field => $messages) {
            $flattened[$field] = implode(' | ', array_map(static fn ($message) => (string) $message, (array) $messages));
        }

        return $flattened;
    }

    private function isSuspiciousHiddenIdArg(?string $value): bool
    {
        if ($value === null) {
            return false;
        }

        $trimmed = trim($value);

        return $trimmed !== '' && ! preg_match('/^\d+$/', $trimmed);
    }

    private function ensureCartTaxesForPkp($cartItems, bool $isPkp): void
    {
        if (! $isPkp) {
            return;
        }

        foreach ($cartItems as $item) {
            $taxId = $item->options['product_tax'] ?? null;
            if (empty($taxId)) {
                throw ValidationException::withMessages([
                    'cart' => "Produk '{$item->name}' wajib memilih pajak karena bisnis PKP.",
                ]);
            }

            $tax = Tax::query()->find($taxId);

            if (!$tax) {
                throw ValidationException::withMessages([
                    'cart' => "Pajak untuk produk '{$item->name}' tidak valid.",
                ]);
            }
        }
    }

    private function isCustomPaymentTerm(?int $termId): bool
    {
        $customTermId = PaymentTerm::customTermId();

        return $customTermId !== null && $termId !== null && $termId === $customTermId;
    }

    private function normalizePaymentTermId(mixed $value): ?int
    {
        if (is_array($value)) {
            $value = $value['paymentTermId'] ?? $value['payment_term_id'] ?? $value[0] ?? null;
        }

        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }

    private function normalizeSupplierId(mixed $value): ?int
    {
        if (is_array($value)) {
            $value = $value['supplier_id'] ?? $value['supplierId'] ?? $value['id'] ?? $value[0] ?? null;
        }

        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }

    private function applyPaymentTermSelection(?int $paymentTermId, bool $syncDropdown = false): void
    {
        $this->payment_term = $paymentTermId ?: null;

        if (! $this->suppressAutoDueDate) {
            if ($this->isCustomPaymentTerm($this->payment_term)) {
                $this->dueDateIsManual = true;
            } else {
                $this->dueDateIsManual = false;
                $this->updateDueDateFromPaymentTerm();
            }
        }

        if ($syncDropdown) {
            $this->dispatch('setPaymentTerm', $this->payment_term)
                ->to(PaymentTermSearchDropdown::class);
        }
    }

    public function updatedPaymentTerm($value): void
    {
        $paymentTermId = $this->normalizePaymentTermId($value);

        if ($this->suppressAutoDueDate) {
            $this->payment_term = $paymentTermId;
            return;
        }

        $this->applyPaymentTermSelection($paymentTermId);
    }

    public function handlePaymentTermChanged($paymentTermId = null): void
    {
        $normalizedTermId = $this->normalizePaymentTermId($paymentTermId);

        if ($this->suppressAutoDueDate) {
            $this->payment_term = $normalizedTermId;
            return;
        }

        $this->applyPaymentTermSelection($normalizedTermId);
    }

    private function updateDueDateFromPaymentTerm(): void
    {
        $previousDueDate = $this->due_date;
        $nextDueDate = $this->date;

        $termId = $this->payment_term ? (int) $this->payment_term : null;
        if (! $termId || ! $this->date) {
            $this->due_date = $nextDueDate;
            if ($previousDueDate !== $this->due_date) {
                $this->bumpDueDateRenderVersion();
            }
            return;
        }

        $term = PaymentTerm::find($termId);
        if (! $term) {
            $this->due_date = $nextDueDate;
            if ($previousDueDate !== $this->due_date) {
                $this->bumpDueDateRenderVersion();
            }
            return;
        }

        $nextDueDate = Carbon::parse($this->date)
            ->addDays($term->longevity)
            ->format('Y-m-d');

        $this->due_date = $nextDueDate;
        if ($previousDueDate !== $this->due_date) {
            $this->bumpDueDateRenderVersion();
        }
    }

    public function updatedDate($value): void
    {
        if ($this->dueDateIsManual) {
            return;
        }

        $this->updateDueDateFromPaymentTerm();
    }

    public function updatedSupplierId($value): void
    {
        $this->handleSupplierSelected($value);
    }

    public function handleSupplierSelected($supplier_id): void
    {
        $supplierId = $supplier_id ?: null;
        $this->supplier_id = $supplierId;

        $paymentTermId = $this->resolveDefaultPaymentTermId();
        if ($supplierId) {
            $supplier = Supplier::find($supplierId);
            if ($supplier?->payment_term_id) {
                $paymentTermId = (int) $supplier->payment_term_id;
            }
        }

        $this->applyPaymentTermSelection($paymentTermId, true);
    }

    public function updatedDueDate($value): void
    {
        $this->dueDateIsManual = true;

        $customTermId = PaymentTerm::customTermId();
        if ($customTermId && (int) $this->payment_term !== $customTermId) {
            $this->suppressAutoDueDate = true;
            try {
                $this->payment_term = $customTermId;
                $this->dispatch('setPaymentTerm', $customTermId)
                    ->to(PaymentTermSearchDropdown::class);
            } finally {
                $this->suppressAutoDueDate = false;
            }
        }
    }

    public function restoreCart(): void
    {
        Cart::instance('purchase')->destroy();
        session()->put(ProductCart::revisionSessionKey('purchase'), 1);
        $cart = Cart::instance('purchase');
        $isPkp = $this->isPkpEnabled();

        foreach ($this->purchase->purchaseDetails as $detail) {
            // Edit-load hydration: stored monetary values are authoritative. Never
            // recompute totals or strip historical tax on read; untouched rows must
            // preserve their exact persisted monetary values through save.
            $storedTax = round((float) ($detail->product_tax_amount ?? 0), 2);
            $storedTotal = round((float) $detail->sub_total, 2);
            $storedDpp = round($storedTotal - $storedTax, 2);
            $productTax = $detail->tax_id;

            $discountType = strtolower((string) ($detail->product_discount_type ?? 'fixed'));
            $discountInput = $detail->resolveEnteredDiscountInput();
            $enteredCurrencyDiscount = $detail->resolveEnteredCurrencyDiscount();

            $cartOptions = [
                // Immutable cart-line identity independent of Gloudemans' options hash.
                ProductCart::CART_LINE_ID_OPTION => (string) \Illuminate\Support\Str::uuid(),
                // Stable identity of the persisted row. Product ID cannot serve
                // this purpose: a document may hold several lines per product.
                PurchaseMonetaryEditService::DETAIL_ID_OPTION => $detail->id,
                'product_id' => $detail->product_id,
                'product_discount' => $enteredCurrencyDiscount,
                'product_discount_input' => round($discountInput, 2),
                'product_discount_type' => $discountType,
                'code' => $detail->product_code,
                'stock' => $detail->product->product_quantity ?? 0,
                'product_tax' => $productTax,
                'unit_price' => $detail->effective_entered_unit_price,
                'canonical_unit_price' => $detail->unit_price,
                'sub_total_before_tax' => $storedDpp,
                'product_tax_amount' => $storedTax,
                'pricing_source' => $detail->pricing_source ?? 'manual',
                'sub_total' => $storedTotal,
                'purchase_unit_id' => $detail->purchase_unit_id,
                'product_unit_conversion_id' => $detail->product_unit_conversion_id,
                'entered_quantity' => $detail->effective_entered_quantity,
                'entered_unit_price' => $detail->effective_entered_unit_price,
                'entered_product_discount_amount' => round($discountInput, 2),
                'conversion_factor' => $detail->effective_conversion_factor,
                'unit_name' => $detail->effective_unit_name,
                'base_unit_name' => $detail->effective_base_unit_name,
                // Loading is not a pricing event. The stored total stays
                // authoritative until an eligible cart interaction sets this true.
                \App\Support\RowTotalRoundingCalculator::RECALC_FLAG => false,
            ];

            $cartItemPrice = $detail->effective_entered_unit_price;

            $cartItem = $cart->add([
                'id' => $detail->product_id,
                'name' => $detail->product_name,
                'qty' => $detail->effective_entered_quantity,
                'price' => $cartItemPrice,
                'weight' => 1,
                'options' => $cartOptions,
            ]);
        }
    }

    public function handleShippingUpdated($shipping)
    {
        $this->shipping = $shipping;
    }

    public function handleGlobalDiscountUpdated($discount)
    {
        $this->global_discount = $discount;
    }

    public function handleGlobalDiscountTypeUpdated($type): void
    {
        $this->global_discount_type = $type;
    }

    public function handleTaxIncludedUpdated(bool $included)
    {
        $this->is_tax_included = $included;
    }

    public function handleSupplierCreated(array $supplier): void
    {
        // Supplier was just created, the dropdown will auto-select it
        // We need to set the payment term from the newly created supplier
        $this->supplier_id = $supplier['id'] ?? null;
        $paymentTermId = isset($supplier['payment_term_id']) && $supplier['payment_term_id']
            ? (int) $supplier['payment_term_id']
            : $this->resolveDefaultPaymentTermId();

        $this->applyPaymentTermSelection($paymentTermId, true);
    }

    /**
     * @throws Throwable
     */
    public function submit(?string $supplierId = null, ?string $paymentTermId = null, ?int $expectedCartRevision = null)
    {
        if ($expectedCartRevision !== null) {
            $currentRevision = (int) session(ProductCart::revisionSessionKey('purchase'), 0);
            if ($currentRevision <= 0 || $expectedCartRevision !== $currentRevision) {
                $this->purchaseSubmitWarning('purchase.submit.cart_revision_mismatch', [
                    'expected_cart_revision' => $expectedCartRevision,
                    'current_cart_revision' => $currentRevision,
                ]);
                $this->dispatch('notify', ['type' => 'error', 'message' => 'Keranjang berubah saat menyimpan. Silakan periksa nilai terbaru dan klik Simpan lagi.']);
                throw ValidationException::withMessages([
                    'cart' => 'Keranjang berubah saat menyimpan. Silakan periksa nilai terbaru dan klik Simpan lagi.',
                ]);
            }
        }
        $rawSupplierArg = $supplierId;
        $rawPaymentTermArg = $paymentTermId;
        $parsedSupplierArg = $this->normalizeSupplierId($supplierId);
        $parsedPaymentTermArg = $this->normalizePaymentTermId($paymentTermId);

        $this->purchaseSubmitDebug('purchase.submit.start', [
            'hidden_supplier_arg' => $rawSupplierArg,
            'hidden_payment_term_arg' => $rawPaymentTermArg,
            'supplier_id_state_before_submit' => $this->supplier_id,
            'payment_term_state_before_submit' => $this->payment_term,
            'purchase_status' => $this->purchase?->status,
            'payment_status' => $this->purchase?->payment_status,
        ]);

        $this->purchaseSubmitDebug('purchase.submit.hidden_payload_parsed', [
            'hidden_supplier_arg' => $rawSupplierArg,
            'hidden_payment_term_arg' => $rawPaymentTermArg,
            'parsed_supplier_arg' => $parsedSupplierArg,
            'parsed_payment_term_arg' => $parsedPaymentTermArg,
            'supplier_arg_changed_by_parse' => ($rawSupplierArg !== null && $rawSupplierArg !== '') && ((string) $parsedSupplierArg !== $rawSupplierArg),
            'payment_term_arg_changed_by_parse' => ($rawPaymentTermArg !== null && $rawPaymentTermArg !== '') && ((string) $parsedPaymentTermArg !== $rawPaymentTermArg),
        ]);

        // Resolve authority from the persisted record before any submitted
        // header value is applied, so a monetary-only save never even stages a
        // supplier or payment-term change.
        $resolvedEditMode = $this->purchase->resolveEditMode();
        if ($resolvedEditMode === Purchase::EDIT_MODE_NONE) {
            abort(403, 'Anda tidak memiliki akses untuk memperbarui pembelian ini pada status saat ini.');
        }
        if ($resolvedEditMode === Purchase::EDIT_MODE_MONETARY_ONLY) {
            return $this->submitMonetaryOnly();
        }

        if ($this->isSuspiciousHiddenIdArg($rawSupplierArg) || $this->isSuspiciousHiddenIdArg($rawPaymentTermArg)) {
            $this->purchaseSubmitWarning('purchase.submit.hidden_payload_invalid', [
                'hidden_supplier_arg' => $rawSupplierArg,
                'hidden_payment_term_arg' => $rawPaymentTermArg,
            ]);
        }

        // Use passed values from hidden inputs if available (bypasses broken wire:model binding)
        if ($supplierId !== null && $supplierId !== '') {
            $this->supplier_id = (int) $supplierId;
        }
        if ($paymentTermId !== null && $paymentTermId !== '') {
            $this->payment_term = (int) $paymentTermId;
        }

        // Fallback: Re-sync payment_term from supplier if still not set
        if ($this->supplier_id && !$this->payment_term) {
            $supplier = Supplier::find($this->supplier_id);
            $paymentTermId = $supplier?->payment_term_id
                ? (int) $supplier->payment_term_id
                : $this->resolveDefaultPaymentTermId();
            $this->applyPaymentTermSelection($paymentTermId);

            $this->purchaseSubmitDebug('purchase.submit.payment_term_fallback_applied', [
                'supplier_id' => $this->supplier_id,
                'resolved_payment_term_id' => $paymentTermId,
            ]);
        }

        $failureStage = 'before_validation';
        $purchase = null;
        $transactionStarted = false;

        try {
            $purchase = $this->purchase;

            $this->purchaseSubmitDebug('purchase.submit.before_validation', [
                'hidden_supplier_arg' => $rawSupplierArg,
                'hidden_payment_term_arg' => $rawPaymentTermArg,
            ]);

            $failureStage = 'authorization_check';
            // Resolve effective document business with authorization
            $resolvedBusiness = app(EffectiveDocumentBusinessResolver::class)
                ->resolve($this->selectedSettingId);
            $businessChanged = $resolvedBusiness['setting_id'] !== $this->purchase->setting_id;

            // Prevent business change if document is not in draft status
            if ($businessChanged && $this->purchase->status !== Purchase::STATUS_DRAFTED) {
                throw ValidationException::withMessages([
                    'setting_id' => 'Bisnis hanya dapat diubah untuk dokumen yang masih dalam status draft.',
                ]);
            }

            $failureStage = 'validation';
            $this->validate([
                'supplier_id' => 'required|exists:suppliers,id',
                'supplier_purchase_number' => [
                    'nullable',
                    'string',
                    'max:255',
                    Rule::unique('purchases', 'supplier_purchase_number')
                        ->ignore($this->purchaseId)
                        ->where('setting_id', $resolvedBusiness['setting_id'])
                        ->whereNull('archived_at'),
                ],
                'tax_ref_no' => 'nullable|string|max:255|unique:purchases,tax_ref_no,' . $this->purchaseId . ',id,setting_id,' . $resolvedBusiness['setting_id'],
                'date' => 'required|date',
                'due_date' => 'required|date|after_or_equal:date',
                'payment_term' => 'required|exists:payment_terms,id',
                'note' => 'nullable|string|max:1000',
            ], [
                'supplier_id.required' => 'Pilih pemasok terlebih dahulu.',
                'supplier_id.exists' => 'Pemasok yang dipilih tidak valid.',
                'supplier_purchase_number.unique' => 'Nomor pembelian pemasok sudah digunakan.',
                'tax_ref_no.unique' => 'Nomor Faktur Pajak sudah digunakan.',
                'date.required' => 'Tanggal pembelian wajib diisi.',
                'date.date' => 'Format tanggal tidak valid.',
                'due_date.required' => 'Tanggal jatuh tempo wajib diisi.',
                'due_date.date' => 'Format tanggal tidak valid.',
                'due_date.after_or_equal' => 'Tanggal jatuh tempo harus lebih besar dari atau sama dengan tanggal pembelian.',
                'payment_term.required' => 'Pilih jatuh tempo terlebih dahulu.',
                'payment_term.exists' => 'Jatuh tempo yang dipilih tidak valid.',
            ]);

            $failureStage = 'cart_check';
            $cart = Cart::instance('purchase');

            if ($cart->count() === 0) {
                $this->purchaseSubmitWarning('purchase.submit.aborted_empty_cart');
                $this->dispatch('notify', ['type' => 'error', 'message' => 'Produk harus dipilih']);
                return;
            }

            $failureStage = 'ensure_cart_taxes_for_pkp';
            $cartItems = $cart->content();
            // PKP status and tax-inclusive pricing are independent: the former decides
            // whether rows carry tax at all, the latter only how a price is expressed.
            $resolvedIsPkp = (bool) $resolvedBusiness['is_pkp'];
            $this->ensureCartTaxesForPkp($cartItems, $resolvedIsPkp);

            $failureStage = 'db_transaction';
            $sequenceAllocator = app(\App\Services\Sequence\DocumentSequenceAllocator::class);
            $sequenceNamespace = $businessChanged
                ? $sequenceAllocator->buildNamespace(
                    \App\Services\Sequence\DocumentType::PURCHASE,
                    (int) $resolvedBusiness['setting_id'],
                    Carbon::parse($this->date)
                )
                : null;

            $operation = function () use (
                $businessChanged,
                $resolvedBusiness,
                $cartItems,
                &$failureStage,
                &$detailCount,
                &$detailQuantityTotal,
                &$detailTaxTotal
            ): Purchase {
                $purchase = $this->purchase; // already loaded in mount()

            $failureStage = 'calculating_totals';
            $globalDiscount = is_numeric($this->global_discount) ? (float) $this->global_discount : 0;
            $resolvedTaxIncluded = $this->isPkp ? (bool) $this->is_tax_included : false;
            $discount_amount = $this->global_discount_type === 'fixed' ? $globalDiscount : 0;
            $discount_percentage = $this->global_discount_type === 'percentage' ? $globalDiscount : 0;
            $normalizedPurchase = app(PurchaseNormalizer::class)->normalize([
                'discount_percentage' => $discount_percentage,
                'discount_amount' => $discount_amount,
                'shipping_amount' => $this->shipping,
                'paid_amount' => $purchase->paid_amount,
                'tax_id' => $purchase->tax_id,
                'tax_percentage' => $purchase->tax_percentage,
                'is_tax_included' => $resolvedTaxIncluded,
            ], $cartItems, (bool) $resolvedBusiness['is_pkp'], (int) $resolvedBusiness['setting_id'], $this->purchase);
            $header = $normalizedPurchase['header'];

            $supplierPurchaseNumber = $this->supplier_purchase_number ?: null;
            $taxRefNo = $this->isPkp ? ($this->tax_ref_no ?: null) : null;

            $failureStage = 'purchase_update';
            $updateData = [
                'date' => $this->date,
                'due_date' => $this->due_date,
                'discount_percentage' => $header['discount_percentage'],
                'discount_amount' => $header['discount_amount'],
                'shipping_amount' => $header['shipping_amount'],
                'tax_id' => $header['tax_id'],
                'tax_percentage' => $header['tax_percentage'],
                'tax_amount' => $header['tax_amount'],
                'total_amount' => $header['total_amount'],
                'due_amount' => $header['due_amount'],
                'is_tax_included' => $resolvedTaxIncluded,
                'supplier_id' => $this->supplier_id,
                'supplier_purchase_number' => $supplierPurchaseNumber,
                'tax_ref_no' => $taxRefNo,
                'note' => $this->note,
                'payment_term_id' => $this->payment_term,
            ];

            // If business changed, use atomic service to move and regenerate reference
            if ($businessChanged) {
                // Perform atomic move before other updates (move will update setting_id and reference)
                DocumentReferenceService::movePurchaseToSetting(
                    $purchase,
                    $resolvedBusiness['setting_id'],
                    Carbon::parse($this->date)
                );
                $this->reference = $purchase->reference;
                // Remove setting_id and reference from updateData since move already handled them
                unset($updateData['setting_id'], $updateData['reference']);
            }

            $purchase->update($updateData);

            $this->purchaseSubmitInfo('purchase.submit.purchase_updated', [
                'purchase_id' => $purchase->id,
                'supplier_id' => $purchase->supplier_id,
                'payment_term_id' => $purchase->payment_term_id,
                'status' => $purchase->status,
                'total_amount' => (float) $purchase->total_amount,
                'tax_amount' => (float) $purchase->tax_amount,
            ]);

            $failureStage = 'tags_sync';
            $this->purchase->syncTags($this->tags);
            $this->purchaseSubmitDebug('purchase.submit.tags_synced', [
                'purchase_id' => $purchase->id,
                'tag_count' => count($this->tags),
            ]);

            // Remove old details
            $failureStage = 'details_delete';
            $deletedDetailCount = (int) $purchase->purchaseDetails()->delete();
            $this->purchaseSubmitDebug('purchase.submit.details_deleted', [
                'purchase_id' => $purchase->id,
                'deleted_detail_count' => $deletedDetailCount,
            ]);

            // Re-add from cart
            $failureStage = 'details_recreate';
            $detailCount = 0;
            $detailQuantityTotal = 0;
            $detailTaxTotal = 0.0;
            foreach ($normalizedPurchase['details'] as $item) {
                $purchase->purchaseDetails()->create([
                    'product_id' => $item['product_id'],
                    'product_name' => $item['product_name'],
                    'product_code' => $item['product_code'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'price' => $item['price'],
                    'product_discount_type' => $item['product_discount_type'],
                    'product_discount_amount' => $item['product_discount_amount'],
                    'sub_total' => $item['sub_total'],
                    'product_tax_amount' => $item['product_tax_amount'],
                    'tax_id' => $item['tax_id'],
                    'pricing_source' => $item['pricing_source'] ?? 'manual',
                    'purchase_unit_id' => $item['purchase_unit_id'] ?? null,
                    'product_unit_conversion_id' => $item['product_unit_conversion_id'] ?? null,
                    'entered_quantity' => $item['entered_quantity'] ?? null,
                    'entered_unit_price' => $item['entered_unit_price'] ?? null,
                    'entered_product_discount_amount' => $item['entered_product_discount_amount'] ?? null,
                    'conversion_factor' => $item['conversion_factor'] ?? null,
                    'unit_name' => $item['unit_name'] ?? null,
                    'base_unit_name' => $item['base_unit_name'] ?? null,
                ]);

                $detailCount++;
                $detailQuantityTotal += (int) $item['quantity'];
                $detailTaxTotal += (float) $item['product_tax_amount'];
            }

                $this->purchaseSubmitDebug('purchase.submit.details_recreated', [
                    'purchase_id' => $purchase->id,
                    'detail_count' => $detailCount,
                    'detail_quantity_total' => $detailQuantityTotal,
                    'detail_tax_total' => $detailTaxTotal,
                ]);

                return $purchase;
            };

            $purchase = $sequenceNamespace !== null
                ? $sequenceAllocator->executeWholeOperationWithConflictRetry(
                    $operation,
                    static fn (): array => [$sequenceNamespace],
                    3
                )
                : DB::transaction($operation, 3);

            $this->purchaseSubmitInfo('purchase.submit.committed', [
                'purchase_id' => $purchase->id,
            ]);
            Cart::instance('purchase')->destroy();

            $successMessage = 'Pembelian berhasil diperbarui.';
            if ((int) $this->purchase->setting_id !== (int) session('setting_id')) {
                $targetBusiness = Setting::find($this->purchase->setting_id);
                if ($targetBusiness) {
                    $successMessage = "Pembelian untuk {$targetBusiness->company_name} dengan referensi {$this->purchase->reference} berhasil diperbarui.";
                }
            }
            session()->flash('success', $successMessage);
            // Fresh read: cross-business reassignment may have changed setting_id during the save
            return redirect()->to(\Modules\Purchase\Support\PurchaseSaveRedirect::url($this->purchase->fresh()));

        } catch (ValidationException $e) {
            if ($transactionStarted && DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            $this->purchaseSubmitWarning('purchase.submit.validation_failed', [
                'failure_stage' => $failureStage,
                'hidden_supplier_arg' => $rawSupplierArg,
                'hidden_payment_term_arg' => $rawPaymentTermArg,
                'validation_errors' => $this->flattenValidationErrors($e),
            ]);
            throw $e;
        } catch (\Exception $e) {
            if ($transactionStarted && DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            Log::error('purchase.submit.exception', $this->purchaseSubmitBaseContext([
                'failure_stage' => $failureStage,
                'hidden_supplier_arg' => $rawSupplierArg,
                'hidden_payment_term_arg' => $rawPaymentTermArg,
                'purchase_id' => $purchase?->id ?? $this->purchaseId,
                'exception_class' => $e::class,
                'message' => $e->getMessage(),
                'exception' => $e,
            ]));

            session()->flash('error', 'Gagal memperbarui pembelian. Silakan coba lagi.');
            return;
        }
    }

    /**
     * Post-receipt save. Delegates to the single protected persistence path so
     * this never reaches the delete-and-recreate detail branch in submit().
     */
    private function submitMonetaryOnly()
    {
        $this->purchaseSubmitDebug('purchase.submit.monetary_only.start');

        $cart = Cart::instance('purchase');

        if ($cart->count() === 0) {
            $this->purchaseSubmitWarning('purchase.submit.monetary_only.aborted_empty_cart');
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Produk tidak boleh kosong']);
            return;
        }

        $cartItems = $cart->content();
        $this->ensureCartTaxesForPkp($cartItems, $this->isPkpEnabled());

        try {
            // Only monetary header inputs are passed. PKP status and the
            // tax-inclusive flag are derived server-side from the locked
            // document's own business, never from this component's state.
            app(PurchaseMonetaryEditService::class)->apply($this->purchase, $cartItems, [
                'global_discount' => $this->global_discount,
                'global_discount_type' => $this->global_discount_type,
                'shipping' => $this->shipping,
            ], isGlobal: $this->isGlobal);
        } catch (MonetaryEditException $e) {
            $this->purchaseSubmitWarning('purchase.submit.monetary_only.rejected', [
                'purchase_id' => $this->purchaseId,
                'message' => $e->getMessage(),
            ]);
            $this->dispatch('notify', ['type' => 'error', 'message' => $e->getMessage()]);
            throw ValidationException::withMessages([$e->field() => $e->getMessage()]);
        } catch (\Exception $e) {
            Log::error('purchase.submit.monetary_only.exception', [
                'purchase_id' => $this->purchaseId,
                'exception_class' => $e::class,
                'message' => $e->getMessage(),
            ]);
            session()->flash('error', 'Gagal memperbarui pembelian moneter.');
            return;
        }

        $this->purchase->refresh();
        Cart::instance('purchase')->destroy();

        session()->flash('success', 'Pembaruan moneter pembelian berhasil.');
        if ($this->isGlobal) {
            $stillEligible = Purchase::globalPaymentEligible()
                ->whereNull('archived_at')
                ->find($this->purchase->id);

            if ($stillEligible) {
                return redirect()->route('purchases.global-payments.show', $this->purchase->id);
            }

            return redirect()->route('purchases.global-payments.index');
        }

        return redirect()->to(\Modules\Purchase\Support\PurchaseSaveRedirect::url($this->purchase));
    }

    public function render(): Factory|Application|View|\Illuminate\View\View|\Illuminate\Contracts\Foundation\Application
    {
        return view('livewire.purchase.edit-form', [
            'supplierIdForView' => $this->supplier_id === null ? '' : (string) $this->supplier_id,
            'paymentTermForView' => $this->payment_term === null ? '' : (string) $this->payment_term,
            'dueDateForView' => $this->due_date ?? '',
            'isPkp' => $this->isPkp,
        ]);
    }
}
