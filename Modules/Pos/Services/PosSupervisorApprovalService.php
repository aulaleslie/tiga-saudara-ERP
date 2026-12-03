<?php

namespace Modules\Pos\Services;

use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\Pos\Entities\PosSupervisorApproval;
use Modules\Pos\Services\Exceptions\PosOtpRateLimitedException;

class PosSupervisorApprovalService
{
    private readonly PosActionApprovalPolicyService $policyService;
    private readonly PosOtpVerificationService $otpService;

    public function __construct(
        ?PosActionApprovalPolicyService $policyService = null,
        ?PosOtpVerificationService $otpService = null
    ) {
        $this->policyService = $policyService ?? app(PosActionApprovalPolicyService::class);
        $this->otpService = $otpService ?? app(PosOtpVerificationService::class);
    }
    /**
     * @return array{
     *     approval_id:int,
     *     approved:bool,
     *     approved_by:int|null,
     *     approval_result:string,
     *     reason:string|null
     * }
     */
    public function approvePriceOverride(
        int $settingId,
        int $targetSessionId,
        int $requestedBy,
        string $supervisorIdentifier,
        string $supervisorPin,
        int $lineId,
        float $fromUnitPrice,
        float $toUnitPrice
    ): array {
        return $this->approveSessionAction(
            $settingId,
            $targetSessionId,
            $requestedBy,
            $supervisorIdentifier,
            $supervisorPin,
            PosSupervisorApproval::ACTION_PRICE_OVERRIDE,
            ['pos.overrides.price', 'pos.supervisor.approval'],
            [
                'line_id' => $lineId,
                'from_unit_price' => round($fromUnitPrice, 2),
                'to_unit_price' => round($toUnitPrice, 2),
            ]
        );
    }

    /**
     * @return array{
     *     approval_id:int,
     *     approved:bool,
     *     approved_by:int|null,
     *     approval_result:string,
     *     reason:string|null
     * }
     */
    public function approveSafeDrop(
        int $settingId,
        int $targetSessionId,
        int $requestedBy,
        string $supervisorIdentifier,
        string $supervisorPin
    ): array {
        return $this->approveSessionAction(
            $settingId,
            $targetSessionId,
            $requestedBy,
            $supervisorIdentifier,
            $supervisorPin,
            PosSupervisorApproval::ACTION_SAFE_DROP_APPROVAL,
            ['pos.safeDrops.approve', 'pos.supervisor.approval']
        );
    }

    /**
     * @return array{
     *     approval_id:int,
     *     approved:bool,
     *     approved_by:int|null,
     *     approval_result:string,
     *     reason:string|null
     * }
     */
    public function approveVarianceOverride(
        int $settingId,
        int $targetSessionId,
        int $requestedBy,
        string $supervisorIdentifier,
        string $supervisorPin
    ): array {
        return $this->approveSessionAction(
            $settingId,
            $targetSessionId,
            $requestedBy,
            $supervisorIdentifier,
            $supervisorPin,
            PosSupervisorApproval::ACTION_SESSION_CLOSE_VARIANCE_APPROVAL,
            ['pos.sessions.approve-variance', 'pos.supervisor.approval']
        );
    }

    /**
     * @return array{
     *     approval_id:int,
     *     approved:bool,
     *     approved_by:int|null,
     *     approval_result:string,
     *     reason:string
     * }
     */
    private function recordRejected(
        string $actionType,
        int $settingId,
        int $targetSessionId,
        int $requestedBy,
        string $reason,
        string $supervisorIdentifier,
        array $context = []
    ): array {
        $approval = PosSupervisorApproval::query()->create([
            'setting_id' => $settingId,
            'action_type' => $actionType,
            'target_type' => 'pos_session',
            'target_id' => $targetSessionId,
            'requested_by' => $requestedBy,
            'approved_by' => null,
            'approval_result' => PosSupervisorApproval::RESULT_REJECTED,
            'reason' => $reason,
            'context_snapshot' => array_merge([
                'supervisor_identifier' => $supervisorIdentifier,
            ], $context),
            'occurred_at' => now(),
        ]);

        return [
            'approval_id' => (int) $approval->id,
            'approved' => false,
            'approved_by' => null,
            'approval_result' => PosSupervisorApproval::RESULT_REJECTED,
            'reason' => $reason,
        ];
    }

    /**
     * @param  array<int, string>  $requiredPermissions
     * @return array{
     *     approval_id:int,
     *     approved:bool,
     *     approved_by:int|null,
     *     approval_result:string,
     *     reason:string|null
     * }
     */
    private function approveSessionAction(
        int $settingId,
        int $targetSessionId,
        int $requestedBy,
        string $supervisorIdentifier,
        string $supervisorPin,
        string $actionType,
        array $requiredPermissions,
        array $context = []
    ): array {
        $supervisor = User::query()
            ->where('email', $supervisorIdentifier)
            ->first();

        if (! $supervisor || ! (bool) $supervisor->is_active) {
            return $this->recordRejected(
                $actionType,
                $settingId,
                $targetSessionId,
                $requestedBy,
                'INVALID_CREDENTIALS',
                $supervisorIdentifier,
                $context
            );
        }

        // Super Admin can access any setting, otherwise verify setting membership
        if (! $supervisor->hasRole('Super Admin')) {
            $belongsToSetting = $supervisor->settings()
                ->where('setting_id', $settingId)
                ->exists();

            if (! $belongsToSetting) {
                return $this->recordRejected(
                    $actionType,
                    $settingId,
                    $targetSessionId,
                    $requestedBy,
                    'INVALID_CREDENTIALS',
                    $supervisorIdentifier,
                    $context
                );
            }
        }

        if (! Hash::check($supervisorPin, (string) $supervisor->password)) {
            return $this->recordRejected(
                $actionType,
                $settingId,
                $targetSessionId,
                $requestedBy,
                'INVALID_CREDENTIALS',
                $supervisorIdentifier,
                $context
            );
        }

        // Super Admin can do anything
        if (! $supervisor->hasRole('Super Admin')) {
            foreach ($requiredPermissions as $permission) {
                if (! $supervisor->can($permission)) {
                    return $this->recordRejected(
                        $actionType,
                        $settingId,
                        $targetSessionId,
                        $requestedBy,
                        'MISSING_PERMISSION',
                        $supervisorIdentifier,
                        $context
                    );
                }
            }
        }

        $approval = PosSupervisorApproval::query()->create([
            'setting_id' => $settingId,
            'action_type' => $actionType,
            'target_type' => 'pos_session',
            'target_id' => $targetSessionId,
            'requested_by' => $requestedBy,
            'approved_by' => $supervisor->id,
            'approval_result' => PosSupervisorApproval::RESULT_APPROVED,
            'reason' => null,
            'context_snapshot' => array_merge([
                'supervisor_identifier' => $supervisorIdentifier,
            ], $context),
            'occurred_at' => now(),
        ]);

        return [
            'approval_id' => (int) $approval->id,
            'approved' => true,
            'approved_by' => (int) $supervisor->id,
            'approval_result' => PosSupervisorApproval::RESULT_APPROVED,
            'reason' => null,
        ];
    }

    /**
     * Approve a safe drop (cash pickup) using OTP-based verification
     * 
     * @return array{
     *     approval_id:int,
     *     approved:bool,
     *     approved_by:int|null,
     *     approval_result:string,
     *     reason:string|null
     * }
     */
    public function approveSafeDropWithOtp(
        int $supervisorId,
        string $otpCode,
        \Modules\Pos\Entities\PosSession $session,
        float $amount,
        int $cashierId
    ): array {
        $actionType = PosSupervisorApproval::ACTION_SAFE_DROP_APPROVAL;
        $settingId = (int) $session->setting_id;
        $targetSessionId = (int) $session->id;

        // Atomic rate-limit admission across all POS OTP routes before verifying code
        $rateLimit = $this->otpService->reserveAttemptSlot($cashierId, $supervisorId);
        if ($rateLimit['blocked']) {
            throw new PosOtpRateLimitedException(
                $rateLimit['retry_after'],
                (string) ($rateLimit['scope'] ?? 'pair')
            );
        }

        $supervisor = User::query()->find($supervisorId);

        if (! $supervisor) {
            return $this->recordRejected(
                $actionType,
                $settingId,
                $targetSessionId,
                $cashierId,
                'INVALID_SUPERVISOR',
                (string) $supervisorId
            );
        }

        try {
            $this->policyService->assertCanApproveActionWithOtp(
                $supervisor,
                PosActionApprovalPolicyService::ACTION_SAFE_DROP,
                $settingId,
                true
            );
        } catch (DomainException $e) {
            return $this->recordRejected(
                $actionType,
                $settingId,
                $targetSessionId,
                $cashierId,
                $e->getMessage(),
                (string) $supervisorId
            );
        }

        // Verify OTP code and reserve accepted step atomically within the active DB transaction
        $verification = $this->otpService->verifyAndReserveStep($supervisor, $otpCode);
        if (! $verification['valid']) {
            return $this->recordRejected(
                $actionType,
                $settingId,
                $targetSessionId,
                $cashierId,
                (string) ($verification['reason'] ?? 'INVALID_OTP'),
                (string) $supervisorId
            );
        }

        // OTP succeeded — release the reserved failure slot
        $this->otpService->releaseAttemptSlot($cashierId, $supervisorId);

        $approval = PosSupervisorApproval::query()->create([
            'setting_id' => $settingId,
            'action_type' => $actionType,
            'target_type' => 'pos_session',
            'target_id' => $targetSessionId,
            'requested_by' => $cashierId,
            'approved_by' => $supervisor->id,
            'approval_result' => PosSupervisorApproval::RESULT_APPROVED,
            'authorization_method' => PosSupervisorApproval::METHOD_OTP,
            'reason' => null,
            'context_snapshot' => [
                'supervisor_id' => $supervisorId,
                'amount' => round($amount, 2),
                'authorization_method' => PosSupervisorApproval::METHOD_OTP,
            ],
            'occurred_at' => now(),
        ]);

        return [
            'approval_id' => (int) $approval->id,
            'approved' => true,
            'approved_by' => (int) $supervisor->id,
            'approval_result' => PosSupervisorApproval::RESULT_APPROVED,
            'authorization_method' => PosSupervisorApproval::METHOD_OTP,
            'reason' => null,
        ];
    }
}
