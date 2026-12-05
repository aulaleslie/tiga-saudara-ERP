<?php

namespace App\Livewire\Purchase;

use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Modules\Purchase\Entities\Purchase;

class SupplierPurchaseNumberEditor extends Component
{
    #[Locked]
    public int $purchaseId;

    public ?string $supplierPurchaseNumber = null;
    public bool $editing = false;
    public bool $canEdit = false;

    #[Locked]
    public bool $globalMode = false;

    public function mount(int $purchaseId, bool $globalMode = false): void
    {
        $this->globalMode = $globalMode;

        if ($this->globalMode) {
            $purchase = $this->findPurchaseForGlobalMode($purchaseId);
        } else {
            $purchase = Purchase::withArchived()->findOrFail($purchaseId);
            $this->ensurePurchaseBelongsToCurrentSetting($purchase);
        }

        $this->purchaseId = $purchaseId;
        $this->supplierPurchaseNumber = $purchase->supplier_purchase_number;
        $this->canEdit = $this->authorizeCanEdit($purchase);
    }

    public function startEditing(): void
    {
        $this->authorizeEdit();
        $this->editing = true;
    }

    public function cancelEdit(): void
    {
        $this->authorizeEdit();
        $purchase = $this->findPurchase();
        $this->supplierPurchaseNumber = $purchase->supplier_purchase_number;
        $this->editing = false;
    }

    public function save(): void
    {
        $this->authorizeEdit();
        $purchase = $this->findPurchase();

        $data = $this->validate([
            'supplierPurchaseNumber' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('purchases', 'supplier_purchase_number')
                    ->ignore($this->purchaseId)
                    ->where('setting_id', $purchase->setting_id)
                    ->whereNull('archived_at'),
            ],
        ]);

        $value = $data['supplierPurchaseNumber'];
        $normalizedValue = $value === '' ? null : $value;

        $purchase->update([
            'supplier_purchase_number' => $normalizedValue,
        ]);

        $this->supplierPurchaseNumber = $purchase->supplier_purchase_number;
        $this->editing = false;

        $this->dispatch('notify', ['type' => 'success', 'message' => 'Nomor pembelian pemasok diperbarui.']);
    }

    public function render()
    {
        return view('livewire.purchase.supplier-purchase-number-editor');
    }

    private function authorizeCanEdit(Purchase $purchase): bool
    {
        if ($purchase->isArchived()) {
            return false;
        }

        if ($this->globalMode) {
            $user = auth()->user();
            if (! $user) {
                return false;
            }
            $isPaymentEligible = Purchase::globalPaymentEligible()->whereNull('archived_at')->whereKey($purchase->id)->exists();

            return app(\App\Support\Documents\DocumentBusinessAuthority::class)
                ->canEditPurchaseInlineMetadata($user, $purchase, $isPaymentEligible);
        }

        return Gate::allows('purchases.update');
    }

    private function authorizeEdit(): void
    {
        if ($this->globalMode) {
            $purchase = $this->findPurchaseForGlobalMode($this->purchaseId);
            abort_unless($this->authorizeCanEdit($purchase), 403);
        } else {
            abort_if(Gate::denies('purchases.update'), 403);
            $purchase = Purchase::withArchived()->findOrFail($this->purchaseId);
            $this->ensurePurchaseBelongsToCurrentSetting($purchase);
            abort_if($purchase->isArchived(), 403);
        }
    }

    private function findPurchase(): Purchase
    {
        if ($this->globalMode) {
            return $this->findPurchaseForGlobalMode($this->purchaseId);
        }

        $purchase = Purchase::withArchived()->findOrFail($this->purchaseId);
        $this->ensurePurchaseBelongsToCurrentSetting($purchase);

        return $purchase;
    }

    private function findPurchaseForGlobalMode(int $purchaseId): Purchase
    {
        $user = auth()->user();
        $purchase = Purchase::withArchived()->findOrFail($purchaseId);

        if ($user && app(\App\Support\Documents\DocumentBusinessAuthority::class)->canViewPurchaseGeneralGlobal($user, $purchase)) {
            return $purchase;
        }

        abort_if(Gate::denies('purchasePayments.global.access'), 403);

        return Purchase::globalPaymentEligible()
            ->whereNull('archived_at')
            ->findOrFail($purchaseId);
    }

    private function ensurePurchaseBelongsToCurrentSetting(Purchase $purchase): void
    {
        $currentSettingId = session('setting_id');

        if (! is_null($currentSettingId) && (int) $purchase->setting_id !== (int) $currentSettingId) {
            abort(404);
        }
    }
}
