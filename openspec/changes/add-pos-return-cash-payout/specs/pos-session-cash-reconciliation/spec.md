# POS Session Cash Reconciliation Delta

## ADDED Requirements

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
