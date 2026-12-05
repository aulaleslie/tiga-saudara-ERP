<?php

namespace Modules\Purchase\Support;

use App\Models\User;
use App\Support\Documents\DocumentBusinessAuthority;
use Modules\Purchase\Entities\Purchase;
use Modules\Purchase\Entities\ReceivedNote;

class PurchaseDetailActionResolver
{
    public function __construct(
        private DocumentBusinessAuthority $authority,
    ) {}

    /**
     * Resolve all eligible detail/list actions for a Purchase in the given context.
     *
     * @param string $detailContext 'scoped' | 'global' | 'global_payment'
     * @return array<string, mixed>
     */
    public function resolve(User $user, Purchase $purchase, string $detailContext = 'scoped'): array
    {
        $isArchived = $purchase->isArchived();
        $isGlobalPayment = $detailContext === 'global_payment';

        $canGeneralEdit = ! $isArchived && $this->authority->canPerformPurchaseAction($user, $purchase, 'purchases.update');
        $rawEditMode = $purchase->resolveEditMode();

        $hasPendingReceival = $rawEditMode === Purchase::EDIT_MODE_FULL
            && $purchase->receivedNotes()->where('status', ReceivedNote::STATUS_PENDING)->exists();

        $editMode = Purchase::EDIT_MODE_NONE;
        if ($canGeneralEdit && $rawEditMode !== Purchase::EDIT_MODE_NONE && ! $hasPendingReceival) {
            $editMode = $rawEditMode;
        } elseif (
            ! $isArchived
            && $isGlobalPayment
            && $rawEditMode === Purchase::EDIT_MODE_MONETARY_ONLY
            && $user->can('purchasePayments.global.access')
            && $user->can('purchases.update')
            && $user->can('purchases.received.monetary.edit')
        ) {
            $editMode = Purchase::EDIT_MODE_MONETARY_ONLY;
        }

        $editUrl = null;
        if ($editMode !== Purchase::EDIT_MODE_NONE) {
            $editUrl = ($isGlobalPayment && ! $canGeneralEdit && $editMode === Purchase::EDIT_MODE_MONETARY_ONLY)
                ? route('purchases.global-payments.edit-monetary', $purchase->id)
                : route('purchases.edit', $purchase->id);
        }

        $canReceive = ! $isArchived
            && in_array($purchase->status, ['APPROVED', 'RECEIVED PARTIALLY', 'RECEIVED_PARTIALLY'], true)
            && $this->authority->canPerformPurchaseAction($user, $purchase, 'purchases.receive');

        $canCorrect = ! $isArchived
            && in_array($purchase->status, ['RECEIVED', 'RECEIVED PARTIALLY', 'RECEIVED_PARTIALLY'], true)
            && $this->authority->canAccessBusiness($user, (int) $purchase->setting_id)
            && $user->can('correct', $purchase);

        $canGlobalPaymentCreate = ! $isArchived
            && $purchase->live_due_amount > 0
            && $user->can('purchasePayments.global.access')
            && $user->can('purchasePayments.create')
            && Purchase::globalPaymentEligible()->whereNull('archived_at')->whereKey($purchase->id)->exists();

        return [
            'is_archived' => $isArchived,
            'edit_mode' => $editMode,
            'can_edit' => $editMode !== Purchase::EDIT_MODE_NONE,
            'edit_url' => $editUrl,
            'can_duplicate' => $this->authority->canPerformPurchaseAction($user, $purchase, 'purchases.create'),
            'can_submit_approval' => ! $isArchived
                && $purchase->status === 'DRAFTED'
                && $this->authority->canPerformPurchaseAction($user, $purchase, 'purchases.update'),
            'can_return_to_draft' => ! $isArchived
                && $purchase->status === 'REJECTED'
                && $this->authority->canPerformPurchaseAction($user, $purchase, 'purchases.update'),
            'can_approve' => ! $isArchived
                && $purchase->status === 'WAITING_APPROVAL'
                && $this->authority->canPerformPurchaseAction($user, $purchase, 'purchases.approval'),
            'can_reject' => ! $isArchived
                && $purchase->status === 'WAITING_APPROVAL'
                && $this->authority->canPerformPurchaseAction($user, $purchase, 'purchases.approval'),
            'can_receive' => $canReceive,
            'can_correct' => $canCorrect,
            'can_show_payments' => ! $isArchived
                && $purchase->status === 'RECEIVED'
                && ($this->authority->canPerformPurchaseAction($user, $purchase, 'purchases.create')
                    || $this->authority->canPerformPurchaseAction($user, $purchase, 'purchasePayments.access')),
            'can_add_payment' => ! $isArchived
                && $purchase->status === 'RECEIVED'
                && $purchase->due_amount > 0
                && ($this->authority->canPerformPurchaseAction($user, $purchase, 'purchasePayments.create')
                    || $this->authority->canPerformPurchaseAction($user, $purchase, 'purchases.create')),
            'can_global_payment_create' => $canGlobalPaymentCreate,
            'can_delete' => ! $isArchived
                && in_array($purchase->status, ['DRAFTED', 'REJECTED'], true)
                && $this->authority->canPerformPurchaseAction($user, $purchase, 'purchases.delete'),
            'can_archive' => ! $isArchived
                && $purchase->status === 'APPROVED'
                && $this->authority->canPerformPurchaseAction($user, $purchase, 'purchases.archive'),
            'can_edit_inline_metadata' => $this->authority->canEditPurchaseInlineMetadata($user, $purchase, $isGlobalPayment),
            'can_manage_attachments' => ! $isArchived
                && $this->authority->canPerformPurchaseAction($user, $purchase, 'purchases.update'),
        ];
    }
}
