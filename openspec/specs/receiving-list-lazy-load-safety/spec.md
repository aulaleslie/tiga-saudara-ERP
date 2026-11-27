# receiving-list-lazy-load-safety Specification

## Purpose

Ensure Purchase receiving views and `ReceivedNoteDetail` display accessors never trigger lazy-loading violations on orphan receipt lines, and persist product identity snapshots at receipt submission time.

## Requirements

### Requirement: ReceivedNoteDetail display accessors never trigger lazy loading
`ReceivedNoteDetail::getDisplayProductNameAttribute()` and `ReceivedNoteDetail::getDisplayProductCodeAttribute()` SHALL only read `product` and `purchaseDetail` relations when those relations are already loaded. When no snapshot or loaded relation resolves a product name, the accessor SHALL return `null` without triggering a lazy load.

#### Scenario: Orphan detail with unloaded relations
- **WHEN** `display_product_name` is accessed on a `ReceivedNoteDetail` with `po_detail_id = NULL`, `product_id = NULL`, `product_name = NULL`, and no loaded relations while lazy loading is disabled
- **THEN** it returns `null` without throwing `LazyLoadingViolationException`

### Requirement: Receiving views eager-load product relations and render orphan lines safely
All controller queries feeding `receiving-details` (`PurchaseController::receivingsList`, `PurchaseController::show`, `PurchaseController::showReceivings`, and `GlobalPurchasePaymentController::show`) SHALL eager-load `receivedNoteDetails.product` and `receivedNoteDetails.purchaseDetail.product`. An orphan receipt line with no resolvable product SHALL render `Unknown` instead of crashing.

#### Scenario: Receivings list and purchase show render with an orphan line
- **WHEN** a user opens `purchases.receiving.index` or `purchases.show` while lazy loading is disabled and a receipt contains a line with `po_detail_id = NULL`, `product_id = NULL`, and `product_name = NULL`
- **THEN** the response returns HTTP 200 without a lazy-load violation
- **AND** the orphan line displays `Unknown`

### Requirement: Receipt submission snapshots product identity
`PurchaseController::storeReceive` SHALL persist `product_id` and `product_name` on newly created `ReceivedNoteDetail` rows at submission time so pending, rejected, and cancelled lines retain product identity even if purchase lines are later deleted.

#### Scenario: Store receive persists product snapshot on pending detail
- **WHEN** a valid receiving is submitted via `PurchaseController::storeReceive`
- **THEN** the created pending `received_note_details` row has `product_id` and `product_name` populated
