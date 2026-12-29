# Spec Delta

## MODIFIED Requirements

### Requirement: POS transaction keyword search

The POS transaction list SHALL support case-insensitive partial keyword matching over transaction code, receipt number, customer name, transaction-level note, saved and current product names/codes, and bundle/component names/codes. Input SHALL split on whitespace, with AND across tokens and OR across fields or items per token. Barcode and serial attributes SHALL be excluded from keyword matching.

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

#### Scenario: Partial note search
- **WHEN** an operator searches a differently cased fragment of a transaction's persisted note
- **THEN** that transaction is eligible even when no other supported field matches

#### Scenario: Tokens span notes and other fields
- **WHEN** an operator searches `budi delivery` and a transaction has customer Budi and a note containing delivery
- **THEN** that transaction matches
- **AND** a transaction missing either token across all supported fields does not match

#### Scenario: Literal wildcard characters in notes
- **WHEN** a keyword contains `%`, `_`, or `!` and matches text in a note
- **THEN** those characters are treated literally rather than expanding the match

#### Scenario: Empty notes preserve other search paths
- **WHEN** a transaction's note is null or empty
- **THEN** it remains searchable through other supported fields without errors or invented note matches

#### Scenario: Note matches retain scope and pagination
- **WHEN** note text matches older transactions across businesses and the operator applies it without an explicit date range
- **THEN** matching visible historical transactions are eligible under the existing all-date search behavior
- **AND** business visibility, active filters, ordering, pagination, and accurate transaction totals remain enforced

## ADDED Requirements

### Requirement: POS keyword control advertises note search
The POS transaction list keyword input SHALL mention notes among its supported search fields.

#### Scenario: Operator discovers note search
- **WHEN** an operator views the POS transaction list keyword input
- **THEN** its placeholder includes catatan alongside the existing supported fields
