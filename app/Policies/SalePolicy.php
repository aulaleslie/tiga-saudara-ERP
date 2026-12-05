<?php

namespace App\Policies;

use App\Models\User;
use Modules\Sale\Entities\Sale;

class SalePolicy
{
    public function overrideReportingDate(User $user, Sale $sale, bool $isGlobal = false): bool
    {
        // Verify sale is in an eligible post-approval status
        if (!in_array($sale->status, [
            Sale::STATUS_APPROVED,
            Sale::STATUS_DISPATCHED_PARTIALLY,
            Sale::STATUS_DISPATCHED,
            Sale::STATUS_RETURNED_PARTIALLY,
            Sale::STATUS_RETURNED,
        ])) {
            return false;
        }

        if ($isGlobal) {
            if (!$user->hasPermissionTo('salePayments.global.access')) {
                return false;
            }
        } else {
            // Verify sale belongs to an accessible business for this user
            if (! app(\App\Support\Documents\DocumentBusinessAuthority::class)->canAccessBusiness($user, (int) $sale->setting_id)) {
                return false;
            }
        }

        // Check if user has the reporting-date override permission
        return $user->hasPermissionTo('sales.reporting-date.override');
    }

    public function overrideDueDate(User $user, Sale $sale, bool $isGlobal = false): bool
    {
        // Verify sale is in an eligible post-approval status
        if (!in_array($sale->status, [
            Sale::STATUS_APPROVED,
            Sale::STATUS_DISPATCHED_PARTIALLY,
            Sale::STATUS_DISPATCHED,
            Sale::STATUS_RETURNED_PARTIALLY,
            Sale::STATUS_RETURNED,
        ])) {
            return false;
        }

        if ($isGlobal) {
            if (!$user->hasPermissionTo('salePayments.global.access')) {
                return false;
            }
        } else {
            // Verify sale belongs to an accessible business for this user
            if (! app(\App\Support\Documents\DocumentBusinessAuthority::class)->canAccessBusiness($user, (int) $sale->setting_id)) {
                return false;
            }
        }

        // Check if user has the due-date override permission
        return $user->hasPermissionTo('sales.due-date.override');
    }
}
