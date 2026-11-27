# Handoff — Receiving approval crashes: lazy load [product] on ProductStock

## Symptom

```
local.ERROR: Attempted to lazy load [product] on model [Modules\Product\Entities\ProductStock] but lazy loading is disabled.
Illuminate\Database\LazyLoadingViolationException
```

Approving a pending purchase receipt fails, and the user sees an error instead of the approval. Lazy loading is disabled outside production (`app/Providers/AppServiceProvider.php:29`). In production it silently runs extra queries instead.

## Stack (app frames)

```
app/Services/Notification/StockNotificationService.php(42)   checkLocationStock(): $product = $stock->product;
Modules/Purchase/Http/Controllers/PurchaseController.php(1387)   approveReceiving → $stockNotifications->checkLocationStock($productStock, ...)
PurchaseController.php(1176) / (1605)                         approval lock / transaction wrapper
```

## Root cause (verified)

1. `approveReceiving` loads stock rows as one collection (~L1274):
   `ProductStock::whereIn('product_id', $productIds)->where('location_id', ...)->lockForUpdate()->get()->keyBy('product_id')`.
   Laravel turns on lazy-load prevention only for models fetched in a result set of **more than one** row. So it crashes only when the receipt has **two or more products** that already have stock at that location. Single-product receipts, which most existing tests use, pass. The user's failing receipt (note 1690) has 2 lines: SIDU F4 70 and HEAD PRINTER CANON IX 6770.
2. `StockNotificationService` reads relations directly from `ProductStock`:
   - L42 and L94: `$stock->product`
   - L98: `$stock->location->location_name` (create path, reached when stock drops below the alert)
   - L128: `$stock->product->setting_id` (resolve path, reached when stock rises above the alert, e.g. on receiving)
3. The same service is called from other places that also pass collection-loaded stock rows, so they are exposed to the same failure:
   - `Modules/Adjustment/Services/BreakageApprovalService.php:471`
   - `Modules/Adjustment/Services/StockOpnameApprovalService.php:456`
   - `Modules/Adjustment/Http/Controllers/AdjustmentController.php:1336`

This existed before the current receiving fixes. The service last changed in `116d793e` (2026-10-18). The two recent fixes just made it easy to reach, with a two-product receipt.

## Required behavior

- Approving a receipt with any number of products, at a location where they already have stock, succeeds with no lazy-load violation.
- `StockNotificationService` never triggers a relation load on a `ProductStock` it receives. Low-stock notifications are still created and resolved exactly as now: same recipients, fingerprints, messages and thresholds.
- Breakage approval, stock opname approval and manual adjustment keep working for multi-row stock updates.

## Fix (agent may refine)

1. **Service (the main fix, covers all callers):** in `StockNotificationService`, resolve relations without lazy loading. For example, add private helpers:
   - `productFor(ProductStock $stock): ?Product`: return `$stock->product` if `relationLoaded('product')`. Otherwise `Product::find($stock->product_id)`, then `$stock->setRelation('product', $result)`.
   - `locationNameFor(ProductStock $stock): string`: the same pattern for `location`, falling back to `'Lokasi'`.

   Use these at L42, L94, L98 and L128. An explicit `find()` is not a lazy load, so prevention allows it.
2. **Callers (cheap and avoids the extra query):** where the caller already has the product in hand, attach it before calling. In `approveReceiving`, call `$productStock->setRelation('product', $product)` before `checkLocationStock`; `$product` is already the locked model. Do the same in the Adjustment callers if the product is in scope. Keep the service fallback anyway.
3. Don't change lock order, transaction boundaries or notification semantics.

## Tests

- **Approval (main regression):** add a test, for example in `tests/Feature/PurchaseApproveReactivatesReturnedSerialTest.php` or `Modules/Purchase/Tests/Feature/PurchaseLazyLoadingPreventionTest.php`, with `Model::preventLazyLoading(true)`. Set up an approved purchase with **two non-serialized products**, each with an existing `ProductStock` row at the receiving location. Submit and approve one receipt covering both. Assert:
  - approval succeeds and the receipt is `APPROVED`
  - stock increments correctly for both products
- **Notification path:** set one product's stock below `product_stock_alert`, with an open location low-stock notification, so the approval crosses back above it. Assert the notification is resolved and nothing lazy-loads.
- **Unit:** call `StockNotificationService::checkLocationStock()` with a `ProductStock` fetched in a 2-row collection without eager loads. It must not throw and must create or resolve notifications correctly. Do this for both the create path, which uses `location`, and the resolve path.
- **Adjustment:** if there's an existing multi-row breakage or opname approval test, run it with lazy-load prevention. Otherwise add one minimal two-product breakage approval test.

## Verification

```
php artisan test --filter='StockNotification|PurchaseApproveReactivatesReturnedSerialTest|PurchaseLazyLoadingPreventionTest|PurchaseConversionReceivingTest|BreakageApproval|StockOpnameApproval|Adjustment'
```

Do not run migrations or destructive commands against the local MySQL database. The user will retry approving receipt 1690 manually.

## Process

This is a separate fix. Run `/opsx:propose fix-stock-notification-lazy-load` using this handoff, then `/opsx:apply`.
