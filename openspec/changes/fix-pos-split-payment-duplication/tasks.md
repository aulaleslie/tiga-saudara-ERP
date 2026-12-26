# Tasks

## 1. Prevent inherited split payments

- [x] 1.1 Add and pass a POS 16924-shaped regression in the existing split/debt checkout tests: Rp13,100,000 paid Rp1,000,000 plus a second owner with free items; assert exactly one legitimate payment, paid Rp1,000,000, due Rp12,100,000, and unchanged line/cost totals.
- [x] 1.2 Replace inherited multi-payment lists with explicit owner slices including empty arrays, preserve legacy scalar allocations, and verify tests for absent/empty slices, staged entries, zero down payment, and positive-total zero-allocation groups.
- [x] 1.3 Mark zero-total generated POS Sales PAID without synthetic payments using existing settlement semantics; verify positive-total zero-paid remains UNPAID and aggregate POS stays PARTIAL until all balances clear.
- [x] 1.4 Persist authoritative per-entry/per-owner allocations through FinalizePosCheckoutService instead of zero placeholders and enforce minor-unit conservation against actual posted payments before commit; verify mixed methods, cash change, and mismatch rollback tests.
- [x] 1.5 Cover zero-allocation bundle owners, normal nonzero owner allocations, and idempotent replay in the split, multi-payment, and debt suites; verify payment identity, quantities, tax, stock, and checkout totals remain consistent.

## 2. Historical evidence and dry-run audit

- [x] 2.1 Implement a chunked read-only classifier using captured checkout entries, original stage mappings, owner links, split summaries, and original tender/change; verify zero-total and positive-total zero-allocation candidate fixtures plus clean controls.
- [x] 2.2 Classify inconsistent placeholder allocations using corroborated original posting evidence and block genuinely contradictory or missing provenance; verify POS 16924-shaped evidence and amount/timestamp-only false-positive fixtures.
- [x] 2.3 Add dependency checks for returns/refunds, credits, owner transfers, replacement/invalidation chains, monetary edits, and ambiguous later payments; verify blocked reasons and an independently traceable later collection fixture.
- [x] 2.4 Register pos:repair-split-payments with default dry-run, optional setting/transaction/date filters and JSON reporting; verify bounded iteration, archived child visibility, distinct payment/checkout counts, inclusive date filters, and no business/audit database writes.
- [x] 2.5 Document audit examples and classification meanings, including that the observed 102 checkouts and 117 rows are candidates rather than automatic repair counts; verify command help and example JSON fields agree with implementation.

## 3. Selected audited correction

- [x] 3.1 Add the repair audit model and additive migration with unique checkout correction identity, versioned fingerprint, actor/reason, affected payment IDs, evidence, and before/after values; verify migration and audit uniqueness on fresh SQLite.
- [x] 3.2 Implement apply validation requiring one explicit transaction, originating setting, actor, reason, and preview fingerprint; verify rejected scopes, missing metadata, invalid actor, and stale evidence leave all settlement data unchanged.
- [x] 3.3 Lock and reload checkout/Sales/payment/dependency evidence using stable order and existing settlement lock conventions; invalidate only verified exact payment IDs using targeted SalePayment behavior and reconcile headers/projection in one transaction; verify legitimate checkout and later payments survive.
- [x] 3.4 Add repair tests matching POS 16924 and the multi-method POS 16750 pattern; assert exact invalidation delta, correct zero-total status, correct POS paid/due, and immutable checkout snapshots, allocations, session facts, Sale prices, inventory, dispatches, and costs.
- [x] 3.5 Verify injected reconciliation/audit failures roll back all changes, concurrent evidence changes are rejected, and a second apply reports already repaired without another success audit or financial mutation.
- [x] 3.6 Document exact preview/apply examples, manual-review handling, audit inspection, and recovery after committed correction; verify examples include selection, setting, actor, reason, fingerprint and explain that no data repair runs during migration.

## 4. Integration verification

- [x] 4.1 Run focused POS split posting, multi-payment finalize, debt checkout, global settlement, and new repair tests using php artisan test with suitable filters; record results and resolve failures attributable to the change.
- [x] 4.2 Run composer test:fresh-sqlite to verify migration and broader compatibility; record any unrelated pre-existing failures with reproducible details.
- [x] 4.3 Run the completed command in dry-run on available historical data and inspect POS 16924, 16777, and 16750 plus positive-total candidates; deliver classifications and before/after proposals without applying real database changes.

## Workflow follow-up

- Deploy the verified posting fix before scheduling any selected historical repairs.
- Review the audit report and explicitly select production repairs as a separate operational action.
