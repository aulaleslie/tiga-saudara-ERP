# Spec Delta

## ADDED Requirements

### Requirement: Eligible reacquisition establishes undispatched current inventory
Successful purchase receiving, consignment receiving, and purchase-return replacement receiving SHALL clear obsolete operational dispatch linkage when reactivating an eligible serial. Existing workflow authorization, physical-condition, owner, location, tax, and provenance rules SHALL remain enforced. Earlier sale and payment records SHALL remain intact.

#### Scenario: Previously sold serial is repurchased by another business
- **WHEN** an authorized approved purchase receipt reacquires an eligible sold serial at the receiving business
- **THEN** the same serial becomes active at the new location with the receipt's tax identity and no current dispatch link
- **AND** it passes existing sellable rules if all other sale conditions are satisfied
- **AND** both acquisition associations and the earlier sale history remain available

#### Scenario: Consignment or replacement receiving reuses a sold serial
- **WHEN** consignment receiving or purchase-return replacement receiving successfully reactivates an eligible sold serial
- **THEN** obsolete dispatch linkage is cleared in the same transaction as that workflow's existing receiving effects
- **AND** workflow-specific custody and stock accounting are preserved

#### Scenario: Serial is sold after reacquisition
- **WHEN** an eligible reactivated serial is subsequently dispatched
- **THEN** its current link identifies the new dispatch and its lifecycle becomes sold
- **AND** previous dispatch and receiving evidence remain unchanged

### Requirement: Reacquisition respects unresolved serial claims
Reacquisition approval SHALL reject a serial with an unresolved return claim, reservation, or held custody and identify the blocking document. Eligibility SHALL be revalidated under authoritative locks at mutation time. Failure SHALL leave receiving, stock, serial state, financial effects, and history unchanged.

#### Scenario: Return remains unresolved
- **WHEN** receiving approval encounters an unresolved claim against the serial even if its lifecycle otherwise permits reuse
- **THEN** approval is rejected with a reference to the blocking return rather than cancelling it automatically

#### Scenario: Competing receipts target one serial
- **WHEN** two receiving approvals attempt to reactivate the same sold serial
- **THEN** at most one acquisition commits and the other fails without partial effects

#### Scenario: Receiving fails after serial mutation
- **WHEN** an effect fails before the receiving transaction commits
- **THEN** dispatch link, serial state, history, and stock roll back together
