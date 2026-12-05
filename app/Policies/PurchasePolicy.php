<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\Response;
use Modules\Purchase\Entities\Purchase;

class PurchasePolicy
{
    public function correct(User $user, Purchase $purchase): bool
    {
        // Verify purchase is in an eligible status for correction
        if (!in_array($purchase->status, [
            Purchase::STATUS_RECEIVED,
            Purchase::STATUS_RECEIVED_PARTIALLY,
        ])) {
            return false;
        }

        // Verify purchase belongs to an accessible business for this user
        if (! app(\App\Support\Documents\DocumentBusinessAuthority::class)->canAccessBusiness($user, (int) $purchase->setting_id)) {
            return false;
        }

        // Super Admin bypass (no need to explicitly grant permission)
        if ($user->hasRole('Super Admin')) {
            return true;
        }

        // Check if user has the correction permission
        return $user->hasPermissionTo('purchases.received.correct');
    }

    public function overrideReportingDate(User $user, Purchase $purchase, bool $isGlobal = false): bool
    {
        // Verify purchase is in an eligible post-approval status
        if (!in_array($purchase->status, [
            Purchase::STATUS_APPROVED,
            Purchase::STATUS_RECEIVED_PARTIALLY,
            Purchase::STATUS_RECEIVED,
            Purchase::STATUS_RETURNED_PARTIALLY,
            Purchase::STATUS_RETURNED,
        ])) {
            return false;
        }

        if ($isGlobal) {
            if (!$user->hasPermissionTo('purchasePayments.global.access')) {
                return false;
            }
        } else {
            // Verify purchase belongs to an accessible business for this user
            if (! app(\App\Support\Documents\DocumentBusinessAuthority::class)->canAccessBusiness($user, (int) $purchase->setting_id)) {
                return false;
            }
        }

        // Check if user has the reporting-date override permission
        return $user->hasPermissionTo('purchases.reporting-date.override');
    }

    public function overrideDueDate(User $user, Purchase $purchase, bool $isGlobal = false): bool
    {
        // Verify purchase is in an eligible post-approval status
        if (!in_array($purchase->status, [
            Purchase::STATUS_APPROVED,
            Purchase::STATUS_RECEIVED_PARTIALLY,
            Purchase::STATUS_RECEIVED,
            Purchase::STATUS_RETURNED_PARTIALLY,
            Purchase::STATUS_RETURNED,
        ])) {
            return false;
        }

        if ($isGlobal) {
            if (!$user->hasPermissionTo('purchasePayments.global.access')) {
                return false;
            }
        } else {
            // Verify purchase belongs to an accessible business for this user
            if (! app(\App\Support\Documents\DocumentBusinessAuthority::class)->canAccessBusiness($user, (int) $purchase->setting_id)) {
                return false;
            }
        }

        // Check if user has the due-date override permission
        return $user->hasPermissionTo('purchases.due-date.override');
    }
}
