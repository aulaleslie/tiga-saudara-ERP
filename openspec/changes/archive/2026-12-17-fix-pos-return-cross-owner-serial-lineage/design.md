# Design

## Context

See proposal.md for motivation. Local read-only investigation found transaction 15936, checkout 15542, product 4035. Return 253 / line 379 completed A (serial 2797) to B (2727). Original sale/detail/dispatch are 220662/439923/441725 under White Knight (owner 4). B now belongs to replacement sale/detail/dispatch 220670/439933/441737 under Top IT (owner 2); dispatch 441737 links back through pos_return_line_id 379. Pending return 254 / line 380 stores B to A but retains the original source references. A was ACTIVE and not broken at inspection; this is evidence at inspection time, not a promise of later eligibility.

PosReturnApprovalPreviewPlannerService::resolveDispatchDetail detects B's current dispatch, rejects its sale mismatch, and retains the blocker even when falling back to the stored original dispatch. dispatchMatchesLine requires exact source sale/detail identity. PosReturnSerialReplacementChainResolver already follows causal return events instead of rejecting reused serial identities. PosReturnApprovalPlanPersistenceService consumes stored parent-line dispatch references for claims; lifecycle locks and revalidates before execution. Consequently a preview-only bypass would leave downstream ownership and claim context incorrect.

## Goals / Non-Goals

**Goals:** Preserve original POS provenance while deriving one authoritative current fulfillment context across preview and execution. Continue valid pending intent without document recreation. Keep execution atomic and auditable.

**Non-Goals:** Automatic execution of return 254, historical repair, new replacement eligibility policy, bundle scope redesign, cash payout changes, schema changes or a broad return subsystem rewrite.

## Decisions

### 1. Resolve provenance and current fulfillment separately

Extend the existing replacement-lineage services with a shared context resolver rather than relaxing sale matching globally. Start with original POS/checkout provenance and the claimed held occurrence; follow completed, non-reversed return lines and generated replacement dispatch links to prove the effective sale, detail, dispatch, owner and location. Preserve acquisition-boundary and in-flight checks and distinguish event IDs from reusable serial identities. Reject missing, ambiguous or unrelated evidence. A mutable serial dispatch pointer alone is not sufficient proof.

Use the context in submission and preview and across persisted-plan claim checks, receiving and execution. Original transaction/checkout and completed historical events remain traceable; execution fields and claim keys must consistently represent the proven current occurrence. Avoid hardcoded transaction IDs or product-only dispatch matching.

### 2. Revalidate pending intent without mutating previews

Preview computes effective context in memory, retains original provenance and reports actionable blockers. Existing #254-shaped pending records are accepted only if selected serial pair, product, quantity and financial intent validate against the proven occurrence. At final approval, rebuild and validate under existing dependency locks before any context synchronization or linked Sales Return creation. Persist effective targets/provenance within the same transaction and reload relations before downstream consumers use them. Validate already-linked Sales Returns against the resolved plan; conflicting links remain blocked rather than silently rewritten. No backfill or repair command is required for the observed pending record, which has no linked Sales Return.

Alternative rejected: rewriting pending records on page load or changing B's serial dispatch pointer to the original sale. Both conceal provenance and can misdirect stock or accounting.

### 3. Move value from the current owner

Classify same-owner versus cross-owner using the effective source owner and selected replacement location owner. Reuse current owner-transfer accounting for proven residual charge and backed payments; for B to A debit the current Top IT sale, receive B at its source location and dispatch eligible A from White Knight. Do not deduct the original charge twice, create fresh customer payments/refunds or rewrite the first completed return. Preserve original collection evidence and sibling transfer allocations. Current receipts and lookup must agree with the resulting held occurrence.

Alternative rejected: merely suppressing dispatch_context_mismatch. It can misclassify the second replacement as same-owner because the original source and A share owner 4.

### 4. Focus verification on behavior and affected services

Create isolated fixtures reproducing the observed cross-owner chain and stale pending references; never depend on local numeric IDs. Extend POSReturnCrossOwnerReplacementTest and POSReturnApprovalPreviewPlannerTest, and the existing preview mutation-safety coverage where appropriate. Add targeted chain/claim cases alongside existing serial lineage tests, reusing project fixture patterns.

Required focused assertions:
- A to B to A completes with one held unit, both events preserved, correct current dispatch/owner and a subsequent A return eligible.
- Pending legacy-shaped B to A previews without writes and executes the same document; first completed event remains unchanged.
- Charge, effective paid, debt, stock buckets, serial state and original collection evidence reconcile; unrelated line/sibling allocations remain unchanged. Include fully paid and partially paid backing.
- Cross-owner followed by same-owner replacement uses the current source without an extra owner transfer.
- Unrelated/ambiguous lineage, competing current-occurrence claims and unavailable/reserved replacements remain blocked.
- A state change after preview is revalidated; injected execution failure rolls back context and physical/accounting writes; retry adds no duplicate effects.

Run composer test:fresh-sqlite with filters for the changed test classes and directly affected existing suites. Expand only for failures or additional affected behavior; a full repository suite is not required by this change. SQLite verifies transactional behavior but does not prove MySQL lock contention. Reuse existing lock patterns; add a focused MySQL concurrency check only if locking behavior changes.

After implementation, optionally inspect the real transaction with read-only snapshot/preview calls to confirm #254 resolves to current source 220670/439933/441737 and White Knight replacement ownership. Compare relevant rows before and after preview. Do not approve, dispatch, repair or settle local business records for verification.

## Risks / Trade-offs

- Incomplete historical lineage -> block with an actionable reason; no guessed dispatch or broad history repair.
- Mixed original/effective references -> shared context and end-to-end assertions covering claims, persisted plan and physical effects.
- Duplicate owner charge or payment -> use current remaining authority and backing chain; assert aggregate and sibling invariants.
- Stale preview or competing replacement -> validate context and reservation state within the existing locked approval transaction.
- Broader bundle behavior -> preserve existing scope and run directly affected lineage coverage when shared resolver paths change.

## Migration Plan

Deploy code after focused regressions pass; no schema migration or data backfill is planned. Reopen pending return preview and require ordinary authorized approval. Existing invalid intent remains blocked for review. Code rollback restores prior validation behavior; it does not reverse legitimate completed business events. Any later business reversal uses existing audited workflows.
