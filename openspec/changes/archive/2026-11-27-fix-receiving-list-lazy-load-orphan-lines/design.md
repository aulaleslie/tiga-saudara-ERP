# Design

## Context

`received_note_details.po_detail_id` is `ON DELETE SET NULL`, while `product_id` and `product_name` were previously populated only at approval time. Pending/rejected lines whose purchase lines were later replaced became orphaned, causing `ReceivedNoteDetail::getDisplayProductNameAttribute()` to fall through to `$this->product?->product_name` and trigger `LazyLoadingViolationException` on `purchases.receiving.index`.

## Decisions

### Lazy-load-safe accessors on `ReceivedNoteDetail`
In `getDisplayProductNameAttribute()` and `getDisplayProductCodeAttribute()`, replace the unconditional fallback with `relationLoaded('purchaseDetail')` + `purchaseDetail->relationLoaded('product')` guards, returning `null` if nothing is loaded.

### Consistent eager-loading
Add `'receivedNoteDetails.product'` and `'receivedNoteDetails.purchaseDetail.product'` to:
- `PurchaseController::receivingsList`
- `PurchaseController::show`
- `PurchaseController::showReceivings`
- `GlobalPurchasePaymentController::show`

### Submit-time product snapshot
In `PurchaseController::storeReceive`, `$purchase->purchaseDetails()->with('product')->get()` already eager-loads `product`. Include `'product_id' => $detail->product_id` and `'product_name' => $detail->product_name ?? $detail->product?->product_name` in `ReceivedNoteDetail::create([...])` while keeping the approval-time snapshot unchanged.

### Existing orphan rows
Do not backfill orphaned rows (`po_detail_id IS NULL`); they render as `Unknown` safely. No migration is added in this change.
