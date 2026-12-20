# pos-supervisor-otp-approval Specification

## Purpose
TBD - created by archiving change pos-cash-pickup-otp-supervisor. Update Purpose after archive.
## Requirements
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

### Requirement: Supervisor searchable dropdown in cash pickup modal

The POS cash pickup modal Step 2 SHALL present a searchable text input for selecting a supervisor instead of an email field. The dropdown SHALL follow the same vanilla JS pattern as the POS customer search: debounced input (250ms) triggering a fetch to the supervisor search endpoint, results rendered as clickable list items. Once a supervisor is selected, the input SHALL be replaced with the selected supervisor's name and a clear button. The OTP code input SHALL only become active after a supervisor is selected.

#### Scenario: Cashier searches for supervisor by name
- **WHEN** the cashier types "ahmad" in the supervisor search input
- **THEN** the system SHALL display a dropdown of matching supervisors after 250ms debounce
- **AND** each result SHALL show the supervisor's name and email

#### Scenario: Cashier selects a supervisor
- **WHEN** the cashier clicks on a supervisor in the dropdown results
- **THEN** the search input SHALL be replaced with the selected supervisor's name and a clear button
- **AND** the OTP code input SHALL become enabled/focused
- **AND** the selected supervisor's ID SHALL be stored for form submission

#### Scenario: Cashier clears supervisor selection
- **WHEN** the cashier clicks the clear button on the selected supervisor
- **THEN** the search input SHALL reappear empty
- **AND** the OTP code input SHALL become disabled
- **AND** the stored supervisor ID SHALL be cleared

#### Scenario: No eligible supervisors available
- **WHEN** the supervisor search returns zero results for any query
- **THEN** the UI SHALL display the message "Tidak ada supervisor dengan OTP aktif."

### Requirement: OTP-based supervisor approval for cash pickup

The system SHALL verify the supervisor's identity using a 6-digit TOTP code via `TwoFactorService::verifyCode()` instead of password verification. The `POST /pos/sessions/{session}/pickup` endpoint SHALL accept `supervisor_id` (integer) and `otp_code` (string, 6 digits) instead of `supervisor_email` and `supervisor_password`. The `PosSupervisorApprovalService` SHALL have a new method `approveSafeDropWithOtp()` that looks up the supervisor by ID, runs the same eligibility checks (active, setting, permissions), and verifies the TOTP code.

#### Scenario: Successful cash pickup with valid OTP
- **WHEN** the cashier submits a cash pickup with a valid `supervisor_id` and correct `otp_code`
- **THEN** the system SHALL approve the safe drop
- **AND** the system SHALL create a `PosSupervisorApproval` record with result APPROVED
- **AND** the system SHALL return `expected_cash_after` in the response

#### Scenario: Cash pickup with invalid OTP code
- **WHEN** the cashier submits a cash pickup with a valid `supervisor_id` but incorrect `otp_code`
- **THEN** the system SHALL return HTTP 422 with error message "Kode OTP tidak valid."
- **AND** the safe drop SHALL NOT be created

#### Scenario: Cash pickup with supervisor who has no TOTP
- **WHEN** the cashier submits a cash pickup with a `supervisor_id` for a user without TOTP enabled
- **THEN** the system SHALL return HTTP 422 with error message "Supervisor belum mengaktifkan OTP."

#### Scenario: Cash pickup with non-existent supervisor
- **WHEN** the cashier submits a cash pickup with a `supervisor_id` that does not match any user
- **THEN** the system SHALL return HTTP 422 with error message "Supervisor tidak ditemukan."

#### Scenario: Confirm button requires both supervisor and OTP
- **WHEN** the cashier is on Step 2 of the cash pickup modal
- **THEN** the "Konfirmasi Pengambilan" button SHALL be disabled until both a supervisor is selected AND a 6-digit OTP code is entered

### Requirement: OTP approves the existing action request
The system SHALL allow the requester to select a supervisor and submit a six-digit authenticator code to approve their pending active POS action request. It MUST recheck supervisor activity, store membership, confirmed OTP, and action-specific approval authority on submission. The approval endpoint SHALL only approve and issue a token. For scoped cart actions, the UI SHALL immediately execute after successful approval when the user submitted `Verifikasi & Jalankan` for the displayed action. Other actions retain later confirmation.

#### Scenario: Valid OTP approves the exact pending request
- **WHEN** the requester submits valid supervisor OTP for an eligible pending request
- **THEN** that request becomes approved and receives one execution token
- **AND** its target, requested value, and reason remain unchanged
- **AND** no mutation occurs through the approval endpoint itself
- **AND** scoped cart UI execution follows the confirmation contract in `pos-supervised-cart-actions`; checkout, cancellation, and payout still require their existing final confirmation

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

### Requirement: Fast cart OTP entry omits reason collection
OTP entry for quantity reduction, line removal, cart clearing, unit-price override, and line-total override SHALL show the exact action and target, supervisor selection, code entry, and `Verifikasi & Jalankan`. It MUST NOT collect a reason or require another approval-method choice after request creation.

#### Scenario: Review an exact change
- **WHEN** the requester opens fast OTP entry for a scoped action
- **THEN** the UI MUST identify the target and requested change, including old and new values for quantity and overrides or affected items for cart clearing
- **AND** no reason field MUST appear and no reason MUST be required in the request

### Requirement: Fast cart OTP retains retry and queue fallback
Failed OTP verification SHALL leave the cart unchanged and allow retry or `Tanpa OTP`. Switching to the queue SHALL reuse a still-valid pending request when one exists and preserve its exact target and values; the normal queue final-confirmation flow SHALL apply.

#### Scenario: Invalid code
- **WHEN** verification fails for a still-valid pending cart request
- **THEN** no mutation MUST be submitted and the requester MUST be able to retry or use queue approval

#### Scenario: Supervisor unavailable
- **WHEN** no eligible supervisor is found
- **THEN** the UI MUST explain OTP unavailability and offer the existing queue route without cart mutation

#### Scenario: Switch to queue
- **WHEN** the requester switches to `Tanpa OTP` after a failed attempt
- **THEN** the existing pending request MUST remain the single actionable request for that intent
- **AND** the existing queue status check and later confirmation MUST remain available without requiring a reason retrospectively

### Requirement: Shared OTP consumers retain their existing behavior
Checkout, transaction cancellation, cash pickup, and return payout SHALL retain their existing approval and execution behavior. Fast execution SHALL apply only to the scoped cart UI and MUST NOT activate merely because another caller uses the shared OTP dialog.

#### Scenario: Cancellation or payout uses shared OTP entry
- **WHEN** an excluded action opens the shared OTP dialog and verification succeeds
- **THEN** its existing post-approval execution and confirmation flow MUST remain unchanged

