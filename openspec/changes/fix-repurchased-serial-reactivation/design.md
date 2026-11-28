# Design

## Context

See proposal.md for motivation. In the restored snapshot, serial #2148 (`X9LU895494`) has RECEIVED history #4284, SOLD #4749 for dispatch detail #435880, and later RECEIVED #4801 for receipt detail #4488 / approved receiving #1674 / purchase `PD-BL-2026-11-00180`. Its state is ACTIVE at location 6, non-tax, but retains dispatch #435880. The snapshot contains one ACTIVE serial with a dispatch link. These are investigation observations, not hard-coded repair inputs.

`PurchaseController` already validates locked serials in its receiving transaction, but its reactivation update omits `dispatch_detail_id`. Similar omissions exist in consignment receiving and purchase-return replacement receiving. `ReceivingSerialNumberValidationService` permits SOLD/RETURNED reuse; shared availability scopes correctly reject current dispatch links. `RegisteredOccurrences` can fall back to an old registration, and POS has a separate replacement-chain resolver. The sold-serial receiving test does not seed a real dispatch link and therefore misses the defect.

## Goals / Non-Goals

**Goals:** Establish one consistent transition for eligible reacquisition, preserve acquisition-specific attribution, and provide conservative audited correction of existing defects. Use current Laravel/module conventions and focused verification.

**Non-Goals:** Reverse original sales/payments, synthesize Sales Returns, change stock quantities during repair, weaken sellable scopes, rewrite historical dispatch lists, redesign return entitlement accounting, or execute production repairs during deployment.

## Decisions

### 1. Share the reactivation transition without unifying workflow accounting

Add a Product-module service used by ordinary receiving, consignment receiving, and purchase-return replacement receiving. It validates and mutates an existing serial under the caller's database transaction and serial row lock. Retain existing owner/location/tax, physical-condition, provenance, and accounting rules; clear the obsolete current dispatch link as part of successful reactivation. Keep approval-time validation authoritative rather than trusting AJAX or submission validation. Preserve previous dispatch snapshots, SOLD histories, and receiving associations.

Centralize unresolved-claim checks across standard Sales Return and POS Return using their existing consuming-status rules; rejected, explicitly cancelled, and fully resolved claims do not block. Serial-bearing saved claims/reservations and held custody block with document references. Maintain HeldSerialGuard rather than bypassing it. Use the same serial lock at return claim creation/execution and reacquisition; lock related evidence in deterministic order consistent with callers. Ensure repair follows that order too. A model-wide ACTIVE-implies-null rule is rejected because unrelated custody transitions require workflow context.

### 2. Bound attribution using causal acquisition evidence

Introduce a shared acquisition-boundary resolver for current serial provenance. Successful new acquisition records must reference their approved receipt or replacement-receiving evidence. Purchase and consignment receipts establish new acquisition boundaries. Purchase-return replacement receiving establishes a boundary for a separately reacquired replacement serial; an ordinary repair/release of the same held unit does not sever its legitimate return chain.

Evaluate the selected customer-held occurrence against the latest applicable acquisition on that same serial. Check both backward registration/replacement fallback and forward POS replacement traversal so a stale root cannot reclaim a newly acquired leaf. Historical root attribution remains available for reporting and consumed-entitlement accounting; operational eligibility uses the boundary-aware result. Keep original entitlement consumed even when an old serial is no longer operationally eligible. Resolve legacy boundaries from approved receiving associations and causal history. Never compare IDs across different history tables; ambiguous timestamps or missing evidence fail closed for mutation.

Revalidate on lookup/submission and at receiving/execution, including POS approval paths that execute receiving. A return already saved before acquisition cannot bypass this check. Same-acquisition repair/replacement and resold-new-acquisition returns remain supported.

### 3. Provide a separate conservative maintenance command

Proposed interface: `serials:repair-stale-dispatch-links {--serial-id=*} {--apply} {--actor=} {--reason=}`. No selector scans candidates in bounded batches; IDs allow targeted review. Dry-run returns candidate evidence and explicit eligible/skipped counts without writes. Apply requires an existing operator and a reason, rechecks each candidate inside its own transaction, and skips changed/uncertain records while reporting why.

Eligibility requires ACTIVE, an existing linked dispatch, a later approved acquisition for that product/serial, matching current location/tax/owner classification, and no later invalidating movement, unresolved claim, transfer claim, consignment claim, broken condition, or held custody. A later legitimate movement that cannot be reconciled is skipped. Require retained historical dispatch serial evidence before clearing its current pointer. Existing status alone is never evidence of repurchase.

Persist a Product-owned correction audit with serial ID/text, old/new dispatch, supporting receipt/history identity, before/after snapshots, actor, reason, and timestamp in the correction transaction. Follow the repo's existing repair-audit model/migration conventions. Failure to audit rolls back the pointer update. Already corrected records have no candidate link and produce no repeat audit. Do not append a synthetic physical RECEIVED event or alter inventory transactions.

### 4. Focus verification on observable lifecycle failures

Use isolated SQLite fixtures via focused `php artisan test --filter=...`; do not run tests against the restored snapshot. Extend `ReceiveSoldSerialNumberTest` with a real original dispatch, a later receipt in a different business/tax bucket, and a subsequent sale. Assert the cleared link, exactly-once stock changes, new sale pointer, both receipt associations, and original financial/history preservation.

Add focused cases for consignment and purchase-return replacement reactivation; unresolved standard/POS claims and held custody; ordinary and registered/replacement acquisition boundaries; same-acquisition return compatibility; command dry-run/apply/idempotency/skips/audit rollback; stale preview and competing approval rejection. Extend existing `PurchaseApproveFirstWinsSerialConflictTest`, `StandardSerialRegistrationFlowTest`, `POSReturnResoldSerialTest`, and availability-scope coverage where practical. SQLite proves stale-state and rollback behavior; use a focused two-connection MySQL test on a disposable database to verify row-lock serialization for claim-vs-acquisition and receipt-vs-receipt races. Do not claim SQLite verifies MySQL concurrency.

## Risks / Trade-offs

- Incomplete legacy provenance → skip repair and reject uncertain mutation with evidence for review.
- Historical attribution helpers also affect entitlement accounting → separate operational boundary checks from historical counting and test both.
- Different receiving paths have different custody policies → share transition checks, preserve caller accounting and disposition.
- Lock-order deadlocks → consistent serial/evidence locking and focused database-engine concurrency verification.
- Fixing only the pointer can hide a stock defect → repair changes no quantities; report classification disagreement rather than inventing balances.

## Migration Plan

1. Deploy additive correction-audit storage, transition fixes, return-boundary enforcement, and command together. No data correction runs in migrations.
2. Complete focused tests on isolated databases, then inspect a read-only dry-run against the latest production snapshot, targeting #2148 first.
3. After separate operational authorization, run reviewed apply against the intended environment with actor/reason and retain output. Verify sellable eligibility and unchanged stock/financial totals.
4. For rollback, disable further command application and revert code as needed. Retain audit and historical evidence; do not blindly restore an old dispatch pointer after subsequent activity. Any compensating correction requires a new locked evidence review.
