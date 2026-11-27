# Design

## Context

`PurchaseController::approveReceiving` locks `ProductStock` rows as a multi-row collection (`whereIn('product_id', $productIds)->get()->keyBy('product_id')`). Laravel enables lazy-load prevention on multi-row collections, causing `StockNotificationService::checkLocationStock()` to throw `LazyLoadingViolationException` when accessing `$stock->product` or `$stock->location`.

## Decisions

### Resolve relations explicitly in `StockNotificationService`
Add two private helpers to `App\Services\Notification\StockNotificationService`:
- `productFor(ProductStock $stock): ?Product`: returns `$stock->product` if `$stock->relationLoaded('product')`; otherwise loads `Product::find($stock->product_id)` and attaches it via `$stock->setRelation('product', $product)`.
- `locationNameFor(ProductStock $stock): string`: returns `$stock->location?->location_name ?? $stock->location?->name ?? 'Lokasi'` if loaded; otherwise loads `Location::find($stock->location_id)`, attaches it via `$stock->setRelation('location', $location)`, and returns the name with `'Lokasi'` fallback.

Use these helpers everywhere `StockNotificationService` reads `$stock->product` or `$stock->location` so all callers (`PurchaseController`, `BreakageApprovalService`, `StockOpnameApprovalService`, `AdjustmentController`) are protected without changing lock order, transaction boundaries, or notification behavior.

### Attach already-locked `$product` in `approveReceiving`
In `PurchaseController::approveReceiving`, call `$productStock->setRelation('product', $product)` before `checkLocationStock()` to avoid an extra `Product::find()` query.
