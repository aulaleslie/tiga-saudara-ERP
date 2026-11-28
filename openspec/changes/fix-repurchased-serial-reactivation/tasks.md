# Tasks

## 1. Safe shared reactivation

- [x] 1.1 Add a shared locked reactivation operation and unresolved standard/POS return-claim, reservation, and custody checks; verify focused tests reject blockers with document references and preserve all state on failure.
- [ ] 1.2 Integrate ordinary purchase receiving, clearing obsolete dispatch linkage while preserving historical associations; extend `ReceiveSoldSerialNumberTest` with a real dispatch, cross-business/non-tax receipt, and resale, asserting new linkage and exactly-once stock effects. (Implementation complete; pending full end-to-end sale dispatch execution in test.)
- [ ] 1.3 Integrate consignment receiving and purchase-return replacement receiving without changing their disposition/accounting rules; verify focused reactivation and rollback tests for both workflows. (Implementation complete; pending dedicated consignment rollback test.)
- [ ] 1.4 Preserve approval-time validation and common lock ordering across receiving and return claim mutations; extend first-wins/stale-state tests and add focused two-connection MySQL coverage for receipt-vs-receipt and claim-vs-acquisition races on a disposable database. (Claim locking implemented; pending disposable two-connection MySQL race test coverage.)

## 2. Acquisition-aware return attribution

- [x] 2.1 Implement a shared acquisition-boundary resolver using causal approved receipt/replacement evidence, with conservative legacy handling; verify focused cases for ordinary/consignment acquisitions, reacquired replacements, same-unit repair, and ambiguous ordering.
- [x] 2.2 Apply the boundary to standard registration/replacement fallback and POS replacement-chain lookup/submission; verify ordinary, registered, and replacement serials cannot return against pre-acquisition sales, including after resale.
- [ ] 2.3 Revalidate the boundary at standard custody receiving and POS execution/approval, preserving historical entitlement accounting; verify stale requests roll back and same-acquisition repair/replacement returns plus new-sale returns remain valid. (Implementation complete; pending end-to-end stale-return execution rollback test.)
- [x] 2.4 Document acquisition-boundary and unresolved-claim behavior near the affected workflow documentation; verify the documented outcomes match the focused return tests.

## 3. Audited repair tooling

- [x] 3.1 Add Product-owned correction audit model/storage and transactional repair service; verify isolated migration compatibility and tests for complete evidence snapshots, audit failure rollback, and no stock/financial mutations.
- [ ] 3.2 Add `serials:repair-stale-dispatch-links` with bounded scanning, repeatable serial-ID filters, default dry-run, explicit apply, actor/reason checks, and skip reporting; verify focused command tests for invalid input, eligible cases, missing or conflicting provenance, active custody/claims, changed preview state, and repeat-run safety. (Pending: changed-preview-state concurrency test.)
- [x] 3.3 Add a synthetic regression fixture matching serial #2148's receive/sell/repurchase sequence; verify apply clears only the old pointer, preserves both purchases and old sale evidence, enables sellability, and writes one correction audit.
- [x] 3.4 Write the maintenance runbook with dry-run/apply examples, evidence interpretation, required actor/reason, and rollback constraints; verify examples against command help and isolated fixtures without applying to production or the restored snapshot.

## 4. Focused integration verification

- [ ] 4.1 Run focused `php artisan test --filter=...` groups for reactivation, acquisition boundaries, repair, existing serial availability, standard registration, POS resold serials, and first-wins approval; record commands/results and use the disposable MySQL race tests for actual lock guarantees. Broaden only for a concrete failure or uncovered dependency. (Pending: disposable MySQL race tests.)
- [x] 4.2 Run the repair command in read-only dry-run against the restored snapshot, first targeting #2148 and then scanning candidates; record evidence and skip reasons without applying any corrections.
- [x] 4.3 Validate the completed change with `openspec validate fix-repurchased-serial-reactivation --strict` and inspect the diff for unrelated edits; deliver focused verification results and remaining operational limitations.

## Workflow follow-up

- Production repair application requires a separately authorized execution with reviewed targets, actor, and reason; deployment must not apply repairs automatically.
- Archive only after implementation and review are complete.
