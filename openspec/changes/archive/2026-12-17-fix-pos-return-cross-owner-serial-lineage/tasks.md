# Tasks

## 1. Current fulfillment resolution

- [x] 1.1 Add a shared proven current fulfillment context to existing serial replacement lineage resolution; verify isolated fixtures resolve original sale to generated replacement sale across owners, distinguish reused serial occurrences, and reject unrelated, ambiguous, reversed, acquisition-boundary-crossing or in-flight evidence.
- [x] 1.2 Integrate the resolved context into submission and approval preview without weakening dispatch identity checks; extend POSReturnApprovalPreviewPlannerTest for cross-owner A to B to A and original-source pending intent, asserting effective sale/detail/dispatch/owner/location and unchanged source rows after preview.

## 2. Pending compatibility and transactional execution

- [x] 2.1 Align approval-plan persistence, occurrence claim keys and locked lifecycle revalidation with current fulfillment context, preserving original provenance; verify a pending #254-shaped fixture executes without recreation while its prior completed return remains unchanged, and conflicting existing linked Sales Returns remain blocked.
- [x] 2.2 Apply receiving, replacement-owner classification, dispatch and owner payment allocation against the current source; extend POSReturnCrossOwnerReplacementTest to verify cross-owner A to B to A stock buckets, serial state, backed paid/debt/charge conservation, no fresh collection or refund, and preservation of unrelated line/sibling payment allocations for paid and partially paid fixtures.
- [x] 2.3 Verify same-owner continuation after a cross-owner hop and subsequent return of newly held A using focused end-to-end fixtures; assert correct held occurrence and no owner transfer for a same-owner step, with lookup/current receipt agreement and ordered completed history.
- [x] 2.4 Add focused rejection and atomicity regressions for duplicate occurrence claims, reserved/unavailable replacement, state changes after preview, injected failure and retry; verify no partial context, linked document, inventory, serial, charge or payment effects and no duplicated effects after retry.

## 3. Focused integration verification

- [x] 3.1 Run composer test:fresh-sqlite with filters for changed test classes plus directly affected existing preview mutation-safety, serial lineage and owner-transfer tests; record exact commands/results and broaden only for failures or newly identified impact. If lock behavior changes, run a targeted MySQL concurrency check rather than treating SQLite as lock-contention evidence.
- [x] 3.2 Perform a read-only local before/after snapshot and preview check for TNC-TXN-2026-12-2104 if the fixture still matches investigation evidence; verify return #254 resolves current source 220670/439933/441737 and White Knight replacement ownership, report any legitimate blockers, and confirm no business-row mutation. Do not approve or repair the actual return as a test.
- [x] 3.3 Validate this change with openspec validate fix-pos-return-cross-owner-serial-lineage --strict and review the diff; verify implementation and tests stay within the scoped behavior and unrelated backup/ content is untouched.
