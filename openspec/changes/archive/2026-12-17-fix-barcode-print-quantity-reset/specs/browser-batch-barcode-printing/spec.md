# Spec Delta

## ADDED Requirements

### Requirement: Quantity editing preserves the operator's input
A newly selected product SHALL start with quantity 1. Operators SHALL be able to replace it with another quantity without background updates resetting a valid entry. Clearing the field temporarily during editing MUST NOT force it back to 1. Existing product-selection merge behavior SHALL remain supported.

#### Scenario: Valid quantities survive updates
- **WHEN** the operator enters 100 or 12 and waits for workspace updates to finish
- **THEN** the field SHALL retain the entered quantity
- **AND** its settled batch total SHALL reflect that quantity

#### Scenario: Operator clears before typing
- **WHEN** the operator clears 1, pauses, and types 12
- **THEN** the field SHALL allow the temporary empty edit and retain 12 afterward
- **AND** the empty edit SHALL NOT be silently changed to a printable quantity

#### Scenario: Other rows change
- **WHEN** the operator adds a different product, removes another row, or refreshes selected-business pricing after entering a valid quantity
- **THEN** surviving products SHALL retain their own quantities without reassignment or reset

### Requirement: Preview and print validate the latest entered quantities
Preview and Print SHALL use the latest entered values, including an action clicked immediately after typing. Both MUST reject blank, zero, negative, fractional, non-numeric or above-100 quantities with clear feedback and reject batches exceeding 200 labels. Invalid edits MUST NOT silently become valid quantities or produce a print document.

#### Scenario: Immediate action uses the new value
- **WHEN** an operator changes a quantity from 1 to 12 and immediately clicks Preview or Print
- **THEN** the action SHALL process 12 labels for that product
- **AND** the settled quantity field, total, preview and print payload SHALL agree

#### Scenario: Invalid edit blocks action
- **WHEN** an operator requests Preview or Print with a blank, zero, negative, fractional, non-numeric or above-100 quantity
- **THEN** the workspace SHALL identify the invalid quantity
- **AND** it SHALL NOT display a successful batch preview or open a print document for that invalid batch

#### Scenario: Total limit remains enforced
- **WHEN** individually valid quantities sum to more than 200
- **THEN** Preview and Print SHALL reject the batch with a total-limit error

#### Scenario: Corrected edit can proceed
- **WHEN** the operator corrects an invalid quantity to 12 and requests Preview or Print
- **THEN** the action SHALL succeed subject to existing product, authorization and price checks
- **AND** it SHALL use 12 rather than an earlier valid value
