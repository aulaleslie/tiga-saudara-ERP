# Proposal

## Why

An approved repurchase can reactivate a serial while retaining its previous sale's dispatch link, leaving received stock unavailable for resale. The restored production snapshot demonstrates this for `X9LU895494`; historical return attribution can also cross a later acquisition unless explicitly bounded.

## What Changes

- Reactivate eligible serials atomically during purchase receiving, consignment receiving, and purchase-return replacement receiving, clearing obsolete operational dispatch links and preserving historical evidence.
- Permit cross-business repurchase under existing receiving authorization and ownership rules without reversing the earlier sale or payment.
- Reject reacquisition while unresolved return claims, reservations, or custody remain; identify the blocking document.
- Bound Sales Return/POS Return attribution to the current acquisition, including registered and replacement serial chains, with mutation-time revalidation.
- Add a separate audited repair command: dry-run by default, explicit apply, locked evidence revalidation, ambiguous-record skips, and idempotent repeat execution. Repair changes no stock or financial balances.
- Use focused regression verification of the affected workflows, not a default full-suite run.

## Capabilities

### New Capabilities

- `serial-dispatch-link-repair`: Evidence-based maintenance correction of obsolete current dispatch links, with dry-run, audit, and repeat-run safety.

### Modified Capabilities

- `serial-availability-and-condition`: Eligible reacquisition must establish undispatched operational state without weakening shared availability scopes.
- `return-serial-registration`: Historical registered/replacement attribution must respect later acquisition boundaries without breaking valid returns within one acquisition.

## Impact

Targets `PurchaseController`, `ReceivingSerialNumberValidationService`, `ConsignmentReceivingService`, `PurchasesReturnSettlementController`, shared return attribution/claim/custody services, POS replacement-chain resolution, a maintenance command, and focused tests. Existing purchase associations, dispatch snapshots, serial history, financial records, permissions, and inventory accounting remain authoritative. No production repair executes during deployment or proposal creation.
