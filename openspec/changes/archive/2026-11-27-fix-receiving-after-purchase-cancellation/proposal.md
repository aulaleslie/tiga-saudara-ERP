# Proposal

## Why

Local MySQL reproduction confirmed that receiving succeeds and cancels correctly, but receiving again fails when reusing the supplier delivery number or the cancelled serials. This prevents the recovery already intended by purchase receival cancellation, including products ordered as 1 roll = 100 meters.

## What Changes

- Exclude only `CANCELLED` purchase receipts from the existing per-purchase supplier delivery-number duplicate check and replace the database unique index `received_notes_po_external_unique` with a non-cancelled-only unique constraint; retain cancelled receipts' original numbers as history.
- Accept `RECEIVING_CANCELLED` serials through shared receiving validation and both purchase approval checks, using the existing serial reactivation and history behavior.
- Permit reuse on the same or another purchase and through consignment receiving, subject to existing eligibility rules.
- Apply immediately to existing affected records after running the additive index migration, without backfills or manual status repair.
- Use focused regression verification and repeat the local MySQL controller reproduction with rollback.

## Capabilities

### New Capabilities

None.

### Modified Capabilities

- `purchase-receival-cancellation`: Explicitly release cancelled receipt identifiers for new receiving while retaining terminal receipt history and exact conversion quantities.
- `consignment-custody-receiving`: Explicitly permit safe reuse of purchase-cancelled serials through the shared receiving policy.

## Impact

- `Modules/Purchase/Database/Migrations/`: replace `received_notes_po_external_unique` with a non-cancelled-only unique constraint (generated column unique index in MySQL, partial unique index in SQLite).
- `Modules/Purchase/Http/Controllers/PurchaseController.php`: delivery-number duplicate filtering and the two serial approval allowlists.
- `Modules/Product/Services/ReceivingSerialNumberValidationService.php`: shared serial eligibility and accurate reuse feedback, affecting AJAX validation, purchase submission, and consignment submission/approval.
- Focused tests near purchase serial policy, receiving conversion, cancellation execution, receiving approval, and consignment custody receiving.
- No API payload, permission, conversion arithmetic, or cancellation reversal changes. Existing `RETURNED`/`SOLD` behavior remains intact.
