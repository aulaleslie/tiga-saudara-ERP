<?php

namespace App\Support\Documents;

use App\Models\User;
use Modules\Purchase\Entities\Purchase;
use Modules\Sale\Entities\Sale;
use Modules\Setting\Entities\Setting;

class DocumentBusinessAuthority
{
    public function activeSettingId(): ?int
    {
        $settingId = session('setting_id');

        return is_null($settingId) ? null : (int) $settingId;
    }

    public function isInActiveBusiness(int $settingId): bool
    {
        $activeSettingId = $this->activeSettingId();

        return is_null($activeSettingId) || $settingId === $activeSettingId;
    }

    private function userCan(User $user, string $permission): bool
    {
        try {
            return $user->can($permission);
        } catch (\Spatie\Permission\Exceptions\PermissionDoesNotExist) {
            return false;
        }
    }

    public function canAccessCrossBusiness(User $user, int $settingId): bool
    {
        if ($user->hasRole('Super Admin')) {
            return Setting::whereKey($settingId)->exists();
        }

        if (! $this->userCan($user, 'documents.business.override')) {
            return false;
        }

        return $user->settings()->where('settings.id', $settingId)->exists();
    }

    public function canAccessBusiness(User $user, int $settingId): bool
    {
        if ($this->isInActiveBusiness($settingId)) {
            return true;
        }

        return $this->canAccessCrossBusiness($user, $settingId);
    }

    public function canViewSaleScoped(User $user, Sale $sale): bool
    {
        if (! $this->userCan($user, 'sales.show')) {
            return false;
        }

        if ($this->isInActiveBusiness((int) $sale->setting_id)) {
            return true;
        }

        return $this->userCan($user, 'globalSalesSearch.access');
    }

    public function canViewSaleGeneralGlobal(User $user, Sale $sale): bool
    {
        if (! $this->userCan($user, 'sales.show')) {
            return false;
        }

        return $this->canAccessBusiness($user, (int) $sale->setting_id);
    }

    public function canViewPurchaseScoped(User $user, Purchase $purchase): bool
    {
        if (! $this->userCan($user, 'purchases.show')) {
            return false;
        }

        if ($purchase->isArchived() && ! $this->userCan($user, 'purchases.archive')) {
            return false;
        }

        return $this->isInActiveBusiness((int) $purchase->setting_id);
    }

    public function canViewPurchaseGeneralGlobal(User $user, Purchase $purchase): bool
    {
        if (! $this->userCan($user, 'purchases.show')) {
            return false;
        }

        if ($purchase->isArchived() && ! $this->userCan($user, 'purchases.archive')) {
            return false;
        }

        return $this->canAccessBusiness($user, (int) $purchase->setting_id);
    }

    public function canPerformSaleAction(User $user, Sale $sale, string $permission): bool
    {
        if (! $this->userCan($user, $permission)) {
            return false;
        }

        return $this->canAccessBusiness($user, (int) $sale->setting_id);
    }

    public function canPerformPurchaseAction(User $user, Purchase $purchase, string $permission): bool
    {
        if (! $this->userCan($user, $permission)) {
            return false;
        }

        return $this->canAccessBusiness($user, (int) $purchase->setting_id);
    }

    public function canEditSaleInlineMetadata(User $user, Sale $sale, bool $isGlobalPaymentContext = false): bool
    {
        if (! is_null($sale->archived_at)) {
            return false;
        }

        if ($isGlobalPaymentContext && $this->userCan($user, 'salePayments.global.access') && $this->userCan($user, 'sales.edit')) {
            return true;
        }

        return $this->canPerformSaleAction($user, $sale, 'sales.edit');
    }

    public function canEditPurchaseInlineMetadata(User $user, Purchase $purchase, bool $isGlobalPaymentContext = false): bool
    {
        if ($purchase->isArchived()) {
            return false;
        }

        if ($isGlobalPaymentContext && $this->userCan($user, 'purchasePayments.global.access') && $this->userCan($user, 'purchases.update')) {
            return true;
        }

        return $this->canPerformPurchaseAction($user, $purchase, 'purchases.update');
    }
}
