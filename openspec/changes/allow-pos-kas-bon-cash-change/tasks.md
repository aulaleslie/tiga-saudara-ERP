# Tasks

## 1. Authoritative collection settlement

- [x] 1.1 Update `PosKasBonSettlementService` normalization and locked validation to distinguish tender from applied amounts, reject non-cash overpayment and forged totals, derive deterministic cash allocations/change and accept fully returned positive cash tender without zero-value Sale payments. Extend `PosKasBonSettlementServiceTest` for cash Rp200,000 against debt Rp150,000, mixed Rp100,000 transfer plus Rp100,000 cash, exact/partial/transfer-only, fully returned cash and multiple cash rows; run that focused class with `php artisan test --filter=PosKasBonSettlementServiceTest`.
- [x] 1.2 Persist tender/change snapshots and one gross collection inflow plus one positive change outflow, retaining owner-priority allocation, stale checks and idempotency. Extend the same service tests to verify split-owner applied amounts, identical retry without duplicate events, changed-tender retry rejection, stale review and transactional rollback; verify the focused class passes.
- [x] 1.3 Adjust `PosKasBonCollectionController` request validation/response for positive tender with zero applied cash where appropriate, leaving reference/evidence ownership rules intact. Add direct endpoint assertions in `PosKasBonUiAndReceiptTest` for accepted over-tender and rejected malformed/non-cash excess requests, then run the affected test filters.

## 2. Cashier form and collection receipt

- [x] 2.1 Update `public/js/pos-kas-bon-collection.js` and `sell/modals/kas_bon_collection.blade.php` to retain entered Jumlah, derive applied payload, show cash received/change immediately, and enable valid excess-cash submission while blocking non-cash excess. Preserve empty initial selection, row descriptions/references/evidence and upload blocking. Extend and run `node tests/js/pos-kas-bon-collection-state.test.cjs` for arithmetic, fully returned cash, payload values and row add/remove preservation.
- [x] 2.2 Verify success presentation and `receipts/kas-bon-collection.blade.php` show authoritative applied total, tender/change and remaining debt clearly for cash-only and mixed payments; adjust rendering as needed. Extend `PosKasBonUiAndReceiptTest` for print/reprint snapshot stability and new display wording while retaining note/reference/evidence assertions; run `php artisan test --filter=PosKasBonUiAndReceiptTest`.
- [x] 2.3 Update `Modules/Pos/Docs/pos_kas_bon_collection_guide.md` to replace zero-change rules with Jumlah-as-tender examples, non-cash cap, applied Total Pembayaran, and gross inflow/change-outflow accounting; verify its examples match the spec and that obsolete no-change claims are removed.

## 3. Focused integration verification

- [x] 3.1 Extend `PosKasBonSessionReconciliationTest` with excess-cash and mixed-payment collections, asserting receiving-session gross tender/change/net cash, cached expected cash versus signed ledger, protected summary/closing values, split-owner non-duplication and unchanged original session/new-sales totals. Run `php artisan test --filter=PosKasBonSessionReconciliationTest`.
- [x] 3.2 Record results of the affected JS test and three PHP classes/selected regression filters, resolving failures caused by this change. Confirm the Rp150,000 debt / Rp200,000 cash example across form, persisted settlement, receipt and session totals. Use focused checks only; do not run the full suite or `composer test:fresh-sqlite`.
