# Proposal

## Why

POS return approval currently records a CASH refund and completes the return without recording money leaving a cashier drawer. Separating refund entitlement from physical payout will make unpaid refunds visible and reconcile the paying session's expected cash.

## What Changes

- Add a searchable **Pembayaran Retur** surface inside POS for current-business, approved, unpaid POS refunds; exclude ordinary Sales Returns and historical completed returns.
- Prospectively change final return approval to establish immutable owner-allocated refund entitlement without creating payout payment evidence. Cash-payable returns await payment; zero-cash returns complete immediately.
- Allow full cash payout regardless of original payment methods, from the paying cashier's current open terminal session.
- Reuse POS direct-action permissions and `/pos/supervisor/approval-requests` for users lacking direct permission; no OTP. Bind single-use, ten-minute approval tokens to the return, amount, cashier and session.
- Atomically confirm handover, create linked refund payments and one refund cash-out event, consume approval when required, and complete the return. Allow signed negative expected cash.
- Preserve split-owner accounting, historical evidence, balance visibility restrictions and existing stock/serial/replacement execution. Block ordinary edits/cancellation after payout.
- Use focused automated verification and targeted UI checks; do not make a full-suite run a default completion requirement.

## Capabilities

### New Capabilities

- `pos-return-cash-payout`: Refund entitlement, payout queue, direct/supervised authorization, atomic handover and session accounting.

### Modified Capabilities

- `pos-return-approval-execution`: Defer cash-payment evidence and cash-payable completion until physical payout while preserving commercial and inventory execution.
- `pos-session-cash-reconciliation`: Include distinct return outflows in session reconciliation without treating them as pickups or reducing gross sales again.

## Impact

Primarily `Modules/Pos` return lifecycle, entities/migrations, POS shell, supervisor request/token services, permission registration and session summary/close reporting. Linked `SaleReturnPayment` evidence and Sales Return completion projections must recognize deferred payout. Existing approval-execution specs currently require immediate completion/payment evidence and are deliberately amended. Standard Sales Return settlement remains outside scope. No historical backfill, automatic cash correction, partial payout, OTP flow or new reversal workflow.
