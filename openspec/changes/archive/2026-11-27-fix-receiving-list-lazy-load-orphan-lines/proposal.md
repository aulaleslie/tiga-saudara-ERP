# Proposal

## Why

The receivings list (`purchases.receiving.index` → `PurchaseController::receivingsList`) crashes when lazy loading is disabled (`Attempted to lazy load [product] on model [Modules\Purchase\Entities\ReceivedNoteDetail]`) because orphaned `received_note_details` rows (`po_detail_id = NULL`, `product_id = NULL`, `product_name = NULL`) fall through to `$this->product?->product_name` in `ReceivedNoteDetail::getDisplayProductNameAttribute()`, and several queries feeding `receiving-details` do not eager-load `receivedNoteDetails.product` and `receivedNoteDetails.purchaseDetail.product`. Furthermore, `PurchaseController::storeReceive` does not snapshot `product_id` and `product_name` on submission, leaving pending/rejected rows vulnerable to orphaning if purchase lines are later deleted.

## What Changes

- Make `ReceivedNoteDetail::getDisplayProductNameAttribute()` (and `getDisplayProductCodeAttribute()`) strictly lazy-load safe by only reading already-loaded relations (`relationLoaded('product')` and `relationLoaded('purchaseDetail')` + `purchaseDetail->relationLoaded('product')`), returning `null` otherwise so views render `Unknown`.
- Eager-load `receivedNoteDetails.product` and `receivedNoteDetails.purchaseDetail.product` in `PurchaseController` (`receivingsList`, `show`, `showReceivings`) and `GlobalPurchasePaymentController::show`.
- Snapshot `product_id` and `product_name` on `ReceivedNoteDetail::create()` inside `PurchaseController::storeReceive` (already loading `product` via `$purchase->purchaseDetails()->with('product')->get()`).
- Add focused tests in `PurchaseLazyLoadingPreventionTest` and `PurchaseStoreReceiveValidationTest` covering orphan lines on the receivings list and purchase show page, unit-level accessor safety, and submit-time product snapshotting.

## Capabilities

### New Capabilities

- `receiving-list-lazy-load-safety`: Lazy-load-safe product display resolution on `ReceivedNoteDetail`, consistent eager-loading across receiving views, and submit-time product snapshots on new receipt lines.

### Modified Capabilities

None.

## Impact

- `Modules/Purchase/Entities/ReceivedNoteDetail.php`
- `Modules/Purchase/Http/Controllers/PurchaseController.php`
- `Modules/Purchase/Http/Controllers/GlobalPurchasePaymentController.php`
- `Modules/Purchase/Tests/Feature/PurchaseLazyLoadingPreventionTest.php` and `tests/Feature/PurchaseStoreReceiveValidationTest.php`
- No schema migrations, backfills, or API changes.
