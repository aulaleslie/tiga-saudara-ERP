# cross-business-stock-inventory Specification

## Purpose
Give users holding `inventory.view_remaining_stock` a single report showing remaining stock (good and broken, tax and non-tax) for every product across all businesses they are assigned to, with drill-down to per-location detail and sellable serial numbers, so stock no longer has to be checked one business at a time.

## Requirements
### Requirement: System SHALL gate the cross-business stock inventory menu on the `inventory.view_remaining_stock` permission
Only users holding `inventory.view_remaining_stock` SHALL be able to access the menu entry and its underlying report route/component.

#### Scenario: Permitted user accesses the menu
- **WHEN** a user holding `inventory.view_remaining_stock` navigates to the cross-business stock inventory menu
- **THEN** the report loads and renders

#### Scenario: Unpermitted user is denied
- **WHEN** a user lacking `inventory.view_remaining_stock` attempts to access the report route directly
- **THEN** the system responds with a 403 and does not render any stock data

### Requirement: System SHALL scope visible businesses to the acting user's assigned businesses, except for Super Admin
Business options in the filter dropdown and business columns in the table SHALL be restricted to businesses the acting user is assigned to via the `user_setting` pivot (`User::settings()`), except a user holding the `Super Admin` role SHALL see all businesses unconditionally regardless of assignment.

#### Scenario: Non-Super-Admin user sees only assigned businesses
- **WHEN** a user assigned to 2 of 7 businesses loads the report
- **THEN** the business filter dropdown lists only those 2 businesses, and the table shows columns only for those 2 businesses

#### Scenario: Super Admin sees all businesses regardless of assignment
- **WHEN** a user holding the `Super Admin` role loads the report
- **THEN** the business filter dropdown lists all businesses in the system, and the table shows columns for all businesses, regardless of any `user_setting` assignment

#### Scenario: Business filter defaults to all assigned businesses
- **WHEN** a user with any set of assigned businesses loads the report with no prior filter selection
- **THEN** all businesses visible to that user are selected by default

### Requirement: System SHALL display one row per product with Good and Bad stock quantities per business
For each product row, the system SHALL show, per visible business, a Good quantity (`SUM(quantity_tax) + SUM(quantity_non_tax)` across the business's locations) and a Bad quantity (`SUM(broken_quantity_tax) + SUM(broken_quantity_non_tax)` across the business's locations), sourced from `product_stocks` joined through `locations.setting_id`.

#### Scenario: Product with stock in multiple businesses
- **WHEN** a product has stock recorded in `product_stocks` across 3 of the user's visible businesses
- **THEN** the product's row shows a Good and Bad value for each of those 3 businesses

#### Scenario: Product with no stock in a visible business
- **WHEN** a product has no `product_stocks` rows for a given visible business
- **THEN** that business's Good and Bad columns show zero for that product's row

### Requirement: System SHALL allow each business's columns to collapse to a subtotal or expand to per-location detail
By default, a business's Good/Bad columns SHALL show the aggregated subtotal across all of its locations. The user SHALL be able to toggle that business's column group to show Good/Bad broken out per individual `location_id` under that business's `setting_id`, and toggle back to the collapsed subtotal.

#### Scenario: Business with a single location
- **WHEN** a business has exactly one location
- **THEN** its collapsed and expanded views show identical Good/Bad values for that one location

#### Scenario: Expanding a multi-location business
- **WHEN** a user toggles expand on a business with 3 locations
- **THEN** that business's column group is replaced with 3 sets of Good/Bad columns, one per location, and the values sum to the previously shown collapsed subtotal

#### Scenario: Collapsing back
- **WHEN** a user toggles collapse on a previously expanded business
- **THEN** that business's columns return to the single aggregated Good/Bad subtotal

### Requirement: System SHALL surface tax/non-tax composition as an informational tooltip against the business's PKP status
When a business's `is_pkp` flag is true and any portion of the displayed Good or Bad quantity for that business (or, when expanded, that location) originates from `quantity_non_tax`/`broken_quantity_non_tax`, a tooltip SHALL show that non-tax quantity. When `is_pkp` is false and any portion originates from `quantity_tax`/`broken_quantity_tax`, a tooltip SHALL show that tax quantity. This is informational only and SHALL NOT block, alter, or validate the displayed totals.

#### Scenario: PKP business with non-tax stock, collapsed view
- **WHEN** a business with `is_pkp = true` has an aggregated Good quantity where part of the sum comes from `quantity_non_tax`
- **THEN** the collapsed cell shows a tooltip indicator stating the aggregated non-tax quantity across that business's locations

#### Scenario: PKP business with non-tax stock, expanded view
- **WHEN** the same business is expanded to per-location columns
- **THEN** each location's cell shows a tooltip indicator stating that specific location's non-tax quantity, independently of the other locations

#### Scenario: Non-PKP business with tax stock
- **WHEN** a business with `is_pkp = false` has a Good or Bad quantity where part of the sum comes from `quantity_tax` or `broken_quantity_tax`
- **THEN** a tooltip indicator states that tax quantity

#### Scenario: No mismatch present
- **WHEN** a business's displayed quantity has no portion in the "unexpected" tax bucket for its PKP status
- **THEN** no tooltip indicator is shown for that cell

### Requirement: System SHALL provide a serial number lookup dialog for serialized products
For any product where `products.serial_number_required` is true, each non-zero Good/Bad cell SHALL show a button that opens a dialog listing serial numbers scoped to that exact business, location (or all of the business's locations when the business is collapsed), and condition (Good or Bad). Good dialogs SHALL use the canonical sellable scope. Bad dialogs SHALL use the canonical available-broken scope. `MISSING`, `SOLD`, `RETURNED`, `RETURN_IN_PROCESS`, dispatched, and return-in-process serials SHALL not appear in either operational dialog.

#### Scenario: Opening the dialog from a Good cell
- **WHEN** a user clicks the serial button on a Good cell for a serialized product
- **THEN** the dialog opens listing only active-compatible, not-broken, not-returning, undispatched serials for that product and business/location scope

#### Scenario: Opening the dialog from a Bad cell
- **WHEN** a user clicks the serial button on a Bad cell for a serialized product
- **THEN** the dialog opens listing only available-broken serials for that product and business/location scope

#### Scenario: Missing serial is excluded from both dialogs
- **WHEN** a good-condition serial retains the requested location but has `status=MISSING`
- **THEN** it appears in neither the Good nor Bad operational dialog

#### Scenario: Good and Bad dialog counts reconcile with stock condition
- **WHEN** a serialized location has five active-good serials, one active-broken serial, and three missing serials while ProductStock reports five good and one broken
- **THEN** the Good dialog contains five serials and the Bad dialog contains one serial

#### Scenario: Non-serialized product has no serial button
- **WHEN** a product has `serial_number_required = false`
- **THEN** no serial button is shown on any of its cells, regardless of quantity

#### Scenario: Zero-quantity cell has no serial button
- **WHEN** a serialized product's Good or Bad quantity for a given business/location is zero
- **THEN** no serial button is shown for that specific cell

### Requirement: System SHALL support a single search box combining product-identity search and exact barcode/serial lookup
The search input SHALL apply two independent match paths, combined with OR: (1) the existing multi-token, order-independent search across product name, product code, barcode, category name, and brand name; (2) an exact-match lookup against `products.barcode` and `product_serial_numbers.serial_number`. A serial number match SHALL resolve to its owning product's row in the table. When the complete search value exactly matches a serial that is currently eligible for an operational Good or Bad serial dialog, the on-screen table SHALL apply a soft yellow stabilo-style marker only to that serial's corresponding stock cell. The marker SHALL identify the matching business and condition in collapsed view, and the matching location and condition in expanded view. It SHALL NOT alter displayed information, automatically open the serial dialog, or appear in Excel exports.

#### Scenario: Multi-word product identity search
- **WHEN** a user searches "acer 8 core i3"
- **THEN** products whose name contains all of "acer", "8", "core", and "i3" as substrings, in any order, are returned
- **AND** no serial-location marker is shown

#### Scenario: Exact barcode match
- **WHEN** a user searches a value that exactly matches a product's `barcode`
- **THEN** that product's row is returned
- **AND** no serial-location marker is shown

#### Scenario: Partial barcode does not match
- **WHEN** a user searches a value that is a substring or prefix of a product's `barcode` but not the full value
- **THEN** that product is not returned via the barcode path, though it may still be returned via the product-identity path if the fragment matches name, code, category, or brand
- **AND** no serial-location marker is shown

#### Scenario: Exact serial number match resolves to the owning product
- **WHEN** a user searches a value that exactly matches a `product_serial_numbers.serial_number`
- **THEN** the table shows the row for the product that owns that serial number
- **AND** the serial dialog does not open automatically
- **AND** marker visibility follows the serial's operational status and the currently visible business and location columns

#### Scenario: Exact operational good serial match in collapsed view
- **WHEN** the complete search value exactly matches an operational Good serial in a currently visible business
- **AND** that business is collapsed
- **THEN** the table shows the row for the product that owns that serial
- **AND** only the matching business's Good subtotal cell receives the serial-location marker
- **AND** the serial dialog does not open automatically

#### Scenario: Exact operational bad serial match in collapsed view
- **WHEN** the complete search value exactly matches an operational Bad serial in a currently visible business
- **AND** that business is collapsed
- **THEN** only the matching business's Bad subtotal cell receives the serial-location marker

#### Scenario: Exact serial match in expanded view
- **WHEN** the complete search value exactly matches an operational Good or Bad serial in a currently visible location
- **AND** the containing business is expanded
- **THEN** only the matching location's corresponding Good or Bad cell receives the serial-location marker

#### Scenario: Exact non-operational serial match
- **WHEN** the complete search value exactly matches a serial that is `MISSING`, `SOLD`, `RETURNED`, `RETURN_IN_PROCESS`, dispatched, or in a return process
- **THEN** the table continues to show the owning product according to the existing exact serial search behavior
- **AND** no Good or Bad stock cell receives the serial-location marker

#### Scenario: Matching serial is outside the visible business scope
- **WHEN** the complete search value exactly matches a serial whose business is not among the report's currently selected and visible businesses
- **THEN** no stock cell receives the serial-location marker

#### Scenario: Search changes or is cleared
- **WHEN** a marked exact serial search is changed to a non-matching value or cleared
- **THEN** the serial-location marker is removed

#### Scenario: Excel export during marked search
- **WHEN** a user exports the report while an exact operational serial search is marked on screen
- **THEN** the Excel export contains the existing data and formatting without the serial-location marker

### Requirement: System SHALL support category, brand, and availability filters alongside pagination
The report SHALL provide searchable checkbox multi-selects for categories (including descendants), brands, and products, with OR within each selector and AND across selectors and other applied criteria. It SHALL retain the existing availability filter and pagination. Selection changes SHALL remain draft until Apply; applying SHALL reset pagination to page one.

#### Scenario: Filtering by category
- **WHEN** a user selects 2 categories
- **THEN** products belonging to at least one of the 2 selected categories are shown

#### Scenario: Filtering to available stock only
- **WHEN** a user selects the "available" availability filter
- **THEN** only products with a nonzero Good or Bad quantity in at least one visible business are shown

#### Scenario: Filtering to non-available stock only
- **WHEN** a user selects the "non-available" availability filter
- **THEN** only products with zero Good and Bad quantity across all visible businesses are shown

#### Scenario: Combined descendant and product filtering
- **WHEN** the user applies parent category ATK, two brands, and selected products
- **THEN** matching products belong to ATK or its descendants, one selected brand, and the selected product set without duplicate rows

### Requirement: System SHALL display a cross-business total Good and Bad quantity per product row
Immediately after the "Merek" (Brand) column, the system SHALL display two additional columns, "Total Bagus" and "Total Rusak", showing each product's Good and Bad quantity summed across all currently selected/visible businesses. These totals SHALL remain unaffected by whether any individual business's columns are collapsed to a subtotal or expanded to per-location detail. The Excel export SHALL mirror these two columns in the same position, vertically merged across all header tiers, consistent with the existing Produk/Kategori/Merek columns.

#### Scenario: Totals sum across multiple selected businesses
- **WHEN** a product has Good quantity of 5 in Business A and 3 in Business B, both currently selected
- **THEN** the "Total Bagus" column for that product's row shows 8

#### Scenario: Totals unaffected by expand/collapse toggle
- **WHEN** a user toggles a business's columns from collapsed to expanded (or back)
- **THEN** the "Total Bagus" and "Total Rusak" values for every product row remain unchanged

#### Scenario: Totals reflect only currently selected businesses
- **WHEN** a user deselects a business from the business filter
- **THEN** the "Total Bagus" and "Total Rusak" columns recalculate to exclude that business's quantities

#### Scenario: Excel export includes the same total columns
- **WHEN** a user exports the report to Excel
- **THEN** the exported file contains "Total Bagus" and "Total Rusak" columns positioned immediately after "Merek", with values matching the on-screen totals for the applied filters

### Requirement: System SHALL export the report to Excel, always fully expanded to per-location detail
Excel export SHALL offer Stok saja (default), Harga saja, and Stok + Harga independently of the price-display toggle. All modes SHALL respect applied criteria and authorized businesses. Exports containing stock SHALL always expand locations and retain existing Good/Bad and in-delivery quantities. Harga saja SHALL omit stock/location columns. Each price-bearing mode SHALL show four prices once per business, product identity, category, brand, and base-unit Satuan.

#### Scenario: Exporting while a business is collapsed on screen
- **WHEN** a user with one business collapsed on screen triggers the Excel export
- **THEN** the exported file shows that business broken out per location, not as a collapsed subtotal

#### Scenario: Export respects business-visibility scope
- **WHEN** a non-Super-Admin user assigned to 2 businesses exports the report
- **THEN** the exported file contains columns only for those 2 businesses' locations

#### Scenario: Export respects applied filters
- **WHEN** a user has applied a category filter and a search term before exporting
- **THEN** the exported rows match exactly the filtered result set shown on screen (before pagination)

#### Scenario: Price-only export with availability filter
- **WHEN** the user exports Harga saja with Tersedia applied and prices hidden on screen
- **THEN** the file contains only products matching applied availability and selected businesses, four prices per business, and no stock quantities or location columns

#### Scenario: Combined export does not repeat prices per location
- **WHEN** the user exports Stok + Harga for a business with three locations
- **THEN** stock appears per location and business prices appear once with base-unit Satuan

### Requirement: System SHALL display outstanding approved purchase quantities globally and per business
For each product row, the report SHALL display `Dalam Pengiriman` as the outstanding quantity from non-archived purchases belonging to the currently selected and visible businesses whose status is `APPROVED` or `RECEIVED PARTIALLY`. For each purchase detail, outstanding quantity SHALL equal its ordered base-unit quantity minus the sum received through approved receiving notes, clamped to zero before aggregation. The global value SHALL sum the per-business values across the currently selected businesses. In-delivery quantity SHALL remain informational, SHALL NOT be added to Good or Bad stock, and SHALL NOT affect the availability filter.

#### Scenario: Approved purchase has not been received
- **WHEN** a selected business has an approved non-archived purchase detail for 10 base units and no approved receiving-note quantity
- **THEN** that business's `Dalam Pengiriman` value is 10
- **AND** the global value includes those 10 units

#### Scenario: Purchase is partially received
- **WHEN** a selected business has a `RECEIVED PARTIALLY` purchase detail for 10 base units and approved receiving notes total 3 base units
- **THEN** that business's `Dalam Pengiriman` value is 7

#### Scenario: Unapproved receiving note does not reduce the projection
- **WHEN** an eligible purchase detail has a receiving-note quantity whose parent receiving note is not approved
- **THEN** that quantity is not subtracted from `Dalam Pengiriman`

#### Scenario: Ineligible purchase is excluded
- **WHEN** a purchase is archived or has a status other than `APPROVED` or `RECEIVED PARTIALLY`
- **THEN** its details contribute zero to `Dalam Pengiriman`

#### Scenario: Received quantity exceeds ordered quantity
- **WHEN** approved receiving-note quantities for a purchase detail exceed its ordered quantity
- **THEN** that detail contributes zero rather than a negative quantity

#### Scenario: Business selection changes the global quantity
- **WHEN** the user deselects a visible business
- **THEN** its outstanding purchase quantities disappear from the report
- **AND** the global `Dalam Pengiriman` value is recalculated from the remaining selected businesses

#### Scenario: In-delivery quantity does not imply stock availability
- **WHEN** a product has zero Good and Bad stock but has a positive `Dalam Pengiriman` quantity
- **THEN** the stock values remain zero
- **AND** the existing availability filter continues to classify the product from Good and Bad stock only

### Requirement: System SHALL present in-delivery quantities at global and business scope only
The report SHALL place one global `Dalam Pengiriman` column alongside the global Good and Bad totals and one `Dalam Pengiriman` column in each selected business group. A business's in-delivery value SHALL remain visible and unchanged when that business is expanded to locations; the report SHALL NOT allocate, repeat, or infer in-delivery quantities per location.

#### Scenario: Business is collapsed
- **WHEN** a selected business is shown in collapsed form
- **THEN** its group shows Good, Bad, and `Dalam Pengiriman` quantities

#### Scenario: Business is expanded
- **WHEN** the user expands a business into its location-level Good and Bad columns
- **THEN** the business-level `Dalam Pengiriman` quantity remains present once in that business group
- **AND** no location receives an in-delivery column or inferred share

#### Scenario: Excel export contains the same scopes
- **WHEN** the report is exported
- **THEN** the export contains one global `Dalam Pengiriman` column and one per selected business
- **AND** its always-expanded location sections contain only their existing Good and Bad quantities

### Requirement: System SHALL provide consistent decimal and conversion quantity display modes
The report SHALL provide a report-wide selector between `Hanya Angka` and `Dengan Satuan`. The selected mode SHALL apply to every existing and new quantity column on screen and in the export, including global, business, and location Good and Bad quantities and global and business in-delivery quantities. Changing display mode SHALL NOT change stored or aggregated quantity values.

#### Scenario: Decimal mode formats a whole quantity
- **WHEN** a quantity is mathematically equal to 10 in `Hanya Angka` mode
- **THEN** it is displayed as `10` without `,00`

#### Scenario: Decimal mode formats a fractional quantity
- **WHEN** a quantity is 10.5 in `Hanya Angka` mode
- **THEN** it is displayed as `10,50`

#### Scenario: Decimal mode rounds display precision
- **WHEN** a quantity is 10.126 in `Hanya Angka` mode
- **THEN** it is displayed as `10,13`
- **AND** the underlying aggregate is not rounded to that display value

#### Scenario: Conversion mode uses the largest configured conversion
- **WHEN** a product's base unit is `Pcs`, its largest conversion is `Karton` with factor 144, and a quantity is 150
- **THEN** `Dengan Satuan` mode displays `1 Karton 6 Pcs`

#### Scenario: Conversion mode preserves a fractional remainder
- **WHEN** the same product has a quantity of 150.5
- **THEN** `Dengan Satuan` mode displays `1 Karton 6,50 Pcs`

#### Scenario: Conversion mode has no configured conversion
- **WHEN** a product has base unit `Pcs`, no configured conversion, and quantity 17.5
- **THEN** `Dengan Satuan` mode displays `17,50 Pcs`

#### Scenario: Conversion mode has no base unit
- **WHEN** a product has no base unit and quantity 17.5
- **THEN** `Dengan Satuan` mode displays `17,50`

#### Scenario: Decimal export preserves numeric cells
- **WHEN** the report is exported in `Hanya Angka` mode
- **THEN** quantity cells remain numeric spreadsheet values with display precision of at most two decimal places and no displayed decimal places for whole values

#### Scenario: Conversion export uses denominated text
- **WHEN** the report is exported in `Dengan Satuan` mode
- **THEN** quantity cells contain the same unit-denominated text as the corresponding report quantities

### Requirement: System SHALL load report quantities with bounded query growth
Rendering a paginated report SHALL bulk-load stock, in-delivery aggregates, and unit metadata for the page's products and selected businesses. Database queries SHALL NOT execute once per product, business, location, purchase detail, or quantity cell. Changing only the quantity display mode SHALL reuse already-loaded aggregate data rather than issuing stock or purchase aggregation queries solely to recalculate formatting. Export processing SHALL use bounded batches so its working set does not grow by loading all related stock, purchase-detail, receiving-note, and conversion rows simultaneously.

#### Scenario: Page contains additional products and businesses
- **WHEN** the number of products on a page or selected businesses increases
- **THEN** the report uses bulk aggregation without introducing per-product, per-business, per-location, or per-cell database queries

#### Scenario: User changes quantity display mode
- **WHEN** the user switches between `Hanya Angka` and `Dengan Satuan` without changing report filters or pagination
- **THEN** the displayed quantities are reformatted from the same aggregate values
- **AND** no stock or purchase aggregation query is issued solely because of the mode change

#### Scenario: Large filtered result is exported
- **WHEN** an export contains more products than one processing batch
- **THEN** all matching rows are exported
- **AND** related quantities and unit metadata are loaded and released in bounded batches

### Requirement: Filter selectors SHALL retain visible multi-selection state
Category, brand, and product selectors SHALL keep search text and checkbox options open during selection, show all selected chips in a bounded scroll area above inputs, and provide counts, individual removal, and clear-all. Search SHALL follow Sales by Product token matching, result caps, and overflow feedback.

#### Scenario: Repeated selection and removal
- **WHEN** the user checks two search results then removes one chip
- **THEN** search text persists, the list remains available, and chips and count reflect the draft selection

### Requirement: Draft filters SHALL be separate from applied report state
General search, business, availability, and selector criteria SHALL remain draft until Apply. Cancel SHALL restore applied criteria; Reset SHALL apply default criteria with all authorized businesses and clear search/selections. Applied summary, pagination, serial markers, and every export SHALL use applied criteria. Exports SHALL be blocked while draft criteria differ.

#### Scenario: Search and cancel preserve current results
- **WHEN** the user changes a barcode or serial search or business selection without Apply
- **THEN** rows, visible business columns, serial marker, and applied summary remain unchanged and export is blocked
- **AND** Cancel restores applied inputs and export eligibility

#### Scenario: Apply and reset
- **WHEN** the user applies valid criteria from another page
- **THEN** page one and its applied summary load once using those criteria
- **AND** Reset returns to initial all-stock, all-authorized-business criteria with no category, brand, product, or search restriction

#### Scenario: Empty business selection
- **WHEN** the user attempts Apply with no authorized business selected
- **THEN** the report requests at least one business rather than substituting another business or querying all businesses

### Requirement: Price display SHALL be optional and independent of filter application
Tampilkan Harga SHALL default off and immediately show or hide four price columns once per selected business without applying draft criteria. Prices SHALL remain once per business during location expansion. Satuan SHALL identify the base unit; quantity conversion mode SHALL NOT change price units or values.

#### Scenario: Show prices with unapplied selections
- **WHEN** an authorized user enables Tampilkan Harga while business changes are still draft
- **THEN** prices appear for the currently applied businesses and products and the draft business changes remain unapplied

#### Scenario: Expand and convert quantities
- **WHEN** prices are visible and the user expands locations or switches quantity format
- **THEN** business prices appear once, unchanged and denominated per base unit

### Requirement: Business prices SHALL use current stored values and preserve missingness
Each price section SHALL show Harga Modal from average purchase price, Harga Jual, Tier 1, and Tier 2 from that product's current selected-business price record. Prices SHALL NOT fall back to another business, legacy product values, historical sales snapshots, or calculated stock values. Missing records or null fields SHALL display an em dash and export blank; saved zero SHALL remain numeric zero.

#### Scenario: Distinct business prices with a missing record
- **WHEN** business A has four stored prices and business B has no price record
- **THEN** A shows its own values and B shows unavailable values without borrowing A's prices

#### Scenario: Zero and numeric magnitude
- **WHEN** stored prices include zero and 2500000.00
- **THEN** display and serialized export preserve those magnitudes, and zero remains distinct from missing

### Requirement: Price access SHALL require the existing price-view permission
Price display and price-bearing exports SHALL require both report access and products.view_prices. Business scope SHALL be reauthorized server-side on relevant actions. Unauthorized users SHALL retain stock-only access and SHALL NOT receive price values through rendered content, component state, or downloads, including manipulated requests.

#### Scenario: Stock-only user attempts price access
- **WHEN** a report user without price-view permission requests a price-bearing export or manipulates the display toggle
- **THEN** price access is denied server-side without disclosing price values and stock-only reporting remains available

#### Scenario: Business access changes
- **WHEN** an applied business is no longer authorized before pagination, price display, or export
- **THEN** its stock and prices are excluded or access is rejected without disclosure

### Requirement: Filter and price interactions SHALL use bounded report loading
Draft selector searches SHALL NOT rerun stock or purchase aggregation. Apply and pagination SHALL load each result page once. Price reads SHALL be bulk scoped to page or export-batch products and authorized businesses, without per-cell queries. Presentation changes SHALL reuse loaded stock aggregates. Export source processing SHALL remain batched.

#### Scenario: Apply and presentation query counts
- **WHEN** the user applies from page two, types draft searches, then toggles prices and quantity formatting
- **THEN** Apply loads one page, draft searches perform no report aggregation, and presentation changes perform no stock or purchase aggregation

#### Scenario: Large export price loading
- **WHEN** an export spans several processing batches and selected businesses
- **THEN** every matching product is exported and related source data is loaded per batch without per-product or per-business queries

### Requirement: Main search SHALL remain draft on typing and support Enter submission
Typing or pasting in the main Pencarian field SHALL keep the keyword as local draft input without sending Livewire requests or triggering loading indicators. Pressing Enter in the main Pencarian field or clicking Terapkan Filter SHALL immediately submit the latest visible keyword (without requiring blur) and all current draft filters with the same validation and results. Successful submission SHALL reset pagination to page one and load the applied result page once.

#### Scenario: Enter applies a keyword and other draft filters
- **WHEN** the user edits the main search keyword and other draft filters and presses Enter in the main Pencarian field
- **THEN** the report applies the keyword and all current draft selections exactly as Terapkan Filter would
- **AND** the applied summary and result rows reflect those criteria

#### Scenario: Immediate Enter or Terapkan Filter after typing
- **WHEN** the user types or pastes a keyword and immediately presses Enter or clicks Terapkan Filter without blurring the input
- **THEN** the report applies the complete keyword currently visible in the input in a single submission
- **AND** no delayed synchronization reverts the applied keyword or triggers another report load

#### Scenario: Enter from a later result page
- **WHEN** the user is on a result page after page one and submits a valid keyword with Enter
- **THEN** the report returns to page one and loads the applied result page once

#### Scenario: Enter with no selected business
- **WHEN** the user deselects every business and presses Enter in the main Pencarian field
- **THEN** the report displays the same business-selection validation error as Terapkan Filter
- **AND** the previously applied report remains unchanged

#### Scenario: Empty keyword submission
- **WHEN** the user clears the main keyword and presses Enter or clicks Terapkan Filter with valid draft filters
- **THEN** the report applies those filters without a keyword restriction

#### Scenario: Typing remains local draft without network requests
- **WHEN** the user edits the keyword without pressing Enter or clicking Terapkan Filter
- **THEN** no Livewire request is sent and no loading indicator is triggered
- **AND** the currently applied report remains unchanged
- **AND** Cancel and Reset continue to restore or clear the draft keyword accurately
