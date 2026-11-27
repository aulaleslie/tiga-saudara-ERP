# Spec Delta

## ADDED Requirements

### Requirement: Cancelled receipts release supplier delivery numbers
The system SHALL exclude `CANCELLED` receipts from supplier delivery-number uniqueness checks within a Purchase. Every other receipt status SHALL retain the existing duplicate-blocking behavior. Reusing a number SHALL create a new receipt and preserve the cancelled receipt's number and history.

#### Scenario: Receive again using the cancelled delivery number
- **WHEN** an eligible Purchase is received again using a supplier delivery number present only on its cancelled receipts
- **THEN** submission succeeds if all other validations pass
- **AND** a new pending receipt is created while each cancelled receipt remains unchanged

#### Scenario: Non-cancelled receipt still reserves the number
- **WHEN** a Purchase already has a pending, approved, or rejected receipt using the submitted supplier delivery number
- **THEN** receiving submission fails with the existing duplicate-number error and creates no receipt

### Requirement: Purchase-cancelled serials can be received again
The system SHALL allow an otherwise eligible `RECEIVING_CANCELLED` serial to be received on the same or another eligible Purchase. Serial eligibility SHALL agree across interactive validation, submission, and approval. Existing rules for other statuses, physical condition, return processing, permissions, and document eligibility SHALL remain enforced.

#### Scenario: Reuse the same serial on the reopened Purchase
- **WHEN** a serial from a cancelled approved receipt is submitted and approved on a new receipt for the same eligible Purchase
- **THEN** receiving succeeds and the same serial record becomes `ACTIVE` at the new receiving location and tax identity
- **AND** original receipt links, cancellation history, and a new received history event remain available

#### Scenario: Reuse on another Purchase
- **WHEN** the same product serial in `RECEIVING_CANCELLED` is submitted and approved on another eligible Purchase
- **THEN** the new receipt becomes its current receiving provenance without modifying the cancelled receipt

#### Scenario: Serial is no longer eligible at approval
- **WHEN** a submitted serial becomes active through another receiving before approval
- **THEN** approval rejects the entire receipt without partial stock or serial effects

#### Scenario: Physical condition or return processing blocks reuse
- **WHEN** a cancelled serial is marked broken or in return processing
- **THEN** receiving validation rejects it without creating an effective receipt

### Requirement: Re-receiving preserves canonical conversion quantities
Receiving after cancellation SHALL use the Purchase line's existing conversion snapshot and count only effective approved quantities. A cancelled receipt SHALL remain terminal and ineffective. Existing affected Purchases SHALL support this flow without data repair or document editing.

#### Scenario: Receive cancel and receive one roll again
- **WHEN** a Purchase ordered as 1 roll = 100 meters receives one roll, that receipt is approved and cancelled, and a new one-roll receipt using the original delivery number is approved
- **THEN** stock moves from 0 to 100 to 0 to 100 meters
- **AND** the Purchase moves from `APPROVED` to `RECEIVED` to `APPROVED` to `RECEIVED`
- **AND** the cancelled receipt contributes zero to received totals

#### Scenario: Conversion product also requires serials
- **WHEN** the same one-roll flow uses a serial-tracked product with one serial per canonical base unit
- **THEN** the original 100 eligible cancelled serials can be received again
- **AND** final stock is 100 meters with 100 active serials and preserved cancellation history
