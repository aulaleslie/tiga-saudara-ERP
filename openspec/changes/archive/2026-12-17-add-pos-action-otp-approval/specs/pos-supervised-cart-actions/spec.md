# Spec Delta

## MODIFIED Requirements

### Requirement: Approval Request State MUST Be Deterministic And Queryable
The system SHALL expose deterministic approval states so users can explicitly check whether a submitted request is still pending, approved, rejected, cancelled, consumed, or expired. Pending requests SHALL expire ten minutes after creation; approved execution tokens SHALL expire ten minutes after approval. Expired or consumed requests MUST NOT expose a usable token. Both approval routes SHALL use these lifetimes.

#### Scenario: Pending request remains actionable for re-check
- **WHEN** a user checks approval status for a request that is still pending
- **THEN** the response MUST return `pending`, MUST NOT return execution token, and MUST allow user to check again later

#### Scenario: Approved request issues execution token
- **WHEN** a supervisor approves a pending request and the requester checks status
- **THEN** the response MUST return `approved` and MUST include a one-time execution token for the requested action

#### Scenario: Rejected request closes without mutation
- **WHEN** a supervisor rejects a pending request and the requester checks status
- **THEN** the response MUST return `rejected` and MUST keep cart state unchanged

#### Scenario: Pending request expires
- **WHEN** ten minutes have elapsed since creation without a decision
- **THEN** status returns expired and both queue and OTP approval require a new request

#### Scenario: Approved token expires
- **WHEN** ten minutes have elapsed since approval without execution
- **THEN** status exposes no usable token and execution requires a new request

## ADDED Requirements

### Requirement: All active POS request actions support both approval routes
Clear cart, remove line, reduce quantity, unit price override, line total override, transaction cancellation, debt checkout, and return refund payout SHALL support queue approval or supervisor OTP. Existing direct permissions, Super Admin bypass, request permissions, and business eligibility rules MUST remain enforced. Retired action types MUST remain non-actionable.

#### Scenario: Authorized user executes directly
- **WHEN** a user has the action's direct permission or Super Admin authority
- **THEN** the normal action proceeds without an approval request or OTP prompt

#### Scenario: Restricted user chooses approval route
- **WHEN** an eligible restricted user requests any active supervised action
- **THEN** the action remains unchanged until either route approves and the requester explicitly confirms execution

#### Scenario: Approval authority requires direct action permission
- **WHEN** a user has supervisory approval permission but lacks the requested action's direct permission
- **THEN** they cannot approve that action by either route
- **AND** no separate requester-versus-approver identity prohibition is required

#### Scenario: Loaded-transaction clear remains restricted
- **WHEN** a user without direct clear permission tries clearing a loaded transaction
- **THEN** existing transaction-empty restrictions still apply and OTP does not bypass them

### Requirement: Route switching preserves one request
The action UI SHALL offer Request approval and Approve with OTP for the same requested action, value, and reason. A pending queue request SHALL be eligible for OTP approval without creating a duplicate. Approved requests SHALL show the existing result without extending expiry or minting another token. Rejected, cancelled, expired, or invalidated requests SHALL require a new request.

#### Scenario: Pending queue request switches to OTP
- **WHEN** the cashier chooses OTP for an existing pending request
- **THEN** the request ID, approved scope, value, and reason are preserved

#### Scenario: Approved request is revisited
- **WHEN** the cashier changes route or repeats approval after a successful decision
- **THEN** the existing result is returned without another approval, token, or expiry extension

### Requirement: Approval decisions have one atomic winner
Queue approval, OTP approval, rejection, cancellation, replacement, and expiry SHALL coordinate so that only a valid pending request can receive its first decision. At most one approval token and successful decision audit SHALL be created. A losing concurrent decision MUST NOT overwrite the winning status or expose another requester's token.

#### Scenario: Queue approval races with OTP approval
- **WHEN** both routes attempt to approve the same pending request
- **THEN** exactly one approval commits and the other observes its resulting state

#### Scenario: Cancellation or rejection races with approval
- **WHEN** cancellation or rejection commits before a competing approval
- **THEN** the competing approval cannot issue an execution token

### Requirement: Final execution revalidates exact scope and supervisor authority
Both routes SHALL require explicit Lanjutkan confirmation and a single-use token bound to requester, store, session, action, target, approved value, and relevant authoritative context. Execution SHALL recheck supervisor activity, store access, and approval permissions. Relevant changes or revoked authority SHALL require fresh approval without partial effects.

#### Scenario: Relevant context changes
- **WHEN** the target line quantity, approved pricing context, transaction payment state, or payout claim version changes as relevant to its action
- **THEN** the stale approval cannot execute and fresh approval is required

#### Scenario: Unrelated change does not invalidate line approval
- **WHEN** another line changes without affecting the target line's approved context or calculation
- **THEN** that unrelated edit alone does not invalidate the target line's approval

#### Scenario: Supervisor loses authority
- **WHEN** an approver becomes inactive or loses the required action permission or store membership before execution
- **THEN** execution is denied without mutation or successful execution audit

#### Scenario: Token belongs to another requester
- **WHEN** a cashier supplies a token belonging to a different requester
- **THEN** execution is denied even when action and target otherwise match

#### Scenario: Execution is repeated or cancelled
- **WHEN** the cashier repeats a consumed token or cancels instead of choosing Lanjutkan
- **THEN** the requested action is not applied again or applied by cancellation
