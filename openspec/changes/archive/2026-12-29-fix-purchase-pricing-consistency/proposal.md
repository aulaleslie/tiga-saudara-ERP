# Proposal

## Why

Purchase edits can save a new actual unit price and total while retaining an old displayed price and pricing authority. Cart recalculation, delayed edits, and the alternate creation page can also discard the user's intended price or total, making saved purchases disagree with the values entered.

## What Changes

- Make unit-price and row-total edits reciprocal, with the last valid committed edit determining pricing authority.
- Normalize entered/base-unit prices, discounts, tax allocation, totals, and pricing markers together; retain the existing two-decimal entered-price and six-decimal canonical-price contracts.
- Preserve exact committed row totals through save, unchanged reload, detail, and print, including non-divisible totals.
- Coordinate pending cart edits with Save; validate inputs consistently and prevent stale events from targeting another same-product line.
- Synchronize cached canonical prices after reverse calculation and keep row identity valid through quantity, unit, discount, and tax changes.
- Apply the same contract to Livewire and the reachable Alpine creation route, including fractional quantities and server-validated pricing intent.
- Persist complete monetary snapshots for authorized received-purchase edits without changing receipt, inventory, product-cost, payment, or lifecycle protections.

Historical repair, bulk normalization, backfills, and automatic rewriting on read are explicitly excluded. Existing purchases, including the records used to investigate this issue, are not repair targets. No new permission or Sales/POS behavior is introduced.

## Capabilities

### New Capabilities

None.

### Modified Capabilities

- `purchase-manual-line-total-authority`: Reciprocal unit-price/total authority, validated consistent saves, pending-edit coordination, stable line targeting, and equivalent entry-point behavior.
- `privileged-post-fulfillment-monetary-edits`: Complete Purchase monetary snapshots and trusted tax-mode propagation during in-place monetary editing.

## Impact

- Purchase Livewire cart/create/edit components and views; alternate Alpine cart, calculator helper, and controller submission adapter.
- PurchaseNormalizer, PurchaseUomConversionService, PurchaseMonetaryEditService, and PurchaseDetail monetary allowlist; detail/print hydration contracts.
- Existing feature/Livewire/JavaScript tests plus targeted browser verification for event ordering.
- Reuse Laravel 10, Livewire 3, existing decimal arithmetic and schema. No dependency, migration, historical repair command, or deployment-time data modification is planned.
