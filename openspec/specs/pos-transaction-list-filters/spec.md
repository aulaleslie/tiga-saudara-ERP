# POS Transaction List Filters Specification

## Purpose

Let operators narrow POS transaction history through combined customer and item filters, predictable date scope, and explicit, restorable search controls.

## Requirements

### Requirement: POS filters combine at transaction level

The POS transaction list SHALL combine customer, product, category, keyword, exact identity, status, owner, and effective date restrictions with AND. Multiple selected values within one multi-select SHALL use OR. Product and category matches SHALL be evaluated independently across transaction items, including bundle components. Each result SHALL represent the complete transaction once.

#### Scenario: Different items satisfy different groups
- **WHEN** a transaction contains Drill in Tools and Paint in Paint, and product Drill plus category Paint are selected
- **THEN** the transaction appears because both groups match within the transaction
- **AND** neither item needs to satisfy both groups

#### Scenario: Customer restricts selected products
- **WHEN** customer Budi and products Drill and Paint are selected
- **THEN** only Budi's transactions containing Drill or Paint appear
- **AND** other items do not disqualify those transactions

#### Scenario: Bundle component satisfies item filter
- **WHEN** a selected product exists only as a persisted component of a bundle on a transaction
- **THEN** that transaction satisfies the product filter

#### Scenario: Categories follow current hierarchy
- **WHEN** a parent category is selected
- **THEN** matching includes products currently in that category or any descendant, including bundle components
- **AND** a product moved to another category is evaluated using its current category

### Requirement: POS date scope distinguishes browsing from search

The list SHALL initially show today's transactions. Applying a nonempty keyword, barcode/serial value, status filter, or customer/product/category selection SHALL use all dates unless a date range is explicitly enabled. Reset SHALL clear criteria and restore today. Dates SHALL restrict transaction creation time in the application's existing date timezone, and the list SHALL clearly display creation date and effective scope.

#### Scenario: Initial visit
- **WHEN** an operator opens the list without saved search criteria
- **THEN** only transactions created today are requested and the scope reads Hari ini

#### Scenario: Historical search without explicit dates
- **WHEN** the operator applies a keyword, exact identity, status, or customer/product/category filter without explicitly enabling dates
- **THEN** matching older transactions are eligible and the scope reads Semua tanggal
- **AND** default or stale date-input values do not constrain the search

#### Scenario: Explicit range remains active with search
- **WHEN** the operator enables a date range, including a range consisting only of today, and applies a search
- **THEN** both the selected range and all other criteria constrain results
- **AND** clearing the keyword does not disable the explicit range

#### Scenario: Clearing some criteria preserves historical scope
- **WHEN** the operator clears the keyword while a status, product, category, customer, or exact identity criterion remains
- **THEN** the next application retains all dates unless a range is explicitly enabled

#### Scenario: Empty criteria and reset
- **WHEN** all search and filter criteria are removed and no explicit range is enabled, or the operator resets the list
- **THEN** the effective scope returns to today
- **AND** owner restriction alone does not automatically broaden it to all dates

#### Scenario: Creation date determines inclusion
- **WHEN** a draft created yesterday is completed or updated today and today's range is applied
- **THEN** it is excluded because its creation date is yesterday

#### Scenario: Invalid range
- **WHEN** an enabled range contains invalid dates or its start is after its end
- **THEN** the request reports a clear validation error and does not run an unconstrained fallback search

### Requirement: POS filter drawer supports bounded multi-selection

The filter drawer SHALL provide searchable checkbox multi-selects for customer, product, and category, with removable selections above their inputs and bounded large-selection displays. It SHALL expose explicit date-range activation, keep Apply, Cancel, and Reset reachable, and show only committed filters in a compact summary above results. Selecting values SHALL NOT fetch transaction results until applied.

#### Scenario: Many selected values
- **WHEN** many values are selected or the viewport is short
- **THEN** selected values are bounded or summarized by count, the drawer body scrolls, and footer actions remain reachable

#### Scenario: Filter lookup remains useful for history
- **WHEN** the operator searches selector options for an item present in visible historical transactions
- **THEN** lack of current saleable stock does not by itself hide that option
- **AND** lookup does not reveal transactions outside the operator's business visibility

#### Scenario: Cancel drawer edits
- **WHEN** the operator changes selections and cancels, closes, presses Escape, or dismisses the drawer without applying
- **THEN** unapplied drawer edits are discarded and the current results and applied summary remain unchanged

#### Scenario: Applied summary opens editing
- **WHEN** the operator clicks a customer, product, category, or date summary group
- **THEN** the drawer reopens at the corresponding section with the applied selections

### Requirement: POS applied criteria survive navigation

The page URL SHALL encode applied keyword, exact identity, selected filters, status/owner, date mode and enabled range, page, and rows per page (`per_page` in 10, 20, 50, 100, defaulting to 20). Refreshing, sharing an authorized link, returning from transaction details, and browser history navigation SHALL restore that applied state. Unapplied edits SHALL NOT alter the URL. New criteria and page-size changes SHALL start at page one; pagination and refresh SHALL retain committed criteria.

#### Scenario: All-date search survives refresh
- **WHEN** an operator refreshes a shared URL for an all-date search on page two with 50 rows per page
- **THEN** the same criteria, all-date mode, page, and rows per page are restored without reintroducing today's range

#### Scenario: Explicit today differs from default today
- **WHEN** the URL restores an explicitly selected today range and the operator adds a keyword
- **THEN** the explicit range remains restrictive
- **AND** adding a keyword to default-today browsing instead searches all dates

#### Scenario: Navigation ignores draft changes
- **WHEN** an operator changes keyword text without applying and moves to another page or changes rows per page
- **THEN** pagination continues using the committed keyword and filters

#### Scenario: Reset clears restored state
- **WHEN** the operator resets a restored search
- **THEN** filters and keyword/identity are cleared, page one is loaded for today with the default page size, and the URL represents that reset state

### Requirement: POS transaction list provides accessible controls and server-backed pagination

The POS transaction list SHALL present a high-contrast button hierarchy across the toolbar, drawer, row actions, and pagination with distinct hover, keyboard focus, active, and disabled states that do not rely on color alone. Pagination SHALL use server-side responses with clickable page numbers, ellipses, a clear current-page indicator, direct page jump, a rows-per-page selector (10, 20, 50, 100; default 20), and clear empty/out-of-range handling.

#### Scenario: Multi-page navigation and direct jump
- **WHEN** a filtered result spans multiple pages
- **THEN** the pagination bar displays clickable page numbers with ellipses when needed, highlights the active page without relying on color alone, and allows jumping directly to a valid page while rejecting invalid or out-of-range jump input

#### Scenario: Changing rows per page resets to page one
- **WHEN** the operator changes rows per page from 20 to 50 on page two
- **THEN** the list requests page one with `per_page=50` using committed criteria and updates the URL

#### Scenario: Out-of-range page recovery
- **WHEN** an operator opens a URL whose page exceeds the available last page for non-empty results
- **THEN** the UI reports the out-of-range page clearly and offers direct recovery to the last page or page one without silently dropping filters
