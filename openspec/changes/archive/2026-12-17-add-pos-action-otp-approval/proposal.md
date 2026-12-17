# Proposal

## Why

Restricted POS actions currently depend on the supervisor approval queue, while cash pickup already supports an authenticator OTP at the terminal. Cashiers need either approval route for the same action without weakening existing permissions, explicit execution confirmation, or audit evidence.

## What Changes

- Offer queue approval or supervisor OTP for all eight active request actions: clear cart, remove line, reduce quantity, unit price override, line total override, transaction cancellation, debt checkout, and return refund payout.
- Both routes decide the same request atomically and issue one execution token; the cashier still confirms with `Lanjutkan`.
- Select active, confirmed-TOTP supervisors by action-specific permission and store membership, preserving Super Admin rules and direct execution. Do not introduce a separate self-approval restriction: approvers already require the corresponding direct permission.
- Expire pending requests after ten minutes and approved execution tokens ten minutes after approval. Revalidate supervisor authority and relevant action context at execution.
- Prevent accepted OTP time-step reuse across POS actions and cash pickup; limit failed attempts and preserve queue fallback.
- Distinguish OTP and queue decisions in audits without storing codes. Preserve values and reason when switching routes.
- Verify with focused feature, unit, concurrency, and UI checks; retain existing business eligibility restrictions.

## Capabilities

### New Capabilities

None.

### Modified Capabilities

- `pos-supervisor-otp-approval`: Action-aware supervisor discovery, OTP approval of existing requests, replay prevention, attempt limits, and audit provenance, including shared cash pickup protection.
- `pos-supervised-cart-actions`: Dual-route request lifecycle, atomic decisions, expiry, relevant context binding, authority revalidation, and final execution semantics across active POS request actions.

## Impact

Touches POS approval controllers/routes/services, token validation, supervisor search, sell and return-payout views, and focused POS tests. Add additive module migrations for durable POS OTP-use state and approval method metadata as needed. Reuse the installed authenticator library without adding a dependency; keep registration/login behavior outside scope. Coordinate with the completed `add-pos-return-cash-payout` change for its payout-specific claim/version/session guards. No permission bundle changes, retired-action revival, or relaxation of loaded-transaction clear restrictions.
