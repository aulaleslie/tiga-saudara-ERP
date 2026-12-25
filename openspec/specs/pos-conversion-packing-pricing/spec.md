# pos-conversion-packing-pricing Specification

## Purpose

This specification defines how POS cart lines for products with a box (unit) conversion are quantified in base units and priced by decomposing the quantity into full box groups and a loose remainder, charging the cheaper of box price versus per-unit tier price for each group, so that packed lines reprice deterministically on quantity and customer-tier changes without additional database queries.
## Requirements
### Requirement: Base-unit quantity tracking

The system SHALL track POS cart line quantity in the product's base unit. When a line is added by scanning a sales-enabled conversion (box) barcode in the acting business, the system SHALL set the initial quantity to the conversion factor (number of base units per box) and record the conversion as a packing hint on the line.

#### Scenario: Scanning a box barcode adds factor base units
- **WHEN** a cashier scans the box barcode of a product whose box conversion factor is 5
- **THEN** the line quantity is set to 5 base units
- **AND** the read-only breakdown shows "1 box"

#### Scenario: Quantity is always expressed in base units
- **WHEN** a line for a product with a box conversion has quantity 6
- **THEN** the quantity 6 represents 6 base units (not 6 boxes)

#### Scenario: Disabled box scan does not mutate cart
- **WHEN** a cashier scans a sales-disabled conversion barcode in the acting business
- **THEN** the scan SHALL be rejected before adding or incrementing a line
- **AND** scan/search fallback SHALL NOT add the base product instead

### Requirement: Selected conversion determines packing basis

For a non-bundle line added with an explicit eligible conversion, the system SHALL capture that conversion's factor, active-business price, and labels as its packing basis, independently of other conversions or their order. Existing tier and override rules SHALL continue to apply. The system SHALL NOT substitute another conversion when the selected conversion has no price row.

#### Scenario: Selected 50-piece pack uses its configured price
- **WHEN** a non-tier customer adds one RJ45 TEMBUS 50-piece pack priced at Rp50,000, with a base price of Rp5,000 and an enabled 100-piece pack priced at Rp100,000
- **THEN** the quantity is 50 base units and the line total is Rp50,000
- **AND** the breakdown identifies one 50-piece pack, regardless of conversion creation order

#### Scenario: Selected 100-piece pack uses its own basis
- **WHEN** the same product is added as one 100-piece pack for a non-tier customer
- **THEN** its quantity is 100 base units and its line total is Rp100,000
- **AND** its breakdown identifies one 100-piece pack

#### Scenario: Active business determines the selected pack price
- **WHEN** the selected 50-piece pack costs Rp50,000 in one business and Rp60,000 in the acting business
- **THEN** a new non-tier line in the acting business totals Rp60,000

#### Scenario: Missing selected conversion price does not select a different pack
- **WHEN** an eligible selected conversion has no price row in the acting business and another conversion does
- **THEN** the existing base-price fallback applies to the selected conversion's base-unit quantity
- **AND** the other conversion's pack price is not applied

### Requirement: Per-group cheapest-of packing pricing

For a line whose captured pricing basis includes a sales-enabled box conversion, the system SHALL price the quantity by decomposing it into full box groups and a loose remainder. For each full group of `factor` base units the system SHALL charge the cheaper of the box price versus `factor × tier base-unit price`. The remainder (fewer than `factor` base units) SHALL be priced as loose base units at the tier base-unit price. Each box group SHALL be evaluated independently. The line total SHALL be the sum of all group and remainder charges.

#### Scenario: Non-tier customer, quantity crosses one box plus remainder
- **WHEN** base-unit price is 45000, box factor is 5, box price is 210000, no customer tier, and quantity is 6
- **THEN** the box group is priced at min(210000, 5×45000=225000) = 210000
- **AND** the remainder of 1 is priced at 45000
- **AND** the line total is 255000

#### Scenario: Reseller tier prioritized when cheaper
- **WHEN** reseller base-unit price is 42000, box factor is 5, box price is 210000, and quantity is 6
- **THEN** the box group is priced at min(210000, 5×42000=210000) = 210000
- **AND** the remainder of 1 is priced at 42000
- **AND** the line total is 252000

#### Scenario: Loose base units below one full box
- **WHEN** base-unit price is 45000, box factor is 5, and quantity is 3
- **THEN** no box group is formed
- **AND** the line total is 3 × 45000 = 135000

### Requirement: Reprice on quantity and customer-tier change

The system SHALL re-pack and re-price an automatically priced line on every quantity change and on every customer-tier change, recomputing the line total from the packing rules. Line price SHALL NOT remain frozen at add time. A successful manual unit-price override, including the unit price carried forward from a prior row-total override, SHALL take precedence over automatic packing and tier pricing on later quantity changes. A customer change SHALL continue to clear applied overrides and reprice under the selected customer's rules.

#### Scenario: Quantity change updates the price
- **WHEN** an automatically priced packed line has quantity 5 priced at 210000 and the cashier changes quantity to 6 (non-tier, base price 45000)
- **THEN** the line total is recomputed to 255000

#### Scenario: Selecting a reseller customer reprices packed lines
- **WHEN** a packed line of quantity 6 is priced at 255000 for a non-tier customer and a reseller customer (base-unit price 42000) is then selected
- **THEN** the line total is recomputed to 252000

#### Scenario: Overridden packed row keeps its unit price on quantity change
- **WHEN** a packed row has an authoritative overridden unit price and its quantity changes
- **THEN** its unit price MUST remain the overridden unit price
- **AND** its new total MUST be calculated from the new quantity without automatic conversion or tier repricing

#### Scenario: Customer change clears packed row override
- **WHEN** a customer change follows an override on a packed row
- **THEN** the override MUST be cleared
- **AND** the row MUST be repriced for the new customer using the applicable automatic rules

### Requirement: Blended-line storage with authoritative line total

The system SHALL store a packed line as a single line whose `line_total` is authoritative (integer minor units) and whose `unit_price` is a display-only blended value equal to `line_total / qty`. For an automatically priced packed row recalculated by user interaction, the system SHALL first compute the internal packed total, then round the final tax-inclusive customer-facing line total using the effective business configuration. Cart totals SHALL derive from the authoritative line total so displayed totals tie out exactly, independent of blended-price rounding. Explicit unit-price and line-total overrides SHALL bypass automatic row-total rounding.

#### Scenario: Totals derive from authoritative line total
- **WHEN** a packed line has an authoritative line total of 255000 and quantity 6 with a blended unit price of 42500
- **THEN** the cart subtotal contribution for that line is exactly 255000

#### Scenario: Blended unit price that does not divide evenly does not corrupt the total
- **WHEN** a packed line has an authoritative line total of 100000 and quantity 3 with a blended unit price that rounds to 33333.33
- **THEN** the cart subtotal contribution for that line is exactly 100000, not 99999.99

#### Scenario: Automatic packed result rounds only after packing
- **WHEN** packing rules produce an automatic final tax-inclusive line amount of `78999.00` and the business increment is `100.00`
- **THEN** the authoritative customer-facing packed line total SHALL be `79000.00`
- **AND** the system SHALL NOT round individual full-box groups or loose-unit remainder charges

#### Scenario: Overridden packed total remains exact
- **WHEN** an authorized user explicitly overrides a packed row total to `78949.00`
- **THEN** the authoritative packed row total SHALL remain `78949.00`
- **AND** automatic row-total rounding SHALL NOT apply

### Requirement: Cached pricing basis with zero-DB re-pricing

The system SHALL capture all pricing inputs required for packing (conversion factor, box price, base-unit price, tier prices, and tax identity/rate) onto the cart line once, at add or scan time, as a `pricing_basis`. Subsequent quantity changes on automatically priced rows and customer-tier changes SHALL re-pack using the cached `pricing_basis` without issuing additional database queries. Prices SHALL be frozen at scan time; the system SHALL NOT re-query pricing mid-cart. Quantity changes on overridden rows SHALL retain the overridden unit price and SHALL NOT re-pack.

#### Scenario: Quantity update issues no pricing queries
- **WHEN** an automatically priced packed line's quantity is changed
- **THEN** the line is re-packed using the cached `pricing_basis`
- **AND** no database query is issued to resolve the conversion, product, or tax price

#### Scenario: Admin price change mid-cart does not affect an existing line
- **WHEN** a line is added with a cached box price of 210000 and an administrator later changes the box price to 220000
- **THEN** subsequent quantity changes on that automatically priced line re-pack against the cached 210000

#### Scenario: Overridden quantity update does not use the cached price
- **WHEN** a packed line has an applied manual price override and its quantity changes
- **THEN** the overridden unit price MUST remain authoritative
- **AND** the cached box and tier prices MUST NOT replace it

### Requirement: Packed rows retain conversion identity

The system SHALL keep packed rows with different effective conversion identities separate. Repeated adds sharing an effective conversion SHALL retain existing merging behavior. Quantity and customer changes SHALL retain the cached conversion basis; rebuilding an absent basis SHALL respect the row's explicit conversion. Unselected product-search candidate selection SHALL retain its existing behavior.

#### Scenario: Different pack sizes remain separate in either add order
- **WHEN** a non-tier cashier adds one 50-piece pack and one 100-piece pack of the same product in either order
- **THEN** two rows retain their respective pack identities and totals of Rp50,000 and Rp100,000
- **AND** the cart contribution totals Rp150,000

#### Scenario: Repeated pack add merges consistently
- **WHEN** the same 50-piece pack is added twice with the same captured prices
- **THEN** the row quantity is 100 base units and its total is Rp100,000
- **AND** the breakdown shows two 50-piece packs

#### Scenario: Cached selected basis survives quantity and price changes
- **WHEN** a 50-piece pack row is captured at Rp50,000 and its master price later changes, then its quantity is changed to 51 base units
- **THEN** the non-tier line total is Rp55,000 using the captured Rp5,000 loose-unit price
- **AND** repricing issues no product, conversion, price, or tax lookup queries

#### Scenario: Missing basis rebuild retains explicit selection
- **WHEN** a row for the 50-piece conversion lacks its cached basis and automatic repricing rebuilds that basis
- **THEN** the rebuilt basis uses the row's selected 50-piece conversion and acting-business price
- **AND** it does not substitute the 100-piece conversion

### Requirement: Packing applies to any line whose product has a box conversion

The system SHALL capture `pricing_basis` including the box candidate for any stock-managed product line whose product has a sales-enabled box conversion in the acting business, regardless of whether the line was entered via box barcode or via product search. Packing SHALL therefore be considered on such lines even when they were not added by scanning the box barcode.

#### Scenario: Product-search line still benefits from box packing
- **WHEN** a product with a box conversion is added via product search (not box scan) and quantity is set to 6 (non-tier)
- **THEN** the line is priced with box packing to a line total of 255000

#### Scenario: Disabled box is omitted from new pricing basis
- **WHEN** a product is added via ordinary product search while BOX is sales-disabled
- **THEN** the captured pricing basis SHALL exclude BOX
- **AND** existing normal pricing and other eligible conversion behavior SHALL apply

#### Scenario: Toggle does not rewrite an existing cached basis
- **WHEN** BOX is disabled after a POS line captured its pricing basis
- **THEN** the existing line SHALL retain its frozen pricing basis and zero-query repricing contract
- **AND** subsequent new BOX scans SHALL be rejected using the current business flag

