# Tasks

## 1. Prospective refund claims and lifecycle

- [x] 1.1 Add module migrations/models for unique per-return claims, owner allocations, payout evidence and payment/cash-event links with policy marker and minor-unit monetary comparisons. Verify fresh isolated SQLite migrations and unique constraints with focused schema/model tests; no historical backfill.
- [x] 1.2 Refactor approval-preview execution to persist actual-refund entitlement and debt reduction atomically, defer cash payments, retain quantity consumption, and leave positive-cash returns awaiting settlement. Verify through the public approval route with paid, partly paid and debt-only fixtures; assert no cash event/payment before handover.
- [x] 1.3 Adapt linked Sales Return balances, completion/timestamps and source archival to deferred payout while preserving replacement/stock/serial execution. Update affected approval/settlement tests and verify split-owner, mixed replacement/refund, zero-cash completion and approval retry do not duplicate commercial effects.
- [x] 1.4 Guard legacy POS and linked Sales Return settlement/payment endpoints against bypassing new claims. Verify direct endpoint calls cannot pay or complete new cash claims without the payout coordinator and historical completed/ordinary Sales Return behavior remains unchanged.

## 2. Existing supervisor-list authorization

- [x] 2.1 Register direct payout and request permissions plus RETURN_REFUND_PAYOUT action/audit mappings in existing permission governance. Verify permission tests cover direct, request-only, unauthorized and existing Super Admin behavior without broad automatic direct grants.
- [x] 2.2 Extend request creation, supervisor queue/filter/detail and decision handling for refund targets with receipt/customer/original tender, full amount, business and session snapshots. Verify queue scoping and both supervisor permissions; approval/rejection must create no payment or drawer movement.
- [x] 2.3 Bind ten-minute single-use tokens to exact claim/version/amount/business/requester/session and invalidate unusable authority. Verify expiry, changed amount, closed/different session, other cashier/business/action, cancelled/rejected requests and consumed-token attempts with focused authorization tests; document the direct-versus-request permission behavior alongside existing POS permission guidance.

## 3. Atomic cash handover

- [x] 3.1 Implement one payout coordinator and routes for direct and supervised full handover, using frozen claim allocations and deterministic session/claim/token locks. Verify a split-owner payout creates linked payments totaling the claim, one RETURN_REFUND_OUT event, correct completion and no repeated source payment/debt/stock corrections.
- [x] 3.2 Add replay and concurrency protection with uniqueness and scoped existing-payout responses. Verify duplicate clicks, two competing sessions and token reuse produce at most one payment set/outflow; use an isolated focused MySQL race test for payout-versus-payout and payout-versus-close where SQLite cannot establish row-lock behavior.
- [x] 3.3 Enforce atomic failure and signed expected cash without a balance cap. Verify injected failures after payment/event/token/audit stages roll back all payout effects and token consumption; verify negative resulting cash, transfer/mixed original tender, invalid partial amount, nonterminal session and foreign/closed session cases.
- [x] 3.4 Protect paid-return edit/cancel/archive-reversal actions and preserve payout references/actors/time. Verify ordinary mutations cannot erase evidence, historical completed returns never enter the queue, and a different cashier's current session pays without changing the source session.

## 4. POS surface and session accounting

- [x] 4.1 Add Pembayaran Retur in the existing POS sell shell with paginated search, eligible current-business refunds, request status/checking and explicit Konfirmasi Penyerahan Tunai; preserve cart state and disallow amount edits. Verify focused view/route tests cover both permission paths and stale/already-paid UI recovery.
- [x] 4.2 Update return details and lifecycle toolbar to display Menunggu Pembayaran and paid handover references, routing new claims through the payout flow. Verify mixed/zero-cash status rendering and no legacy settlement bypass control for new claims; document the cashier/supervisor steps in the feature handoff.
- [x] 4.3 Add distinct refund-outflow labels/totals to session timeline, summary/reconciliation and affected close/finalize reporting. Verify Rp500000 opening plus Rp1000000 net cash sales minus Rp200000 refund equals Rp1300000, counted Rp1300000 yields zero variance, and gross sales/pickups/change/Kas Bon totals are unaffected.
- [x] 4.4 Preserve expected-cash visibility filters in payout and summary responses. Verify users without pos.sessions.viewExpectedCash can perform authorized refunds without receiving protected drawer values and signed ledger/cache/closing balances agree.

## 5. Focused integration verification

- [x] 5.1 Run the new payout test groups plus affected approval-preview execution, POSReturnSettlementWorkflowTest, POSCartApprovalAsyncFlowTest, session summary/visibility and POSSessionCloseWorkflowTest filters in the project's isolated test environment. Record exact commands/results and any focused production-engine race-test limitation; broaden only for demonstrated adjacent failures, not a default full-suite run.
- [x] 5.2 Smoke-check one direct and one request/approve/confirm POS flow, queue rejection/expiry and an unchanged cart using synthetic local/staging data. Record UI evidence or explicitly mark unavailable browser/app verification pending; do not mutate live historical transactions.
- [x] 5.3 Record migration/permission rollout and forward-fix rollback constraints in the handoff, reconcile each spec scenario to focused test or explicit smoke evidence, and run openspec validate add-pos-return-cash-payout. Verify no unrelated files or historical evidence were changed.
