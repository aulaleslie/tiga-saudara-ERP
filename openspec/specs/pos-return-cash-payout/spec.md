# pos-return-cash-payout Specification

## Purpose

Provide auditable full cash refunds for approved POS returns, connecting actual customer handover to the paying cashier session and preserving owner-specific financial allocations.

## Requirements

### Requirement: Approval establishes a bounded refund entitlement
New POS return approval SHALL persist the actual cash payable and its owner-specific allocations separately from debt reduction and merchandise value. Approval SHALL NOT mark the cash portion paid. Ordinary Sales Returns and existing completed returns SHALL NOT acquire new payout entitlement automatically.

#### Scenario: Return includes debt reduction
- **WHEN** approved returned value is Rp800000, with Rp600000 debt reduction and Rp200000 cash refundable
- **THEN** cash payable is Rp200000, debt reduction remains Rp600000, and no cash payment or drawer outflow exists yet

#### Scenario: Zero cash payable
- **WHEN** an approved return is entirely debt reduction or replacement
- **THEN** it completes without a payout claim requiring handover or a zero-value cash payment

#### Scenario: Existing completed return
- **WHEN** deployment or a read encounters a historical completed return with refund evidence
- **THEN** its payments, status and session history remain unchanged and it is excluded from new payouts

### Requirement: POS exposes eligible refunds for the current business
POS SHALL expose a searchable Pembayaran Retur list with return reference, original receipt, customer, full remaining refund and approval state. Eligibility SHALL require a new unpaid entitlement from an approved active POS Return whose POS business matches the current business. Owner allocations SHALL NOT replace the POS business as the queue boundary.

#### Scenario: Split-owner return
- **WHEN** a current-business POS Return includes refunds for two source owners
- **THEN** the queue presents one customer refund and preserves both owner allocations

#### Scenario: Ineligible target submitted directly
- **WHEN** a caller submits an ordinary Sales Return, another business's return, a reversed return, or an unapproved return to a payout endpoint
- **THEN** access or eligibility validation rejects the action without financial effects

### Requirement: Payout follows direct or queued POS authorization
A user with direct refund-payout permission SHALL proceed to handover confirmation without a supervisor request. Other eligible cashiers SHALL use the existing supervisor approval list. Queued decisions SHALL require both supervisory approval permission and the refund-payout action permission. No OTP SHALL be required. Existing Super Admin authority SHALL be preserved.

#### Scenario: Directly permitted cashier
- **WHEN** a cashier with direct payout permission selects an eligible refund
- **THEN** handover confirmation is available without a second approver and direct authority is recorded in the audit

#### Scenario: Supervised cashier
- **WHEN** a cashier lacking direct permission requests a payout
- **THEN** the request appears at /pos/supervisor/approval-requests with return, receipt, customer, original payment methods, full amount, requester and session
- **AND** approval alone creates neither payment nor drawer deduction

#### Scenario: Rejected or pending request
- **WHEN** a cashier attempts payout with a pending or rejected request
- **THEN** handover execution is blocked without cash or payment effects

### Requirement: Queued authority is bound and short lived
Payout approval SHALL authorize exactly one return entitlement, amount, business, requesting cashier and open terminal session. Tokens SHALL expire ten minutes after issuance and be consumed at most once. Expiry, session closure or changed entitlement SHALL require a fresh request. Other action tokens SHALL NOT authorize refunds.

#### Scenario: Session or amount changes
- **WHEN** a cashier uses approval from a closed or different session, or its approved amount differs from the current entitlement
- **THEN** payout fails and requires a fresh request

#### Scenario: Token expired or belongs to another action
- **WHEN** payout receives an expired token or a valid cart-action token
- **THEN** payout is rejected with no financial effects

### Requirement: Cashier confirms a full physical handover
The paying cashier SHALL explicitly confirm full cash handover from their current open terminal session. Partial amounts SHALL NOT be accepted. Original cash, non-cash or mixed tender SHALL all be eligible for approved cash payout. Payout SHALL NOT be capped by expected drawer cash, including when the resulting balance is negative.

#### Scenario: Different cashier and day
- **WHEN** today's cashier pays an eligible refund for yesterday's sale by another cashier
- **THEN** only today's paying session receives the outflow and the original session remains unchanged

#### Scenario: Transfer purchase refunded in cash
- **WHEN** a permitted or supervisor-authorized cashier confirms a refund for an originally transfer-paid purchase
- **THEN** the full refund is paid in cash and deducted from the paying drawer

#### Scenario: Negative resulting balance
- **WHEN** expected cash is Rp100000 and an authorized Rp200000 payout is confirmed
- **THEN** the payout succeeds and expected cash becomes -Rp100000

### Requirement: Payout commits exactly once and atomically
Handover SHALL atomically record one customer payout, linked owner-specific refund payments, one session cash outflow, audit evidence, required token consumption and completion status. Failed execution SHALL leave none of these effects. Retries or concurrent attempts SHALL NOT pay an entitlement twice or repeat commercial, inventory or debt corrections.

#### Scenario: Split-owner handover
- **WHEN** a Rp200000 entitlement allocated Rp120000 and Rp80000 across two owners is paid
- **THEN** refund-payment allocations total Rp200000 and exactly one Rp200000 drawer outflow is recorded

#### Scenario: Duplicate or concurrent confirmation
- **WHEN** two confirmations target the same entitlement or a successful request is retried
- **THEN** at most one payout commits and subsequent attempts identify the existing payout without a further deduction

#### Scenario: Failure after payment insertion
- **WHEN** payment persistence succeeds but a later ledger, token, audit or completion step fails
- **THEN** the entire transaction rolls back, preserving the unpaid entitlement and unconsumed approval

### Requirement: Paid refunds retain immutable payout evidence
Paid returns SHALL reject ordinary edits and cancellation that would alter or erase payout evidence. Payout history SHALL identify return, receipt, allocated payments, business, cashier, session, authorizer or direct authority, amount and handover time. A future correction SHALL require a separate audited workflow.

#### Scenario: Cancellation after cash handover
- **WHEN** ordinary cancellation or editing targets a paid return
- **THEN** the action is rejected and payment and cash-event history remain intact
