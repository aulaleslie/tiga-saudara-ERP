# pos-session-cash-reconciliation Specification

## Purpose
TBD - created by archiving change fix-pos-session-summary-display. Update Purpose after archive.

## Requirements

### Requirement: Display opening float on session summary
The session summary page SHALL display the opening float amount (Saldo Awal) extracted from the OPEN_FLOAT cash events for the session.

These display and input requirements SHALL apply only to viewers with `pos.sessions.viewExpectedCash`; other viewers SHALL NOT receive the revealing reconciliation card or its protected data.

#### Scenario: Opening float displays correctly
- **WHEN** a user with balance visibility views a closed POS session summary
- **THEN** the Perhitungan Kas card displays opening float value calculated from all OPEN_FLOAT events with direction IN

#### Scenario: No opening float
- **WHEN** a user with balance visibility views a session with no opening float events
- **THEN** opening float displays as Rp 0.00

### Requirement: Display cash sales total on session summary
The session summary page SHALL display the total cash sales amount (Penjualan Kas) calculated from CASH_SALE_IN events for the session.

These display and input requirements SHALL apply only to viewers with `pos.sessions.viewExpectedCash`; other viewers SHALL NOT receive the revealing reconciliation card or its protected data.

#### Scenario: Cash sales amount displays
- **WHEN** a user with balance visibility views a closed session summary
- **THEN** the Perhitungan Kas card shows total cash sales from all CASH_SALE_IN events with direction IN

#### Scenario: No cash sales events
- **WHEN** a viewer with balance visibility accesses a session with no cash sales events
- **THEN** cash sales displays as Rp 0.00

### Requirement: Display safe drops total on session summary
The session summary page SHALL display the total amount picked up (Pengambilan Kas) extracted from SAFE_DROP_OUT events for the session.

These display and input requirements SHALL apply only to viewers with `pos.sessions.viewExpectedCash`; other viewers SHALL NOT receive the revealing reconciliation card or its protected data.

#### Scenario: Safe drops display
- **WHEN** a user with balance visibility views a closed session summary
- **THEN** the Perhitungan Kas card shows total safe drops from all SAFE_DROP_OUT events with direction OUT

#### Scenario: No safe drops
- **WHEN** a viewer with balance visibility accesses a session with no safe drop events
- **THEN** safe drops displays as Rp 0.00

### Requirement: Input non-cash transaction total
The session summary page SHALL provide an editable input field for the user to enter the total amount of non-cash transactions not captured in the cash event timeline.

These display and input requirements SHALL apply only to viewers with `pos.sessions.viewExpectedCash`; other viewers SHALL NOT receive the revealing reconciliation card or its protected data.

#### Scenario: Non-cash input available
- **WHEN** a user with balance visibility views a session summary
- **THEN** the Perhitungan Kas card contains an input field labeled "Penjualan Non-Kas" with placeholder "0.00"

#### Scenario: Non-cash amount is numeric
- **WHEN** a user with balance visibility enters a non-cash amount
- **THEN** the input accepts numeric values >= 0 with 2 decimal places

### Requirement: Display cash reconciliation formula
The session summary page SHALL calculate and display the cash reconciliation result using the formula: `opening_float + cash_sales + non_cash - safe_drops`.

These display and input requirements SHALL apply only to viewers with `pos.sessions.viewExpectedCash`; other viewers SHALL NOT receive the revealing reconciliation card or its protected data.

#### Scenario: Reconciliation calculates correctly
- **WHEN** a user with balance visibility enters values for opening float, cash sales, non-cash, and safe drops are displayed
- **THEN** the reconciliation card shows the calculated expected cash total
- **AND** the formula matches: opening_float + cash_sales + non_cash - safe_drops = expected_cash

#### Scenario: Reconciliation with no safe drops
- **WHEN** a viewer with balance visibility accesses a session with no safe drops (pickup = 0)
- **THEN** reconciliation calculates as: opening_float + cash_sales + non_cash = expected_cash

#### Scenario: Reconciliation with zero values
- **WHEN** a viewer with balance visibility accesses a session where all cash event components are zero
- **THEN** reconciliation shows Rp 0.00

### Requirement: Display expected cash vs actual comparison
The session summary page SHALL display both the expected cash total (calculated from reconciliation) and the actual total sales amount for comparison.

These display and input requirements SHALL apply only to viewers with `pos.sessions.viewExpectedCash`; other viewers SHALL NOT receive the revealing reconciliation card or its protected data.

#### Scenario: Expected cash matches sales total
- **WHEN** a user with balance visibility views a balanced session (expected_cash equals sales_total)
- **THEN** both values display in the reconciliation card with matching amounts

#### Scenario: Expected cash differs from sales total
- **WHEN** a viewer with balance visibility accesses a session whose expected cash does not match actual sales total
- **THEN** both values display so user can identify variance

### Requirement: Reconciliation card positioning
The Perhitungan Kas (cash reconciliation) card SHALL be positioned on the session summary page between the session overview and the timeline/transactions sections.

These display and input requirements SHALL apply only to viewers with `pos.sessions.viewExpectedCash`; other viewers SHALL NOT receive the revealing reconciliation card or its protected data.

#### Scenario: Card layout in summary
- **WHEN** a user with balance visibility views the session summary page
- **THEN** the Perhitungan Kas card is visible in a prominent location with proper spacing
- **AND** the card uses Bootstrap styling consistent with other cards on the page

### Requirement: Currency formatting
All currency values in the reconciliation card SHALL be formatted as Indonesian Rupiah (Rp) with thousands separator and 2 decimal places.

#### Scenario: Currency display
- **WHEN** reconciliation card renders currency values
- **THEN** amounts display as "Rp X.XXX.XXX,XX" format (e.g., "Rp 7.000.000,00")

### Requirement: Checkout cash events SHALL represent physical drawer movement
For every posted checkout containing a cash payment, the system SHALL record the actual cash amount tendered by the customer as a cash-in event and SHALL record change returned to the customer exactly once as a separate cash-out event. The net checkout contribution to expected drawer cash MUST equal cash tendered minus change returned.

#### Scenario: Cash-only checkout with change
- **WHEN** a customer tenders Rp800,000 cash for a Rp780,000 checkout and receives Rp20,000 change
- **THEN** the session ledger SHALL contain a Rp800,000 cash-in event
- **AND** the session ledger SHALL contain a Rp20,000 change-out event
- **AND** the checkout SHALL increase expected drawer cash by Rp780,000

#### Scenario: Cash-only checkout without change
- **WHEN** a customer tenders exactly Rp780,000 cash for a Rp780,000 checkout
- **THEN** the session ledger SHALL contain a Rp780,000 cash-in event
- **AND** the session ledger SHALL NOT contain a change-out event for that checkout
- **AND** the checkout SHALL increase expected drawer cash by Rp780,000

#### Scenario: Mixed-payment checkout with cash change
- **WHEN** a checkout is paid using cash and one or more non-cash methods and the cash tender creates customer change
- **THEN** the session ledger SHALL record only the actual cash component as cash inflow
- **AND** the session ledger SHALL record the full customer change exactly once as cash outflow
- **AND** non-cash payment amounts SHALL NOT increase expected drawer cash

#### Scenario: Non-cash-only checkout
- **WHEN** a checkout is paid entirely through non-cash methods
- **THEN** the checkout SHALL create neither a cash-sale-in event nor a change-out event
- **AND** the checkout SHALL NOT change expected drawer cash

### Requirement: Expected drawer cash SHALL be derived consistently from the cash-event ledger
The system SHALL calculate expected drawer cash by adding all cash-in events and subtracting all cash-out events, with neutral events having no monetary effect. The cached session expected-cash value and recalculated ledger value MUST use the same event amounts and directions.

#### Scenario: Opening float and checkout with change
- **WHEN** a session opens with Rp5,000,000 and later posts a Rp780,000 sale paid with Rp800,000 cash and Rp20,000 change
- **THEN** the expected drawer cash SHALL be Rp5,780,000
- **AND** recalculating from the ledger SHALL produce the same Rp5,780,000 value as the session cache

#### Scenario: Safe drop after cash checkout
- **WHEN** the session records cash tender and change for a checkout and subsequently records an approved safe drop
- **THEN** expected drawer cash SHALL equal opening float plus cash tender minus change minus the safe drop

#### Scenario: Replayed checkout finalization
- **WHEN** a posted checkout response is replayed using its existing idempotency key
- **THEN** no additional cash-in or change-out event SHALL be created
- **AND** expected drawer cash SHALL remain unchanged by the replay

#### Scenario: Approved outflow creates a negative balance
- **WHEN** cash-in events total Rp950000 and an approved Rp1000000 pickup is recorded as cash-out
- **THEN** ledger recalculation and the session cache SHALL both equal -Rp50000 without a zero floor

### Requirement: Closed-session cash history SHALL remain immutable
Deploying the corrected cash-event behavior MUST NOT silently rewrite cash events or expected-cash audit values for sessions that were already closed or finalized. Historical discrepancies MAY be surfaced through a read-only diagnostic.

#### Scenario: Existing closed session contains legacy change accounting
- **WHEN** the corrected behavior is deployed and a closed or finalized session contains legacy cash events
- **THEN** the system SHALL preserve those event rows and their recorded audit history
- **AND** deployment SHALL NOT automatically replace or rebalance the session's stored events

#### Scenario: Diagnostic identifies legacy double deduction
- **WHEN** an authorized operator runs the optional historical diagnostic
- **THEN** it SHALL report affected sessions and the calculated discrepancy without mutating session or cash-event data

### Requirement: Kas Bon collection cash belongs to the receiving session
Cash received through POS Kas Bon collection SHALL be recorded as collection cash inflow in the receiving session, with change recorded exactly once as outflow. Net drawer movement SHALL equal cash tender minus change. Non-cash SHALL not increase expected drawer cash. The originating checkout and session SHALL remain unchanged.

#### Scenario: Cash collection with change
- **WHEN** the current session collects Rp50,000 of an older Kas Bon using Rp100,000 cash tender and Rp50,000 change
- **THEN** the receiving ledger records Rp100,000 collection inflow and Rp50,000 change outflow
- **AND** expected drawer cash increases by Rp50,000
- **AND** the original session remains unchanged

#### Scenario: Transfer-only collection
- **WHEN** a collection is paid entirely by transfer
- **THEN** it is associated with the receiving session without any cash inflow or change outflow

### Requirement: Session reporting distinguishes collections from sales
Session summaries and reconciliation SHALL separately display Kas Bon cash and non-cash collections. Cash thresholds, closing expected cash, and variance SHALL include net collection cash through the cash-event ledger. Expected cash SHALL NOT be a pickup limit. Revealing collection and reconciliation components SHALL be disclosed only to viewers with `pos.sessions.viewExpectedCash`. Collection SHALL not inflate new-sales totals or count multiple times because payment is split across generated Sales.

#### Scenario: Mixed collection and pickup
- **WHEN** opening float is Rp200,000 and a Rp100,000 collection comprises Rp60,000 cash and Rp40,000 transfer
- **THEN** expected cash is Rp260,000 before other movements, without imposing a pickup maximum
- **AND** the session reports to authorized balance viewers Rp60,000 cash collections and Rp40,000 non-cash collections separately from new sales

#### Scenario: Split-owner collection
- **WHEN** one collection creates payments across multiple generated Sales
- **THEN** session reporting counts the collection and its physical cash movement once

### Requirement: Sale payment invalidation preserves recorded collection cash
Invalidating a Sale payment SHALL NOT delete or reverse the receiving session's historical collection cash movement or receipt. Debt projection SHALL follow canonical active settlement independently. Physical cash corrections SHALL remain the responsibility of a separate workflow outside POS collection.

#### Scenario: Invalidation during the receiving session
- **WHEN** Sales invalidates a collected payment while the receiving session is still open and no money has been returned
- **THEN** live debt reflects invalidation and expected drawer cash retains the money physically received

#### Scenario: Invalidation after session closure
- **WHEN** Sales invalidates a collected payment after the receiving session is closed or finalized
- **THEN** the closed session's collection cash events and finalized history remain unchanged

### Requirement: Return payouts are distinct physical cash outflows
Each confirmed POS return payout SHALL reduce expected cash in the paying session exactly once and appear as a distinct return outflow. Return payouts SHALL NOT increase safe-drop totals or change totals, rewrite the original session, or reduce recorded gross checkout sales a second time.

#### Scenario: Refund with opening float and sales
- **WHEN** a session has Rp500000 opening float, Rp1000000 net cash sales and a confirmed Rp200000 return payout
- **THEN** expected drawer cash is Rp1300000 and the refund is separately identifiable in its cash-event history
- **AND** the payout does not change gross checkout sales, checkout change or safe-drop totals

### Requirement: Reconciliation surfaces include return payouts consistently
Authorized session summary, reconciliation and closing surfaces SHALL include a separate return-payout total and subtract it in cash reconciliation. Threshold, cached expected cash, closing count and variance SHALL use the same signed ledger balance. Revealing reconciliation components SHALL remain restricted by pos.sessions.viewExpectedCash.

#### Scenario: Close after refund payout
- **WHEN** a session with expected cash Rp1300000 after a refund closes with counted cash Rp1300000
- **THEN** closing variance is zero and summary, reconciliation and cached expected cash agree

#### Scenario: Unauthorized balance viewer
- **WHEN** a user without pos.sessions.viewExpectedCash accesses payout and session screens
- **THEN** expected cash and protected reconciliation components remain undisclosed
- **AND** permitted refund amount and handover actions remain available without requiring balance visibility

#### Scenario: Signed balance is preserved
- **WHEN** a permitted payout changes the ledger balance from Rp100000 to -Rp100000
- **THEN** summary, closing and variance use -Rp100000 without a zero floor
