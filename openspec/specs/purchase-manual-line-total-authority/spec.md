# purchase-manual-line-total-authority Specification

## Purpose

Purchase cart rows preserve a valid manually committed total and allocate any applicable tax without precision drift.

## Requirements

### Requirement: Purchase manual line total remains authoritative
The Purchase cart SHALL allow a user to commit a valid final `Total Baris` for a standard non-bundled row. The cart SHALL persist the committed total as the row `sub_total` to two monetary decimals, even when the derived two-decimal unit price multiplied by quantity differs from that total.

#### Scenario: Non-PKP non-divisible line total is preserved
- **WHEN** a user in a non-PKP Purchase cart commits Total Baris Rp1.460.000 for a standard row with quantity 1.200
- **THEN** the row `sub_total` SHALL equal Rp1.460.000, not Rp1.460.004
- **AND** the row pre-tax subtotal SHALL equal Rp1.460.000
- **AND** the row tax amount SHALL equal Rp0

#### Scenario: Rounded derived unit price does not overwrite purchase total
- **WHEN** the committed Purchase total divided by the row quantity requires more than two decimal places per unit
- **THEN** the system SHALL store/display a two-decimal derived unit price
- **AND** it SHALL NOT recompute the committed row total from that rounded unit price during the same total-edit event

### Requirement: Purchase manual line total tax allocation reconciles
For a PKP Purchase cart row with an applicable tax, Total Baris SHALL always be the final tax-inclusive amount entered by the user, whether the Purchase document is tax-included or tax-exclusive. The system SHALL allocate pre-tax subtotal and tax from that committed final total so their two-decimal sum equals the committed row total exactly. It SHALL NOT add tax on top of the committed Total Baris in tax-exclusive mode.

#### Scenario: PKP tax-included non-divisible total is preserved
- **WHEN** a user commits a valid non-divisible Total Baris to a standard Purchase row in a PKP cart with tax inclusion and an applicable tax
- **THEN** the row `sub_total` SHALL equal the committed Total Baris exactly
- **AND** `sub_total_before_tax + product_tax_amount` SHALL equal the committed Total Baris exactly

#### Scenario: PKP tax-exclusive non-divisible total is preserved
- **WHEN** a user commits a valid non-divisible Total Baris to a standard Purchase row in a PKP cart with tax exclusion and an applicable tax
- **THEN** the row `sub_total` SHALL equal the committed Total Baris exactly
- **AND** `sub_total_before_tax + product_tax_amount` SHALL equal the committed Total Baris exactly

### Requirement: Stored Purchase manual total survives edit and reload
When a stored Purchase is eligible for editing, its persisted authoritative line subtotal and tax allocation SHALL be hydrated into the edit cart and retained after a user changes Total Baris, saves the document, and opens it for editing again.

#### Scenario: Stored PKP Purchase is edited and reopened
- **WHEN** a user opens an eligible stored PKP Purchase with a standard row of quantity 1.200
- **AND** changes that row's Total Baris to Rp1.460.000
- **AND** saves and reopens the Purchase for editing
- **THEN** the persisted and rehydrated row `sub_total` SHALL equal Rp1.460.000 exactly
- **AND** the rehydrated `sub_total_before_tax + product_tax_amount` SHALL equal Rp1.460.000 exactly

#### Scenario: Stored non-PKP Purchase is edited and reopened
- **WHEN** a user opens an eligible stored non-PKP Purchase with a standard row of quantity 1.200
- **AND** changes that row's Total Baris to Rp1.460.000
- **AND** saves and reopens the Purchase for editing
- **THEN** the persisted and rehydrated row `sub_total` and pre-tax subtotal SHALL equal Rp1.460.000 exactly
- **AND** the persisted and rehydrated tax amount SHALL equal Rp0

### Requirement: Purchase manual total edit safeguards remain intact
The Purchase cart SHALL retain the existing validation and row eligibility rules for manual line-total edits.

#### Scenario: Invalid or excluded Purchase row does not change
- **WHEN** a user commits a blank, nonnumeric, negative, or disallowed line total to a Purchase row
- **THEN** the system SHALL retain the prior row monetary values
- **AND** it SHALL retain the existing validation or row-editability behavior

### Requirement: Saved Purchase manual line total keeps its derived unit price
When a Purchase row is saved after a user committed a manual Total Baris, the saved entered unit price SHALL be the price derived from that committed total (before any discount, rounded to two monetary decimals), not the unit price in effect before the total was committed. The saved canonical unit price SHALL be derived from that entered unit price and the row conversion factor.

#### Scenario: Create with overridden line total stores the derived unit price
- **WHEN** a user creates a Purchase with a row priced Rp1.200.000, quantity 2, no discount, and commits Total Baris Rp2.157.350
- **THEN** the saved purchase detail entered unit price SHALL equal Rp1.078.675
- **AND** the saved canonical unit price SHALL equal Rp1.078.675
- **AND** the saved row `sub_total` SHALL equal Rp2.157.350
- **AND** the Purchase detail page SHALL display unit price Rp1.078.675 for that row

#### Scenario: Edit with overridden line total stores the derived unit price
- **WHEN** a user edits an existing Purchase and commits a new Total Baris on a row whose saved unit price is Rp1.200.000 with quantity 2
- **THEN** after saving, the purchase detail entered unit price SHALL equal the new total divided by 2, rounded to two decimals
- **AND** it SHALL NOT remain Rp1.200.000

#### Scenario: Overridden line total with fixed discount stores the pre-discount unit price
- **WHEN** a user commits Total Baris Rp2.000.000 on a row with quantity 2 and a fixed per-unit discount of Rp50.000 in a tax-included Purchase without tax
- **THEN** the saved entered unit price SHALL equal Rp1.050.000
- **AND** the saved row `sub_total` SHALL equal Rp2.000.000

#### Scenario: Non-divisible overridden line total keeps the committed total
- **WHEN** a user commits Total Baris Rp1.000.000 on a row with quantity 3
- **THEN** the saved entered unit price SHALL equal Rp333.333,33
- **AND** the saved row `sub_total` SHALL equal Rp1.000.000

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
