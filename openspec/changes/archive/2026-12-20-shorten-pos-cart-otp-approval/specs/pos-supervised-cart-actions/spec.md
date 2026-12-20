# Cart action approval delta

## MODIFIED Requirements

### Requirement: Approved Restricted Actions MUST Require Explicit Final Confirmation
The POS system SHALL require explicit final confirmation before mutating the cart. For quantity reduction, line removal, cart clearing, unit-price override, and line-total override via OTP, submitting `Verifikasi & Jalankan` against the displayed action SHALL provide that confirmation before verification; successful verification SHALL immediately trigger execution. Queue approval and all other actions SHALL retain separate post-approval confirmation.

#### Scenario: User confirms approved action
- **WHEN** a queue-approved request is approved and the requester chooses `Lanjutkan`
- **THEN** the system MUST consume the execution token exactly once and MUST apply the approved mutation

#### Scenario: User cancels approved action
- **WHEN** a queue-approved request is approved and the requester chooses `Batalkan`
- **THEN** the system MUST NOT apply the mutation and MUST leave cart state unchanged

#### Scenario: Token replay is rejected
- **WHEN** a consumed execution token is reused
- **THEN** the system MUST reject the request and MUST NOT apply any cart mutation

#### Scenario: OTP submission confirms the scoped cart action
- **WHEN** the requester submits `Verifikasi & Jalankan` for a displayed scoped cart action and verification succeeds
- **THEN** the system MUST immediately submit the exact approved mutation without another confirmation prompt or click
- **AND** successful execution MUST consume the token exactly once and refresh the cart

#### Scenario: Execution fails after approval
- **WHEN** OTP approval succeeds but execution is rejected because the cart changed
- **THEN** the UI MUST report execution failure rather than completion and refresh authoritative state
- **AND** it MUST NOT silently execute a different value or repeat the action


### Requirement: Both row overrides MUST follow role-aware supervisory governance
The POS system SHALL apply valid `LINE_UNIT_PRICE_OVERRIDE` and `LINE_TOTAL_OVERRIDE` immediately for a user with `pos.overrides.price`, and SHALL require the existing request, supervisor decision, one-time token, and route-specific explicit confirmation flow defined above for other users, unless the user is Super Admin.

#### Scenario: Restricted cashier requests either row override
- **WHEN** a cashier without direct override permission submits a valid unit price or row total
- **THEN** the system MUST create a line-scoped approval request and MUST NOT alter the row until approval is executed

#### Scenario: Direct or Super Admin execution bypasses approval
- **WHEN** a user with direct permission or Super Admin authority submits a valid row override
- **THEN** the system MUST apply it immediately and record the action in the approval audit trail

### Requirement: Approval requests MUST state which value they change
Each row-override request and supervisor review SHALL identify the action type, source value, requested value, delta, product and line identity, requester, and any supplied reason, comparing unit price with unit price and row total with row total.

#### Scenario: Supervisor review distinguishes both actions
- **WHEN** a supervisor reviews a pending row override
- **THEN** the queue MUST label unit prices and row totals according to the active action type

#### Scenario: OTP override has no reason
- **WHEN** a requester chooses OTP for an active row override
- **THEN** the request and review MUST retain the exact change context without requiring or fabricating a reason


## ADDED Requirements

### Requirement: Restricted cart actions offer approval route before reasons
The POS UI SHALL offer `Dengan OTP` and `Tanpa OTP` before any approval reason prompt for quantity reduction, line removal, cart clearing, unit-price override, and line-total override. Users with direct authority SHALL retain their existing direct flow.

#### Scenario: Choose OTP
- **WHEN** a restricted user chooses `Dengan OTP` for a scoped cart action
- **THEN** the UI MUST show the requested change, supervisor selection, and OTP entry without a reason prompt or field
- **AND** quantity or override value entry MUST be available before verification

#### Scenario: Choose no OTP
- **WHEN** a restricted user chooses `Tanpa OTP`
- **THEN** the existing optional reason, request submission, queue decision, status check, and later confirmation MUST remain available

#### Scenario: Dismiss route selection
- **WHEN** the user dismisses the route choice
- **THEN** no approval request or cart mutation MUST be created by that choice

#### Scenario: Direct authority
- **WHEN** a directly authorized user or Super Admin performs a scoped action
- **THEN** the route choice MUST NOT add approval requirements to the existing direct flow
