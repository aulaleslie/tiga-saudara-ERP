# document-list-search Specification

## Purpose

Provide expanded, business-scoped search across operational document lists—including purchases, sales, returns, stock transfers, and POS transactions—by document identifiers, counterparties, products, bundles, and persisted serial/barcode history while preserving list filters, pagination, and authorized row actions.
## Requirements
### Requirement: Purchase list expanded search
The system SHALL allow users to search the operational purchase list by purchase header identifiers, supplier, tags, and purchased product item snapshots.

#### Scenario: Search purchase by external purchase number
- **WHEN** a user searches the purchase list using a value contained in `purchases.supplier_purchase_number`
- **THEN** the list includes matching purchases for the active setting

#### Scenario: Search purchase by tax reference
- **WHEN** a user searches the purchase list using a value contained in `purchases.tax_ref_no`
- **THEN** the list includes matching purchases for the active setting

#### Scenario: Search purchase by supplier reference number
- **WHEN** a user searches the purchase list using a value contained in `purchases.supplier_reference_no`
- **THEN** the list includes matching purchases for the active setting

#### Scenario: Search purchase by product item
- **WHEN** a user searches the purchase list using a value contained in a purchase detail `product_name` or `product_code`
- **THEN** the list includes the purchase that owns the matching detail row

### Requirement: Sales list expanded search
The system SHALL allow users to search the operational sales list by sale header identifiers, customer, tags, and sold product item snapshots.

#### Scenario: Search sale by imported sales reference
- **WHEN** a user searches the sales list using a value contained in `sales.imported_sales_reference_number`
- **THEN** the list includes matching sales for the active setting

#### Scenario: Search sale by tax reference
- **WHEN** a user searches the sales list using a value contained in `sales.tax_ref_no`
- **THEN** the list includes matching sales for the active setting

#### Scenario: Search sale by product item
- **WHEN** a user searches the sales list using a value contained in a sale detail `product_name` or `product_code`
- **THEN** the list includes the sale that owns the matching detail row

### Requirement: Purchase return list expanded search
The system SHALL allow users to search the operational purchase return list by return header identifiers, supplier, returned product item snapshots, and source purchase identifiers.

#### Scenario: Search purchase return by return reference
- **WHEN** a user searches the purchase return list using a value contained in `purchase_returns.reference`
- **THEN** the list includes matching purchase returns

#### Scenario: Search purchase return by supplier
- **WHEN** a user searches the purchase return list using a value contained in the linked supplier name or return supplier name
- **THEN** the list includes matching purchase returns

#### Scenario: Search purchase return by returned product item
- **WHEN** a user searches the purchase return list using a value contained in a purchase return detail `product_name` or `product_code`
- **THEN** the list includes the purchase return that owns the matching detail row

#### Scenario: Search purchase return by source purchase number
- **WHEN** a user searches the purchase return list using a value contained in a linked source purchase `reference`, `supplier_purchase_number`, `supplier_reference_no`, or `tax_ref_no`
- **THEN** the list includes the purchase return that has at least one matching source purchase through its return details

### Requirement: Sale return list expanded search
The system SHALL allow users to search the operational sale return list by return header identifiers, customer, returned product item snapshots, and source sale identifiers.

#### Scenario: Search sale return by return reference
- **WHEN** a user searches the sale return list using a value contained in `sale_returns.reference`
- **THEN** the list includes matching sale returns

#### Scenario: Search sale return by customer
- **WHEN** a user searches the sale return list using a value contained in the sale return customer name or linked customer name/contact name
- **THEN** the list includes matching sale returns

#### Scenario: Search sale return by returned product item
- **WHEN** a user searches the sale return list using a value contained in a sale return detail `product_name` or `product_code`
- **THEN** the list includes the sale return that owns the matching detail row

#### Scenario: Search sale return by source sale number
- **WHEN** a user searches the sale return list using a value contained in `sale_returns.sale_reference`, linked source sale `reference`, `imported_sales_reference_number`, or `tax_ref_no`
- **THEN** the list includes the sale return that matches the source sale identifier

### Requirement: Search composition preserves list behavior
The system SHALL preserve existing list behavior, including accessible row action menus, when expanded search is used.

#### Scenario: Search preserves active filters
- **WHEN** a user searches a supported document list while status filters, payment filters, supplier filters, archive visibility, or summary-card filters are active on that list
- **THEN** the search results are constrained by the active filters

#### Scenario: Search preserves sorting and pagination
- **WHEN** a user searches a supported document list and changes sorting or pagination
- **THEN** the list applies the expanded search together with the selected sort and page state

#### Scenario: Matching multiple detail rows does not duplicate documents
- **WHEN** a search term matches more than one detail row for the same document
- **THEN** the list displays that document once

#### Scenario: Missing snapshot fields are safe
- **WHEN** a legacy document detail has an empty product snapshot field
- **THEN** expanded search remains renderable and does not error

#### Scenario: Search preserves available row actions
- **WHEN** a user searches the Purchase, Sales, Global Purchase Payment, or Global Sales Payment list
- **THEN** each displayed result retains a usable three-dot menu containing its authorized actions

### Requirement: Stock Transfers list expanded search
The system SHALL allow users to search the Stock Transfers list by partial or full transfer document number, current name or primary barcode of a product associated with the transfer, and serial number associated with the transfer at any persisted stage. Search SHALL retain the list's existing transfer visibility rules and SHALL return each matching transfer once.

#### Scenario: Search by current product name
- **WHEN** a user searches with part or all of the current name of a product recorded on a transfer
- **THEN** the list includes that transfer even if the product name changed after the transfer was created

#### Scenario: Search by primary barcode
- **WHEN** a user searches with part or all of the current primary barcode of a product recorded on a transfer
- **THEN** the list includes that transfer

#### Scenario: Conversion barcode is excluded
- **WHEN** a search value matches only a product unit-conversion barcode
- **THEN** that barcode does not cause a transfer to appear

#### Scenario: Search by serial at any stage
- **WHEN** a user searches with part or all of a serial number persisted with a transfer's request, allocation, or movement, including a superseded or cancelled stage
- **THEN** the list includes the associated transfer

#### Scenario: Preserve list scope and behavior
- **WHEN** a search term matches several lines or serial records on one transfer, including one outside the user's visible-transfer scope
- **THEN** each visible matching transfer appears once, hidden transfers remain absent, and existing sorting, pagination, and row actions remain available

#### Scenario: Preserve existing header search
- **WHEN** a user searches with part or all of a transfer document number
- **THEN** matching visible transfers remain discoverable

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

### Requirement: POS keyword control advertises note search
The POS transaction list keyword input SHALL mention notes among its supported search fields.

#### Scenario: Operator discovers note search
- **WHEN** an operator views the POS transaction list keyword input
- **THEN** its placeholder includes catatan alongside the existing supported fields
