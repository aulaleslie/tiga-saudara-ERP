# Design

## Context

See proposal.md for motivation. The existing capability explicitly mandates zero change; this change deliberately replaces that rule. `PosKasBonSettlementService` currently ignores submitted tender for settlement, copies amount to tender, and fixes change to zero. The JS likewise rejects totals above due. Existing collection and method columns, receipt branches, cash events and session summary already support separate tender/change values. Existing tests with tender/change names often actually assert zero change, so test names alone are not evidence of coverage.

## Goals / Non-Goals

**Goals:** Keep one cashier cash input, derive authoritative applied amounts, and reconcile settlement, immutable receipt and physical cash without double deduction.

**Non-Goals:** Separate payment-target/tender inputs, change for partial installments below the full debt, non-cash overpayment refunds, new payment permissions, changes to normal checkout or global payments, historical corrections, or broad test-suite execution.

## Decisions

### Calculate applied settlement separately from entered money

Use currency minor units for calculation, converting at existing persistence boundaries. For locked live due D, aggregate non-cash N and cash tender C, reject N > D, then compute:

```
applied cash = min(C, D - N)
applied total = N + applied cash
change = C - applied cash
remaining debt = D - applied total
```

Each entered row must be positive and the applied total must be positive. If N equals D, cash can be fully returned as change and contributes zero Sale allocation. Allocate any aggregate applied cash across cash rows in submitted order, bounded by each row's tender, retaining deterministic per-method change. This handles existing method configurations without adding a new method-count policy. Do not create zero-value Sale payments. Non-cash always applies its full amount. Simply removing the overpayment guard would overstate settlement and is rejected.

### Preserve the existing request shape and explicit applied amounts

Keep `amount_to_pay` as applied total, `methods[].amount` as applied method amount, and `methods[].tender_amount` as money received. The UI keeps entered Jumlah separately and constructs the applied payload using the formulas above. Existing equal-amount/equal-tender clients remain valid. Missing tender defaults to amount; non-cash tender, if supplied, must equal amount. Server normalization must permit a zero applied cash row only when its positive tender is fully returned. Recompute expected applied amounts under the existing serialization/row locks using PaymentMethod.is_cash and locked live debt, and reject inconsistent totals, negative values or unsupported tender relationships. Never trust client classification, applied totals or change. Preserve stale fingerprint rejection rather than silently settling a changed bill.

Retain canonical request binding of amounts and tender for retries. A changed tender must not replay an earlier result; identical retries preserve existing successful result behavior even after session closure. No new hashing mechanism is needed.

### Reuse financial evidence and session accounting

Persist collection.amount and method.amount as applied money; collection.cash_tender_amount as gross cash received; method.tender_amount/change_amount as actual per-method tender/change. Store aggregate tender (cash plus non-cash), applied total, change and remaining debt in the immutable receipt snapshot. Feed only applied values into existing owner-priority Sale allocation. Record one gross KAS_BON_COLLECTION_IN and, if positive, one CHANGE_OUT in the receiving session atomically. Retain ledger recalculation/cache refresh. Session summary already subtracts collection change; verify it without adding a second subtraction or changing checkout sales totals.

### Keep cashier state and display meanings clear

Keep localized Jumlah entry and free-text Keterangan, reference and upload state. Display Total Pembayaran as applied total alongside cash received, Kembalian Tunai and remaining debt in the modal; use returned authoritative amounts on success. Ensure cash-only and mixed receipts distinguish applied method amounts from total tender and change. Preserve initially empty selection and all row state when adding/removing methods. Update the collection guide's zero-change and no-outflow claims.

### Focus verification on the changed boundary

Extend `tests/js/pos-kas-bon-collection-state.test.cjs` with excess cash, mixed overpayment, non-cash rejection, row-state preservation, zero-applied cash and submitted payload assertions. Extend `PosKasBonSettlementServiceTest`, `PosKasBonUiAndReceiptTest` and `PosKasBonSessionReconciliationTest` for the same arithmetic, split-owner allocation, immutable receipt, gross inflow/change outflow, cache/ledger agreement, retry and rollback. Retain focused partial/exact/transfer-only, reference/evidence and stale-review regressions. Run the JS test file and affected PHP classes/filters only. Do not run the full suite or `composer test:fresh-sqlite` for this change.

## Risks / Trade-offs

- Applied and entered money can be confused -> separate JS entered state, explicit payload meanings and assertions on persisted Sale payments.
- Double deduction of change -> gross inflow plus one outflow and ledger/cache/session-summary assertions.
- Existing zero-change expectations can mask missing coverage -> update conflicting assertions and test cash above the actual live debt, including direct forged requests.
- Mixed payment may leave a cash row with no applied value -> preserve its tender/change evidence, skip Sale allocation and reject zero-value non-cash rows.

## Migration Plan

No schema migration or data backfill is planned. Deploy the service/controller and browser assets together; new UI payload semantics require the new server validation. Preserve all historical zero-change collections and receipt snapshots. Roll back application/assets together while retaining already recorded tender/change evidence; do not reverse ledger history as part of deployment.
