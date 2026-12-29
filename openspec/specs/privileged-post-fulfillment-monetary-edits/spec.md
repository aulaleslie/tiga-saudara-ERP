## Purpose

Enable privileged users to edit monetary values in fulfilled purchase and sale documents with granular authorization, while preserving execution facts and maintaining separate correction workflows.

## Requirements

### Requirement: Approved unfulfilled documents remain fully editable with explicit authority
The system SHALL allow an approved Purchase that has not been received and an approved Sale that has not been dispatched to use the existing full edit behavior, including quantity changes, only when the user has ordinary edit authority and the corresponding approved-document permission.

#### Scenario: Authorized approved purchase can change quantity before receiving
- **WHEN** a user with `purchases.update` and `purchases.approved.edit` edits an `APPROVED` Purchase with no receipt execution
- **THEN** the system SHALL allow the existing full document edit behavior, including quantity changes

#### Scenario: Authorized approved sale can change quantity before dispatch
- **WHEN** a user with `sales.edit` and `sales.approved.edit` edits an `APPROVED` Sale with no dispatch execution
- **THEN** the system SHALL allow the existing full document edit behavior, including quantity changes

### Requirement: Privileged users can edit fulfilled document monetary values in place
The system SHALL allow a user with ordinary edit authority plus `purchases.received.monetary.edit` to edit a Purchase in `RECEIVED` or `RECEIVED PARTIALLY` status, and a user with ordinary edit authority plus `sales.dispatched.monetary.edit` to edit a Sale in `DISPATCHED`, `DISPATCHED PARTIALLY`, or `RETURNED PARTIALLY` status, within the active setting. The edit SHALL persist supported monetary values directly to the existing document header and detail rows.

#### Scenario: Authorized user changes a received purchase line price
- **WHEN** an authorized user saves a monetary edit for an eligible received Purchase
- **THEN** the system SHALL update the allowed monetary values on the existing Purchase and PurchaseDetail records
- **AND** the system SHALL retain every existing PurchaseDetail primary key

#### Scenario: Authorized user changes a dispatched sale monetary value
- **WHEN** an authorized user saves a monetary edit for an eligible dispatched Sale
- **THEN** the system SHALL update the allowed monetary values on the existing Sale and SaleDetails records
- **AND** the system SHALL retain every existing SaleDetails primary key

#### Scenario: Unauthorized user is denied
- **WHEN** a user lacks either ordinary edit authority or the applicable post-fulfillment monetary permission and attempts to open or save an eligible document
- **THEN** the system SHALL deny the action at the backend
- **AND** the system SHALL not change the document

#### Scenario: Authorized user edits a partially returned sale
- **WHEN** an authorized user opens or saves a monetary edit for a Sale in RETURNED PARTIALLY status
- **THEN** ordinary and existing global monetary-edit entry points SHALL support the remaining sale under their existing authorization and setting rules
- **AND** fully returned Sales SHALL not gain edit eligibility from this change

### Requirement: Partially returned monetary edits preserve completed return evidence
A monetary edit after a partial return SHALL apply supported monetary adjustments only to the remaining sale and reconcile current totals, retained payments and debt using existing payment rules. It MUST preserve completed refund amounts and settlement evidence, return history, detail identities, quantities, serials, dispatches, stock and cost snapshots. Fully returned zero-quantity audit rows MUST NOT gain charges.

#### Scenario: Remaining quantity is repriced
- **GIVEN** a Sale originally contains 5 pcs and a completed cash return has reduced it to 4 pcs
- **WHEN** an authorized user changes its remaining unit price
- **THEN** the new line value SHALL use 4 pcs
- **AND** the completed refund and original return evidence SHALL remain unchanged
- **AND** current totals and debt SHALL reconcile under existing payment rules

#### Scenario: Protected execution inputs are tampered with
- **WHEN** a monetary edit attempts to change quantity, serials, product identity or protected row membership
- **THEN** the backend SHALL reject the edit without changing the Sale or its execution history

#### Scenario: Fully returned audit line stays uncharged
- **WHEN** another remaining item is monetarily edited on a partially returned Sale
- **THEN** a fully returned zero-quantity audit line SHALL remain preserved and uncharged

### Requirement: Fulfilled document monetary edits preserve execution facts
For post-fulfillment monetary editing, the system SHALL prohibit changes to quantity, product identity, row membership, bundle composition, counterparty, document date, reference, payment method, business/setting, receipt or dispatch records, locations, serials, and stock movements. The UI SHALL not offer those changes, and the backend SHALL reject altered values or a non-one-to-one line mapping.

#### Scenario: Quantity cannot be changed after receiving or dispatch
- **WHEN** an authorized user opens a received or dispatched document in monetary-only mode
- **THEN** quantity, add-row, remove-row, product, and bundle controls SHALL be unavailable
- **AND** a submission that changes any protected quantity or line membership SHALL be rejected

#### Scenario: Existing receipt and dispatch links survive monetary edit
- **WHEN** a post-fulfillment monetary edit is successfully saved
- **THEN** existing receipt-note detail, dispatch-detail, bundle, serial, and stock-history links SHALL remain attached to their original document detail rows

### Requirement: Fulfilled document monetary edits do not change price or cost snapshots
Saving a post-fulfillment monetary edit SHALL not create or update product stock, `last_purchase_price`, `average_purchase_price`, purchase-cost replay data, or SaleDetails cost snapshot values. The system SHALL not invoke receiving, dispatch, product-price, historical-replay, purchase-cost-recalculation, or sales-cost-snapshot services as part of this edit.

#### Scenario: Late invoice price adjustment leaves product prices and HPP untouched
- **WHEN** an authorized user changes a received Purchase or dispatched Sale monetary value
- **THEN** product price records and existing SaleDetails cost snapshot values SHALL retain their values from before the edit

### Requirement: Existing received-purchase correction behavior remains separate
The system SHALL retain the existing `purchases.received.correct` workflow, correction audit, payment reconciliation, and explicit optional cost-recalculation behavior without changing its authorization, route, data model, or outcomes.

#### Scenario: Existing correction workflow remains available
- **WHEN** a user with `purchases.received.correct` opens an eligible received Purchase correction action
- **THEN** the system SHALL provide the existing correction workflow independently of the new monetary-only edit permission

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
