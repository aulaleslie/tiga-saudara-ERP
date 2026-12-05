<?php

namespace Modules\Purchase\Support;

use App\Support\Documents\DocumentBusinessAuthority;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Modules\Purchase\Entities\Purchase;

/**
 * Where to land after a Purchase is successfully created or updated, never on a 403/404:
 *
 * 1. Scoped Purchase detail when the Purchase is in the active setting and the user can view it;
 * 2. General global Purchase detail when the Purchase is in another accessible business and the
 *    user has general cross-business detail authority;
 * 3. Otherwise the Purchase list when the user has purchases.access;
 * 4. Otherwise home.
 */
class PurchaseSaveRedirect
{
    public static function url(Purchase $purchase): string
    {
        $user = Auth::user();
        $authority = app(DocumentBusinessAuthority::class);

        if ($user) {
            if ($authority->isInActiveBusiness((int) $purchase->setting_id)) {
                if ($authority->canViewPurchaseScoped($user, $purchase)) {
                    return route('purchases.show', $purchase);
                }
            } elseif ($authority->canViewPurchaseGeneralGlobal($user, $purchase)) {
                return route('purchases.global.show', $purchase->id);
            }

            return Gate::forUser($user)->allows('purchases.access') ? route('purchases.index') : route('home');
        }

        $activeSettingId = session('setting_id');
        $inActiveSetting = is_null($activeSettingId) || (int) $purchase->setting_id === (int) $activeSettingId;

        if (Gate::allows('purchases.show') && $inActiveSetting) {
            return route('purchases.show', $purchase);
        }

        return Gate::allows('purchases.access') ? route('purchases.index') : route('home');
    }
}
