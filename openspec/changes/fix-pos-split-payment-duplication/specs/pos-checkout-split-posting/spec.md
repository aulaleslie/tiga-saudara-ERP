# Spec Delta

## ADDED Requirements

### Requirement: Split Sales receive only their allocated payments
Each owner Sale SHALL receive only its own allocated payment entries, including an explicitly empty set for zero allocation. This MUST hold for single-method, multi-method, staged, full-payment, debt, and bundle checkouts. Zero-allocation groups MUST NOT inherit the original checkout payment list or create positive payment records.

#### Scenario: Free accessories under another owner
- **WHEN** a Rp13,100,000 checkout allocates its Rp1,000,000 down payment to one owner and Rp0 to a free-accessory owner
- **THEN** only the first owner receives a Rp1,000,000 payment and no payment record is created for the accessory owner

#### Scenario: Positive-total owner has no allocation
- **WHEN** a valid partial-payment allocation assigns Rp0 to a positive-total owner Sale
- **THEN** that Sale receives no payment entries and retains its full outstanding balance

#### Scenario: Bundle owner receives zero allocation
- **WHEN** bundle posting creates an owner group with no allocated payment
- **THEN** that group receives an empty payment set regardless of whether its Sale total is zero or positive

### Requirement: Posted payments conserve allocated settlement
Payment amounts posted per owner and per payment entry SHALL equal their planned applied allocations in minor units. Owner totals and persisted checkout allocation records MUST reconcile to the checkout applied payment after change. Any mismatch MUST abort finalization atomically without partial business records.

#### Scenario: Multiple payment methods
- **WHEN** a checkout has two payment entries and multiple owner Sales
- **THEN** each entry is distributed exactly once across owner payments with method, stage, and reference identity preserved

#### Scenario: Cash change
- **WHEN** tender exceeds the checkout amount and change is returned
- **THEN** owner settlement totals equal tender minus change and the original tender remains recorded separately

#### Scenario: Payment mismatch
- **WHEN** generated owner payment records disagree with the planned allocation
- **THEN** finalization fails and all Sale, payment, dispatch, inventory, and checkout changes from the attempt roll back

#### Scenario: Finalization replay
- **WHEN** a successful checkout is retried with its original idempotency key
- **THEN** no additional payments or allocations are created

### Requirement: Split Sale payment status follows its own balance
A zero-total POS Sale with zero settlement SHALL be paid with zero due and no synthetic payment. A positive-total Sale with zero settlement SHALL be unpaid. POS payment status SHALL derive from all related live balances and MUST NOT become paid merely because another owner Sale has a payment.

#### Scenario: Partial POS with zero-total accessory Sale
- **WHEN** a Rp13,100,000 owner Sale has Rp1,000,000 paid and its related accessory Sale totals Rp0
- **THEN** the accessory Sale is paid, the positive-total Sale is partial, and the POS remains partial with Rp12,100,000 due

#### Scenario: Every owner balance settled
- **WHEN** every related Sale has zero live outstanding balance
- **THEN** the POS is paid, including any zero-total owner Sales
