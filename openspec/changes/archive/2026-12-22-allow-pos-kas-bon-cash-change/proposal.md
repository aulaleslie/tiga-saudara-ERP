# Proposal

## Why

Cashiers currently cannot enter cash above a Kas Bon transaction's remaining debt, so POS cannot show the change owed to the customer. Allowing cash tender above the debt makes collection work like normal POS payment while preserving accurate debt and drawer balances.

## What Changes

- Keep the existing cash Jumlah input as cash received; allow excess cash and calculate change immediately.
- Apply at most the live debt to settlement, including mixed payments; reject aggregate non-cash amounts above the debt.
- Show applied payment, cash received, change and remaining debt in the form, success result and collection receipt.
- Persist applied method amounts separately from tender/change and record gross cash inflow plus exactly one change outflow.
- Preserve partial payments, empty initial method selection, descriptions, references, evidence, stale-review checks and idempotency.
- Use focused verification of affected collection, receipt and session cash behavior only.

## Capabilities

### New Capabilities

None.

### Modified Capabilities

- `pos-kas-bon-collection`: Replace mandatory zero-change collection with cash tender/change calculation, bounded applied settlement and explicit mixed-payment rules.

## Impact

Affected areas are `public/js/pos-kas-bon-collection.js`, the Kas Bon modal, `PosKasBonSettlementService`, collection controller validation/response, collection receipt rendering and the collection guide. Reuse existing collection/method tender/change columns and receiving-session cash events; no schema migration or historical rewrite is anticipated. Existing session reconciliation requirements already describe gross tender minus change and remain applicable. Verification targets existing Kas Bon JS and PHP tests; no full-suite run is planned.
