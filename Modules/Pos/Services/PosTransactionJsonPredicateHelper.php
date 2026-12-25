<?php

namespace Modules\Pos\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

class PosTransactionJsonPredicateHelper
{
    /**
     * Escape LIKE wildcards using '!' as the escape character and wrap in %...%.
     */
    public function toLikePattern(string $token): string
    {
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $token);

        return '%' . mb_strtolower($escaped, 'UTF-8') . '%';
    }

    /**
     * Match a scalar JSON string property (e.g. line_meta.bundle_name) with case-insensitive LIKE.
     *
     * @param  Builder|QueryBuilder  $query
     */
    public function orWhereJsonScalarLike($query, string $column, string $jsonKey, string $likePattern): void
    {
        $driver = $query->getConnection()->getDriverName();

        if ($driver === 'sqlite') {
            $query->orWhereRaw(
                "({$column} IS NOT NULL AND json_valid({$column}) AND json_type({$column}, '$.{$jsonKey}') = 'text' AND LOWER(json_extract({$column}, '$.{$jsonKey}')) LIKE ? ESCAPE '!')",
                [$likePattern]
            );

            return;
        }

        $query->orWhereRaw(
            "({$column} IS NOT NULL AND JSON_VALID({$column}) AND JSON_TYPE(JSON_EXTRACT({$column}, '$.{$jsonKey}')) = 'STRING' AND LOWER(JSON_UNQUOTE(JSON_EXTRACT({$column}, '$.{$jsonKey}'))) LIKE ? ESCAPE '!')",
            [$likePattern]
        );
    }

    /**
     * Match a scalar JSON string property (e.g. line_meta.barcode) with exact case-insensitive equality.
     *
     * @param  Builder|QueryBuilder  $query
     */
    public function orWhereJsonScalarExactInsensitive($query, string $column, string $jsonKey, string $value): void
    {
        $driver = $query->getConnection()->getDriverName();
        $lowerValue = mb_strtolower($value, 'UTF-8');

        if ($driver === 'sqlite') {
            $query->orWhereRaw(
                "({$column} IS NOT NULL AND json_valid({$column}) AND json_type({$column}, '$.{$jsonKey}') = 'text' AND LOWER(json_extract({$column}, '$.{$jsonKey}')) = ?)",
                [$lowerValue]
            );

            return;
        }

        $query->orWhereRaw(
            "({$column} IS NOT NULL AND JSON_VALID({$column}) AND JSON_TYPE(JSON_EXTRACT({$column}, '$.{$jsonKey}')) = 'STRING' AND LOWER(JSON_UNQUOTE(JSON_EXTRACT({$column}, '$.{$jsonKey}'))) = ?)",
            [$lowerValue]
        );
    }

    /**
     * Match persisted bundle component saved name/code fields inside line_meta.bundle_items[*].
     * Searches only product_name, name, product_code, and code string values.
     *
     * @param  Builder|QueryBuilder  $query
     */
    public function orWhereBundleComponentSnapshotLike($query, string $column, string $likePattern): void
    {
        $driver = $query->getConnection()->getDriverName();

        if ($driver === 'sqlite') {
            $query->orWhereRaw(
                "({$column} IS NOT NULL AND json_valid({$column}) AND json_type({$column}, '$.bundle_items') = 'array' AND EXISTS (
                    SELECT 1
                    FROM json_each({$column}, '$.bundle_items') AS bi
                    WHERE (
                        (json_type(bi.value, '$.product_name') = 'text' AND LOWER(json_extract(bi.value, '$.product_name')) LIKE ? ESCAPE '!')
                        OR (json_type(bi.value, '$.name') = 'text' AND LOWER(json_extract(bi.value, '$.name')) LIKE ? ESCAPE '!')
                        OR (json_type(bi.value, '$.product_code') = 'text' AND LOWER(json_extract(bi.value, '$.product_code')) LIKE ? ESCAPE '!')
                        OR (json_type(bi.value, '$.code') = 'text' AND LOWER(json_extract(bi.value, '$.code')) LIKE ? ESCAPE '!')
                    )
                ))",
                [$likePattern, $likePattern, $likePattern, $likePattern]
            );

            return;
        }

        $query->orWhereRaw(
            "({$column} IS NOT NULL AND JSON_VALID({$column}) AND JSON_TYPE(JSON_EXTRACT({$column}, '$.bundle_items')) = 'ARRAY' AND (
                JSON_SEARCH(LOWER(CAST(JSON_EXTRACT({$column}, '$.bundle_items[*].product_name') AS CHAR)), 'one', ?, '!') IS NOT NULL
                OR JSON_SEARCH(LOWER(CAST(JSON_EXTRACT({$column}, '$.bundle_items[*].name') AS CHAR)), 'one', ?, '!') IS NOT NULL
                OR JSON_SEARCH(LOWER(CAST(JSON_EXTRACT({$column}, '$.bundle_items[*].product_code') AS CHAR)), 'one', ?, '!') IS NOT NULL
                OR JSON_SEARCH(LOWER(CAST(JSON_EXTRACT({$column}, '$.bundle_items[*].code') AS CHAR)), 'one', ?, '!') IS NOT NULL
            ))",
            [$likePattern, $likePattern, $likePattern, $likePattern]
        );
    }

    /**
     * Match persisted bundle component product_ids against products matching a SQL predicate on alias `bp`.
     *
     * @param  Builder|QueryBuilder  $query
     * @param  array<int, mixed>  $bindings
     */
    public function orWhereBundleComponentProductMatches(
        $query,
        string $column,
        string $productPredicateSql,
        array $bindings
    ): void {
        $driver = $query->getConnection()->getDriverName();

        if ($driver === 'sqlite') {
            $query->orWhereRaw(
                "({$column} IS NOT NULL AND json_valid({$column}) AND json_type({$column}, '$.bundle_items') = 'array' AND EXISTS (
                    SELECT 1
                    FROM json_each({$column}, '$.bundle_items') AS bi
                    JOIN products AS bp ON bp.id = CAST(json_extract(bi.value, '$.product_id') AS INTEGER)
                    WHERE json_extract(bi.value, '$.product_id') IS NOT NULL
                      AND ({$productPredicateSql})
                ))",
                $bindings
            );

            return;
        }

        // Keep the catalog predicate in a non-mergeable derived table so MySQL/MariaDB
        // evaluate it once, rather than rescanning every product for each transaction line.
        // The unsigned maximum LIMIT prevents derived merging without truncating candidates.
        $query->orWhereRaw(
            "({$column} IS NOT NULL AND JSON_VALID({$column}) AND JSON_TYPE(JSON_EXTRACT({$column}, '$.bundle_items')) = 'ARRAY' AND JSON_LENGTH(JSON_EXTRACT({$column}, '$.bundle_items')) > 0 AND EXISTS (
                SELECT 1
                FROM (
                    SELECT bp.id
                    FROM products AS bp
                    WHERE ({$productPredicateSql})
                    LIMIT 18446744073709551615
                ) AS matching_bundle_products
                WHERE (
                    JSON_CONTAINS(JSON_EXTRACT({$column}, '$.bundle_items[*].product_id'), CAST(matching_bundle_products.id AS CHAR))
                    OR JSON_CONTAINS(JSON_EXTRACT({$column}, '$.bundle_items[*].product_id'), CONCAT('\"', matching_bundle_products.id, '\"'))
                )
            ))",
            $bindings
        );
    }

    /**
     * Match persisted bundle component product_ids directly against a list of integer IDs.
     *
     * @param  Builder|QueryBuilder  $query
     * @param  array<int, int>  $productIds
     */
    public function orWhereBundleComponentProductIdIn($query, string $column, array $productIds): void
    {
        if ($productIds === []) {
            return;
        }

        $driver = $query->getConnection()->getDriverName();

        if ($driver === 'sqlite') {
            $placeholders = implode(', ', array_fill(0, count($productIds), '?'));
            $query->orWhereRaw(
                "({$column} IS NOT NULL AND json_valid({$column}) AND json_type({$column}, '$.bundle_items') = 'array' AND EXISTS (
                    SELECT 1
                    FROM json_each({$column}, '$.bundle_items') AS bi
                    WHERE json_extract(bi.value, '$.product_id') IS NOT NULL
                      AND CAST(json_extract(bi.value, '$.product_id') AS INTEGER) IN ({$placeholders})
                ))",
                $productIds
            );

            return;
        }

        $checks = [];
        $bindings = [];
        foreach ($productIds as $id) {
            $intId = (int) $id;
            $checks[] = "JSON_CONTAINS(JSON_EXTRACT({$column}, '$.bundle_items[*].product_id'), ?) OR JSON_CONTAINS(JSON_EXTRACT({$column}, '$.bundle_items[*].product_id'), ?)";
            $bindings[] = (string) $intId;
            $bindings[] = '"' . $intId . '"';
        }

        $checksSql = implode(' OR ', $checks);
        $query->orWhereRaw(
            "({$column} IS NOT NULL AND JSON_VALID({$column}) AND JSON_TYPE(JSON_EXTRACT({$column}, '$.bundle_items')) = 'ARRAY' AND ({$checksSql}))",
            $bindings
        );
    }

    /**
     * Match exact normalized serial inside persisted bundle component serials:
     * - line_meta.bundle_items[*].assigned_serials[*]
     * - line_meta.bundle_item_serials.*[*] (object map or nested arrays)
     *
     * @param  Builder|QueryBuilder  $query
     */
    public function orWhereBundleComponentSerialExactInsensitive($query, string $column, string $normalizedSerial): void
    {
        $driver = $query->getConnection()->getDriverName();
        $lowerSerial = mb_strtolower($normalizedSerial, 'UTF-8');

        if ($driver === 'sqlite') {
            $query->orWhereRaw(
                "({$column} IS NOT NULL AND json_valid({$column}) AND json_type({$column}, '$.bundle_items') = 'array' AND EXISTS (
                    SELECT 1
                    FROM json_each({$column}, '$.bundle_items') AS bi
                    JOIN json_each(bi.value, '$.assigned_serials') AS bis
                    WHERE json_type(bi.value, '$.assigned_serials') = 'array'
                      AND bis.type = 'text'
                      AND LOWER(TRIM(bis.value)) = ?
                ))",
                [$lowerSerial]
            );

            $query->orWhereRaw(
                "({$column} IS NOT NULL AND json_valid({$column}) AND json_type({$column}, '$.bundle_item_serials') IN ('object', 'array') AND EXISTS (
                    SELECT 1
                    FROM json_each({$column}, '$.bundle_item_serials') AS bmap
                    JOIN json_each(bmap.value) AS bser
                    WHERE bmap.type = 'array'
                      AND bser.type = 'text'
                      AND LOWER(TRIM(bser.value)) = ?
                ))",
                [$lowerSerial]
            );

            return;
        }

        $jsonEncodedLower = json_encode($lowerSerial, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $query->orWhereRaw(
            "({$column} IS NOT NULL AND JSON_VALID({$column}) AND JSON_TYPE(JSON_EXTRACT({$column}, '$.bundle_items')) = 'ARRAY'
                AND JSON_CONTAINS(LOWER(CAST(JSON_EXTRACT({$column}, '$.bundle_items[*].assigned_serials[*]') AS CHAR)), ?))",
            [$jsonEncodedLower]
        );

        $query->orWhereRaw(
            "({$column} IS NOT NULL AND JSON_VALID({$column}) AND JSON_TYPE(JSON_EXTRACT({$column}, '$.bundle_item_serials')) IN ('OBJECT', 'ARRAY')
                AND (
                    JSON_CONTAINS(LOWER(CAST(JSON_EXTRACT({$column}, '$.bundle_item_serials.*[*]') AS CHAR)), ?)
                    OR JSON_CONTAINS(LOWER(CAST(JSON_EXTRACT({$column}, '$.bundle_item_serials[*][*]') AS CHAR)), ?)
                ))",
            [$jsonEncodedLower, $jsonEncodedLower]
        );
    }
}
