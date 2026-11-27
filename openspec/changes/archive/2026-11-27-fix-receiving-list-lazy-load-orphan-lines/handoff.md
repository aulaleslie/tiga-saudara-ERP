# Handoff — Receiving list crashes: lazy load [product] on ReceivedNoteDetail

## Symptom

```
local.ERROR: Attempted to lazy load [product] on model [Modules\Purchase\Entities\ReceivedNoteDetail] but lazy loading is disabled.
view: Modules/Purchase/Resources/views/receivings/receiving-details.blade.php
```

The whole receivings list page (`purchases.receiving.index` → `PurchaseController::receivingsList`) returns an error, so no receipt can be viewed from it. Lazy loading is disabled outside production (`app/Providers/AppServiceProvider.php:29`). In production this would silently run N+1 queries instead.

## Stack (app frames)

```
ReceivedNoteDetail.php(105)                   getDisplayProductNameAttribute → $this->product?->...
receivings/receiving-details.blade.php(15)    {{ $detail->display_product_name ?? ... }}
receiving/list.blade.php(125)                 @include('purchase::receivings.receiving-details')
```

## Root cause (verified on local DB)

These two `received_note_details` rows have no way to resolve a product name:

| rnd.id | received_note | status | po_detail_id | product_id | product_name | created |
|---|---|---|---|---|---|---|
| 4060 | 1433 (PO 19828) | REJECTED | NULL | NULL | NULL | 2026-11-09 |
| 4158 | 1508 (PO 19863) | REJECTED | NULL | NULL | NULL | 2026-11-14 |

How a row gets into this state:

1. `storeReceive` creates `ReceivedNoteDetail` with only `po_detail_id`, `quantity_received`, `pending_serial_numbers` and `note` (`PurchaseController.php` ~L1011). The `product_id`/`product_name` snapshot is written only on **approval** (~L1274, ~L1514). Pending and rejected rows never get one.
2. `po_detail_id` is `ON DELETE SET NULL` (migration `2026_09_16_000002_backfill_and_preserve_received_note_details_history.php`). When the purchase lines are later replaced or deleted (for example a full edit after a rejection), the row loses its only link to a product.
3. `ReceivedNoteDetail::getDisplayProductNameAttribute()` (~L91-106) checks the loaded relations first. Its last line then falls back to `$this->product?->product_name ?? $this->purchaseDetail?->product?->product_name`, which lazy-loads `product` even when `product_id` is NULL. That line is what throws.
4. `receivingsList` eager-loads `receivedNoteDetails.purchaseDetail` but not `receivedNoteDetails.product` or `receivedNoteDetails.purchaseDetail.product`.

This existed before `fix-receiving-after-purchase-cancellation` and `fix-receive-location-required-feedback`; neither change touches these paths. The data appeared on Nov 9 and Nov 14.

## Required behavior

- No page that renders `receiving-details` ever lazy-loads: the receivings list, the purchase show page, the per-purchase receivings index, `PurchaseReceivingsDataTable`, and the global purchase payment page.
- A receipt line with no resolvable product renders the existing fallback text (`Unknown`) instead of breaking the page.
- New receipt lines keep a product snapshot from the moment they are submitted, so later purchase-line deletion can't orphan them. This covers pending, rejected and cancelled lines.

## Fix (agent may refine)

1. **Make the accessor safe.** In `ReceivedNoteDetail::getDisplayProductNameAttribute()`, the final fallback must only read relations that are already loaded, using `relationLoaded('product')` and `relationLoaded('purchaseDetail')` + `purchaseDetail->relationLoaded('product')`. Otherwise return `null`. Never trigger a relation load from the accessor.
2. **Eager-load consistently.** Add `receivedNoteDetails.product` and `receivedNoteDetails.purchaseDetail.product` to every query that feeds `receiving-details`:
   - `PurchaseController` ~L83 (`receivingsList`), ~L352 (show), ~L1094 (receivings index)
   - `GlobalPurchasePaymentController` ~L74
   - `PurchaseReceivingsDataTable` ~L64 already has both; keep it.
3. **Snapshot at submission.** In `storeReceive`'s `ReceivedNoteDetail::create([...])`, also write `'product_id' => $detail->product_id` and `'product_name' => $detail->product_name ?? $detail->product?->product_name`. Load `product` for the details being received so this doesn't cause a lazy load. Keep the approval-time snapshot as it is.
4. **Existing orphan rows:** no automatic recovery. The product link for 4060 and 4158 is gone, and those notes are REJECTED with no stock effect. Don't write a backfill; after fix 1 they render as `Unknown`. Optionally add a one-off backfill migration for non-orphaned rows (`product_id IS NULL AND po_detail_id IS NOT NULL` → copy from `purchase_details`). Report how many rows it would touch before adding it.

## Tests

- Extend `Modules/Purchase/Tests/Feature/PurchaseLazyLoadingPreventionTest.php`, with lazy-load prevention enabled:
  - **List renders:** the receivings list renders 200 with at least two received notes, one of which has a line with `po_detail_id = NULL`, `product_id = NULL` and `product_name = NULL`. Assert that `Unknown` is shown.
  - **Show page:** the same orphan line on the purchase show page renders without a lazy-load violation.
- In `tests/Feature/PurchaseStoreReceiveValidationTest.php`, or the nearest store-receive test: after a successful `storeReceive`, the new pending `received_note_details` row has `product_id` and `product_name` filled.
- Unit-level: `display_product_name` on a detail with no loaded relations and null snapshot returns `null` and does not throw.

## Verification

```
php artisan test --filter='PurchaseLazyLoadingPreventionTest|PurchaseStoreReceiveValidationTest|PurchaseConversionReceivingTest|PurchaseReceivalCancellationExecutionTest'
```

Do not run migrations or destructive commands against the local MySQL database. The user will verify manually by opening the receivings list.

## Process

This is a separate fix. Run `/opsx:propose fix-receiving-list-lazy-load-orphan-lines` using this handoff, then `/opsx:apply`.
