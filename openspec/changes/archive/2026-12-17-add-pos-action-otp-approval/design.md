# Design

## Context

See proposal.md for motivation. `PosApprovalRequestService` owns creation, polling, decisions, and audits. Queue approval requires `pos.supervisor.approval` plus the same permission used for direct execution in `PosCartActionAuthorizationService`; payout uses `PosRolePolicyService::hasDirectReturnPayoutAuthority`. There is no separate action-specific approve-only permission. A user eligible to approve already has direct authority for that action; normal operation does not need self-approval. Request creation does not prohibit directly authorized users, and approval has no identity-inequality check. Preserve that behavior.

Queue decisions currently read pending state and then update without a shared atomic decision boundary. Tokens default to ten minutes and consumption uses a conditional update. Polling can expose expired or consumed tokens. Pending requests have no enforced expiry. `validateToken` accepts an acting user ID but does not itself compare it to the requester unless callers pass the expected requester; make ownership unconditional.

Cash pickup uses `PosSupervisorApprovalService::approveSafeDropWithOtp`, a pickup-specific supervisor search, and `TwoFactorService::verifyCode`. The verifier passes `1` as the installed library's old-timestamp argument, not its window, and does not persist the returned accepted time step. This permits code reuse. Search applies the SQL limit before store/permission filters and returns empty results for an empty query, conflicting with the existing search spec. Correct these while extending action-aware discovery.

Row overrides already have canonical values, fingerprints, cart locks, and rollback/compensation patterns. Return payout already validates claim version/amount and uses token-before-request row locking. These foundations must be reused. The main cart spec also retains contradictory legacy cart-total requirements alongside explicit retirement requirements; this change follows the active action enum and retirement behavior and does not revive legacy actions.

## Goals / Non-Goals

**Goals:** One request lifecycle regardless of authentication route; durable POS OTP replay protection; bounded guessing; consistent execution guards; targeted verification of existing behavior and additions.

**Non-Goals:** Changing role bundles, granting approve-only permissions, introducing a self-approval prohibition, changing login or authenticator registration, adding SMS/email codes, reopening retired overrides, or changing cash pickup into the queue/token/final-confirmation workflow.

## Decisions

### 1. Reuse requests and execution coordinators

Add an authenticated OTP decision endpoint scoped to the request's requester, active setting, and POS session, reachable by both sell and payout pages. Keep payout request creation through its existing claim-specific endpoint. The client creates one request only after collecting its value/reason; both choices operate on that ID. Expose OTP on existing pending requests. OTP success transitions to the same approved state; existing action coordinators execute only after Lanjutkan. Do not create a second immediate-mutation path.

Use the existing action-to-direct-permission mapping as the single authority for queue approval, OTP eligibility, and execution checks. Reject unsupported and retired actions. Search defaults to pickup for compatibility and accepts an explicit active action for other callers. Apply eligibility before limiting results; support empty query per the current spec. Require active users, confirmed OTP, store membership via the existing settings relation, and both permissions; preserve Super Admin membership/permission bypass but still require active confirmed OTP for OTP verification.

Alternative: independent OTP handlers on every mutation endpoint. Rejected because they duplicate approval context and allow queue and OTP to diverge.

### 2. Serialize decisions and preserve existing lock order

Centralize queue/OTP approve, reject, cancellation, request replacement, and expiry decisions. Use transactions and authoritative row reloads/conditional transitions, with token-before-request order when a token exists, matching payout cancellation/execution. OTP verification and durable replay reservation must participate in a documented consistent lock order; take the supervisor replay lock before decision locks for OTP paths, with no reverse acquisition path. New token insertion and successful decision audit commit with the winning approval. Losing callers see the existing state, cannot issue a second token, and cannot extend expiry. Return tokens only to the owning requester.

Check pending expiry lazily on every decision/status/list/execution boundary; use created_at + ten minutes, including predeployment pending records. Approved expiry remains ten minutes from approval. No scheduler is needed for correctness. Rejected/cancelled/expired/invalidated requests require a new request. A declined OTP credential attempt leaves the business request pending unless it independently expired or another decision won.

### 3. Use a POS-specific durable OTP verifier

Reuse the installed Google2FA library with its correct timestamp/window signature, allowing the existing intended +/- one time-step drift. Add a module-owned replay-state table keyed by supervisor ID and a nonreversible enrollment identity, with the last accepted time step. Use a unique key and database lock/conditional advancement to prevent concurrent reuse across all POS actions and cash pickup. Store neither raw code nor secret. A new authenticator enrollment gets independent state. Do not change generic login/registration verification semantics.

Reserve the accepted step atomically with successful approval/audit. Roll it back if approval persistence fails. Cash pickup must couple the replay reservation to its approval and safe-drop transaction, so business validation failure cannot leave a successful orphan approval or consumed code. Rechecking an already approved request returns its result before attempting to reserve another OTP step.

Alternative: per-request replay flags or process-local cache. Rejected because another request, action, worker, or pickup could accept the same code.

### 4. Apply attempt limits across both POS OTP routes

Use shared atomic counters with five failed credential attempts per cashier/supervisor pair per five-minute window. Proposed aggregate default: twenty failures per cashier per five minutes, independent of supervisor ID. This numeric aggregate default is an implementation assumption, configurable without changing the agreed pair policy. Key limits by authenticated cashier identity across stores/routes to avoid route switching bypasses. Return HTTP 429 and retry timing while blocked; the fifth failure records failure and subsequent attempts are blocked. Already-decided requests and business-context failures do not count as credential failures. Counters must survive failed approval transactions and use the deployment's shared cache. Queue requests/decisions do not consume these limits.

### 5. Bind relevant context and revalidate at execution

Snapshot authoritative context server-side at request creation; validate it at approval and final execution while holding the existing cart/database locks. A client value mismatch alone remains retryable without consuming the token, preserving existing override semantics; authoritative context drift invalidates the request and requires a fresh one.

| Action | Relevant binding beyond requester/store/session/action/target |
| --- | --- |
| Quantity reduction | Exact line identity, product/serial selection, source quantity, requested lower quantity, loaded transaction identity |
| Line removal | Exact line contents and loaded transaction identity |
| Unit price / line total | Existing canonical minor-unit values and full pricing fingerprint, including dependencies that influence that row |
| Cart clear | Whole cart contents and loaded transaction state; preserve existing loaded-transaction restriction |
| Transaction cancellation | Transaction identity, ownership/eligibility and lifecycle version/state |
| Debt checkout | Transaction/cart commercial totals and payment state, customer/debt eligibility |
| Return refund payout | Existing claim ID, version, amount, return identity, paying session, and unpaid eligibility |

Unrelated edits must not invalidate line requests unless they change relevant calculation dependencies. At execution, recheck approver activity, store membership, `pos.supervisor.approval`, and the exact direct action permission, preserving Super Admin rules. OTP enrollment is checked when authenticating; execution authority checks apply equally to queue and OTP. Integrate payout's custom token validation as well as the general token service. Denial has no mutation, consumed token, or successful execution audit.

### 6. Keep UI and audit evidence consistent

Use shared vanilla-JS modal behavior compatible with existing sell and cash pickup patterns, including debounced action-aware supervisor selection, six-digit input, disabled confirmation until complete, error/retry messages, and clearing OTP on close/success/route change. Preserve requested value and reason during route switching. Do not persist OTP in browser storage. Keep Periksa and Lanjutkan state isolated by action and line and add the same option on the payout page. Explicitly display expiry and fresh-request guidance; never execute upon OTP success.

Persist authorization method on requests/audit metadata with historical queue fallback. Decision audits identify exact action, target, values, actors, time, and request; execution audits continue to indicate actual mutation success. Failed credential evidence must not mark the business request rejected. Ensure request logging excludes OTP and secret fields.

## Risks / Trade-offs

- One approval per authenticator step adds waiting for supervisors authorizing multiple actions -> show a fresh-code message and retain the queue alternative.
- More execution revalidation can invalidate previously valid tokens -> give a clear fresh-request message without partial mutation.
- Cache counters can diverge across app instances -> require the existing shared production cache; test atomic behavior rather than relying on process-local state.
- SQLite cannot establish production row-lock race behavior -> use focused SQLite tests for outcomes and a disposable MySQL/MariaDB integration run for competing decisions/replay/execution.
- Wider context binding can over-invalidate requests -> test both relevant drift and unrelated edits explicitly for each action family.

## Migration Plan

1. Add replay state and nullable authorization method metadata through additive POS migrations compatible with SQLite and MySQL/MariaDB; treat historical decisions as queue approvals.
2. Deploy migrations before server/client changes. Old clients remain able to use existing request and queue routes; cash pickup retains its payload and UI flow while receiving shared replay/attempt protection.
3. Run focused verification below and a staging smoke check on sell, queue, payout, and pickup.
4. Roll back application changes first if necessary; leave additive columns/tables in place to preserve evidence and replay history. Rolling back the OTP protection code restores the old reuse weakness and is an explicit operational trade-off.

## Focused Verification

- Extend existing `POSCartApprovalAsyncFlowTest`, `POSCartReduceQtyWithApprovalTest`, `PosApprovalTokenServiceTest`, `PosSafeDropOtpPickupTest`, row-override, debt, and payout suites rather than introducing broad unrelated coverage.
- Data-drive the eight-action permission matrix: direct execution, supervisory permission alone denied, exact action permission required, and Super Admin bypass; no new self-approval ban.
- Test both routes converge on one request/token, no mutation before confirmation, no expiry refresh, pending/approved expiry boundaries, cancellation/rejection races, and requester/store/session isolation.
- Freeze time for valid/invalid/expired/reused OTP, fresh-step success, enrollment replacement, shared pickup replay protection, pair and aggregate throttles, retry timing, and credential redaction.
- Verify relevant drift and unrelated edits, authority revocation, failed execution rollback, token replay, retired-action rejection, and loaded-transaction clear restrictions.
- Exercise real competing transactions on MySQL/MariaDB for queue versus OTP, OTP versus OTP on different requests, and cancel versus execute. Assert one winner and no duplicate token, audit, payout, or mutation; do not claim SQLite proves row-lock correctness.
- UI smoke checks: both choices, pending-request switch, no eligible supervisor, failed OTP fallback, expiry, Lanjutkan/Batalkan, and independent quantity/price states on sell and payout screens. Run focused `php artisan test` filters or `composer test:fresh-sqlite` with focused arguments supported by the script. Broaden only if failures indicate wider impact.
