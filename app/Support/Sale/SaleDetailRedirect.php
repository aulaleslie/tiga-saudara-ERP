<?php

namespace App\Support\Sale;

use App\Support\Documents\DocumentBusinessAuthority;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Modules\Sale\Entities\Sale;

/**
 * Where to land after a sale was successfully created or edited:
 *
 * 1. Scoped detail when the sale is in the active business and the user has sales.show;
 * 2. General global detail when the sale is in another accessible business and the user
 *    has general cross-business detail authority (without requiring global-payment permission);
 * 3. Scoped detail if the user has sales.show + globalSalesSearch.access (legacy read bypass);
 * 4. Otherwise an authorized list (sales.index when sales.access is allowed) or home.
 */
class SaleDetailRedirect
{
    public static function url(Sale $sale): string
    {
        $user = Auth::user();
        $authority = app(DocumentBusinessAuthority::class);

        if ($user) {
            if ($authority->isInActiveBusiness((int) $sale->setting_id)) {
                if (Gate::forUser($user)->allows('sales.show')) {
                    return route('sales.show', $sale->id);
                }
            } else {
                if ($authority->canViewSaleGeneralGlobal($user, $sale)) {
                    return route('sales.global.show', $sale->id);
                }

                if ($authority->canViewSaleScoped($user, $sale)) {
                    return route('sales.show', $sale->id);
                }
            }

            return Gate::forUser($user)->allows('sales.access') ? route('sales.index') : route('home');
        }

        return self::canOpen($sale) ? route('sales.show', $sale->id) : (Gate::allows('sales.access') ? route('sales.index') : route('home'));
    }

    public static function canOpen(Sale $sale): bool
    {
        $user = Auth::user();
        $authority = app(DocumentBusinessAuthority::class);

        if ($user) {
            return $authority->canViewSaleScoped($user, $sale)
                || $authority->canViewSaleGeneralGlobal($user, $sale);
        }

        if (Gate::denies('sales.show')) {
            return false;
        }

        if (Gate::allows('globalSalesSearch.access')) {
            return true;
        }

        $current = session('setting_id');

        return is_null($current) || (int) $sale->setting_id === (int) $current;
    }
}
