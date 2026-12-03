# purchase-sales-payment-term-selection Specification

## Purpose

Define reliable supplier/customer and payment-term selection on eligible purchase and sales entry forms, including counterparty defaults and document-specific overrides that survive saving and reopening.

## Requirements

### Requirement: Editable counterparty and payment-term menus remain usable after updates
On purchase and sales create and eligible full-edit forms, the supplier/customer and payment-term menus SHALL remain visibly openable, searchable, selectable, closable, and reopenable after form updates, including delayed and overlapping responses.

#### Scenario: Repeated selections and parent updates do not freeze menus
- **WHEN** a user repeatedly selects payment terms and triggers other form updates on any of the four entry screens
- **THEN** both the counterparty and payment-term menus remain visibly openable and reopenable
- **AND** delayed or overlapping responses do not leave an open menu permanently invisible

#### Scenario: Search results remain interactive after reopening
- **WHEN** a user reopens either menu after a counterparty or payment-term change and searches for another eligible value
- **THEN** the visible results reflect the search
- **AND** selecting a result updates the displayed and backing selection and closes the menu
- **AND** clicking outside closes the menu without changing the selected value

### Requirement: Counterparty selection supplies an overridable payment-term default
Selecting a supplier for a purchase or a customer for a sale SHALL apply that counterparty's payment-term default using existing fallback rules. The user SHALL still be able to select a different eligible term for that document.

#### Scenario: Supplier default followed by a purchase-specific override
- **WHEN** a user selects a supplier with a configured term and then selects another term on purchase create or full edit
- **THEN** the supplier's term is initially selected
- **AND** the user's later term becomes the document's selected term

#### Scenario: Customer default followed by a sale-specific override
- **WHEN** a user selects a customer with a configured term and then selects another term on sales create or full edit
- **THEN** the customer's term is initially selected
- **AND** the user's later term becomes the document's selected term

#### Scenario: Counterparty has no configured term
- **WHEN** a user selects an eligible supplier or customer without a configured term
- **THEN** the existing default-term fallback applies
- **AND** the user can replace it with another eligible term

#### Scenario: User changes to another counterparty
- **WHEN** a user explicitly selects a different supplier or customer after overriding the term
- **THEN** the newly selected counterparty's default or existing fallback applies
- **AND** the user can override that term again

### Requirement: Document-specific term selection remains authoritative
A manual term override SHALL update the due date under existing term and Custom-date rules, survive unrelated form updates, and be persisted on successful create or full-edit submission. Opening an existing document SHALL preserve its saved term and due date, even when the counterparty has a different default.

#### Scenario: Manual override survives update and save
- **WHEN** a user replaces an automatically selected term, changes an unrelated form field, and successfully saves a purchase or sale
- **THEN** the selected term and corresponding due date remain consistent before submission
- **AND** the persisted document references the manually selected term
- **AND** reopening the document retains that saved term and due date
- **AND** the supplier/customer master default remains unchanged

#### Scenario: Existing saved override is preserved on edit initialization
- **WHEN** an eligible document opens for full edit with a saved term differing from its counterparty's default
- **THEN** the saved term and due date are displayed without reapplying the counterparty default

#### Scenario: Custom and calculated due-date behavior remains available
- **WHEN** the user switches between a calculated term and Custom or manually changes the due date
- **THEN** existing due-date calculation and manual-date preservation rules continue to apply
- **AND** both menus remain usable afterward

### Requirement: Dropdown reliability preserves existing eligibility restrictions
Improved menu reliability SHALL NOT expand edit authority or master-data eligibility. Existing monetary-only restrictions SHALL continue to prevent counterparty and term changes, and eligible replacement choices SHALL continue to follow existing active-record and historical-reference rules.

#### Scenario: Monetary-only edit remains locked
- **WHEN** a purchase or sale opens in its existing monetary-only edit mode
- **THEN** supplier/customer and payment-term changes remain unavailable
- **AND** the saved references remain displayed

#### Scenario: Reliability fix does not expose inactive replacement choices
- **WHEN** a user searches for a replacement supplier, customer, or payment term
- **THEN** existing lifecycle eligibility rules still determine which replacements are available
