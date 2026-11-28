# Design

## Context

See proposal.md for motivation. `PosReturnController::approve()` invokes `executeApprovalFromPreview()`. `PosReturnLifecycleService::applyCashSettlementForSaleReturn()` currently inserts CASH `SaleReturnPayment` rows; `finalizeApprovalExecution()` stamps completion and settlement. These paths do not create session cash events. Existing separate settlement endpoints also need guarding against bypass.

`PosReturnSubmissionService` copies the transaction business into the wrapper's `setting_id`; lines retain `source_setting_id` and linked owner/sale details. `PosReturnLookupService` already scopes source lookup by POS business. The wrapper business, not a linked owner's business, governs payout eligibility.

`PosCartActionAuthorizationService` allows direct action permission or an approved token. `PosApprovalRequestService` and `PosApprovalTokenService` provide the supervisor queue, ten-minute token issuance, context validation and conditional single consumption. They require extending supported actions and validation rather than introducing OTP. `PosSessionExpectedCashCalculator` already subtracts all OUT events, but summary category totals and reconciliation presentation need explicit refund support.

Existing tests include `POSReturnSettlementWorkflowTest`, `POSReturnApprovalWorkflowTest`, approval-preview execution tests, `POSCartApprovalAsyncFlowTest`, `POSSessionSummaryViewTest` and `POSSessionCloseWorkflowTest`. Some exercise the older staged lifecycle, so verification must cover the actual approval-preview route too.

## Goals / Non-Goals

**Goals:** Make cash payable distinguishable from money already handed over, conserve owner allocations, and make one database commit authoritative for payout and drawer movement. Keep existing return valuation, debt-first treatment, rounding, stock and serial execution at approval.

**Non-Goals:** No partial payments, non-cash disbursement UI, historical payout inference, new cash reversal mechanism, generic Sales Return payouts, OTP or full-suite verification requirement.

## Decisions

### 1. Persist a prospective entitlement instead of inferring unpaid cash

Introduce a claim header unique to the POS Return, with business, currency-precision amount, policy/version marker, unpaid/paid state, approval time and eventual payout linkage. Persist allocations to each linked Sales Return with actual refundable amount and separate debt-reduction evidence. Use integer minor units for comparisons and allocation sums; convert only at existing decimal persistence boundaries.

Create this evidence inside new final approval from its canonical `actual_refund` and `debt_reduction` results. Do not derive it later from mutable source payments, line `expected_cash_amount`, wrapper total or current sale due. Approval's source-payment corrections must continue reserving the refunded value exactly once; the claim is the durable liability after those corrections. Existing completed returns have no new claim and remain untouched. Older unexecuted drafts approved after deployment use the new path.

A positive claim leaves the wrapper and cash-payable linked Sales Returns in existing `awaiting_settlement`, displayed as **Menunggu Pembayaran**. Non-cash groups may complete independently; a mixed wrapper completes when all execution and payout obligations finish. Awaiting settlement already consumes return quantity and must keep doing so. Leave cash `paid_amount` and cash settlement timestamps unset until handover; expose debt reduction distinctly so balances reconcile. Zero-cash groups complete without zero-value payment rows. Source-sale archival must respect completion timing without preventing approved full-return source corrections.

Alternative rejected: keeping approval-created payment rows plus a second handover flag would continue presenting unpaid refunds as paid. Automatically creating claims for historical paid records cannot prove whether cash was already handed over.

### 2. One payout with owner allocations and one drawer event

Add a payout header unique to its claim, recording business, paying session, cashier, amount, authorization mode, supervisor/request references when applicable and handover timestamp. Link its allocations to newly created `SaleReturnPayment` rows. Maintain unique allocation/payment evidence and a single `RETURN_REFUND_OUT` cash event referencing the payout. Owner allocation sums must equal the claim and payout totals exactly. Do not introduce an owner transfer or pickup to represent the same physical money.

Handover creates payment evidence from frozen allocations without repeating source-sale payment corrections, return receiving, stock mutations, valuation or debt reduction. A return originally paid by transfer or mixed methods can be paid in cash. Session attribution follows the current paying drawer and never the original checkout session.

### 3. Extend the existing role-aware approval list

Proposed permission names: `pos.returns.payout` for direct execution and `pos.returns.payout.request` for requesting execution. Register both through existing permission governance; do not grant direct payout broadly to existing cashier roles. A requester also needs ordinary POS access and ownership of an open terminal session. Supervisor decisions require `pos.supervisor.approval` plus `pos.returns.payout`; preserve existing Super Admin behavior. Direct permission removes the need for a second approver or synthetic approval record.

Add `RETURN_REFUND_PAYOUT` to active action types and all request, permission, audit, filter and queue-label mappings. Use a distinct refund target rather than cart line IDs. Snapshot claim identity/version, business, exact minor-unit amount, requester and session. Supervisor review shows return/receipt/customer and original payment methods. Pending, rejected, cancelled and expired states remain visible in the existing flow.

Tokens expire ten minutes after issue. Validate exact action, target, requester, business, session and amount fingerprint at execution. The generic token validator does not itself check all financial payload fields, so the payout coordinator must. Session closure or changed entitlement invalidates execution and requires a fresh request. Direct execution still performs all business, session and amount checks and records its permission authority.

### 4. Serialize execution against payout and session closure

Use one database transaction for revalidation, payment creation, payout persistence, ledger outflow, token consumption, cache calculation, audit and completion. Lock the paying session first, then claim/return and allocation records in deterministic order; lock token/request before validating and consuming supervised authority. Use the same session locking convention as close/finalize so closure cannot race a payout into a closed drawer. Add unique constraints as the final protection against two sessions paying the same claim.

Recheck active user authority, current business, session ownership/open terminal status, approved and non-reversed return, unpaid claim, immutable allocation sum and authorization before writing. A replay for an already-paid claim returns existing authorized payout context instead of generating payment again; a conflicting request reports already paid. Scope replay responses so another business cannot obtain payout details. A failure rolls back token consumption and all money effects. Expected cash may become negative; do not impose a balance cap or require expected-cash visibility.

### 5. Reuse the POS shell and expose the actual money state

Add **Pembayaran Retur** inside the sell shell as a searchable paginated panel/modal, preserving the existing cart. Include return reference, receipt, customer, full refund and request status. Direct users receive handover confirmation; restricted users request, check approval and then confirm **Konfirmasi Penyerahan Tunai**. No editable amount. Refresh authoritative state after failures/replays and never show a supervisor approval as a completed payout.

Update return detail/status and lifecycle toolbar so the legacy Selesaikan Tunai action cannot bypass the payout coordinator for new claims. Audit linked standard Sales Return payment/settlement endpoints as well: a new POS claim cannot be paid outside this coordinator. Hide/reject ordinary paid-return edit/cancel/archive reversal paths; a future reversal requires separate design. Pending claim invalidation must also invalidate queued authority and follow existing audited lifecycle guards, never silently undo committed commercial execution.

### 6. Reconcile through the ledger with explicit refund totals

Extend event labels and summary/reconciliation views with return outflow totals and payout references. Use the calculator's signed ledger amount for threshold, close/finalize and variance. Keep checkout gross sales, cash tender/change, Kas Bon collections and safe drops distinct. Preserve `pos.sessions.viewExpectedCash` filtering on server responses and UI; permitted users can see a payable refund without receiving protected drawer balances.

### 7. Focus verification on changed financial boundaries

Add focused feature tests for new claim approval, direct/supervised payout, queue scope and session accounting. Reuse fixture helpers; cover public approval-preview and payout routes, not only internal legacy services. Exercise split-owner allocation, mixed return/replacement, debt-only zero refund and transfer-paid purchase cases. Verify once-only replay and competing claims with database constraints; use a small isolated MySQL concurrency test where SQLite cannot prove row-lock behavior. Never use live business transactions for mutating verification.

Run targeted `php artisan test --filter=...` groups in the existing isolated SQLite setup, adding only affected lifecycle, approval, summary/visibility and closing regressions. Record exact commands/results. Run a targeted POS/supervisor UI smoke check if a local app is available; otherwise document it as pending, not passed. Broaden checks only if focused failures expose adjacent impact. No full suite is required by this change.

## Risks / Trade-offs

- Deferred payment changes existing completion assumptions -> update return status/payment projections and the approval tests that currently assume immediate payout; preserve standard Sales Return behavior.
- Approval may already have reduced source customer-payment evidence -> persist the claim in that same transaction and never calculate a second refund from corrected source balances at handover.
- A second payment endpoint could bypass payout protections -> guard POS-linked claim settlement across both POS and Sales Return entry points.
- Concurrent cashiers or session close could race -> deterministic locks, uniqueness, token conditional consumption, and focused rollback/race verification.
- Historical CASH records do not prove physical payment -> no automatic claim backfill or new historical drawer events.
- No partial payout means insufficient physical cash requires waiting -> retain the unpaid claim and request a new session-bound approval when needed; signed expected cash is not a physical balance guarantee.

## Migration Plan

1. Add claim/allocation/payout structures, reference columns and uniqueness/indexes through additive module migrations compatible with SQLite and production MySQL; register permissions and action/event labels.
2. Deploy lifecycle, payout, queue and presentation changes together. Only successful approvals using the new policy create claims; do not infer a rollout cutoff from record dates.
3. Verify with synthetic fixtures and targeted tests, then a local/staging direct and supervised handover smoke flow. Confirm historical records remain byte-for-byte unchanged in relevant evidence fields.
4. After any new claims exist, do not roll back to an application that pays at approval. Disable payout entry if necessary while retaining claims, payments and cash events; fix forward. Drop additive structures only if proven unused, never after recorded payouts.
