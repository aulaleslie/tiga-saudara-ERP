# Spec Delta

## ADDED Requirements

### Requirement: Purchase unit price and row total edits have explicit reciprocal authority
For an authorized editable Purchase row, the last valid explicit unit-price or row-total edit SHALL determine pricing authority. Unit-price edits SHALL calculate the final total using entered quantity, row discount, and tax mode. Row-total edits SHALL derive the pre-discount entered price and allocate tax from the exact committed total. Document discount and shipping SHALL apply after summing row totals.

#### Scenario: Unit price correction calculates the matching total
- **WHEN** an authorized user changes unit price from 2435000.00 to 2185000.00 on a quantity-three row with factor one, no tax, and no discount
- **THEN** entered price and canonical price SHALL represent 2185000.00
- **AND** row subtotal SHALL equal 6555000.00 with manual-unit-price authority

#### Scenario: Row total correction calculates the matching price
- **WHEN** an authorized user commits total 6555000.00 to that quantity-three row
- **THEN** entered price and canonical price SHALL represent 2185000.00
- **AND** row subtotal SHALL equal 6555000.00 with manual-line-total authority

#### Scenario: Last explicit edit replaces earlier pricing intent
- **WHEN** a user changes unit price, then total, then unit price on the same row
- **THEN** the final valid unit-price edit SHALL determine its saved price and calculated total
- **AND** a delayed earlier edit SHALL NOT restore obsolete values

### Requirement: Purchase pricing saves normalize dependent monetary values together
For a newly created or explicitly repriced Purchase row, saving SHALL derive dependent prices, discounts, tax allocations, and total from validated pricing intent and authoritative unit conversion. It SHALL NOT independently persist a contradictory supplied price and subtotal. Valid manual totals SHALL remain exact even when their rounded entered prices cannot reconstruct them.

#### Scenario: Conflicting unit-price payload cannot save contradictory money
- **WHEN** unit-price intent specifies 2435000.00 for quantity three without adjustments but supplies subtotal 6555000.00
- **THEN** the system SHALL derive subtotal 7305000.00 from the authoritative unit price
- **AND** it SHALL NOT save the conflicting supplied subtotal

#### Scenario: Non-divisible total remains authoritative
- **WHEN** a user commits total 100000.00 for quantity three without adjustments and saves and reopens the Purchase
- **THEN** entered price SHALL display 33333.33 and subtotal SHALL remain 100000.00
- **AND** unchanged save, detail, and print SHALL preserve those values

#### Scenario: Same-value quantity confirmation is not repricing
- **WHEN** a row has committed total 100000.00 for quantity three and the user confirms the same quantity
- **THEN** its subtotal SHALL remain 100000.00
- **AND** confirming an unchanged input SHALL NOT reconstruct its total from the rounded price

#### Scenario: Actual quantity change preserves the established unit price
- **WHEN** a user commits total 25000.00 for quantity two without adjustments and then changes quantity to three
- **THEN** entered price SHALL remain 12500.00 and the new total SHALL equal 37500.00
- **AND** genuine quantity changes SHALL retain the existing entered-price precision contract

### Requirement: Purchase save waits for the latest valid cart edits
Save SHALL commit and validate pending unit-price and row-total inputs before consuming cart values. Invalid pending edits SHALL block saving with an actionable error. Keyboard confirmation and immediate Save SHALL have the same result as a completed field edit followed by Save.

#### Scenario: Immediate Save includes the edited price
- **WHEN** a user types unit price 2185000.00 for quantity three and immediately clicks Save
- **THEN** the saved row SHALL contain that price and total 6555000.00
- **AND** the prior session-cart price SHALL NOT displace it

#### Scenario: Immediate Save includes the edited total
- **WHEN** a user types total 6555000.00 and immediately saves or confirms using Enter or Tab
- **THEN** the saved row SHALL retain that total and its derived price

### Requirement: Purchase pricing events retain unambiguous row identity
An edit SHALL apply only to its intended Purchase line, including when one product occurs in several units. Stale or superseded events SHALL be rejected or resolved to that same line without changing a different line. A unit switch following a price or total edit SHALL use the latest canonical price.

#### Scenario: Stale event cannot edit a sibling unit line
- **WHEN** the same product appears as separate BOX and PCS rows and a delayed PCS edit references an obsolete cart identity
- **THEN** it SHALL NOT modify the BOX row

#### Scenario: Total correction survives a unit round trip
- **WHEN** a base-unit row changes from price 2435000.00 to derived price 2185000.00 by committing total 6555000.00 for quantity three
- **AND** the user switches to an eligible conversion unit and back
- **THEN** the resulting base-unit price SHALL remain 2185000.00
- **AND** the obsolete price SHALL NOT reappear

### Requirement: Purchase pricing validation is consistent in both directions
Both price and total inputs SHALL reject blank, nonnumeric, negative, non-finite, and out-of-range amounts before mutating row monetary values. Supported localized input SHALL be parsed consistently. A 100-percent discount SHALL permit only a zero final total. Invalid pending edits SHALL remain visible as validation errors and SHALL NOT silently become zero.

#### Scenario: Invalid price retains previous money
- **WHEN** a user submits an invalid unit price
- **THEN** the system SHALL retain the prior valid row values and show an error
- **AND** Save SHALL remain blocked until the pending input is corrected

#### Scenario: Fully discounted row rejects a positive total
- **WHEN** a row has a 100-percent discount and a user enters a positive final total
- **THEN** the system SHALL reject the edit without changing valid stored cart values

### Requirement: Purchase pricing authority is equivalent across supported entry points
Livewire creation, eligible editing, duplication, and the alternate Purchase creation page SHALL preserve the same validated unit-price and manual-total semantics. The server SHALL validate pricing intent, conversion eligibility, tax context, and authorization rather than trusting client-supplied derived monetary fields.

#### Scenario: Alternate create preserves a non-divisible total
- **WHEN** an authorized user creates a Purchase through the alternate page with quantity three and committed total 100000.00
- **THEN** the saved row SHALL retain manual-line-total authority and total 100000.00
- **AND** it SHALL NOT be automatically reconstructed as 99999.99

#### Scenario: Fractional quantity is used in reverse calculation
- **WHEN** a user commits total 100000.00 for quantity 0.500 without adjustments on either creation page
- **THEN** the derived entered price SHALL equal 200000.00
- **AND** the quantity SHALL NOT be coerced to one

### Requirement: Purchase pricing fixes do not automatically repair historical records
Deployment, reading, printing, and unchanged editing SHALL NOT bulk repair, backfill, or silently reinterpret historical Purchase monetary values. Existing precision-preserving snapshots SHALL remain stable. Newly created rows and rows explicitly repriced by an authorized user SHALL follow the consistent pricing contract.

#### Scenario: Historical mismatch is not repaired on read
- **WHEN** a stored Purchase with contradictory historical price fields is viewed or printed after deployment
- **THEN** no persisted Purchase, payment, receiving, inventory, or cost value SHALL change

#### Scenario: Unchanged historical row is not silently normalized
- **WHEN** an authorized user saves unrelated administrative changes without explicitly repricing an existing historical line
- **THEN** that line's persisted prices, subtotal, and pricing authority SHALL remain unchanged

#### Scenario: Explicit edit replaces obsolete monetary snapshots
- **WHEN** an authorized user explicitly commits a new valid price or total on an eligible historical row
- **THEN** its dependent monetary fields SHALL be synchronized under that new intent
- **AND** unrelated rows SHALL NOT be repaired as a side effect
