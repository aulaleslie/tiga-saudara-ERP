<?php

namespace Modules\Pos\Services;

use App\Models\User;
use DomainException;
use Modules\Pos\Entities\PosActionApprovalRequest;

class PosCartActionAuthorizationService
{
    private readonly PosActionApprovalPolicyService $policyService;

    public function __construct(
        private readonly PosApprovalTokenService $tokenService,
        ?PosActionApprovalPolicyService $policyService = null
    ) {
        $this->policyService = $policyService ?? app(PosActionApprovalPolicyService::class);
    }

    /**
     * Authorize action WITHOUT consuming the approval token.
     *
     * @return array{authorized: bool, reason: string|null, request: PosActionApprovalRequest|null, token_record: \Modules\Pos\Entities\PosActionApprovalToken|null}
     */
    public function authorizeWithoutConsuming(User $user, string $actionType, ?string $approvalToken = null, array $expected = []): array
    {
        // Super Admin users bypass all cart action restrictions
        if ($user->hasRole('Super Admin')) {
            return [
                'authorized' => true,
                'reason' => null,
                'request' => null,
                'token_record' => null,
            ];
        }

        $permission = $this->permissionForAction($actionType);

        $hasDirectPermission = $user->can($permission);

        if ($hasDirectPermission) {
            return [
                'authorized' => true,
                'reason' => null,
                'request' => null,
                'token_record' => null,
            ];
        }

        if (
            $actionType === PosActionApprovalRequest::ACTION_CHECKOUT_AS_DEBT
            && ! $user->can('pos.checkout.debt.request')
        ) {
            throw new DomainException('DEBT_PERMISSION_REQUIRED');
        }

        if ($approvalToken !== null && $approvalToken !== '') {
            $expectedContext = array_merge(['action_type' => $actionType], $expected);
            $tokenRecord = $this->tokenService->validateToken($approvalToken, $user->id, $expectedContext);

            return [
                'authorized' => true,
                'reason' => null,
                'request' => $tokenRecord->approvalRequest,
                'token_record' => $tokenRecord,
            ];
        }

        throw new DomainException('APPROVAL_REQUIRED');
    }

    /**
     * @return array{authorized: bool, reason: string|null, request: PosActionApprovalRequest|null}
     */
    public function authorize(User $user, string $actionType, ?string $approvalToken = null, array $expected = []): array
    {
        // Super Admin users bypass all cart action restrictions
        if ($user->hasRole('Super Admin')) {
            return [
                'authorized' => true,
                'reason' => null,
                'request' => null,
            ];
        }

        $permission = $this->permissionForAction($actionType);

        $hasDirectPermission = $user->can($permission);

        if ($hasDirectPermission) {
            return [
                'authorized' => true,
                'reason' => null,
                'request' => null,
            ];
        }

        if (
            $actionType === PosActionApprovalRequest::ACTION_CHECKOUT_AS_DEBT
            && ! $user->can('pos.checkout.debt.request')
        ) {
            throw new DomainException('DEBT_PERMISSION_REQUIRED');
        }

        if ($approvalToken !== null && $approvalToken !== '') {
            try {
                $expectedContext = array_merge(['action_type' => $actionType], $expected);
                $request = $this->tokenService->validateAndConsume($approvalToken, $user->id, $expectedContext);

                if ($request->action_type !== $actionType) {
                    throw new DomainException('TOKEN_INVALID_OR_EXPIRED');
                }

                return [
                    'authorized' => true,
                    'reason' => null,
                    'request' => $request,
                ];

            } catch (DomainException $e) {
                throw new DomainException($e->getMessage());
            }
        }

        throw new DomainException('APPROVAL_REQUIRED');
    }

    /**
     * Map an active action type to its direct permission.
     *
     * Retired action types are rejected outright: historical records remain
     * readable, but a legacy `PRICE_OVERRIDE` or `TOTAL_PRICE_OVERRIDE` must
     * never authorize a new operation.
     */
    private function permissionForAction(string $actionType): string
    {
        return $this->policyService->directPermissionForAction($actionType);
    }
}
