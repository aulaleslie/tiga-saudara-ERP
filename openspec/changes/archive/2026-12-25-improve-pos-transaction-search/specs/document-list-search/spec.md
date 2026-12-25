# Spec Delta

## ADDED Requirements

### Requirement: POS transaction keyword search

The POS transaction list SHALL support case-insensitive partial keyword matching over transaction code, receipt number, customer name, saved and current product names/codes, and bundle/component names/codes. Input SHALL split on whitespace, with AND across tokens and OR across fields or items per token. Barcode and serial attributes SHALL be excluded from keyword matching.

#### Scenario: Tokens span fields and items
- **WHEN** an operator searches `budi drill paint`
- **THEN** a transaction for Budi containing Drill and Paint matches regardless of token order or case
- **AND** transactions missing any token do not match

#### Scenario: Partial identifiers
- **WHEN** the keyword contains part of a transaction code or receipt number
- **THEN** transactions with that substring in the corresponding identifier are eligible

#### Scenario: Renamed products and bundle components
- **WHEN** a token matches a saved or current name/code of a product or persisted bundle component, or the saved bundle name
- **THEN** its transaction is eligible even if the matching component has no standalone transaction row

#### Scenario: Whitespace-only keyword
- **WHEN** the keyword contains only whitespace
- **THEN** it adds no search restriction and does not activate historical search by itself

#### Scenario: Keyword does not act as serial or barcode lookup
- **WHEN** a keyword matches only a barcode or serial attribute and no supported text field
- **THEN** that identity value alone does not cause a transaction to appear

### Requirement: POS combined exact barcode and serial search

The POS list SHALL provide one Barcode / Nomor Seri field matching a complete barcode OR a complete serial attached to a transaction item or bundle component. Input SHALL be trimmed and remain a single identifier, using existing POS barcode case handling and serial normalization. Exact identity SHALL combine with keyword and other active filters using AND, without partial or wildcard identity matching.

#### Scenario: Full serial succeeds and fragment fails
- **WHEN** a transaction contains serial SN-001234 and the shared field is SN-001234
- **THEN** that transaction matches identity lookup
- **AND** entering only 1234 does not match that serial

#### Scenario: Current and captured barcodes
- **WHEN** the shared field equals a captured barcode, current primary barcode, or current unit-conversion barcode belonging to a product represented in a transaction
- **THEN** that transaction matches, including when the product is a persisted bundle component
- **AND** a barcode fragment does not match

#### Scenario: Barcode and serial collide
- **WHEN** the identifier is a barcode on one transaction and a serial on another
- **THEN** both transactions are eligible subject to all other active restrictions
- **AND** barcode precedence does not suppress serial matches

#### Scenario: Exact identity and keyword must both pass
- **WHEN** an operator supplies a keyword and an exact barcode/serial value
- **THEN** only transactions satisfying both appear, even if the two criteria match different items

#### Scenario: Historical sold serial
- **WHEN** the serial was persisted on a visible transaction but is no longer saleable, in stock, or available at its former location
- **THEN** exact lookup still finds that transaction

### Requirement: POS expanded search preserves scoped transaction results

Expanded POS search SHALL preserve active-business visibility, access controls, status/owner restrictions, pagination, creation-date ordering, and authorized row actions. Multiple matching lines, components, or serials SHALL NOT duplicate transactions or inflate totals. Missing historical relations or optional metadata SHALL NOT cause request failure or invent matches.

#### Scenario: Matching hidden transaction
- **WHEN** identical search values exist in the active business and another business
- **THEN** only transactions already visible under existing list rules appear

#### Scenario: Multiple matches and absent relations
- **WHEN** several lines match one transaction and another legacy transaction lacks current product/customer relations or bundle metadata
- **THEN** the first transaction appears once with an accurate total
- **AND** the legacy transaction remains safely searchable by its available persisted fields

#### Scenario: Row actions after search
- **WHEN** an operator searches and paginates matching draft, loaded, and completed transactions
- **THEN** each result retains its existing authorized actions and status-dependent restrictions
