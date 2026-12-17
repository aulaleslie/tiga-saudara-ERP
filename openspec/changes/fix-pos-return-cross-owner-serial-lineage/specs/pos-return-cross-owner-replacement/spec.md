# Spec Delta

## ADDED Requirements

### Requirement: Return to an earlier owner uses the current owner's commercial source
For a repeated serialized replacement, the system SHALL determine source ownership, receiving location and commercial charge from the proven current fulfillment. Returning to a previous owner MUST move only the affected remaining charge and backed payment allocation from the current owner, preserving aggregate charge, effective paid, debt and collection evidence.

#### Scenario: Cross-owner replacement returns to the original serial
- **WHEN** White Knight's A is replaced by Top IT's B and B is then replaced by eligible A
- **THEN** B is received against Top IT's current sale and location and A is dispatched from White Knight
- **AND** the second replacement transfers the affected charge and backed payment allocation from Top IT to White Knight
- **AND** aggregate customer charge, effective paid and outstanding debt remain unchanged with no new customer collection or refund
- **AND** both completed replacement events remain auditable

#### Scenario: Other lines and payment sources are preserved
- **WHEN** the current sale contains unrelated quantities or payment allocations
- **THEN** the repeated replacement changes only the proven affected charge and its backing allocation chain
- **AND** unrelated lines, collections and sibling allocation chains remain unchanged

#### Scenario: Same-owner continuation uses current fulfillment
- **WHEN** a cross-owner replacement is followed by another replacement within the current owner
- **THEN** receiving and dispatch use that current owner's sale context
- **AND** no owner-value transfer is created for the same-owner step

#### Scenario: Failure or retry preserves accounting exactly once
- **WHEN** a repeated replacement fails during execution or a completed execution is retried
- **THEN** failure rolls back every effect of that attempt and retry creates no duplicate sale, transfer, collection, stock movement or serial history
