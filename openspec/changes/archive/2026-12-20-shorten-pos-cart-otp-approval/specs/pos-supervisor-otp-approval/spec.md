# OTP cart approval delta

## MODIFIED Requirements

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

## ADDED Requirements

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
