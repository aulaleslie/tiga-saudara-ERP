<?php

namespace Modules\Pos\Services;

use App\Models\User;
use DomainException;
use Modules\Pos\Entities\PosActionApprovalRequest;
use Modules\Pos\Entities\PosSupervisorApproval;

class PosActionApprovalPolicyService
{
    public const ACTION_SAFE_DROP = 'SAFE_DROP';

    /**
     * Map an active POS request action (or SAFE_DROP for supervisor search) to its direct permission.
     *
     * Retired action types are rejected outright: historical records remain
     * readable, but a legacy `PRICE_OVERRIDE` or `TOTAL_PRICE_OVERRIDE` must
     * never authorize a new operation.
     */
    public function directPermissionForAction(string $actionType, bool $allowSafeDrop = false): string
    {
        $normalized = strtoupper(trim($actionType));

        if (PosActionApprovalRequest::isRetiredAction($normalized)) {
            throw new DomainException('ACTION_RETIRED');
        }

        if ($allowSafeDrop && in_array($normalized, [self::ACTION_SAFE_DROP, PosSupervisorApproval::ACTION_SAFE_DROP_APPROVAL], true)) {
            return 'pos.safeDrops.approve';
        }

        return match ($normalized) {
            PosActionApprovalRequest::ACTION_CART_CLEAR => 'pos.cart.clear',
            PosActionApprovalRequest::ACTION_LINE_REMOVE => 'pos.cart.line.remove',
            PosActionApprovalRequest::ACTION_QTY_REDUCE => 'pos.cart.line.reduce',
            // Both active row overrides share one direct permission.
            PosActionApprovalRequest::ACTION_LINE_UNIT_PRICE_OVERRIDE => 'pos.overrides.price',
            PosActionApprovalRequest::ACTION_LINE_TOTAL_OVERRIDE => 'pos.overrides.price',
            PosActionApprovalRequest::ACTION_TRANSACTION_CANCEL => 'pos.void',
            PosActionApprovalRequest::ACTION_CHECKOUT_AS_DEBT => 'pos.checkout.debt',
            PosActionApprovalRequest::ACTION_RETURN_REFUND_PAYOUT => 'pos.returns.payout',
            default => throw new DomainException('Invalid action type.'),
        };
    }

    public function supervisorActionFor(string $actionType): string
    {
        $normalized = strtoupper(trim($actionType));

        if (PosActionApprovalRequest::isRetiredAction($normalized)) {
            throw new DomainException('ACTION_RETIRED');
        }

        return match ($normalized) {
            PosActionApprovalRequest::ACTION_CART_CLEAR => PosSupervisorApproval::ACTION_CART_CLEAR_APPROVAL,
            PosActionApprovalRequest::ACTION_LINE_REMOVE => PosSupervisorApproval::ACTION_LINE_REMOVE_APPROVAL,
            PosActionApprovalRequest::ACTION_QTY_REDUCE => PosSupervisorApproval::ACTION_QTY_REDUCE_APPROVAL,
            PosActionApprovalRequest::ACTION_LINE_UNIT_PRICE_OVERRIDE => PosSupervisorApproval::ACTION_LINE_UNIT_PRICE_OVERRIDE,
            PosActionApprovalRequest::ACTION_LINE_TOTAL_OVERRIDE => PosSupervisorApproval::ACTION_LINE_TOTAL_OVERRIDE,
            PosActionApprovalRequest::ACTION_TRANSACTION_CANCEL => PosSupervisorApproval::ACTION_TRANSACTION_CANCEL_APPROVAL,
            PosActionApprovalRequest::ACTION_CHECKOUT_AS_DEBT => PosSupervisorApproval::ACTION_CHECKOUT_AS_DEBT_APPROVAL,
            PosActionApprovalRequest::ACTION_RETURN_REFUND_PAYOUT => PosSupervisorApproval::ACTION_RETURN_REFUND_PAYOUT_APPROVAL,
            default => throw new DomainException('Invalid action type.'),
        };
    }

    public function assertSupportedAction(string $actionType, bool $allowSafeDrop = false): void
    {
        $this->directPermissionForAction($actionType, $allowSafeDrop);
    }

    public function hasDirectAuthority(User $user, string $actionType): bool
    {
        $permission = $this->directPermissionForAction($actionType);

        if ($user->hasRole('Super Admin')) {
            return true;
        }

        return $user->can($permission);
    }

    public function assertRequesterCanCreateRequest(User $requester, string $actionType): void
    {
        $normalized = strtoupper(trim($actionType));
        $this->assertSupportedAction($normalized);

        if ($normalized === PosActionApprovalRequest::ACTION_CHECKOUT_AS_DEBT) {
            if ($requester->hasRole('Super Admin')) {
                return;
            }

            if ($requester->can('pos.checkout.debt') || $requester->can('pos.checkout.debt.request')) {
                return;
            }

            throw new DomainException('DEBT_PERMISSION_REQUIRED');
        }

        if ($normalized === PosActionApprovalRequest::ACTION_RETURN_REFUND_PAYOUT) {
            if ($requester->hasRole('Super Admin')) {
                return;
            }

            if ($requester->can('pos.returns.payout') || $requester->can('pos.returns.payout.request')) {
                return;
            }

            throw new DomainException('REFUND_PAYOUT_PERMISSION_REQUIRED');
        }
    }

    public function supervisorBelongsToSetting(User $supervisor, int $settingId): bool
    {
        if ($supervisor->hasRole('Super Admin')) {
            return true;
        }

        return $supervisor->settings()
            ->where('setting_id', $settingId)
            ->exists();
    }

    public function hasConfirmedTotp(User $supervisor): bool
    {
        return ! empty($supervisor->two_factor_secret) && $supervisor->two_factor_confirmed_at !== null;
    }

    /**
     * Check whether a user currently holds approval authority for an action
     * (used for queue approval, OTP eligibility, and execution-time revalidation).
     *
     * Note: No separate self-approval restriction is imposed because approvers
     * already hold the action's direct permission.
     */
    public function canApproveAction(
        User $supervisor,
        string $actionType,
        ?int $settingId = null,
        bool $allowSafeDrop = false
    ): bool {
        $requiredPermission = $this->directPermissionForAction($actionType, $allowSafeDrop);

        if (! (bool) $supervisor->is_active) {
            return false;
        }

        if ($settingId !== null && ! $this->supervisorBelongsToSetting($supervisor, $settingId)) {
            return false;
        }

        if ($supervisor->hasRole('Super Admin')) {
            return true;
        }

        return $supervisor->can('pos.supervisor.approval') && $supervisor->can($requiredPermission);
    }

    public function canApproveActionWithOtp(
        User $supervisor,
        string $actionType,
        ?int $settingId = null,
        bool $allowSafeDrop = false
    ): bool {
        if (! $this->canApproveAction($supervisor, $actionType, $settingId, $allowSafeDrop)) {
            return false;
        }

        return $this->hasConfirmedTotp($supervisor);
    }

    public function assertCanApproveAction(
        User $supervisor,
        string $actionType,
        ?int $settingId = null,
        bool $allowSafeDrop = false
    ): void {
        $requiredPermission = $this->directPermissionForAction($actionType, $allowSafeDrop);

        if (! (bool) $supervisor->is_active) {
            throw new DomainException('INVALID_SUPERVISOR');
        }

        if ($settingId !== null && ! $this->supervisorBelongsToSetting($supervisor, $settingId)) {
            throw new DomainException('INVALID_SUPERVISOR');
        }

        if ($supervisor->hasRole('Super Admin')) {
            return;
        }

        if (! $supervisor->can('pos.supervisor.approval') || ! $supervisor->can($requiredPermission)) {
            throw new DomainException('MISSING_PERMISSION');
        }
    }

    public function assertCanApproveActionWithOtp(
        User $supervisor,
        string $actionType,
        ?int $settingId = null,
        bool $allowSafeDrop = false
    ): void {
        $this->assertCanApproveAction($supervisor, $actionType, $settingId, $allowSafeDrop);

        if (! $this->hasConfirmedTotp($supervisor)) {
            throw new DomainException('TOTP_NOT_CONFIGURED');
        }
    }
}
