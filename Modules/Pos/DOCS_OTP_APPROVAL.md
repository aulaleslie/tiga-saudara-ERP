# POS Supervisor OTP Approval — Operational Notes

## Supported Actions
All eight active POS approval request actions support both **Queue Approval** and **Supervisor OTP Approval**:
- `CART_CLEAR` (`pos.cart.clear`)
- `LINE_REMOVE` (`pos.cart.line.remove`)
- `QTY_REDUCE` (`pos.cart.line.reduce`)
- `LINE_UNIT_PRICE_OVERRIDE` (`pos.overrides.price`)
- `LINE_TOTAL_OVERRIDE` (`pos.overrides.price`)
- `TRANSACTION_CANCEL` (`pos.void`)
- `CHECKOUT_AS_DEBT` (`pos.checkout.debt`)
- `RETURN_REFUND_PAYOUT` (`pos.returns.payout`)

Cash pickup (`SAFE_DROP`) retains its existing modal and payload while sharing the same durable OTP replay protection and rate-limit counters.

## Fresh-Code Behavior
- Each accepted 6-digit TOTP time step (30-second window, ±1 step drift) for a supervisor's active authenticator enrollment can authorize **at most one** POS approval across all POS actions and cash pickup.
- Reusing a previously accepted code returns HTTP 422 (`OTP_REUSED`) without rejecting the pending business request. Wait for the next 30-second code or use the Supervisor Approval Queue.
- Re-enrolling a supervisor's authenticator creates a new enrollment fingerprint and independent replay state.

## Rate Limits & Shared Production Cache
- **Pair limit:** 5 failed OTP attempts per `(cashier_id, supervisor_id)` pair within 5 minutes (`pos.otp.pair_max_attempts`, `pos.otp.window_seconds`).
- **Cashier-wide aggregate limit:** 20 failed OTP attempts per `cashier_id` within 5 minutes (`pos.otp.cashier_max_attempts`), preventing supervisor cycling.
- Exceeding either limit returns HTTP 429 (`OTP_RATE_LIMITED`) with `retry_after` seconds. Queue approval remains available.
- **Production requirement:** Configure a shared cache store (e.g., Redis) across all application instances so counters remain atomic and consistent.

## Lifetimes & Explicit Confirmation
- Pending requests expire **10 minutes** after creation (`created_at + 10m`).
- Approved execution tokens expire **10 minutes** after approval.
- OTP approval transitions the request to `APPROVED` and issues a one-time execution token; it **never** executes the action automatically. The cashier must still confirm with `Lanjutkan`.

## Migration Ordering & Rollback
1. Run additive migrations (`2026_12_02_000001_create_pos_supervisor_otp_states_table` and `2026_12_02_000002_add_authorization_method_to_pos_approval_tables`) **before** deploying application code.
2. Historical records with `authorization_method = NULL` are treated as `QUEUE` approvals.
3. If rolling back, roll back application code first and leave the additive table/columns in place to preserve audit evidence and replay history.
