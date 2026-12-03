<?php

namespace Modules\Pos\Services;

use App\Models\User;

class PosSupervisorSearchService
{
    private readonly PosActionApprovalPolicyService $policyService;

    public function __construct(?PosActionApprovalPolicyService $policyService = null)
    {
        $this->policyService = $policyService ?? app(PosActionApprovalPolicyService::class);
    }

    /**
     * Search for eligible supervisors (active, confirmed TOTP, store membership, action permissions).
     *
     * @return array{
     *     query:string,
     *     action_type:string,
     *     results:array<int, array{id:int, name:string, email:string}>,
     *     meta:array{limit:int,result_count:int}
     * }
     */
    public function search(int $settingId, string $query = '', int $limit = 10, ?string $actionType = null): array
    {
        $normalizedQuery = trim($query);
        $safeLimit = max(1, min(20, $limit));
        $effectiveAction = ($actionType !== null && trim($actionType) !== '')
            ? strtoupper(trim($actionType))
            : PosActionApprovalPolicyService::ACTION_SAFE_DROP;

        $this->policyService->assertSupportedAction($effectiveAction, true);

        $rows = User::query()
            ->with(['roles.permissions', 'permissions'])
            ->where('is_active', true)
            ->whereNotNull('two_factor_secret')
            ->where('two_factor_secret', '!=', '')
            ->whereNotNull('two_factor_confirmed_at')
            ->when($normalizedQuery !== '', function ($queryBuilder) use ($normalizedQuery) {
                $queryBuilder->where(function ($subQuery) use ($normalizedQuery) {
                    $subQuery->where('name', 'like', '%' . $normalizedQuery . '%')
                        ->orWhere('email', 'like', '%' . $normalizedQuery . '%');
                });
            })
            ->orderBy('name')
            ->orderBy('email')
            ->orderBy('id')
            ->get(['id', 'name', 'email', 'is_active', 'two_factor_secret', 'two_factor_confirmed_at']);

        // Filter eligibility BEFORE applying the result limit so ineligible earlier matches do not hide eligible supervisors.
        $eligible = [];
        foreach ($rows as $user) {
            if (! $this->policyService->canApproveActionWithOtp($user, $effectiveAction, $settingId, true)) {
                continue;
            }

            $eligible[] = [
                'id' => (int) $user->id,
                'name' => (string) $user->name,
                'email' => (string) $user->email,
            ];

            if (count($eligible) >= $safeLimit) {
                break;
            }
        }

        return [
            'query' => $query,
            'action_type' => $effectiveAction,
            'results' => $eligible,
            'meta' => [
                'limit' => $safeLimit,
                'result_count' => count($eligible),
            ],
        ];
    }
}
