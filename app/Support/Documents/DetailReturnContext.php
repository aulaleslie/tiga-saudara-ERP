<?php

namespace App\Support\Documents;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Modules\Purchase\Entities\Purchase;
use Modules\Sale\Entities\Sale;

class DetailReturnContext
{
    public const VALID_DOC_TYPES = ['sale', 'purchase'];
    public const VALID_CONTEXTS = ['scoped', 'global', 'global_payment'];

    /**
     * Build query/form parameters for a detail-originated workflow.
     *
     * @return array{return_doc_type: string, return_doc_id: int, return_context: string}
     */
    public static function params(string $docType, int $docId, string $context = 'scoped'): array
    {
        $normalizedContext = in_array($context, self::VALID_CONTEXTS, true) ? $context : 'scoped';

        return [
            'return_doc_type' => $docType,
            'return_doc_id' => $docId,
            'return_context' => $normalizedContext,
        ];
    }

    /**
     * Extract and validate return context from an incoming request.
     * Rejects arbitrary URLs or invalid/tampered parameters.
     *
     * @return array{doc_type: string, doc_id: int, context: string}|null
     */
    public static function fromRequest(Request $request): ?array
    {
        $docType = $request->input('return_doc_type');
        $docId = $request->input('return_doc_id');
        $context = $request->input('return_context', 'scoped');

        if (! is_string($docType) || ! in_array($docType, self::VALID_DOC_TYPES, true)) {
            return null;
        }

        if (is_null($docId) || ! ctype_digit((string) $docId) || (int) $docId <= 0) {
            return null;
        }

        if (! is_string($context) || ! in_array($context, self::VALID_CONTEXTS, true)) {
            return null;
        }

        return [
            'doc_type' => $docType,
            'doc_id' => (int) $docId,
            'context' => $context,
        ];
    }

    /**
     * Resolve the safe local redirect URL for a detail-originated workflow,
     * falling back to $defaultUrl if no valid matching origin is present,
     * or to an authorized list/home if the originating document is no longer accessible.
     */
    public static function resolveRedirectUrl(
        ?array $returnContext,
        string $expectedDocType,
        string $defaultUrl,
        ?User $user = null
    ): string {
        if ($returnContext === null || $returnContext['doc_type'] !== $expectedDocType) {
            return $defaultUrl;
        }

        $user = $user ?? Auth::user();
        $authority = app(DocumentBusinessAuthority::class);
        $context = $returnContext['context'];
        $docId = $returnContext['doc_id'];

        if (! $user) {
            return $defaultUrl;
        }

        if ($expectedDocType === 'sale') {
            $sale = Sale::find($docId);
            if (! $sale) {
                return self::fallbackListUrl('sale', $context, $user);
            }

            if ($context === 'global_payment'
                && Gate::forUser($user)->allows('salePayments.global.access')
                && is_null($sale->archived_at)
                && Sale::globalPaymentEligible()->whereKey($sale->id)->exists()
            ) {
                return route('sales.global-payments.show', $sale->id);
            }

            if ($authority->isInActiveBusiness((int) $sale->setting_id)) {
                if ($authority->canViewSaleScoped($user, $sale)) {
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

            return self::fallbackListUrl('sale', $context, $user);
        }

        if ($expectedDocType === 'purchase') {
            $purchase = Purchase::find($docId);
            if (! $purchase) {
                return self::fallbackListUrl('purchase', $context, $user);
            }

            if ($context === 'global_payment'
                && Gate::forUser($user)->allows('purchasePayments.global.access')
                && ! $purchase->isArchived()
                && Purchase::globalPaymentEligible()->whereKey($purchase->id)->exists()
            ) {
                return route('purchases.global-payments.show', $purchase->id);
            }

            if ($authority->isInActiveBusiness((int) $purchase->setting_id)) {
                if ($authority->canViewPurchaseScoped($user, $purchase)) {
                    return route('purchases.show', $purchase->id);
                }
            } elseif ($authority->canViewPurchaseGeneralGlobal($user, $purchase)) {
                return route('purchases.global.show', $purchase->id);
            }

            return self::fallbackListUrl('purchase', $context, $user);
        }

        return $defaultUrl;
    }

    /**
     * Resolve an authorized corresponding list or home fallback when a detail page
     * is unavailable (e.g., after delete, archive, or revoked access).
     */
    public static function fallbackListUrl(string $docType, string $context = 'scoped', ?User $user = null): string
    {
        $user = $user ?? Auth::user();
        if (! $user) {
            return route('home');
        }

        if ($docType === 'sale') {
            if ($context === 'global_payment' && Gate::forUser($user)->allows('salePayments.global.access')) {
                return route('sales.global-payments.index');
            }

            return Gate::forUser($user)->allows('sales.access')
                ? route('sales.index')
                : route('home');
        }

        if ($docType === 'purchase') {
            if ($context === 'global_payment' && Gate::forUser($user)->allows('purchasePayments.global.access')) {
                return route('purchases.global-payments.index');
            }

            return Gate::forUser($user)->allows('purchases.access')
                ? route('purchases.index')
                : route('home');
        }

        return route('home');
    }
}
