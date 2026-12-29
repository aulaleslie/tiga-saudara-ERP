<div class="card-body">
    @php
        $supplierMirrorValue = $supplierIdForView ?? '';
        $paymentTermMirrorValue = $paymentTermForView ?? '';
        $dueDateInputValue = $dueDateForView ?? '';
        $dueDateFieldKey = 'purchase-edit-due-date-field-' . $dueDateRenderVersion . '-' . ($dueDateInputValue !== '' ? $dueDateInputValue : 'empty');
        // Post-receipt: only monetary inputs stay live. These locks are a
        // convenience for the user; the server re-derives and enforces the mode.
        $monetaryOnly = $editMode === \Modules\Purchase\Entities\Purchase::EDIT_MODE_MONETARY_ONLY;
    @endphp

    @if($monetaryOnly)
        <div class="alert alert-warning d-flex align-items-center" role="alert">
            <i class="bi bi-lock-fill mr-2"></i>
            <div>
                <strong>Mode Edit Moneter.</strong>
                Barang sudah diterima, sehingga hanya harga, diskon, pajak, dan biaya kirim yang dapat diubah.
                Kuantitas, produk, pemasok, tanggal, dan pembayaran terkunci.
            </div>
        </div>
    @endif

    <div>
        <input type="hidden" id="purchase_supplier_id" wire:model.live="supplier_id" value="{{ $supplierMirrorValue }}">
        <input type="hidden" id="purchase_payment_term" wire:model.live="payment_term" value="{{ $paymentTermMirrorValue }}">
        <div class="form-row">
            <!-- Business Selector (if user has override permission and document is draft) -->
            @php
                try {
                    $hasOverridePermission = auth()->user()->hasRole('Super Admin')
                        || auth()->user()->hasPermissionTo('documents.business.override');
                } catch (\Exception $e) {
                    $hasOverridePermission = false;
                }
            @endphp
            @if($hasOverridePermission && $purchase->status === \Modules\Purchase\Entities\Purchase::STATUS_DRAFTED)
            <div class="col-lg-6 mb-3">
                <livewire:business-selector
                    :selectedSettingId="$selectedSettingId"
                    :isRequired="true"
                    selectId="purchase-edit-business-selector"
                    wire:key="purchase-edit-business-selector"
                />
            </div>
            @endif

            <!-- Referensi -->
            <div class="col-lg-6 mb-3">
                <label for="reference">Referensi <span class="text-danger">*</span></label>
                <input type="text" class="form-control" id="reference" readonly wire:model="reference">
            </div>

            <div class="col-lg-6 mb-3">
                <label for="supplier_search">Pemasok <span class="text-danger">*</span></label>
                @if(! $monetaryOnly)
                <livewire:modules.people.supplier-search-dropdown
                    name="supplier_id"
                    placeholder="Pilih pemasok..."
                    :allow-create="true"
                    :selected="$supplier_id"
                    wire:model.live="supplier_id"
                    :error="$errors->first('supplier_id')"
                    wire:key="edit-purchase-supplier-dropdown"
                />
                @else
                <input type="text" class="form-control" readonly value="{{ $purchase->supplier->customer_name ?? $purchase->supplier->contact_name ?? $purchase->supplier->supplier_name ?? 'Pemasok' }}">
                @endif
            </div>

            <div class="col-lg-6 mb-3">
                <label for="supplier_purchase_number">Nomor Pembelian Supplier</label>
                <input type="text" class="form-control" id="supplier_purchase_number" wire:model="supplier_purchase_number" placeholder="Opsional" @disabled($monetaryOnly)>
                @error('supplier_purchase_number')
                <div class="text-danger">{{ $message }}</div> @enderror
            </div>

            @if($isPkp)
            <div class="col-lg-6 mb-3">
                <label for="tax_ref_no">Nomor Faktur Pajak</label>
                <input type="text" class="form-control" id="tax_ref_no" wire:model="tax_ref_no" placeholder="Opsional" @disabled($monetaryOnly)>
                @error('tax_ref_no')
                <div class="text-danger">{{ $message }}</div> @enderror
            </div>
            @endif

            <!-- Tanggal -->
            <div class="col-lg-6 mb-3">
                <label for="date">Tanggal <span class="text-danger">*</span></label>
                <input type="date" class="form-control" id="date" wire:model.live="date" @disabled($monetaryOnly)>
                @error('date')
                <div class="text-danger">{{ $message }}</div> @enderror
            </div>

            <!-- Jatuh Tempo -->
            <div class="col-lg-6 mb-3">
                <label for="due_date">Tanggal Jatuh Tempo <span class="text-danger">*</span></label>
                <input type="date" class="form-control" id="due_date" wire:model.live="due_date" wire:key="{{ $dueDateFieldKey }}" value="{{ $dueDateInputValue }}" @disabled($monetaryOnly)>
                @error('due_date')
                <div class="text-danger">{{ $message }}</div> @enderror
            </div>

            <!-- Payment Term -->
            <div class="col-lg-6 mb-3">
                <label for="payment_term_search">Term Pembayaran <span class="text-danger">*</span></label>
                @if(! $monetaryOnly)
                <livewire:modules.purchase.payment-term-search-dropdown
                    name="payment_term"
                    placeholder="Pilih term pembayaran..."
                    :allow-create="true"
                    :selected="$payment_term"
                    wire:model.live="payment_term"
                    :error="$errors->first('payment_term')"
                    wire:key="edit-purchase-payment-term-dropdown"
                />
                @else
                <input type="text" class="form-control" readonly value="{{ $purchase->paymentTerm->name ?? 'Term' }}">
                @endif
            </div>

            <div class="col-lg-6 mb-3">
                <label for="tags">Tag Pembelian</label>
                @if(! $monetaryOnly)
                <livewire:utils.tag-selector :initial-tags="$tags ?? []" wire:key="edit-purchase-tag-selector" />
                @else
                <input type="text" class="form-control" readonly value="{{ implode(', ', $tags ?? []) }}">
                @endif
            </div>
        </div>

        <!-- Product Cart -->
        <div class="my-3">
            <livewire:purchase.product-cart :cartInstance="'purchase'" :data="$purchase" :selectedSettingId="$selectedSettingId" wire:key="edit-purchase-product-cart-{{ $selectedSettingId }}" />
        </div>

        <!-- Catatan -->
        <div class="form-group">
            <label for="note">Catatan</label>
            <textarea class="form-control" rows="4" wire:model="note" @disabled($monetaryOnly)></textarea>
            @error('note')
            <div class="text-danger">{{ $message }}</div> @enderror
        </div>

        <!-- Submit -->
        @error('cart')
            <div class="alert alert-danger mt-2">{{ $message }}</div>
        @enderror
        <div class="mt-3">
            <button type="button" class="btn btn-primary"
                wire:loading.attr="disabled"
                x-data="{ saving: false }"
                :disabled="saving"
                @click="
                    if (saving) return;
                    saving = true;
                    const supplierId = document.getElementById('purchase_supplier_id')?.value || null;
                    const paymentTerm = document.getElementById('purchase_payment_term')?.value || null;
                    const runSave = window.purchaseCartCommitCoordinator
                        ? window.purchaseCartCommitCoordinator.saveFormWithCartCommit((revision) => $wire.submit(supplierId, paymentTerm, revision))
                        : $wire.submit(supplierId, paymentTerm);
                    Promise.resolve(runSave).finally(() => { saving = false; });
                ">
                <span wire:loading wire:target="submit" class="spinner-border spinner-border-sm mr-2" role="status" aria-hidden="true"></span>
                <span wire:loading wire:target="submit">Memproses…</span>
                <span wire:loading.remove wire:target="submit">
                    Perbarui Pembelian <i class="bi bi-check ml-1"></i>
                </span>
            </button>
            <a href="{{ route('purchases.index') }}" class="btn btn-secondary">Kembali</a>
        </div>
    </div>
</div>
