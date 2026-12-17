# sales-purchase-detail-workflows Specification

## Purpose

Keep regular Sales and Purchase document work on an authorized detail page, with consistent actions and business context across scoped and global entry points.

## Requirements

### Requirement: Successful document saves open detail
The system SHALL direct successful regular Sales and Purchase create/edit saves to the saved document's authorized detail, using global context when its business differs from the active business. The active business SHALL remain unchanged. Users without applicable detail access SHALL receive an authorized list or home fallback.

#### Scenario: Same-business create or edit
- **WHEN** an authorized user creates or edits a regular Sale or Purchase in the active business
- **THEN** the successful response opens that document's detail if the user has its existing detail permission

#### Scenario: Cross-business create or draft move
- **WHEN** a user authorized to create or move a draft into an accessible business saves it outside the active business
- **THEN** the response opens the saved document in global detail context without requiring global-payment permission
- **AND** the active business remains unchanged and the notification identifies the saved business and reference

#### Scenario: Independent create and view permissions
- **WHEN** a same-business save succeeds but the user lacks all applicable detail access
- **THEN** navigation falls back to an authorized document list or home instead of an inaccessible detail

### Requirement: General global detail supports document lifecycle states
The system SHALL provide authorized global document detail independently of global-payment eligibility, including draft, waiting-approval, rejected, approved, and fulfilled documents. Existing archive visibility rules SHALL remain in force. Payment-only permissions SHALL retain their existing inspection scope.

#### Scenario: Newly created draft is inspectable
- **WHEN** a business-override user with access to the document business opens a newly saved cross-business draft
- **THEN** global detail renders the draft despite its ineligibility for global payment

#### Scenario: Payment access cannot broaden lifecycle inspection
- **WHEN** a user has only existing global-payment access and requests a draft outside that access scope
- **THEN** access is denied or the document is not found

### Requirement: Detail actions follow shared eligibility
Scoped and global Sales/Purchase detail SHALL expose the same applicable document actions as their lists and existing detail workflows, subject to each action's business access, permission, lifecycle, and archive rules. Global context alone SHALL NOT suppress an otherwise authorized action or grant mutation authority.

#### Scenario: Eligible workflow actions are available
- **WHEN** a user with the required business access and action permissions opens a document detail
- **THEN** applicable edit modes, submit, approve/reject, payment/history, dispatch or receiving, correction, duplication, attachments, date adjustments, printing, and delete/archive actions are available wherever those operations exist for that document
- **AND** edit modes and action eligibility match the corresponding list and existing workflow rules

#### Scenario: Hidden actions cannot be invoked directly
- **WHEN** a user without an action permission or target-business authority submits a direct mutation request
- **THEN** the server rejects it without changing document, payment, attachment, or stock data

#### Scenario: Document becomes ineligible after rendering
- **WHEN** document status or archive state changes before an action is submitted
- **THEN** the server rechecks eligibility and refuses an action that is no longer allowed

#### Scenario: Global payment viewer has no extra authority
- **WHEN** a user has global-payment access without document mutation authority for the viewed business
- **THEN** existing authorized payment and metadata capabilities remain available
- **AND** no additional edit, approval, dispatch/receiving, attachment-management, delete, or archive authority is granted

### Requirement: Document business governs presentation and operations
Detail and actions launched from it SHALL use the document's business for company information, validation, and business-scoped resources without changing the active business. Access to general cross-business mutations SHALL require target-business access and the existing action permission, with existing Super Admin behavior preserved.

#### Scenario: Global detail differs from active business
- **WHEN** the active business is A and an authorized user views or operates on a document owned by B
- **THEN** company presentation, tax context, locations, and business-specific validation use B
- **AND** the session remains on A

#### Scenario: Client forges business context
- **WHEN** a client changes a global-mode flag, document identifier, or business identifier to reach an unauthorized document
- **THEN** the server denies the read or write instead of treating the client context as authority

### Requirement: Detail-origin workflows return to parent detail
Successful payment creation/editing, dispatch, receiving, and correction operations launched from detail SHALL return to the originating parent document's authorized detail with scoped/global context preserved. Operations launched from dedicated lists SHALL retain their existing return behavior. Validation failures SHALL retain the form and return context.

#### Scenario: Related operation completes
- **WHEN** an authorized user completes a related operation launched from a Sales or Purchase detail
- **THEN** the system returns to that parent detail in its effective business context
- **AND** a global multi-document payment returns to the originating document rather than another allocated document

#### Scenario: Dedicated-list operation completes
- **WHEN** a related operation is launched from a dedicated payment, dispatch, or receiving list
- **THEN** its established return behavior is preserved

#### Scenario: Validation fails
- **WHEN** a detail-origin operation fails validation
- **THEN** the form retains its errors and input and a later successful submission still returns to the originating detail

#### Scenario: Return context is tampered with
- **WHEN** a client supplies an external return URL or a return target unrelated to the authorized workflow
- **THEN** the system ignores or rejects it and selects an authorized local fallback

### Requirement: Unavailable detail has an authorized fallback
After deletion or archival makes detail unavailable, or return-target access is lost, the system SHALL return to an authorized corresponding list or home. It SHALL NOT render an inaccessible detail or change the active business to manufacture access.

#### Scenario: Delete or archive from detail
- **WHEN** a permitted delete or archive succeeds and the detail is no longer available
- **THEN** the response opens an authorized corresponding list or home with operation feedback

#### Scenario: Access revoked during a workflow
- **WHEN** a related operation finishes but the user can no longer open its return detail
- **THEN** the response selects an authorized list or home fallback
