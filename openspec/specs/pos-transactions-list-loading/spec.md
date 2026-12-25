# POS Transactions List Loading

## Purpose

Ensure the POS transaction list reliably bootstraps on page load, resolves each data fetch into a deterministic UI state, supports manual refresh/retry with active filters, and conditionally displays status-appropriate transaction actions.

## Requirements

### Requirement: POS Transaction List Client Bootstrap MUST Execute Reliably
The POS transaction list page SHALL reliably execute its client bootstrap logic across supported application layouts so that initial data loading is triggered automatically after page render.

#### Scenario: List bootstrap runs on initial page load
- **WHEN** an authorized user opens `/pos/transactions`
- **THEN** the transaction list client script MUST execute and trigger a data request without requiring manual script injection workarounds

#### Scenario: Script stack mismatch no longer blocks list loading
- **WHEN** the page is rendered through the standard application layout
- **THEN** the transaction list MUST not remain permanently in the default `Memuat data...` placeholder due to dropped page scripts

### Requirement: Transaction List MUST Resolve Into Deterministic UI States
The transaction list UI SHALL always resolve each load attempt into one explicit state: populated rows, empty state, or error state.

#### Scenario: Successful load with data
- **WHEN** the data endpoint returns one or more transactions
- **THEN** the table body MUST render transaction rows and remove the default loading placeholder

#### Scenario: Successful load with no data
- **WHEN** the data endpoint returns an empty result set
- **THEN** the table body MUST render a clear empty state message (`Tidak ada transaksi.`)

#### Scenario: Failed load
- **WHEN** the data endpoint request fails
- **THEN** the table body MUST render a visible failure message and status note indicating load failure

### Requirement: Manual Refresh MUST Retry With Active Filters
The list SHALL apply edited criteria only through Apply/Search or Enter in the keyword field and SHALL start new applications at page one. Refresh, retry, pagination, and post-action reloads SHALL use committed filters rather than unapplied edits. Empty status selection SHALL mean all statuses. Every load SHALL retain the existing populated, empty, or error outcome and SHALL NOT silently broaden a failed filtered request.

#### Scenario: User retries after previous failure
- **WHEN** the user retries a failed request
- **THEN** the system MUST send a new data request using that committed search and date scope
- **AND** the list MUST resolve to populated rows, an empty state, or an error state

#### Scenario: Empty status filter loads all statuses
- **WHEN** the user applies criteria while no status filter is selected
- **THEN** the request MUST omit status restriction and the list MUST include eligible draft and completed transactions

#### Scenario: Explicit status filter narrows results
- **WHEN** the user applies one or more selected statuses
- **THEN** the list MUST return only transactions matching those statuses together with other active criteria

#### Scenario: Enter applies the keyword search
- **WHEN** the user presses Enter in the main keyword field
- **THEN** the system MUST apply the edited keyword and selected criteria exactly as the Search action does and return to page one

#### Scenario: Selecting options does not execute transaction search
- **WHEN** the user types in selector lookup fields or toggles selections without applying
- **THEN** only option lookup or draft selection changes occur and the transaction list is not searched

#### Scenario: Refresh preserves applied state
- **WHEN** the user changes keyword text without applying and then retries, paginates, or triggers a transaction action that reloads the list
- **THEN** the reload MUST use the last committed search rather than the unapplied text

### Requirement: Conditional Transaction Actions Visibility
The POS transaction list UI SHALL conditionally hide actions based on the transaction's current status to prevent redundant or invalid state transitions.

#### Scenario: Transaction marked as LOADED hides the Load action
- **WHEN** a transaction has the `LOADED` status
- **THEN** the "Muat" action MUST be hidden in the list UI

#### Scenario: Transaction marked as DRAFT shows the Load action
- **WHEN** a transaction has the `DRAFT` status
- **THEN** the "Muat" action MUST be visible in the list UI
