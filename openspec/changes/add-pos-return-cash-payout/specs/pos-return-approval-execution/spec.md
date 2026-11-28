# POS Return Approval Execution Delta

## MODIFIED Requirements

### Requirement: Final Approval Executes Ready Preview Atomically
The system SHALL allow an authorized approver to execute final POS Return approval from the approval preview page only when the latest preview has zero blockers and zero warnings. Execution MUST use the persisted POS Return line intent and a freshly rebuilt approval preview plan. New approval execution MUST establish refund entitlement without creating physical payout payment evidence. Execution MUST run in one database transaction and MUST rollback all POS Return, Sales Return, Sale, dispatch, stock, serial, payment, and audit mutations when any step fails.

#### Scenario: Ready preview executes successfully
- **WHEN** an authorized user confirms final approval for a pending POS Return whose latest preview has no blockers and no warnings
- **THEN** the system persists the execution plan, applies all required return effects, marks approval approved, leaves cash-payable linked Sales Returns and the POS Return awaiting payment, and completes only groups with no outstanding payout

#### Scenario: Warning blocks final approval
- **WHEN** an authorized user attempts final approval for a pending POS Return whose latest preview has one or more warnings
- **THEN** the system blocks final approval with the warning details
- **AND** no lifecycle, stock, serial, dispatch, payment, Sale, or Sales Return mutation occurs

#### Scenario: Execution rollback on failure
- **WHEN** final approval encounters an error while applying any stock, serial, dispatch, payment, Sale, or Sales Return effect
- **THEN** the system rolls back the entire final approval transaction
- **AND** the POS Return remains pending approval

#### Scenario: Positive refund waits for handover
- **WHEN** final approval determines a positive actual cash refund
- **THEN** the POS Return displays Menunggu Pembayaran, the cash-payable linked Sales Returns remain unpaid, and no refund payment or session outflow is created
- **AND** stock, serial, commercial correction and debt reduction effects commit once

#### Scenario: No cash payable completes immediately
- **WHEN** ready approval has no positive cash refund after debt reduction and replacement execution
- **THEN** the return completes without a zero-value cash payment

### Requirement: Cash Return Corrects Source Sale
For every cash-return POS Return line, the system SHALL receive the returned stock and serials, reduce the original customer-facing Sale detail quantity and monetary fields, reduce the active dispatched quantity, create stock mutation transaction rows for every affected stock-managed product, adjust Sale payments through active/invalidated payment state, persist the actual refund entitlement separately from debt reduction, and leave cash-payable linked Sales Returns awaiting payment until handover creates Sale Return Payment refund evidence and completes them. If all customer-facing Sale detail quantity and active dispatched quantity reach zero, the system SHALL mark the source Sale as returned and archive it with an audit note referencing the POS Return or Sales Return once the applicable return completion requirements are satisfied.

#### Scenario: Partial cash return modifies sale and dispatch
- **WHEN** final approval executes a cash return for part of a Sale line
- **THEN** the source Sale detail quantity and amount are reduced by the returned quantity and cash-return amount
- **AND** the source dispatch detail active dispatched quantity is reduced by the returned quantity
- **AND** stock and mutation transaction records reflect the received return

#### Scenario: Full cash return archives sale
- **WHEN** final approval executes cash returns that reduce all customer-facing Sale detail quantity and active dispatched quantity to zero
- **THEN** the source Sale is marked returned and is archived when the applicable return completion requirements are satisfied
- **AND** the Sale totals, paid amount, due amount, and payment status are set to zero-settled values

#### Scenario: Cash return serial remains visible as returned
- **WHEN** final approval executes a cash return for a serial-tracked item
- **THEN** the returned serial is received back to the original source location as active stock
- **AND** the Sale document keeps the returned serial visible as returned lineage

#### Scenario: Awaiting payout does not release return quantity
- **WHEN** approved commercial correction has committed but cash handover has not occurred
- **THEN** the return continues consuming source return eligibility and another return cannot claim the same quantity or monetary value

### Requirement: Monetary return evidence agrees across approval and settlement
The system SHALL use the same committed rounded commercial amount for preview, approval, linked return totals, source-sale reduction, and aggregate debt reduction plus committed cash refund entitlement. Retry and concurrent requests SHALL NOT allocate that value twice. Replacement-only returns SHALL retain their existing commercial behavior.

#### Scenario: Paid and unpaid portions share one correction amount
- **WHEN** a committed rounded return has both debt-reduction and refundable portions
- **THEN** their sum SHALL equal the committed return amount and all linked monetary evidence SHALL reconcile to it

#### Scenario: Concurrent or repeated approval
- **WHEN** concurrent requests target the same remaining quantity or a completed approval is retried
- **THEN** execution SHALL serialize and revalidate eligibility and cumulative amounts
- **AND** no duplicate refund or sale reduction SHALL occur

#### Scenario: Handover pays the committed entitlement
- **WHEN** a previously approved refund is paid from POS
- **THEN** payment allocations equal the committed actual refund entitlement
- **AND** payout does not recalculate source-sale value, apply debt reduction again or repeat inventory effects
