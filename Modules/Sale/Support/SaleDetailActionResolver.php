<?php

namespace Modules\Sale\Support;

use App\Models\User;
use App\Support\Documents\DocumentBusinessAuthority;
use Modules\Sale\Entities\Sale;

class SaleDetailActionResolver
{
    public function __construct(
        private DocumentBusinessAuthority $authority,
    ) {}

    /**
     * Resolve all eligible detail/list actions for a Sale in the given context.
     *
     * @param string $detailContext 'scoped' | 'global' | 'global_payment'
     * @return array<string, mixed>
     */
    public function resolve(User $user, Sale $sale, string $detailContext = 'scoped'): array
    {
        $isArchived = ! is_null($sale->archived_at);
        $isGlobalPayment = $detailContext === 'global_payment';

        $canGeneralEdit = ! $isArchived && $this->authority->canPerformSaleAction($user, $sale, 'sales.edit');
        $rawEditMode = $sale->resolveEditMode();

        $editMode = Sale::EDIT_MODE_NONE;
        if ($canGeneralEdit && $rawEditMode !== Sale::EDIT_MODE_NONE) {
            $editMode = $rawEditMode;
        } elseif (
            ! $isArchived
            && $isGlobalPayment
            && $rawEditMode === Sale::EDIT_MODE_MONETARY_ONLY
            && $user->can('salePayments.global.access')
            && $user->can('sales.edit')
            && $user->can('sales.dispatched.monetary.edit')
        ) {
            $editMode = Sale::EDIT_MODE_MONETARY_ONLY;
        }

        $editUrl = null;
        if ($editMode !== Sale::EDIT_MODE_NONE) {
            $editUrl = ($isGlobalPayment && ! $canGeneralEdit && $editMode === Sale::EDIT_MODE_MONETARY_ONLY)
                ? route('sales.global-payments.edit-monetary', $sale->id)
                : route('sales.edit', $sale->id);
        }

        $canDispatch = ! $isArchived
            && in_array($sale->status, ['APPROVED', 'DISPATCHED PARTIALLY', 'DISPATCHED_PARTIALLY'], true)
            && $this->authority->canPerformSaleAction($user, $sale, 'sales.dispatch');

        $canGlobalPaymentCreate = ! $isArchived
            && $sale->live_due_amount > 0
            && $user->can('salePayments.global.access')
            && $user->can('salePayments.create')
            && Sale::globalPaymentEligible()->whereNull('archived_at')->whereKey($sale->id)->exists();

        return [
            'is_archived' => $isArchived,
            'edit_mode' => $editMode,
            'can_edit' => $editMode !== Sale::EDIT_MODE_NONE,
            'edit_url' => $editUrl,
            'can_submit_approval' => ! $isArchived
                && $sale->status === 'DRAFTED'
                && $this->authority->canPerformSaleAction($user, $sale, 'sales.edit'),
            'can_approve' => ! $isArchived
                && $sale->status === 'WAITING_APPROVAL'
                && $this->authority->canPerformSaleAction($user, $sale, 'sales.approval'),
            'can_reject' => ! $isArchived
                && $sale->status === 'WAITING_APPROVAL'
                && $this->authority->canPerformSaleAction($user, $sale, 'sales.approval'),
            'can_dispatch' => $canDispatch,
            'can_show_payments' => ! $isArchived
                && $this->authority->canPerformSaleAction($user, $sale, 'salePayments.show'),
            'can_add_payment' => ! $isArchived
                && $sale->due_amount > 0
                && $this->authority->canPerformSaleAction($user, $sale, 'salePayments.create'),
            'can_global_payment_create' => $canGlobalPaymentCreate,
            'can_global_payment_history' => ! $isArchived
                && $isGlobalPayment
                && $user->can('salePayments.global.access'),
            'can_delete' => ! $isArchived
                && in_array($sale->status, ['DRAFTED', 'REJECTED'], true)
                && $this->authority->canPerformSaleAction($user, $sale, 'sales.delete'),
            'can_archive' => ! $isArchived
                && $sale->status === 'APPROVED'
                && $this->authority->canPerformSaleAction($user, $sale, 'sales.archive'),
            'can_edit_inline_metadata' => $this->authority->canEditSaleInlineMetadata($user, $sale, $isGlobalPayment),
            'can_manage_attachments' => ! $isArchived
                && $this->authority->canPerformSaleAction($user, $sale, 'sales.edit'),
        ];
    }
}
