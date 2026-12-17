# Spec Delta

## MODIFIED Requirements

### Requirement: Supervisor search endpoint returns TOTP-enabled eligible supervisors

The system SHALL provide a `GET /pos/sell/supervisors/search` endpoint that returns users eligible to approve the selected active POS action, defaulting to cash pickup when no action is supplied. The endpoint SHALL accept a `q` query parameter for filtering by name or email, and a `limit` parameter (default 10). Only users matching ALL of the following criteria SHALL be returned: `is_active = true`, same `setting_id` as the requesting user (Super Admin bypasses setting check), `two_factor_secret IS NOT NULL`, `two_factor_confirmed_at IS NOT NULL`, has the selected action's direct permission and `pos.supervisor.approval` (Super Admin bypasses permission checks). Cash pickup retains `pos.safeDrops.approve`. Eligibility SHALL be filtered before applying the result limit. Unsupported or retired actions SHALL be rejected. The endpoint SHALL require authentication and `pos.access` permission.

#### Scenario: Search returns matching TOTP-enabled supervisors
- **WHEN** an authenticated POS user sends `GET /pos/sell/supervisors/search?q=ahmad`
- **THEN** the system SHALL return a JSON response with `results` array containing users whose name or email matches "ahmad"
- **AND** each result SHALL include `id`, `name`, and `email` fields
- **AND** all returned users SHALL have TOTP enabled and confirmed
- **AND** all returned users SHALL have `pos.safeDrops.approve` and `pos.supervisor.approval` permissions

#### Scenario: Search with empty query returns all eligible supervisors
- **WHEN** an authenticated POS user sends `GET /pos/sell/supervisors/search` without a `q` parameter or with empty `q`
- **THEN** the system SHALL return all eligible supervisors (up to the limit)

#### Scenario: No eligible supervisors found
- **WHEN** an authenticated POS user sends `GET /pos/sell/supervisors/search?q=nonexistent`
- **THEN** the system SHALL return `{"results": []}`

#### Scenario: Supervisors without TOTP are excluded
- **WHEN** a user has `pos.safeDrops.approve` and `pos.supervisor.approval` permissions but does NOT have `two_factor_confirmed_at` set
- **THEN** that user SHALL NOT appear in the supervisor search results

#### Scenario: Search is specific to the requested action
- **WHEN** the cashier searches supervisors for quantity reduction
- **THEN** results require quantity-reduction permission rather than cash-pickup permission
- **AND** every result is active, has confirmed OTP, and belongs to the active store unless Super Admin

#### Scenario: Ineligible matches do not hide eligible supervisors
- **WHEN** earlier name matches are ineligible but later matches are eligible
- **THEN** eligibility is applied before the requested result limit

## ADDED Requirements

### Requirement: OTP approves the existing action request
The system SHALL allow the requester to select a supervisor and submit a six-digit authenticator code to approve their pending active POS action request. It MUST recheck supervisor activity, store membership, confirmed OTP, and action-specific approval authority on submission. Successful OTP SHALL approve the request without executing its action.

#### Scenario: Valid OTP approves the exact pending request
- **WHEN** the requester submits valid supervisor OTP for an eligible pending request
- **THEN** that request becomes approved and receives one execution token
- **AND** its target, requested value, and reason remain unchanged
- **AND** no cart mutation, checkout, cancellation, or payout occurs before final confirmation

#### Scenario: Search results cannot bypass authority checks
- **WHEN** a selected supervisor loses the action permission before OTP submission
- **THEN** approval fails even if the supervisor previously appeared in search

#### Scenario: Another requester's request is submitted
- **WHEN** a cashier submits OTP for a request outside their requester, store, or session scope
- **THEN** approval is denied without changing the request or exposing its token

### Requirement: Failed OTP verification preserves queue fallback
Invalid, expired, reused, malformed, or ineligible-supervisor OTP attempts SHALL NOT reject the business request or execute its action. A still-valid pending request SHALL remain available for retry or queue approval. If no eligible OTP supervisor exists, the UI SHALL explain OTP unavailability and retain queue approval.

#### Scenario: Incorrect code leaves request pending
- **WHEN** OTP verification fails for a pending request
- **THEN** no execution token is issued and the request stays pending unless independently expired or decided
- **AND** the cashier can retry or use the queue

#### Scenario: No eligible OTP supervisor exists
- **WHEN** supervisor search has no eligible result
- **THEN** the UI explains that no eligible supervisor with active OTP was found and preserves Request approval

### Requirement: Accepted authenticator time steps cannot authorize multiple POS requests
A successfully accepted authenticator time step for a supervisor and authenticator enrollment SHALL authorize at most one POS approval, including cash pickup. Concurrent submissions SHALL have at most one winner. Rejection of reuse SHALL NOT prevent approval using a fresh valid code.

#### Scenario: Code is reused across actions
- **WHEN** a code accepted for quantity reduction is submitted for cash pickup or a different request
- **THEN** the second approval is denied without changing the target action

#### Scenario: Concurrent reuse is serialized
- **WHEN** two different POS requests submit the same supervisor code concurrently
- **THEN** at most one approval succeeds

### Requirement: OTP failures are rate limited without disabling the queue
Five failed OTP attempts within five minutes for a cashier/supervisor pair SHALL block further OTP verification for that pair until the window ends. A cashier-wide limit SHALL also prevent cycling through supervisors. Limits SHALL span POS action OTP and cash pickup; queue approval SHALL remain available.

#### Scenario: Pair limit is reached
- **WHEN** the pair has five failures in the current five-minute window
- **THEN** further OTP attempts receive a rate-limit response with retry timing without verifying the code
- **AND** the request remains available for queue approval

#### Scenario: Cashier cycles through supervisors
- **WHEN** a cashier reaches the aggregate failure limit using multiple supervisors
- **THEN** changing supervisor does not bypass the temporary OTP block

### Requirement: Approval evidence identifies the authorization route
Successful queue and OTP approval evidence SHALL record method, request, action, exact target and values, requester, supervisor, timestamp, and result. OTP values, secrets, and recovery codes MUST NOT appear in audit records, logs, responses, or persisted browser state.

#### Scenario: OTP approval is auditable
- **WHEN** a supervisor approves a request using OTP
- **THEN** its decision is distinguishable from queue approval and linked to eventual execution
- **AND** no authenticator code is retained
