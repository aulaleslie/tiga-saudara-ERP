# Proposal

## Why

Approving a pending purchase receipt with two or more products that already have `ProductStock` rows at the receiving location crashes with `LazyLoadingViolationException` (`Attempted to lazy load [product] on model [Modules\Product\Entities\ProductStock]`). Because Laravel enables lazy-load prevention on multi-row collections, `StockNotificationService::checkLocationStock()` fails when reading `$stock->product` and `$stock->location` directly—affecting `PurchaseController::approveReceiving` as well as multi-row callers in Adjustment (`BreakageApprovalService`, `StockOpnameApprovalService`, `AdjustmentController`).

## What Changes

- Update `App\Services\Notification\StockNotificationService` to resolve `product` and `location` without triggering lazy loads via private helpers (`productFor(ProductStock $stock)` and `locationNameFor(ProductStock $stock)`), caching fetched models via `setRelation(...)`.
- In `PurchaseController::approveReceiving`, attach the already-locked `$product` onto `$productStock` via `$productStock->setRelation('product', $product)` before calling `checkLocationStock()` to avoid redundant queries.
- Add focused unit and feature tests covering `StockNotificationService::checkLocationStock()` on multi-row collections (both create and resolve paths) and multi-product purchase receiving approval with `Model::preventLazyLoading(true)`.

## Capabilities

### New Capabilities

- `stock-notification-lazy-load-safety`: Lazy-load-safe relation resolution in `StockNotificationService` across all multi-row stock mutation callers.

### Modified Capabilities

None.

## Impact

- `app/Services/Notification/StockNotificationService.php`
- `Modules/Purchase/Http/Controllers/PurchaseController.php`
- `tests/Unit/Services/Notification/StockNotificationServiceLazyLoadTest.php` and `Modules/Purchase/Tests/Feature/PurchaseLazyLoadingPreventionTest.php`
- No schema, lock order, transaction boundary, or notification semantics changes.
