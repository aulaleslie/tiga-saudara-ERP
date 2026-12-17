# Spec Delta

## ADDED Requirements

### Requirement: Replacement claims resolve proven current fulfillment context
The system SHALL resolve a returned customer-held serial to its current sale, detail, dispatch, owner and location through completed replacement evidence belonging to the original POS transaction. It MUST preserve original transaction provenance and reject unrelated, ambiguous, reversed or incomplete replacement evidence.

#### Scenario: Return follows a generated replacement sale
- **WHEN** A was replaced by B across owners and B is returned through the original POS transaction
- **THEN** preview and approval use B's proven replacement sale, detail, dispatch, owner and location
- **AND** B's legitimate replacement dispatch does not cause a source-context mismatch

#### Scenario: Unproven current dispatch is rejected
- **WHEN** a selected serial's current dispatch cannot be uniquely connected to the transaction through completed replacement evidence
- **THEN** preview and approval block the return without changing source records or stock

#### Scenario: Reused serial remains a distinct occurrence
- **WHEN** A to B and B to A complete and the newly held A is returned again
- **THEN** eligibility follows the new occurrence and blocks competing claims against that occurrence
- **AND** earlier completed occurrences do not permanently disqualify A

### Requirement: Pending returns revalidate original source references without recreation
The system SHALL allow an existing pending replacement return carrying original source references to continue using its proven current fulfillment context without recreation. Preview MUST be read-only. Approval MUST revalidate intent, lineage, amounts, availability and claim exclusivity before atomically applying the resolved execution context. Completed return evidence MUST remain unchanged.

#### Scenario: Existing pending return can proceed
- **WHEN** a pending B to A return retains the original sale references after completed A to B
- **AND** the current lineage, amounts and replacement eligibility remain valid
- **THEN** its latest preview is ready and approval can complete the same return document
- **AND** the earlier completed return remains unchanged

#### Scenario: State changes before approval
- **WHEN** availability, held occurrence, financial basis or competing claims change after preview
- **THEN** approval revalidates under the existing transaction locks and refuses stale effects
- **AND** failure leaves no partial linked documents, context updates, accounting or inventory effects
