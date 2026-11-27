# stock-notification-lazy-load-safety Specification

## Purpose

Ensure `StockNotificationService` and multi-product Purchase receiving approvals never trigger Eloquent lazy-loading violations on `ProductStock` while preserving low-stock notification creation and resolution behavior.

## Requirements

### Requirement: StockNotificationService never triggers lazy loading on ProductStock
`StockNotificationService::checkLocationStock()` SHALL resolve `product` and `location` without triggering Eloquent lazy loading, even when passed a `ProductStock` fetched in a multi-row collection with `Model::preventLazyLoading(true)`. Low-stock notification creation and resolution semantics (thresholds, recipients, fingerprints, and messages) SHALL remain unchanged.

#### Scenario: Multi-row ProductStock triggers low-stock creation and resolution
- **WHEN** `StockNotificationService::checkLocationStock()` is called with a `ProductStock` fetched in a 2-row collection without eager-loaded relations while lazy loading is disabled
- **THEN** neither the low-stock notification create path nor the resolve path throws `LazyLoadingViolationException`
- **AND** notifications are created when stock drops to or below `product_stock_alert` and resolved when stock rises above `product_stock_alert`

### Requirement: Multi-product purchase receiving approval succeeds with lazy loading disabled
Approving a pending purchase receipt with two or more products that already have `ProductStock` rows at the receiving location SHALL succeed without lazy-load violations, increment stock for all products, and resolve any open location low-stock notifications whose stock crosses above `product_stock_alert`.

#### Scenario: Approve a two-product receipt with existing ProductStock rows
- **WHEN** an approved purchase with two non-serialized products (both having existing `ProductStock` rows at the receiving location, one below `product_stock_alert` with an open low-stock notification) has a receipt submitted and approved with `Model::preventLazyLoading(true)`
- **THEN** approval succeeds and marks the receipt `APPROVED`
- **AND** stock increments for both products
- **AND** the open location low-stock notification is resolved without lazy-load violations
