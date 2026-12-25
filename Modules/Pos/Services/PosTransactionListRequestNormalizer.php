<?php

namespace Modules\Pos\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Modules\Pos\Entities\PosTransaction;

class PosTransactionListRequestNormalizer
{
    public const DATE_MODE_TODAY = 'today';

    public const DATE_MODE_ALL = 'all';

    public const DATE_MODE_RANGE = 'range';

    public const VALID_DATE_MODES = [
        self::DATE_MODE_TODAY,
        self::DATE_MODE_ALL,
        self::DATE_MODE_RANGE,
    ];

    public const VALID_STATUSES = [
        PosTransaction::STATUS_DRAFT,
        PosTransaction::STATUS_LOADED,
        PosTransaction::STATUS_COMPLETED,
        PosTransaction::STATUS_CANCELLED,
    ];

    public const MAX_QUERY_LENGTH = 200;

    public const MAX_IDENTITY_LENGTH = 255;

    public const MAX_SELECTION_COUNT = 100;

    public const DEFAULT_PER_PAGE = 20;

    public const ALLOWED_PER_PAGE = [10, 20, 50, 100];

    /**
     * Shared validation rules for both data requests and page URL bootstrap.
     *
     * @return array<string, array<int, mixed>>
     */
    private function buildValidationRules(?string $rawDateMode): array
    {
        $rules = [
            'status' => ['nullable', 'array'],
            'status.*' => ['string', Rule::in(self::VALID_STATUSES)],
            'owner_user_id' => ['nullable', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:' . self::MAX_QUERY_LENGTH],
            'identity' => ['nullable', 'string', 'max:' . self::MAX_IDENTITY_LENGTH],
            'customer_ids' => ['nullable', 'array', 'max:' . self::MAX_SELECTION_COUNT],
            'customer_ids.*' => ['integer', 'min:1'],
            'product_ids' => ['nullable', 'array', 'max:' . self::MAX_SELECTION_COUNT],
            'product_ids.*' => ['integer', 'min:1'],
            'category_ids' => ['nullable', 'array', 'max:' . self::MAX_SELECTION_COUNT],
            'category_ids.*' => ['integer', 'min:1'],
            'date_mode' => ['nullable', 'string', Rule::in(self::VALID_DATE_MODES)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', Rule::in(self::ALLOWED_PER_PAGE)],
        ];

        // Explicit today/all modes ignore stale date bounds; validate date_from/date_to only when range or omitted.
        if ($rawDateMode === null || $rawDateMode === self::DATE_MODE_RANGE) {
            $rules['date_from'] = ['nullable', 'date_format:Y-m-d'];
            $rules['date_to'] = ['nullable', 'date_format:Y-m-d'];
        }

        return $rules;
    }

    /**
     * Validate and normalize query parameters for GET /pos/transactions/data.
     *
     * @return array{
     *     ok: bool,
     *     status?: int,
     *     code?: string,
     *     message?: string,
     *     errors?: array<string, mixed>,
     *     filters?: array<string, mixed>,
     *     per_page?: int,
     *     page?: int
     * }
     */
    public function normalizeDataRequest(Request $request): array
    {
        $query = $request->query();
        $rawDateMode = isset($query['date_mode']) && is_string($query['date_mode'])
            ? trim($query['date_mode'])
            : null;
        $rawDateMode = $rawDateMode === '' ? null : $rawDateMode;

        $validator = Validator::make($query, $this->buildValidationRules($rawDateMode));

        if ($validator->fails()) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Parameter filter transaksi tidak valid.',
                'errors' => $validator->errors()->toArray(),
            ];
        }

        $validated = $validator->validated();
        $today = Carbon::now()->toDateString();

        $dateMode = $validated['date_mode'] ?? null;
        $dateFrom = null;
        $dateTo = null;
        $effectiveDateMode = self::DATE_MODE_ALL;

        if ($dateMode === self::DATE_MODE_TODAY) {
            $effectiveDateMode = self::DATE_MODE_TODAY;
            $dateFrom = $today;
            $dateTo = $today;
        } elseif ($dateMode === self::DATE_MODE_ALL) {
            $effectiveDateMode = self::DATE_MODE_ALL;
            $dateFrom = null;
            $dateTo = null;
        } elseif ($dateMode === self::DATE_MODE_RANGE) {
            $dateFrom = $this->normalizeNullableString($validated['date_from'] ?? null);
            $dateTo = $this->normalizeNullableString($validated['date_to'] ?? null);

            if ($dateFrom === null && $dateTo === null) {
                return [
                    'ok' => false,
                    'status' => 422,
                    'code' => 'INVALID_DATE_RANGE',
                    'message' => 'Rentang tanggal tidak valid: pilih minimal satu tanggal saat pembatasan tanggal diaktifkan.',
                ];
            }

            if ($dateFrom !== null && $dateTo !== null && $dateFrom > $dateTo) {
                return [
                    'ok' => false,
                    'status' => 422,
                    'code' => 'INVALID_DATE_RANGE',
                    'message' => 'Rentang tanggal tidak valid: date_from harus sebelum atau sama dengan date_to.',
                ];
            }

            $effectiveDateMode = self::DATE_MODE_RANGE;
        } else {
            // Legacy API compatibility: absent date_mode with bounds => explicit range; bare request => unbounded.
            $dateFrom = $this->normalizeNullableString($validated['date_from'] ?? null);
            $dateTo = $this->normalizeNullableString($validated['date_to'] ?? null);

            if ($dateFrom !== null && $dateTo !== null && $dateFrom > $dateTo) {
                return [
                    'ok' => false,
                    'status' => 422,
                    'code' => 'INVALID_DATE_RANGE',
                    'message' => 'Rentang tanggal tidak valid: date_from harus sebelum atau sama dengan date_to.',
                ];
            }

            if ($dateFrom !== null || $dateTo !== null) {
                $effectiveDateMode = self::DATE_MODE_RANGE;
            } else {
                $effectiveDateMode = self::DATE_MODE_ALL;
            }
        }

        $q = $this->normalizeNullableString($validated['q'] ?? null);
        $identity = $this->normalizeNullableString($validated['identity'] ?? null);

        $filters = [
            'status' => $this->normalizeStatuses($validated['status'] ?? []),
            'owner_user_id' => isset($validated['owner_user_id']) ? (int) $validated['owner_user_id'] : null,
            'q' => $q,
            'identity' => $identity,
            'customer_ids' => $this->normalizePositiveIds($validated['customer_ids'] ?? []),
            'product_ids' => $this->normalizePositiveIds($validated['product_ids'] ?? []),
            'category_ids' => $this->normalizePositiveIds($validated['category_ids'] ?? []),
            'date_mode' => $effectiveDateMode,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
        ];

        return [
            'ok' => true,
            'filters' => $filters,
            'per_page' => (int) ($validated['per_page'] ?? self::DEFAULT_PER_PAGE),
            'page' => (int) ($validated['page'] ?? 1),
        ];
    }

    /**
     * Build initial page bootstrap state from the index URL query,
     * reusing the data endpoint's validation rules so malformed links
     * report a clear validation error instead of silently broadening results.
     *
     * @return array{
     *     today: string,
     *     default_date_from: string,
     *     default_date_to: string,
     *     criteria: array<string, mixed>,
     *     page: int,
     *     bootstrap_error: string|null
     * }
     */
    public function normalizePageBootstrap(Request $request): array
    {
        $today = Carbon::now()->toDateString();
        $query = $request->query();
        $rawDateMode = isset($query['date_mode']) && is_string($query['date_mode'])
            ? trim($query['date_mode'])
            : null;
        $rawDateMode = $rawDateMode === '' ? null : $rawDateMode;

        $validator = Validator::make($query, $this->buildValidationRules($rawDateMode));
        if ($validator->fails()) {
            return [
                'today' => $today,
                'default_date_from' => $today,
                'default_date_to' => $today,
                'criteria' => [
                    'q' => is_string($query['q'] ?? null) ? trim($query['q']) : '',
                    'identity' => is_string($query['identity'] ?? null) ? trim($query['identity']) : '',
                    'status' => [],
                    'owner_user_id' => null,
                    'customer_ids' => [],
                    'product_ids' => [],
                    'category_ids' => [],
                    'date_range_enabled' => false,
                    'date_mode' => self::DATE_MODE_TODAY,
                    'date_from' => null,
                    'date_to' => null,
                ],
                'page' => 1,
                'per_page' => self::DEFAULT_PER_PAGE,
                'bootstrap_error' => 'Parameter filter pada URL tidak valid. Periksa kembali kriteria pencarian atau klik Reset.',
            ];
        }

        $validated = $validator->validated();
        $q = $this->normalizeNullableString($validated['q'] ?? null);
        $identity = $this->normalizeNullableString($validated['identity'] ?? null);
        $statuses = $this->normalizeStatuses($validated['status'] ?? []);
        $ownerUserId = isset($validated['owner_user_id']) ? (int) $validated['owner_user_id'] : null;
        $customerIds = $this->normalizePositiveIds($validated['customer_ids'] ?? []);
        $productIds = $this->normalizePositiveIds($validated['product_ids'] ?? []);
        $categoryIds = $this->normalizePositiveIds($validated['category_ids'] ?? []);
        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? self::DEFAULT_PER_PAGE);

        $hasHistoryCriteria = $this->hasHistorySearchCriteria([
            'q' => $q,
            'identity' => $identity,
            'status' => $statuses,
            'customer_ids' => $customerIds,
            'product_ids' => $productIds,
            'category_ids' => $categoryIds,
        ]);

        $dateModeParam = $validated['date_mode'] ?? null;
        $validDateFrom = $this->normalizeNullableString($validated['date_from'] ?? null);
        $validDateTo = $this->normalizeNullableString($validated['date_to'] ?? null);

        $bootstrapError = null;
        $dateRangeEnabled = false;
        $dateMode = self::DATE_MODE_TODAY;
        $dateFrom = null;
        $dateTo = null;
        $defaultDateFrom = $today;
        $defaultDateTo = $today;

        if ($dateModeParam === self::DATE_MODE_TODAY) {
            $dateMode = self::DATE_MODE_TODAY;
            $dateRangeEnabled = false;
        } elseif ($dateModeParam === self::DATE_MODE_ALL) {
            $dateMode = self::DATE_MODE_ALL;
            $dateRangeEnabled = false;
        } elseif ($dateModeParam === self::DATE_MODE_RANGE || ($dateModeParam === null && ($validDateFrom !== null || $validDateTo !== null))) {
            $dateMode = self::DATE_MODE_RANGE;
            $dateRangeEnabled = true;

            if ($validDateFrom === null && $validDateTo === null) {
                $bootstrapError = 'Rentang tanggal tidak valid: pilih minimal satu tanggal.';
            } elseif ($validDateFrom !== null && $validDateTo !== null && $validDateFrom > $validDateTo) {
                $bootstrapError = 'Rentang tanggal tidak valid: tanggal awal harus sebelum atau sama dengan tanggal akhir.';
            }

            $dateFrom = $validDateFrom;
            $dateTo = $validDateTo;
            $defaultDateFrom = $validDateFrom ?? '';
            $defaultDateTo = $validDateTo ?? '';
        } elseif ($hasHistoryCriteria) {
            $dateMode = self::DATE_MODE_ALL;
            $dateRangeEnabled = false;
        } else {
            $dateMode = self::DATE_MODE_TODAY;
            $dateRangeEnabled = false;
        }

        return [
            'today' => $today,
            'default_date_from' => $defaultDateFrom,
            'default_date_to' => $defaultDateTo,
            'criteria' => [
                'q' => $q ?? '',
                'identity' => $identity ?? '',
                'status' => $statuses,
                'owner_user_id' => $ownerUserId,
                'customer_ids' => $customerIds,
                'product_ids' => $productIds,
                'category_ids' => $categoryIds,
                'date_range_enabled' => $dateRangeEnabled,
                'date_mode' => $dateMode,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
            'page' => $page,
            'per_page' => $perPage,
            'bootstrap_error' => $bootstrapError,
        ];
    }

    /**
     * @param  array<string, mixed>  $criteria
     */
    public function hasHistorySearchCriteria(array $criteria): bool
    {
        $q = $this->normalizeNullableString($criteria['q'] ?? null);
        $identity = $this->normalizeNullableString($criteria['identity'] ?? null);
        $statuses = $criteria['status'] ?? [];
        $customerIds = $criteria['customer_ids'] ?? [];
        $productIds = $criteria['product_ids'] ?? [];
        $categoryIds = $criteria['category_ids'] ?? [];

        return $q !== null
            || $identity !== null
            || (is_array($statuses) && count($statuses) > 0)
            || (is_array($customerIds) && count($customerIds) > 0)
            || (is_array($productIds) && count($productIds) > 0)
            || (is_array($categoryIds) && count($categoryIds) > 0);
    }

    private function normalizeNullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = preg_replace('/^\s+|\s+$/u', '', $value);
        $trimmed = is_string($trimmed) ? $trimmed : trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @param  array<int, mixed>  $values
     * @return array<int, string>
     */
    private function normalizeStatuses(array $values): array
    {
        $normalized = [];
        foreach ($values as $value) {
            if (! is_string($value)) {
                continue;
            }
            $status = strtoupper(trim($value));
            if (in_array($status, self::VALID_STATUSES, true) && ! in_array($status, $normalized, true)) {
                $normalized[] = $status;
            }
        }

        return $normalized;
    }

    /**
     * @param  array<int, mixed>  $values
     * @return array<int, int>
     */
    private function normalizePositiveIds(array $values, ?int $limit = null): array
    {
        $normalized = [];
        foreach ($values as $value) {
            if (! is_numeric($value)) {
                continue;
            }
            $id = (int) $value;
            if ($id > 0 && ! in_array($id, $normalized, true)) {
                $normalized[] = $id;
                if ($limit !== null && count($normalized) >= $limit) {
                    break;
                }
            }
        }

        return $normalized;
    }
}
