<?php

namespace Modules\Pos\Services;

use App\Services\Reports\SaleByProductCategoryTreeResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Modules\Pos\Entities\PosTransaction;
use Modules\Product\Entities\ProductSerialNumber;

class PosTransactionListQuery
{
    public function __construct(
        private readonly PosTransactionJsonPredicateHelper $jsonHelper,
        private readonly SaleByProductCategoryTreeResolver $categoryTreeResolver
    ) {}

    /**
     * Build the scoped, filtered PosTransaction list query before pagination.
     *
     * @param  array<string, mixed>  $filters
     */
    public function build(int $settingId, array $filters = []): Builder
    {
        $query = PosTransaction::query()
            ->where('pos_transactions.setting_id', $settingId)
            ->with(['owner', 'customer']);

        if (! empty($filters['status']) && is_array($filters['status'])) {
            $query->whereIn('pos_transactions.status', $filters['status']);
        }

        if (! empty($filters['owner_user_id'])) {
            $query->where('pos_transactions.owner_user_id', (int) $filters['owner_user_id']);
        }

        if (! empty($filters['date_from'])) {
            $query->where(
                'pos_transactions.created_at',
                '>=',
                Carbon::createFromFormat('Y-m-d', (string) $filters['date_from'])->startOfDay()
            );
        }

        if (! empty($filters['date_to'])) {
            $query->where(
                'pos_transactions.created_at',
                '<=',
                Carbon::createFromFormat('Y-m-d', (string) $filters['date_to'])->endOfDay()
            );
        }

        $q = is_string($filters['q'] ?? null)
            ? (preg_replace('/^\s+|\s+$/u', '', $filters['q']) ?? trim($filters['q']))
            : '';
        if ($q !== '') {
            $this->applyKeywordSearch($query, $q);
        }

        $identity = is_string($filters['identity'] ?? null)
            ? (preg_replace('/^\s+|\s+$/u', '', $filters['identity']) ?? trim($filters['identity']))
            : '';
        if ($identity !== '') {
            $this->applyExactIdentitySearch($query, $identity);
        }

        $customerIds = $this->normalizeIds($filters['customer_ids'] ?? []);
        if ($customerIds !== []) {
            $query->whereIn('pos_transactions.customer_id', $customerIds);
        }

        $productIds = $this->normalizeIds($filters['product_ids'] ?? []);
        if ($productIds !== []) {
            $this->applyProductFilter($query, $productIds);
        }

        $categoryIds = $this->normalizeIds($filters['category_ids'] ?? []);
        if ($categoryIds !== []) {
            $this->applyCategoryFilter($query, $categoryIds);
        }

        return $query
            ->orderByDesc('pos_transactions.created_at')
            ->orderByDesc('pos_transactions.id');
    }

    /**
     * Split on Unicode whitespace, deduplicate case-insensitively, AND across tokens,
     * OR across supported text fields/items per token. Excludes barcode and serial fields.
     */
    private function applyKeywordSearch(Builder $query, string $rawKeyword): void
    {
        $rawTokens = preg_split('/\s+/u', trim($rawKeyword), -1, PREG_SPLIT_NO_EMPTY);
        if (! is_array($rawTokens) || $rawTokens === []) {
            return;
        }

        $tokens = [];
        $seen = [];
        foreach ($rawTokens as $token) {
            $lower = mb_strtolower($token, 'UTF-8');
            if (isset($seen[$lower])) {
                continue;
            }
            $seen[$lower] = true;
            $tokens[] = $token;
        }

        foreach ($tokens as $token) {
            $likePattern = $this->jsonHelper->toLikePattern($token);

            $query->where(function (Builder $tokenQ) use ($likePattern) {
                // 1. Transaction code
                $tokenQ->whereRaw("LOWER(pos_transactions.code) LIKE ? ESCAPE '!'", [$likePattern]);

                // 2. Completed checkout receipt number
                $tokenQ->orWhereExists(function ($sub) use ($likePattern) {
                    $sub->selectRaw('1')
                        ->from('pos_checkouts as pc')
                        ->whereColumn('pc.id', 'pos_transactions.completed_checkout_id')
                        ->whereNotNull('pc.receipt_number')
                        ->whereRaw("LOWER(pc.receipt_number) LIKE ? ESCAPE '!'", [$likePattern]);
                });

                $tokenQ->orWhereExists(function ($sub) use ($likePattern) {
                    $sub->selectRaw('1')
                        ->from('pos_checkouts as pc')
                        ->whereColumn('pc.pos_transaction_id', 'pos_transactions.id')
                        ->whereNotNull('pc.receipt_number')
                        ->whereRaw("LOWER(pc.receipt_number) LIKE ? ESCAPE '!'", [$likePattern]);
                });

                // 3. Customer name
                $tokenQ->orWhereHas('customer', function (Builder $customerQ) use ($likePattern) {
                    $customerQ->whereNotNull('customers.customer_name')
                        ->whereRaw("LOWER(customers.customer_name) LIKE ? ESCAPE '!'", [$likePattern]);
                });

                // 4. Transaction-level note
                $tokenQ->orWhereRaw("LOWER(pos_transactions.note) LIKE ? ESCAPE '!'", [$likePattern]);

                // 5. Transaction lines: saved/current product names & codes, bundle name, persisted/current component names & codes
                $tokenQ->orWhereHas('lines', function (Builder $lineQ) use ($likePattern) {
                    $lineQ->where(function (Builder $itemQ) use ($likePattern) {
                        $itemQ->whereRaw("LOWER(pos_transaction_lines.product_name_snapshot) LIKE ? ESCAPE '!'", [$likePattern])
                            ->orWhere(function (Builder $codeSnapQ) use ($likePattern) {
                                $codeSnapQ->whereNotNull('pos_transaction_lines.product_code_snapshot')
                                    ->whereRaw("LOWER(pos_transaction_lines.product_code_snapshot) LIKE ? ESCAPE '!'", [$likePattern]);
                            })
                            ->orWhereHas('product', function (Builder $prodQ) use ($likePattern) {
                                $prodQ->whereRaw("LOWER(products.product_name) LIKE ? ESCAPE '!'", [$likePattern])
                                    ->orWhereRaw("LOWER(products.product_code) LIKE ? ESCAPE '!'", [$likePattern]);
                            });

                        $this->jsonHelper->orWhereJsonScalarLike(
                            $itemQ,
                            'pos_transaction_lines.line_meta',
                            'bundle_name',
                            $likePattern
                        );

                        $this->jsonHelper->orWhereBundleComponentSnapshotLike(
                            $itemQ,
                            'pos_transaction_lines.line_meta',
                            $likePattern
                        );

                        $this->jsonHelper->orWhereBundleComponentProductMatches(
                            $itemQ,
                            'pos_transaction_lines.line_meta',
                            "LOWER(bp.product_name) LIKE ? ESCAPE '!' OR LOWER(bp.product_code) LIKE ? ESCAPE '!'",
                            [$likePattern, $likePattern]
                        );
                    });
                });
            });
        }
    }

    /**
     * Exact match against a complete barcode OR complete normalized serial attached to any
     * transaction item or persisted bundle component, without stock/saleable restrictions.
     */
    private function applyExactIdentitySearch(Builder $query, string $identity): void
    {
        $lowerBarcode = mb_strtolower($identity, 'UTF-8');
        $normalizedSerial = ProductSerialNumber::normalize($identity);
        $lowerSerial = mb_strtolower($normalizedSerial, 'UTF-8');

        $query->whereHas('lines', function (Builder $lineQ) use ($identity, $lowerBarcode, $normalizedSerial, $lowerSerial) {
            $lineQ->where(function (Builder $idQ) use ($identity, $lowerBarcode, $normalizedSerial, $lowerSerial) {
                // 1. Captured barcode on line_meta.barcode
                $this->jsonHelper->orWhereJsonScalarExactInsensitive(
                    $idQ,
                    'pos_transaction_lines.line_meta',
                    'barcode',
                    $identity
                );

                // 2. Current primary barcode or current unit-conversion barcode on line product
                $idQ->orWhereHas('product', function (Builder $prodQ) use ($lowerBarcode) {
                    $prodQ->where(function (Builder $bcQ) use ($lowerBarcode) {
                        $bcQ->where(function (Builder $primaryQ) use ($lowerBarcode) {
                            $primaryQ->whereNotNull('products.barcode')
                                ->whereRaw('LOWER(products.barcode) = ?', [$lowerBarcode]);
                        })->orWhereExists(function ($convSub) use ($lowerBarcode) {
                            $convSub->selectRaw('1')
                                ->from('product_unit_conversions as puc')
                                ->whereColumn('puc.product_id', 'products.id')
                                ->whereNotNull('puc.barcode')
                                ->whereRaw('LOWER(puc.barcode) = ?', [$lowerBarcode]);
                        });
                    });
                });

                // 3. Current primary barcode or current unit-conversion barcode on persisted bundle component products
                $this->jsonHelper->orWhereBundleComponentProductMatches(
                    $idQ,
                    'pos_transaction_lines.line_meta',
                    '(bp.barcode IS NOT NULL AND LOWER(bp.barcode) = ?) OR EXISTS (
                        SELECT 1
                        FROM product_unit_conversions AS bpuc
                        WHERE bpuc.product_id = bp.id
                          AND bpuc.barcode IS NOT NULL
                          AND LOWER(bpuc.barcode) = ?
                    )',
                    [$lowerBarcode, $lowerBarcode]
                );

                // 4. Persisted line serials
                $idQ->orWhereHas('serials', function (Builder $serialQ) use ($lowerSerial) {
                    $serialQ->whereRaw('LOWER(TRIM(pos_transaction_line_serials.serial_number)) = ?', [$lowerSerial]);
                });

                // 5. Persisted bundle component serials (bundle_items[*].assigned_serials and bundle_item_serials map)
                $this->jsonHelper->orWhereBundleComponentSerialExactInsensitive(
                    $idQ,
                    'pos_transaction_lines.line_meta',
                    $normalizedSerial
                );
            });
        });
    }

    /**
     * Independent EXISTS check: transaction contains at least one selected product
     * (either as a line product or as a persisted bundle component product).
     *
     * @param  array<int, int>  $productIds
     */
    private function applyProductFilter(Builder $query, array $productIds): void
    {
        $query->whereHas('lines', function (Builder $lineQ) use ($productIds) {
            $lineQ->where(function (Builder $prodMatchQ) use ($productIds) {
                $prodMatchQ->whereIn('pos_transaction_lines.product_id', $productIds);

                $this->jsonHelper->orWhereBundleComponentProductIdIn(
                    $prodMatchQ,
                    'pos_transaction_lines.line_meta',
                    $productIds
                );
            });
        });
    }

    /**
     * Independent EXISTS check: transaction contains at least one product (line or persisted bundle component)
     * whose CURRENT category is in the selected categories or any of their descendants.
     *
     * @param  array<int, int>  $categoryIds
     */
    private function applyCategoryFilter(Builder $query, array $categoryIds): void
    {
        $expandedCategoryIds = $this->categoryTreeResolver->expandWithDescendants($categoryIds);
        if ($expandedCategoryIds === []) {
            $query->whereRaw('0 = 1');

            return;
        }

        $placeholders = implode(', ', array_fill(0, count($expandedCategoryIds), '?'));

        $query->whereHas('lines', function (Builder $lineQ) use ($expandedCategoryIds, $placeholders) {
            $lineQ->where(function (Builder $catMatchQ) use ($expandedCategoryIds, $placeholders) {
                $catMatchQ->whereHas('product', function (Builder $prodQ) use ($expandedCategoryIds) {
                    $prodQ->whereIn('products.category_id', $expandedCategoryIds);
                });

                $this->jsonHelper->orWhereBundleComponentProductMatches(
                    $catMatchQ,
                    'pos_transaction_lines.line_meta',
                    "bp.category_id IN ({$placeholders})",
                    $expandedCategoryIds
                );
            });
        });
    }

    /**
     * @param  mixed  $ids
     * @return array<int, int>
     */
    private function normalizeIds(mixed $ids): array
    {
        if (! is_array($ids)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map('intval', $ids),
            fn (int $id) => $id > 0
        )));
    }
}
