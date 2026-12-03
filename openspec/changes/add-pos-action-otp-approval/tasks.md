# Tasks

## 1. Shared authority and additive persistence

- [x] 1.1 Centralize active action permission mapping for direct execution, queue approval, and OTP eligibility; verify a data-driven eight-action matrix covering direct authority, supervisory permission alone, action-specific permission, request permissions, Super Admin, and retired action rejection without adding a self-approval ban.
- [x] 1.2 Add POS module migrations/models for supervisor enrollment replay state and nullable authorization method metadata; verify SQLite and MySQL/MariaDB migrations, unique replay identity, and historical queue fallback.
- [x] 1.3 Extend supervisor search with action context and pickup default, filtering eligible users before limiting and supporting empty queries; verify active/confirmed OTP, store membership, permission mismatch, Super Admin, unknown action, and later eligible matches in focused search tests.

## 2. Atomic request lifecycle

- [x] 2.1 Refactor approval/rejection/cancellation/replacement to share authoritative transactional decisions with documented compatible token-before-request locking; verify one token/audit and no expiry refresh using existing async-flow tests plus deterministic losing-decision tests.
- [x] 2.2 Enforce ten-minute pending expiry and ten-minute approved token expiry in status, queue, decision, and execution paths; verify frozen-time boundary tests, predeployment pending behavior, no usable consumed/expired token, and fresh-request guidance.
- [x] 2.3 Record queue decision provenance and exact request/action/value/actor context, keeping credential failure separate from business rejection; verify successful audit content and transaction rollback on token/audit failure.

## 3. Shared POS OTP protection and decision endpoint

- [x] 3.1 Implement a POS-specific authenticator verifier with explicit drift window, durable accepted-step advancement per supervisor/enrollment, and atomic replay protection; verify accepted/reused/expired/fresh-step codes, enrollment replacement, and rollback on approval persistence failure without altering login/registration verification.
- [x] 3.2 Add shared pair and cashier-wide failure limits with retry timing (five per pair and configurable twenty per cashier per five minutes); verify blocked attempts skip verification, supervisor/route switching cannot bypass counters, counters survive rollback, and queue approval remains usable.
- [x] 3.3 Add a requester/store/session-scoped OTP approval route using existing request context and shared decision logic; verify success returns approved state without mutation, repeated success exposes the original result only, invalid OTP preserves pending status, and forged IDs/scope/action/permissions fail.
- [x] 3.4 Integrate replay/attempt protection into cash pickup with atomic approval/safe-drop persistence; extend PosSafeDropOtpPickupTest to verify cross-action reuse rejection, fresh-code success, unchanged payload/business limits, and no orphan successful approval on payout failure.
- [x] 3.5 Add OTP audit provenance and credential redaction across request logs, audits, errors, and responses; verify captured log/audit assertions contain neither submitted codes nor authenticator secrets.

## 4. Context and execution guards

- [x] 4.1 Bind clear/remove/reduce requests to authoritative action-relevant cart context and validate under existing cart locks; verify exact approved value, relevant drift invalidation, unrelated edit survival, and loaded-transaction clear restrictions in focused cart tests.
- [x] 4.2 Reuse canonical row-override payload/fingerprint/coordinator behavior and bind cancellation/debt requests to relevant authoritative transaction/payment state; verify pricing dependency changes, unrelated edits, request permissions, and no mutation before Lanjutkan in focused override/debt/cancellation tests.
- [x] 4.3 Make requester ownership unconditional in token validation and recheck approver activity, store, and action permissions at execution for both routes; verify cross-requester/session/action rejection and authority revocation without token consumption or partial mutation.
- [x] 4.4 Apply shared execution guards to payout's custom locked token/request validation while preserving claim version/amount/paying-session eligibility; verify claim drift, revoked authority, token reuse, and atomic payout failure using focused payout tests.

## 5. Cashier interface and operational notes

- [x] 5.1 Add shared Request approval / Approve with OTP interaction to all active sell action entry points, retaining request ID/value/reason across switching; verify eligible selection, failed OTP fallback, existing approved result, expiry, explicit Lanjutkan/Batalkan, and independent line/action states with focused UI checks.
- [x] 5.2 Add the same interaction to the return payout screen using claim-specific request creation; verify no cash handover on OTP success alone, no eligible supervisor fallback, and OTP clearing without browser persistence on close/success/route change.
- [x] 5.3 Document OTP fresh-code behavior, pair/aggregate limits, shared production cache requirements, migration ordering, and rollback in existing POS documentation; verify the instructions match configuration and observed UI behavior.

## 6. Focused integration verification

- [x] 6.1 Run focused PHP tests for async cart approval, quantity reduction, row overrides, debt/cancellation, token service, supervisor search, cash pickup OTP, and return payout using php artisan test filters or the fresh SQLite helper; record exact commands/results and resolve regressions without unrelated suite expansion.
- [x] 6.2 Execute competing transactions on a disposable MySQL/MariaDB database for queue versus OTP, cross-request OTP reuse, cancellation versus approval/execution, and repeated execution; verify one winner with no duplicate token, audit, mutation, or payout and record database/version/results.
- [x] 6.3 Smoke-check sell, queue, payout, and cash pickup end to end for both approval routes, expiry, fallback, and explicit confirmation; record the tested action matrix and any environment limitations before claiming verification complete.
