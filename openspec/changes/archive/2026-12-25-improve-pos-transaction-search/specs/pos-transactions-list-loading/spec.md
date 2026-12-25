# Spec Delta

## MODIFIED Requirements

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
