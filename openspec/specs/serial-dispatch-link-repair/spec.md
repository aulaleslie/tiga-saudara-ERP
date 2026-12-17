# serial-dispatch-link-repair Specification

## Purpose

Provide an audited maintenance workflow that corrects proven obsolete serial dispatch links without changing inventory quantities or financial history.

## Requirements

### Requirement: Repair defaults to evidence-only reporting
The maintenance command SHALL default to dry-run and require explicit apply mode, operator identity, and reason before mutation. Reports SHALL identify each candidate, supporting acquisition, old dispatch, eligibility, and skip reason. Deployment SHALL NOT execute repairs automatically.

#### Scenario: Operator inspects candidates
- **WHEN** the command runs without apply mode
- **THEN** it reports candidate evidence without changing serials or creating correction audit entries

#### Scenario: Apply lacks accountability
- **WHEN** apply is requested without a valid operator or nonempty reason
- **THEN** the command rejects mutation

### Requirement: Repair clears only proven obsolete links
Repair SHALL require an active serial with an existing dispatch link, a later approved acquisition matching its current identity and inventory classification, and no subsequent conflicting movement, unresolved return claim, reservation, or custody. Uncertain evidence SHALL produce a skip rather than an inferred correction.

#### Scenario: Proven repurchase remains linked to an earlier sale
- **WHEN** locked evidence proves the current acquisition follows the linked sale and all eligibility checks pass
- **THEN** apply clears only the obsolete current dispatch link
- **AND** inventory quantities, financial records, earlier sale, dispatch snapshots, and acquisition histories remain unchanged

#### Scenario: Evidence is ambiguous or changes after preview
- **WHEN** provenance is missing, ordering is uncertain, classification disagrees, or a later movement or claim invalidates eligibility
- **THEN** the candidate is skipped with its reason and no correction is committed

### Requirement: Corrections are atomic audited and repeatable
Each correction SHALL atomically persist an audit with serial identity, old and new link, supporting receipt, operator, reason, and time. Apply SHALL revalidate current evidence under locks. Repeated execution SHALL create neither duplicate correction effects nor duplicate audits for an already repaired record.

#### Scenario: Audit persistence fails
- **WHEN** the audit cannot be persisted
- **THEN** the dispatch-link correction rolls back

#### Scenario: Repair is repeated
- **WHEN** a corrected serial is evaluated again without a new defect
- **THEN** its state remains unchanged and no duplicate correction audit is written
