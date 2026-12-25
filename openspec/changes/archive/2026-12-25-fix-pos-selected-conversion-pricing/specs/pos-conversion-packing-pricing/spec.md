# Spec Delta

## ADDED Requirements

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
