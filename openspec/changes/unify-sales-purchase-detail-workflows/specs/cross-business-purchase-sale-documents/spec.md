# Spec Delta

## MODIFIED Requirements

### Requirement: Cross-business saves preserve current list navigation
After a successful cross-business create or draft move, the system SHALL redirect to the saved Purchase or Sale's authorized global document detail instead of the active-business list. It SHALL keep the active business unchanged and clearly notify the user of the target business and saved document reference.

#### Scenario: Saved document is outside the active list scope
- **WHEN** a user saves a document for an accessible business other than the active session business
- **THEN** the system SHALL open the saved document in global detail context and display a success notification identifying the target business and document reference
- **AND** the saved draft SHALL be readable without global-payment permission or payment eligibility
- **AND** the active session business SHALL remain unchanged
