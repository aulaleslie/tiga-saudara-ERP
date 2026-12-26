# Proposal

## Why

POS 16924 records Rp1,000,000 tender but projects Rp2,000,000 paid because its zero-total owner Sale inherited the original payment list. A read-only historical scan found 102 checkouts with 117 suspicious active payment rows on zero-total, zero-allocation Sales; this is a candidate population, not a verified repair count.

## What Changes

- Supply explicit owner payment slices, including empty lists, for every split Sale and reject payment conservation failures atomically.
- Mark zero-total POS Sales settled without creating payment records; retain unpaid status for positive-total Sales with no allocation and derive overall POS status from all live balances.
- Provide a dry-run historical audit and explicitly selected, audited repair command for verified inherited checkout payments, including positive-total Sales with zero allocation.
- Preserve later legitimate collections and immutable checkout facts; report ambiguous or dependent settlement histories for manual review.
- Add posting, historical classification, repair, rollback, and rerun regression coverage.

## Capabilities

### New Capabilities

- `pos-split-payment-repair`: Historical detection, evidence reporting, selective invalidation, and repeatable audited correction of inherited split payments.

### Modified Capabilities

- `pos-checkout-split-posting`: Explicit per-owner payment isolation, payment conservation, and zero-total Sale settlement semantics.

## Impact

Targets `Modules/Pos/Services/Adapters/SplitPosCheckoutPostingAdapter.php`, `InlinePosCheckoutPostingAdapter.php`, checkout allocation persistence, and new module command/service/audit storage. Reuses `SalePayment` targeted invalidation, `Sale::reconcileFromActivePayments()`, and `PosSettlementProjectionService`. Tests follow existing POS split, multi-payment, debt, and repair patterns. No new external dependency or payment API is needed. No product repricing, bundle revenue redistribution, inventory mutation, or automatic production repair is included.
