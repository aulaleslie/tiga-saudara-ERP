# Spec Delta

## ADDED Requirements

### Requirement: Consignment receiving accepts eligible purchase-cancelled serials
Consignment receiving SHALL accept otherwise eligible product serials in `RECEIVING_CANCELLED` at submission and approval. Approval SHALL reactivate the existing serial at the approved consignment location and tax identity, preserve prior purchase cancellation evidence, and append consignment receiving provenance. Existing condition, return-process, quantity, location, permission, and lifecycle checks SHALL continue to apply.

#### Scenario: Receive a purchase-cancelled serial into consignment custody
- **WHEN** an authorized user submits and approves a valid consignment receiving with an eligible serial from a cancelled purchase receipt
- **THEN** the existing serial becomes `ACTIVE` at the consignment receiving location and tax identity
- **AND** current provenance resolves to the approved consignment receiving detail
- **AND** prior purchase receiving and cancellation history remain unchanged

#### Scenario: Cancelled serial remains physically ineligible
- **WHEN** a `RECEIVING_CANCELLED` serial is broken or in return processing
- **THEN** consignment receiving rejects it without stock or serial mutation

#### Scenario: Serial is reused before consignment approval
- **WHEN** another receiving reactivates the serial after consignment submission but before approval
- **THEN** consignment approval rejects the receiving atomically
