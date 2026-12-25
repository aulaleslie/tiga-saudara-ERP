<?php

namespace Modules\Pos\Services;

use App\Services\Reports\SaleByProductCategoryTreeResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\People\Entities\Customer;
use Modules\Product\Entities\Product;

class PosTransactionFilterOptionService
{
    public const MIN_QUERY_LENGTH = 2;

    public const OPTION_LIMIT = 25;

    public const BUNDLE_SNAPSHOT_CHUNK_SIZE = 100;

    public const VALID_TYPES = ['customer', 'product', 'category'];

    public function __construct(
        private readonly SaleByProductCategoryTreeResolver $categoryTreeResolver,
        private readonly ?PosTransactionJsonPredicateHelper $jsonHelper = null
    ) {}

    /**
     * Search bounded selector options and/or resolve labels for selected IDs.
     *
     * @param  array<int, int>  $selectedIds
     * @return array{
     *     type: string,
     *     options: array<int, array<string, mixed>>,
     *     has_more: bool,
     *     selected: array<int, array<string, mixed>>
     * }
     */
    public function lookup(int $settingId, string $type, string $rawQuery = '', array $selectedIds = []): array
    {
        $query = trim($rawQuery);
        $selectedIds = array_values(array_unique(array_filter(
            array_map('intval', $selectedIds),
            fn (int $id) => $id > 0
        )));

        return match ($type) {
            'customer' => $this->lookupCustomers($settingId, $query, $selectedIds),
            'product' => $this->lookupProducts($settingId, $query, $selectedIds),
            'category' => $this->lookupCategories($settingId, $query, $selectedIds),
            default => [
                'type' => $type,
                'options' => [],
                'has_more' => false,
                'selected' => [],
            ],
        };
    }

    /**
     * @param  array<int, int>  $selectedIds
     * @return array<string, mixed>
     */
    private function lookupCustomers(int $settingId, string $query, array $selectedIds): array
    {
        $options = [];
        $hasMore = false;

        if (mb_strlen($query, 'UTF-8') >= self::MIN_QUERY_LENGTH) {
            $tokens = $this->tokenize($query);
            $builder = Customer::query()
                ->select(['customers.id', 'customers.customer_name', 'customers.contact_name'])
                ->whereExists(function ($sub) use ($settingId) {
                    $sub->selectRaw('1')
                        ->from('pos_transactions as pt')
                        ->where('pt.setting_id', $settingId)
                        ->whereColumn('pt.customer_id', 'customers.id');
                });

            foreach ($tokens as $token) {
                $pattern = $this->toLikePattern($token);
                $builder->where(function (Builder $sub) use ($pattern) {
                    $sub->whereRaw("LOWER(customers.customer_name) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhere(function (Builder $contactQ) use ($pattern) {
                            $contactQ->whereNotNull('customers.contact_name')
                                ->whereRaw("LOWER(customers.contact_name) LIKE ? ESCAPE '!'", [$pattern]);
                        });
                });
            }

            $rows = $builder
                ->orderBy('customers.customer_name')
                ->limit(self::OPTION_LIMIT + 1)
                ->get();

            if ($rows->count() > self::OPTION_LIMIT) {
                $hasMore = true;
                $rows = $rows->take(self::OPTION_LIMIT);
            }

            $options = $rows->map(fn (Customer $customer) => [
                'id' => (int) $customer->id,
                'label' => (string) $customer->customer_name,
                'sublabel' => (! empty($customer->contact_name) && $customer->contact_name !== $customer->customer_name)
                    ? (string) $customer->contact_name
                    : null,
            ])->values()->all();
        }

        $selected = [];
        if ($selectedIds !== []) {
            $found = Customer::query()
                ->select(['customers.id', 'customers.customer_name'])
                ->whereIn('customers.id', $selectedIds)
                ->whereExists(function ($sub) use ($settingId) {
                    $sub->selectRaw('1')
                        ->from('pos_transactions as pt')
                        ->where('pt.setting_id', $settingId)
                        ->whereColumn('pt.customer_id', 'customers.id');
                })
                ->get()
                ->keyBy('id');

            foreach ($selectedIds as $id) {
                if ($found->has($id)) {
                    $selected[] = [
                        'id' => $id,
                        'label' => (string) $found->get($id)->customer_name,
                        'missing' => false,
                    ];
                } else {
                    $selected[] = [
                        'id' => $id,
                        'label' => "Pelanggan #{$id}",
                        'missing' => true,
                    ];
                }
            }
        }

        return [
            'type' => 'customer',
            'options' => $options,
            'has_more' => $hasMore,
            'selected' => $selected,
        ];
    }

    /**
     * @param  array<int, int>  $selectedIds
     * @return array<string, mixed>
     */
    private function lookupProducts(int $settingId, string $query, array $selectedIds): array
    {
        $options = [];
        $hasMore = false;

        if (mb_strlen($query, 'UTF-8') >= self::MIN_QUERY_LENGTH) {
            $tokens = $this->tokenize($query);
            $matchedById = [];

            // 1a. Bounded SQL query over current products represented on ordinary transaction lines
            $directProdQuery = Product::query()
                ->select(['products.id', 'products.product_name', 'products.product_code'])
                ->whereExists(function ($sub) use ($settingId) {
                    $sub->selectRaw('1')
                        ->from('pos_transaction_lines as ptl')
                        ->join('pos_transactions as pt', 'pt.id', '=', 'ptl.pos_transaction_id')
                        ->where('pt.setting_id', $settingId)
                        ->whereColumn('ptl.product_id', 'products.id');
                });

            $this->applyProductTokenFilter($directProdQuery, $tokens);

            $currentMatches = $directProdQuery
                ->orderBy('products.product_name')
                ->limit(self::OPTION_LIMIT + 1)
                ->get();

            foreach ($currentMatches as $product) {
                $pid = (int) $product->id;
                $matchedById[$pid] = [
                    'id' => $pid,
                    'label' => (string) $product->product_name,
                    'sublabel' => $product->product_code ? (string) $product->product_code : null,
                ];
            }

            // 1b. Bounded SQL query over current products represented as persisted nonempty bundle components
            if (count($matchedById) <= self::OPTION_LIMIT) {
                $bundleProductIds = array_values(array_diff(
                    $this->collectRepresentedBundleComponentProductIds($settingId),
                    array_keys($matchedById)
                ));
                if ($bundleProductIds !== []) {
                    foreach (array_chunk($bundleProductIds, 500) as $idChunk) {
                        $remaining = (self::OPTION_LIMIT + 1) - count($matchedById);
                        if ($remaining <= 0) {
                            break;
                        }
                        $bundleProdQuery = Product::query()
                            ->select(['products.id', 'products.product_name', 'products.product_code'])
                            ->whereIn('products.id', $idChunk);

                        $this->applyProductTokenFilter($bundleProdQuery, $tokens);

                        foreach ($bundleProdQuery->orderBy('products.product_name')->limit($remaining)->get() as $product) {
                            $pid = (int) $product->id;
                            $matchedById[$pid] = [
                                'id' => $pid,
                                'label' => (string) $product->product_name,
                                'sublabel' => $product->product_code ? (string) $product->product_code : null,
                            ];
                        }
                    }
                }
            }

            // 2. Bounded SQL fallback for renamed/deleted products matching saved line snapshots
            if (count($matchedById) <= self::OPTION_LIMIT) {
                $snapshotQuery = DB::table('pos_transaction_lines as ptl')
                    ->join('pos_transactions as pt', 'pt.id', '=', 'ptl.pos_transaction_id')
                    ->leftJoin('products as p', 'p.id', '=', 'ptl.product_id')
                    ->where('pt.setting_id', $settingId)
                    ->whereNotNull('ptl.product_id')
                    ->select([
                        'ptl.product_id',
                        DB::raw('MAX(p.product_name) as current_name'),
                        DB::raw('MAX(p.product_code) as current_code'),
                        DB::raw('MAX(ptl.product_name_snapshot) as snap_name'),
                        DB::raw('MAX(ptl.product_code_snapshot) as snap_code'),
                    ])
                    ->groupBy('ptl.product_id');

                foreach ($tokens as $token) {
                    $pattern = $this->toLikePattern($token);
                    $snapshotQuery->where(function ($sub) use ($pattern) {
                        $sub->whereRaw("LOWER(ptl.product_name_snapshot) LIKE ? ESCAPE '!'", [$pattern])
                            ->orWhere(function ($codeQ) use ($pattern) {
                                $codeQ->whereNotNull('ptl.product_code_snapshot')
                                    ->whereRaw("LOWER(ptl.product_code_snapshot) LIKE ? ESCAPE '!'", [$pattern]);
                            });
                    });
                }

                if ($matchedById !== []) {
                    $snapshotQuery->whereNotIn('ptl.product_id', array_keys($matchedById));
                }

                $snapRows = $snapshotQuery
                    ->limit(self::OPTION_LIMIT + 1)
                    ->get();

                foreach ($snapRows as $row) {
                    $pid = (int) $row->product_id;
                    if ($pid <= 0 || isset($matchedById[$pid])) {
                        continue;
                    }
                    $label = $row->current_name ?: ($row->snap_name ?: "Produk #{$pid}");
                    $code = $row->current_code ?: $row->snap_code;
                    $matchedById[$pid] = [
                        'id' => $pid,
                        'label' => (string) $label,
                        'sublabel' => is_string($code) && trim($code) !== '' ? trim($code) : null,
                    ];
                }
            }

            // 3. Bounded SQL fallback for bundle-only component snapshots (renamed or deleted products)
            if (count($matchedById) <= self::OPTION_LIMIT) {
                $this->appendBundleComponentSnapshotMatches($settingId, $tokens, $matchedById);
            }

            $matched = array_values($matchedById);
            usort($matched, fn (array $a, array $b) => strcasecmp($a['label'], $b['label']));

            if (count($matched) > self::OPTION_LIMIT) {
                $hasMore = true;
                $matched = array_slice($matched, 0, self::OPTION_LIMIT);
            }

            $options = $matched;
        }

        $selected = [];
        if ($selectedIds !== []) {
            // Check representation ONLY for the requested selectedIds using separate ordinary & bundle paths
            $representedCurrent = Product::query()
                ->select(['products.id', 'products.product_name', 'products.product_code'])
                ->whereIn('products.id', $selectedIds)
                ->whereExists(function ($sub) use ($settingId) {
                    $sub->selectRaw('1')
                        ->from('pos_transaction_lines as ptl')
                        ->join('pos_transactions as pt', 'pt.id', '=', 'ptl.pos_transaction_id')
                        ->where('pt.setting_id', $settingId)
                        ->whereColumn('ptl.product_id', 'products.id');
                })
                ->get()
                ->keyBy('id');

            $remainingSelected = array_values(array_diff(
                $selectedIds,
                $representedCurrent->keys()->map(fn ($id) => (int) $id)->all()
            ));

            if ($remainingSelected !== []) {
                $bundleProductSet = array_flip($this->collectRepresentedBundleComponentProductIds($settingId));
                $bundleSelectedIds = array_values(array_filter(
                    $remainingSelected,
                    fn (int $id) => isset($bundleProductSet[$id])
                ));
                if ($bundleSelectedIds !== []) {
                    $bundleCurrent = Product::query()
                        ->select(['products.id', 'products.product_name', 'products.product_code'])
                        ->whereIn('products.id', $bundleSelectedIds)
                        ->get()
                        ->keyBy('id');
                    foreach ($bundleCurrent as $id => $prod) {
                        $representedCurrent->put((int) $id, $prod);
                    }
                }
            }

            $unresolvedIds = array_values(array_diff($selectedIds, $representedCurrent->keys()->map(fn ($id) => (int) $id)->all()));
            $snapshotFallbacks = [];
            if ($unresolvedIds !== []) {
                $directSnaps = DB::table('pos_transaction_lines as ptl')
                    ->join('pos_transactions as pt', 'pt.id', '=', 'ptl.pos_transaction_id')
                    ->where('pt.setting_id', $settingId)
                    ->whereIn('ptl.product_id', $unresolvedIds)
                    ->select([
                        'ptl.product_id',
                        DB::raw('MAX(ptl.product_name_snapshot) as snap_name'),
                        DB::raw('MAX(ptl.product_code_snapshot) as snap_code'),
                    ])
                    ->groupBy('ptl.product_id')
                    ->get();

                foreach ($directSnaps as $snap) {
                    $pid = (int) $snap->product_id;
                    $snapshotFallbacks[$pid] = [
                        'name' => is_string($snap->snap_name) && trim($snap->snap_name) !== '' ? trim($snap->snap_name) : null,
                        'code' => is_string($snap->snap_code) && trim($snap->snap_code) !== '' ? trim($snap->snap_code) : null,
                    ];
                }

                $stillUnresolved = array_values(array_diff($unresolvedIds, array_keys($snapshotFallbacks)));
                if ($stillUnresolved !== []) {
                    $wantedSet = array_flip($stillUnresolved);
                    foreach ($stillUnresolved as $targetPid) {
                        if (isset($snapshotFallbacks[$targetPid])) {
                            continue;
                        }

                        $rawMeta = DB::table('pos_transaction_lines as ptl')
                            ->join('pos_transactions as pt', 'pt.id', '=', 'ptl.pos_transaction_id')
                            ->where('pt.setting_id', $settingId)
                            ->where(function ($sub) use ($targetPid) {
                                $this->jsonHelper()->orWhereBundleComponentProductIdIn($sub, 'ptl.line_meta', [$targetPid]);
                            })
                            ->limit(1)
                            ->value('ptl.line_meta');

                        $meta = is_string($rawMeta) ? json_decode($rawMeta, true) : null;
                        if (! is_array($meta) || empty($meta['bundle_items']) || ! is_array($meta['bundle_items'])) {
                            continue;
                        }

                        foreach ($meta['bundle_items'] as $comp) {
                            if (! is_array($comp)) {
                                continue;
                            }
                            $pid = (int) ($comp['product_id'] ?? 0);
                            if (isset($wantedSet[$pid]) && ! isset($snapshotFallbacks[$pid])) {
                                $name = $comp['product_name'] ?? $comp['name'] ?? null;
                                $code = $comp['product_code'] ?? $comp['code'] ?? null;
                                $snapshotFallbacks[$pid] = [
                                    'name' => is_string($name) && trim($name) !== '' ? trim($name) : null,
                                    'code' => is_string($code) && trim($code) !== '' ? trim($code) : null,
                                ];
                            }
                        }
                    }
                }
            }

            foreach ($selectedIds as $id) {
                if ($representedCurrent->has($id)) {
                    $current = $representedCurrent->get($id);
                    $selected[] = [
                        'id' => $id,
                        'label' => (string) $current->product_name,
                        'sublabel' => $current->product_code ? (string) $current->product_code : null,
                        'missing' => false,
                    ];
                } elseif (isset($snapshotFallbacks[$id])) {
                    $selected[] = [
                        'id' => $id,
                        'label' => (string) ($snapshotFallbacks[$id]['name'] ?? "Produk #{$id}"),
                        'sublabel' => $snapshotFallbacks[$id]['code'],
                        'missing' => false,
                    ];
                } else {
                    $selected[] = [
                        'id' => $id,
                        'label' => "Produk #{$id}",
                        'missing' => true,
                    ];
                }
            }
        }

        return [
            'type' => 'product',
            'options' => $options,
            'has_more' => $hasMore,
            'selected' => $selected,
        ];
    }

    /**
     * @param  array<int, int>  $selectedIds
     * @return array<string, mixed>
     */
    private function lookupCategories(int $settingId, string $query, array $selectedIds): array
    {
        $needsSearch = mb_strlen($query, 'UTF-8') >= self::MIN_QUERY_LENGTH;
        $needsSelected = $selectedIds !== [];

        if (! $needsSearch && ! $needsSelected) {
            return [
                'type' => 'category',
                'options' => [],
                'has_more' => false,
                'selected' => [],
            ];
        }

        // Build separate scoped leaf category candidates for ordinary lines and nonempty bundle components,
        // then combine and deduplicate before resolving ancestor paths.
        $directCategoryIds = DB::table('pos_transaction_lines as ptl')
            ->join('pos_transactions as pt', 'pt.id', '=', 'ptl.pos_transaction_id')
            ->join('products as p', 'p.id', '=', 'ptl.product_id')
            ->where('pt.setting_id', $settingId)
            ->whereNotNull('p.category_id')
            ->distinct()
            ->pluck('p.category_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->all();

        $bundleCategoryIds = [];
        $bundleComponentProductIds = $this->collectRepresentedBundleComponentProductIds($settingId);
        if ($bundleComponentProductIds !== []) {
            foreach (array_chunk($bundleComponentProductIds, 500) as $idChunk) {
                $chunkCatIds = DB::table('products')
                    ->whereIn('id', $idChunk)
                    ->whereNotNull('category_id')
                    ->distinct()
                    ->pluck('category_id')
                    ->map(fn ($id) => (int) $id)
                    ->filter(fn (int $id) => $id > 0)
                    ->all();
                foreach ($chunkCatIds as $catId) {
                    $bundleCategoryIds[] = $catId;
                }
            }
        }

        $leafCategoryIds = array_values(array_unique(array_merge($directCategoryIds, $bundleCategoryIds)));

        $candidateCategoryIds = $this->expandWithAncestors($leafCategoryIds);
        $pathLabels = $candidateCategoryIds !== []
            ? $this->categoryTreeResolver->buildPathLabels($candidateCategoryIds)
            : [];

        $options = [];
        $hasMore = false;

        if ($needsSearch && $pathLabels !== []) {
            $tokens = $this->tokenize($query);
            $matched = [];

            foreach ($pathLabels as $categoryId => $displayPath) {
                $lowerPath = mb_strtolower($displayPath, 'UTF-8');
                $allTokensMatch = true;
                foreach ($tokens as $token) {
                    if (! str_contains($lowerPath, mb_strtolower($token, 'UTF-8'))) {
                        $allTokensMatch = false;
                        break;
                    }
                }

                if ($allTokensMatch) {
                    $matched[] = [
                        'id' => (int) $categoryId,
                        'label' => $displayPath,
                    ];
                }
            }

            usort($matched, fn (array $a, array $b) => strcasecmp($a['label'], $b['label']));

            if (count($matched) > self::OPTION_LIMIT) {
                $hasMore = true;
                $matched = array_slice($matched, 0, self::OPTION_LIMIT);
            }

            $options = $matched;
        }

        $selected = [];
        if ($needsSelected) {
            $candidateSet = array_flip($candidateCategoryIds);
            foreach ($selectedIds as $id) {
                if (isset($candidateSet[$id]) && isset($pathLabels[$id])) {
                    $selected[] = [
                        'id' => $id,
                        'label' => $pathLabels[$id],
                        'missing' => false,
                    ];
                } else {
                    $selected[] = [
                        'id' => $id,
                        'label' => "Kategori #{$id}",
                        'missing' => true,
                    ];
                }
            }
        }

        return [
            'type' => 'category',
            'options' => $options,
            'has_more' => $hasMore,
            'selected' => $selected,
        ];
    }

    /**
     * Apply tokenized name/code LIKE predicates to a Product query.
     *
     * @param  array<int, string>  $tokens
     */
    private function applyProductTokenFilter(Builder $query, array $tokens): void
    {
        foreach ($tokens as $token) {
            $pattern = $this->toLikePattern($token);
            $query->where(function (Builder $sub) use ($pattern) {
                $sub->whereRaw("LOWER(products.product_name) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhere(function (Builder $codeQ) use ($pattern) {
                        $codeQ->whereNotNull('products.product_code')
                            ->whereRaw("LOWER(products.product_code) LIKE ? ESCAPE '!'", [$pattern]);
                    });
            });
        }
    }

    /**
     * Collect distinct positive product IDs from nonempty persisted bundle_items arrays
     * within the current setting, without scanning ordinary lines or hydrating full line_meta.
     *
     * @return array<int, int>
     */
    private function collectRepresentedBundleComponentProductIds(int $settingId): array
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $rows = DB::select(
                "SELECT DISTINCT CAST(json_extract(bi.value, '$.product_id') AS INTEGER) AS product_id
                 FROM pos_transaction_lines AS ptl
                 JOIN pos_transactions AS pt ON pt.id = ptl.pos_transaction_id
                 JOIN json_each(ptl.line_meta, '$.bundle_items') AS bi
                 WHERE pt.setting_id = ?
                   AND ptl.line_meta IS NOT NULL
                   AND json_valid(ptl.line_meta)
                   AND json_type(ptl.line_meta, '$.bundle_items') = 'array'
                   AND json_array_length(ptl.line_meta, '$.bundle_items') > 0
                   AND json_extract(bi.value, '$.product_id') IS NOT NULL",
                [$settingId]
            );

            $ids = [];
            foreach ($rows as $row) {
                $pid = (int) ($row->product_id ?? 0);
                if ($pid > 0) {
                    $ids[$pid] = true;
                }
            }

            return array_keys($ids);
        }

        // MySQL / MariaDB: extract ONLY the distinct JSON arrays of component product_ids
        // from lines that actually have a nonempty bundle_items array.
        $rows = DB::select(
            "SELECT DISTINCT JSON_EXTRACT(ptl.line_meta, '$.bundle_items[*].product_id') AS component_ids
             FROM pos_transaction_lines AS ptl
             JOIN pos_transactions AS pt ON pt.id = ptl.pos_transaction_id
             WHERE pt.setting_id = ?
               AND ptl.line_meta IS NOT NULL
               AND JSON_VALID(ptl.line_meta)
               AND JSON_TYPE(JSON_EXTRACT(ptl.line_meta, '$.bundle_items')) = 'ARRAY'
               AND JSON_LENGTH(JSON_EXTRACT(ptl.line_meta, '$.bundle_items')) > 0",
            [$settingId]
        );

        $ids = [];
        foreach ($rows as $row) {
            if (! is_string($row->component_ids) || $row->component_ids === '') {
                continue;
            }
            $decoded = json_decode($row->component_ids, true);
            if (! is_array($decoded)) {
                continue;
            }
            foreach ($decoded as $val) {
                $pid = (int) $val;
                if ($pid > 0) {
                    $ids[$pid] = true;
                }
            }
        }

        return array_keys($ids);
    }

    /**
     * Bounded lookup over persisted bundle component snapshots (covers renamed or deleted bundle-only components).
     *
     * @param  array<int, string>  $tokens
     * @param  array<int, array<string, mixed>>  $matchedById
     */
    private function appendBundleComponentSnapshotMatches(int $settingId, array $tokens, array &$matchedById): void
    {
        $remaining = (self::OPTION_LIMIT + 1) - count($matchedById);
        if ($remaining <= 0) {
            return;
        }

        $driver = DB::connection()->getDriverName();
        $componentCandidates = [];

        if ($driver === 'sqlite') {
            $sql = "
                SELECT
                    CAST(json_extract(bi.value, '$.product_id') AS INTEGER) AS product_id,
                    MAX(COALESCE(json_extract(bi.value, '$.product_name'), json_extract(bi.value, '$.name'))) AS snap_name,
                    MAX(COALESCE(json_extract(bi.value, '$.product_code'), json_extract(bi.value, '$.code'))) AS snap_code
                FROM pos_transaction_lines AS ptl
                JOIN pos_transactions AS pt ON pt.id = ptl.pos_transaction_id
                JOIN json_each(ptl.line_meta, '$.bundle_items') AS bi
                WHERE pt.setting_id = ?
                  AND ptl.line_meta IS NOT NULL
                  AND json_valid(ptl.line_meta)
                  AND json_type(ptl.line_meta, '$.bundle_items') = 'array'
                  AND json_extract(bi.value, '$.product_id') IS NOT NULL
                  AND CAST(json_extract(bi.value, '$.product_id') AS INTEGER) > 0
            ";
            $bindings = [$settingId];

            foreach ($tokens as $token) {
                $pattern = $this->toLikePattern($token);
                $sql .= " AND (
                    (json_type(bi.value, '$.product_name') = 'text' AND LOWER(json_extract(bi.value, '$.product_name')) LIKE ? ESCAPE '!')
                    OR (json_type(bi.value, '$.name') = 'text' AND LOWER(json_extract(bi.value, '$.name')) LIKE ? ESCAPE '!')
                    OR (json_type(bi.value, '$.product_code') = 'text' AND LOWER(json_extract(bi.value, '$.product_code')) LIKE ? ESCAPE '!')
                    OR (json_type(bi.value, '$.code') = 'text' AND LOWER(json_extract(bi.value, '$.code')) LIKE ? ESCAPE '!')
                )";
                array_push($bindings, $pattern, $pattern, $pattern, $pattern);
            }

            if ($matchedById !== []) {
                $existingIds = array_keys($matchedById);
                $placeholders = implode(', ', array_fill(0, count($existingIds), '?'));
                $sql .= " AND CAST(json_extract(bi.value, '$.product_id') AS INTEGER) NOT IN ({$placeholders})";
                $bindings = array_merge($bindings, $existingIds);
            }

            $sql .= ' GROUP BY CAST(json_extract(bi.value, \'$.product_id\') AS INTEGER) LIMIT ?';
            $bindings[] = $remaining;

            foreach (DB::select($sql, $bindings) as $row) {
                $pid = (int) $row->product_id;
                if ($pid > 0 && ! isset($matchedById[$pid])) {
                    $componentCandidates[$pid] = [
                        'name' => is_string($row->snap_name) && trim($row->snap_name) !== '' ? trim($row->snap_name) : null,
                        'code' => is_string($row->snap_code) && trim($row->snap_code) !== '' ? trim($row->snap_code) : null,
                    ];
                }
            }
        } else {
            // MySQL / MariaDB: pre-filter matching bundle lines in SQL using field-scoped JSON_SEARCH
            // and scan in bounded keyset chunks until enough distinct components are collected or history is exhausted.
            $componentCandidates = $this->collectBundleComponentSnapshotCandidatesChunked(
                $settingId,
                $tokens,
                array_keys($matchedById),
                $remaining,
                self::BUNDLE_SNAPSHOT_CHUNK_SIZE
            );
        }

        if ($componentCandidates === []) {
            return;
        }

        $currentProducts = Product::query()
            ->whereIn('id', array_keys($componentCandidates))
            ->get(['id', 'product_name', 'product_code'])
            ->keyBy('id');

        foreach ($componentCandidates as $pid => $snap) {
            $current = $currentProducts->get($pid);
            $label = $current ? (string) $current->product_name : ($snap['name'] ?? "Produk #{$pid}");
            $code = $current ? $current->product_code : $snap['code'];
            $matchedById[$pid] = [
                'id' => $pid,
                'label' => $label,
                'sublabel' => is_string($code) && trim($code) !== '' ? trim($code) : null,
            ];
        }
    }

    /**
     * Keyset-chunked scanner over SQL-filtered bundle lines used on MySQL/MariaDB so repeated
     * rows for one component never hide older distinct components or under-report has_more.
     *
     * @param  array<int, string>  $tokens
     * @param  array<int, int>  $excludeProductIds
     * @return array<int, array{name: ?string, code: ?string}>
     */
    public function collectBundleComponentSnapshotCandidatesChunked(
        int $settingId,
        array $tokens,
        array $excludeProductIds,
        int $remaining,
        int $chunkSize = self::BUNDLE_SNAPSHOT_CHUNK_SIZE
    ): array {
        if ($remaining <= 0 || $chunkSize <= 0) {
            return [];
        }

        $candidates = [];
        $excludedSet = array_flip($excludeProductIds);
        $lastLineId = null;

        while (count($candidates) < $remaining) {
            $bundleQuery = DB::table('pos_transaction_lines as ptl')
                ->join('pos_transactions as pt', 'pt.id', '=', 'ptl.pos_transaction_id')
                ->where('pt.setting_id', $settingId)
                ->select(['ptl.id', 'ptl.line_meta'])
                ->orderByDesc('ptl.id')
                ->limit($chunkSize);

            if ($lastLineId !== null) {
                $bundleQuery->where('ptl.id', '<', $lastLineId);
            }

            foreach ($tokens as $token) {
                $pattern = $this->toLikePattern($token);
                $bundleQuery->where(function ($sub) use ($pattern) {
                    $this->jsonHelper()->orWhereBundleComponentSnapshotLike($sub, 'ptl.line_meta', $pattern);
                });
            }

            $rows = $bundleQuery->get();
            if ($rows->isEmpty()) {
                break;
            }

            foreach ($rows as $row) {
                $lastLineId = (int) $row->id;
                $meta = is_string($row->line_meta) ? json_decode($row->line_meta, true) : null;
                if (! is_array($meta) || empty($meta['bundle_items']) || ! is_array($meta['bundle_items'])) {
                    continue;
                }

                foreach ($meta['bundle_items'] as $comp) {
                    if (! is_array($comp)) {
                        continue;
                    }
                    $pid = (int) ($comp['product_id'] ?? 0);
                    if ($pid <= 0 || isset($excludedSet[$pid]) || isset($candidates[$pid])) {
                        continue;
                    }
                    $name = $comp['product_name'] ?? $comp['name'] ?? null;
                    $code = $comp['product_code'] ?? $comp['code'] ?? null;
                    $haystack = mb_strtolower(trim((string) $name . ' ' . (string) $code), 'UTF-8');

                    $allMatch = true;
                    foreach ($tokens as $token) {
                        if (! str_contains($haystack, mb_strtolower($token, 'UTF-8'))) {
                            $allMatch = false;
                            break;
                        }
                    }

                    if ($allMatch) {
                        $candidates[$pid] = [
                            'name' => is_string($name) && trim($name) !== '' ? trim($name) : null,
                            'code' => is_string($code) && trim($code) !== '' ? trim($code) : null,
                        ];
                        if (count($candidates) >= $remaining) {
                            return $candidates;
                        }
                    }
                }
            }

            if ($rows->count() < $chunkSize) {
                break;
            }
        }

        return $candidates;
    }

    private function jsonHelper(): PosTransactionJsonPredicateHelper
    {
        return $this->jsonHelper ?? app(PosTransactionJsonPredicateHelper::class);
    }

    /**
     * Expand leaf category IDs upward to include all ancestors (cycle-safe, deduplicated).
     *
     * @param  array<int, int>  $seedIds
     * @return array<int, int>
     */
    private function expandWithAncestors(array $seedIds): array
    {
        if ($seedIds === []) {
            return [];
        }

        $categories = DB::table('categories')
            ->select('id', 'parent_id')
            ->get()
            ->keyBy('id');

        $visited = [];
        foreach ($seedIds as $seedId) {
            $cursor = (int) $seedId;
            while ($cursor > 0 && $categories->has($cursor) && ! isset($visited[$cursor])) {
                $visited[$cursor] = true;
                $parentId = $categories->get($cursor)->parent_id;
                $cursor = $parentId !== null ? (int) $parentId : 0;
            }
        }

        $result = array_keys($visited);
        sort($result, SORT_NUMERIC);

        return $result;
    }

    /**
     * @return array<int, string>
     */
    private function tokenize(string $input): array
    {
        $tokens = preg_split('/\s+/u', trim($input), -1, PREG_SPLIT_NO_EMPTY);

        return is_array($tokens) ? $tokens : [];
    }

    private function toLikePattern(string $token): string
    {
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $token);

        return '%' . mb_strtolower($escaped, 'UTF-8') . '%';
    }
}
