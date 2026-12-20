# pos-supervised-cart-actions Specification

## Purpose
TBD
## Requirements
### Requirement: Qty Column Controls MUST Use Compact Semantic Spinner Styling
The POS sell UI SHALL render quantity controls using a compact spinner composition for both privileged and non-privileged cart rows, with semantic directional styling for decrease and increase actions.

#### Scenario: Non-serial row renders compact spinner structure
- **WHEN** a non-serial cart row is rendered
- **THEN** the qty cell MUST render controls in compact order `[- or supervised slot][qty input][+]` with minimal inter-control spacing.

#### Scenario: Serial-required row renders compact spinner as top row
- **WHEN** a serial-required cart row is rendered
- **THEN** the qty cell MUST render the same compact spinner structure as the top row before serial-specific controls.

#### Scenario: Spinner action colors follow directional semantics
- **WHEN** the qty spinner renders idle action controls
- **THEN** the decrease control MUST use danger-outline styling and the increase control MUST use primary-outline styling while preserving existing button radius and size conventions.

### Requirement: Supervised Qty Slot MUST Preserve Existing Approval Semantics Under Compact Layout
For users without direct quantity-reduction permission, compact spinner rendering MUST NOT alter existing supervised approval slot behavior. The quantity-reduce slot MUST reflect only QTY_REDUCE approval requests for that line; approval requests of other action types (such as PRICE_OVERRIDE) for the same line MUST NOT change the quantity-reduce slot state.

#### Scenario: Pending supervised request keeps Periksa state in left slot
- **WHEN** a non-privileged row has a pending qty-reduction request
- **THEN** the left spinner slot MUST render `Periksa` bound to the active request while qty input and plus control remain aligned in the same compact row.

#### Scenario: Approved supervised request keeps proceed state in left slot
- **WHEN** a non-privileged row has an approved qty-reduction request
- **THEN** the left spinner slot MUST render approved proceed state with token/approved-qty context without changing the compact row order.

#### Scenario: Pending price override does not alter the quantity-reduce slot
- **WHEN** a non-privileged row has a pending or approved PRICE_OVERRIDE request but no QTY_REDUCE request
- **THEN** the quantity-reduce slot MUST render its normal reduce (−) control
- **AND** the quantity-reduce slot MUST NOT render `Periksa` or an approved proceed state

#### Scenario: Independent quantity and price approval states coexist on one line
- **WHEN** a non-privileged row has both a pending QTY_REDUCE request and a pending PRICE_OVERRIDE request
- **THEN** the quantity-reduce slot MUST reflect only the QTY_REDUCE request state
- **AND** the price control MUST reflect only the PRICE_OVERRIDE request state

### Requirement: Restricted Cart Mutations MUST Require Supervisory Approval For Non-Authorized Users
The POS system SHALL require supervisory approval before executing `clear cart`, `remove line`, or `reduce quantity` actions when the acting user lacks direct permission for the action, UNLESS the user has Super Admin role.

#### Scenario: Non-authorized user requests clear cart
- **WHEN** a Floor Staff or Cashier Staff user attempts to clear the cart without direct clear permission
- **THEN** the system MUST create an approval request and MUST NOT clear the cart immediately

#### Scenario: Non-authorized user requests line removal
- **WHEN** a Floor Staff or Cashier Staff user attempts to remove an item line without direct remove permission
- **THEN** the system MUST create an approval request and MUST NOT remove the line immediately

#### Scenario: Non-authorized user requests quantity reduction
- **WHEN** a Floor Staff or Cashier Staff user submits a lower quantity than current quantity without direct reduce permission
- **THEN** the system MUST create an approval request and MUST NOT apply the reduced quantity immediately

#### Scenario: Authorized manager executes directly
- **WHEN** a Store Manager user performs clear cart, remove line, or reduce quantity with required direct permission
- **THEN** the system MUST execute the action immediately without creating approval request

#### Scenario: Super Admin executes cart mutations directly without approval
- **WHEN** a Super Admin user performs clear cart, remove line, or reduce quantity
- **THEN** the system MUST execute the action immediately without creating an approval request
- **AND** the authorization MUST succeed based solely on Super Admin role

#### Scenario: Super Admin with Super Admin role does not require pos.cart.line.reduce permission
- **WHEN** a Super Admin user reduces quantity despite the role lacking the explicit `pos.cart.line.reduce` permission
- **THEN** the system MUST execute the quantity reduction immediately
- **AND** the user MUST NOT be prompted for supervisory approval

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

### Requirement: The current row total MUST be derived through the canonical totals calculator
The source final row total for approval, delta, and audit SHALL come from the canonical POS totals calculator using current discounts, taxes, quantity, customer, and cart context, in minor units, rather than quantity multiplied by unit price.

#### Scenario: Discounted row reports its canonical source total
- **WHEN** an override request is created for a discounted row
- **THEN** the source row total MUST equal the canonical post-discount total

### Requirement: Approval tokens MUST be action-specific and single-use
An approval token SHALL authorize only its exact action type, requester, POS session, target type, and target line; it MUST be consumed at most once.

#### Scenario: Cross-action token is rejected
- **WHEN** a unit-price token is submitted to the row-total endpoint
- **THEN** the system MUST reject it without changing the cart or consuming the token

### Requirement: Supervised execution MUST compare the submitted value against the approved value exactly
Supervised execution SHALL compare submitted unit price or row total to its approved minor-unit value and validate the exact session, line, requester, target type, and fingerprint; it MUST NOT resolve a product-ID fallback.

#### Scenario: Mismatched value remains retryable
- **WHEN** the submitted value differs from the approved value
- **THEN** the system MUST reject without mutation or token consumption and leave the token usable

### Requirement: Failed supervised execution MUST leave no partial effect
Validation, calculation, persistence, token, and audit failures MUST leave no successful audit, consumed token, or applied override; post-persistence failures MUST roll back and restore the exact pre-operation cart while the lock remains held.

#### Scenario: Persistence failure compensates safely
- **WHEN** token or audit persistence fails after cart persistence
- **THEN** the system MUST restore the pre-operation cart before releasing the lock

### Requirement: Every POS cart writer MUST serialize through a cart mutation lock
Every operation that persists, clears, replaces, or hydrates a POS cart SHALL acquire a setting-and-session keyed lock, including both overrides, all line and customer mutations, notes, staged payments, clear, checkout clear, and transaction load or reset.

#### Scenario: Competing mutation waits
- **WHEN** an override holds the cart lock and another writer targets the same cart
- **THEN** the competing writer MUST wait or receive the retryable busy error without changing the cart

### Requirement: Checkout MUST hold the cart mutation lock across its authoritative span
Checkout SHALL hold the lock from authoritative snapshot through posting and clearing so concurrent mutation cannot modify the cart being posted.

#### Scenario: Checkout clears the posted cart
- **WHEN** checkout completes posting
- **THEN** it MUST clear the same cart snapshot that was posted

### Requirement: The cart revision MUST be monotonic across clearing
Cart revisions SHALL advance across every write and survive clearing so a recreated cart cannot reuse an earlier revision or satisfy a stale compare-and-set.

#### Scenario: Recreated cart receives a new revision
- **WHEN** a cart is cleared and recreated for the same session
- **THEN** its revision MUST be greater than every previously issued revision

### Requirement: Execution MUST hold the cart mutation lock across the persistence boundary
One coordinator SHALL serve direct and supervised execution for both active actions and hold the lock through successful commit or completed compensation.

#### Scenario: Direct audit failure is compensated
- **WHEN** direct execution persists the cart but audit fails
- **THEN** the exact pre-operation cart MUST be restored before the lock is released

### Requirement: Successful mutation MUST precede successful audit
Successful audit records SHALL be written only after mutation and approval consumption succeed and SHALL carry the exact active action, session, line, values, reason, fingerprint, actors, timestamp, and result.

#### Scenario: Failed attempt has no success audit
- **WHEN** any override step fails
- **THEN** no successful-execution audit record MUST be written

### Requirement: Override approval state SHALL remain isolated by line and action
Pending and approved override requests SHALL appear only on their target line and be keyed by line and action; quantity and other controls MUST ignore them.

#### Scenario: Both active approvals coexist
- **WHEN** one line has pending unit-price and row-total requests
- **THEN** each control MUST display only its own request state

### Requirement: Relevant mutation MUST invalidate pending approvals for both active actions
Any relevant line or cart mutation SHALL invalidate pending or approved-but-unconsumed requests for both active row-override action types.

#### Scenario: Mutation invalidates both actions
- **WHEN** a relevant line change occurs with both requests pending
- **THEN** both requests MUST be invalidated and neither token may mutate the row

### Requirement: Retired override actions MUST NOT authorize new operations
Legacy `PRICE_OVERRIDE` and `TOTAL_PRICE_OVERRIDE` actions MUST NOT be created or authorize new operations, while historical records remain readable and read-only.

#### Scenario: Legacy history is non-actionable
- **WHEN** historical approval or audit records use a legacy action type
- **THEN** they MUST render without error and MUST NOT authorize mutation

### Requirement: Supervisory Queue MUST Resolve Pending Requests
Users with supervisory approval permission SHALL be able to review, approve, and reject pending POS approval requests.

#### Scenario: Supervisor approves request
- **WHEN** a supervisor approves a pending request from queue
- **THEN** the request status MUST become approved and MUST be available for requester status check

#### Scenario: Supervisor rejects request
- **WHEN** a supervisor rejects a pending request from queue
- **THEN** the request status MUST become rejected and MUST prevent the requested mutation from executing

### Requirement: Authorized Users MUST Be Able To Clear Cart Regardless Of Transaction State
The POS system SHALL allow users with Super Admin authority or users with direct `pos.cart.clear` permission to execute the `clear cart` action even when an active transaction is loaded. This action SHALL unload the transaction (reverting status to DRAFT) while emptying the cart session.

#### Scenario: Super Admin clears cart with loaded transaction
- **WHEN** a Super Admin user attempts to clear the cart while an active transaction is loaded
- **THEN** the system MUST unload the transaction (status reverts to DRAFT), MUST clear the cart immediately, and MUST NOT return a `TRANSACTION_EMPTY_BLOCKED` error

#### Scenario: Authorized user clears cart with loaded transaction
- **WHEN** a user with direct `pos.cart.clear` permission attempts to clear the cart while an active transaction is loaded
- **THEN** the system MUST unload the transaction (status reverts to DRAFT), MUST clear the cart immediately, and MUST NOT return a `TRANSACTION_EMPTY_BLOCKED` error

#### Scenario: Non-authorized user is still blocked from clearing loaded transaction
- **WHEN** a user without `pos.cart.clear` permission attempts to clear the cart while an active transaction is loaded
- **THEN** the system MUST return a `TRANSACTION_EMPTY_BLOCKED` error and MUST NOT unload the transaction or clear the cart

### Requirement: Cart Clear Action UI MUST Maintain Label Consistency
The POS UI SHALL ensure that the "Kosongkan Keranjang" button maintains its intended label during and after action cycles, correctly resetting to its original text upon failure or completion.

#### Scenario: Cart clear action finishes or fails
- **WHEN** the cart clear action is triggered and subsequently completes or encounters an error
- **THEN** the system MUST restore the button label to "Kosongkan Keranjang"

### Requirement: Finish-as-debt checkout MUST require supervisory approval for non-authorized users
The POS system SHALL treat finishing a transaction as debt as a supervised action that follows the same request → approve → token-consume flow as restricted cart mutations. When the acting user lacks direct permission for the action, the system MUST create an approval request and MUST NOT post the debt sale, UNLESS the user has Super Admin role.

#### Scenario: Non-authorized user requests debt checkout
- **WHEN** a Cashier Staff user attempts finish-as-debt without direct debt-checkout permission
- **THEN** the system MUST create an approval request of the debt-checkout action type and MUST NOT post the sale immediately

#### Scenario: Authorized user completes debt checkout directly
- **WHEN** a user holding the direct debt-checkout permission completes finish-as-debt
- **THEN** the system MUST post the debt sale immediately without creating an approval request

#### Scenario: Super Admin completes debt checkout without approval
- **WHEN** a Super Admin user completes finish-as-debt
- **THEN** the system MUST post the debt sale immediately based solely on Super Admin role, without creating an approval request

#### Scenario: Approved debt request issues execution token consumed at finalize
- **WHEN** a supervisor approves a pending debt-checkout request and the requester finalizes the debt checkout with the issued token
- **THEN** the system MUST validate and consume the one-time token for the debt-checkout action before posting the sale, and MUST reject finalize if the token is missing, expired, or for a different action

### Requirement: Cart-total overrides MUST follow role-aware supervisory governance
The POS system SHALL allow a user with direct `pos.overrides.total-price` permission to apply a cart-total override immediately and SHALL require the existing supervisory request, approval, one-time-token, and final-confirmation flow for a user who lacks that permission, unless the user has the Super Admin role.

#### Scenario: Non-authorized user requests a cart-total change
- **WHEN** a cashier without `pos.overrides.total-price` submits a valid target total
- **THEN** the system MUST create a `TOTAL_PRICE_OVERRIDE` approval request
- **AND** MUST NOT alter cart totals or row pricing until approval is confirmed and executed

#### Scenario: Authorized user applies a cart-total change
- **WHEN** a user with `pos.overrides.total-price` submits a valid target total
- **THEN** the system MUST apply the cart-total override without creating an approval request
- **AND** MUST record the direct action in the POS approval audit trail

#### Scenario: Supervisor approves a cart-total change
- **WHEN** a supervisor with `pos.supervisor.approval` and `pos.overrides.total-price` approves a pending `TOTAL_PRICE_OVERRIDE` request
- **THEN** the system MUST issue a one-time execution token for that request
- **AND** the requester MUST explicitly confirm before the cart is altered

### Requirement: Cart-total approval state SHALL be exposed independently of line actions
The cart snapshot SHALL expose pending or approved `TOTAL_PRICE_OVERRIDE` requests as cart-level approval state and MUST NOT attach that state to individual cart rows.

#### Scenario: Cart-total request coexists with a line-price request
- **WHEN** a cart has a pending total-price override and a pending line `PRICE_OVERRIDE`
- **THEN** the cart-level total-price control MUST reflect only the total-price request state
- **AND** the line price control MUST reflect only the line-price request state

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

