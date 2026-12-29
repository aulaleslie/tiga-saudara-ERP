# Spec Delta

## ADDED Requirements

### Requirement: Received Purchase edits persist complete commercial monetary snapshots
An authorized explicit monetary edit to a received Purchase line SHALL persist its normalized entered price, canonical price, entered discount, canonical discount, pricing authority, subtotal, and tax together on the existing detail row. Unchanged lines SHALL retain their historical monetary representation. These commercial values SHALL remain separate from protected inventory and product-cost snapshots.

#### Scenario: Received unit-price edit replaces stale entered price
- **WHEN** an authorized user changes a received quantity-three row from 2435000.00 per unit to 2185000.00 without tax or discounts
- **THEN** the existing detail row SHALL persist entered and canonical prices representing 2185000.00, subtotal 6555000.00, and manual-unit-price authority
- **AND** reopening, detail, and print SHALL show the corrected entered price
- **AND** receipt links, row identity, quantity, inventory, and product-cost indicators SHALL remain unchanged

#### Scenario: Received row-total edit persists its derived price
- **WHEN** an authorized user commits total 6555000.00 to an eligible received quantity-three row without adjustments
- **THEN** the existing row SHALL persist entered price 2185000.00 and manual-line-total authority
- **AND** header total and outstanding balance SHALL reconcile under existing payment rules

#### Scenario: Discount snapshot follows an explicit correction
- **WHEN** an authorized user changes a received line's discount, including to zero
- **THEN** entered discount input and canonical monetary discount SHALL represent the same new discount
- **AND** reopening SHALL NOT restore the prior input

#### Scenario: Global and consignment monetary edits use the same contract
- **WHEN** an authorized user explicitly reprices an eligible Purchase through a global entry point or an existing consignment monetary-edit path
- **THEN** its permitted commercial monetary snapshots SHALL remain synchronized
- **AND** source provenance, quantity, unit identity, receipt evidence, and existing access restrictions SHALL remain intact

### Requirement: Received Purchase recalculation uses the persisted tax interpretation
Received Purchase monetary edits SHALL derive tax treatment from the locked document's business and persisted tax-inclusion mode. Non-PKP edits SHALL contain no tax. Client context SHALL NOT override that interpretation or change protected header tax mode.

#### Scenario: Inclusive received price is not taxed twice
- **WHEN** an authorized user commits tax-inclusive unit price 111.00 on a received quantity-one PKP row with 11-percent tax
- **THEN** final row total SHALL equal 111.00, pre-tax subtotal 100.00, and tax 11.00
- **AND** saving SHALL retain the document's tax-inclusive mode

#### Scenario: Exclusive received price receives tax once
- **WHEN** an authorized user commits tax-exclusive unit price 100.00 on a received quantity-one PKP row with 11-percent tax
- **THEN** final row total SHALL equal 111.00 and tax SHALL equal 11.00

#### Scenario: Non-PKP ignores forged tax context
- **WHEN** a received non-PKP monetary edit submits a tax-inclusive flag or tax amounts
- **THEN** business tax policy SHALL remain authoritative and saved tax SHALL remain zero

### Requirement: Consistent Purchase repricing retains existing monetary edit safeguards
Synchronizing Purchase monetary snapshots SHALL NOT broaden authorization or lifecycle eligibility, modify protected execution facts, or permit a new total below active payments. A rejected edit SHALL leave all header and detail money unchanged. Existing Sale monetary-edit behavior SHALL remain unchanged.

#### Scenario: Payment floor rejects the entire edit
- **WHEN** an eligible Purchase has active payments exceeding a proposed new total
- **THEN** the system SHALL reject the edit atomically
- **AND** no entered price, canonical price, discount, pricing authority, or header balance SHALL be partially updated

#### Scenario: Ordinary update permission alone cannot reprice received purchases
- **WHEN** a user has ordinary Purchase update permission but lacks received-purchase monetary-edit permission
- **THEN** direct attempts to persist a received Purchase price or total change SHALL be denied
- **AND** persisted document and execution values SHALL remain unchanged
