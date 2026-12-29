# Design

## Context

See proposal.md for motivation. The primary create/edit screens use a child Livewire ProductCart and parent CreateForm/EditForm, with prices held in the session cart. `/purchases/create-alpine` is also reachable and posts a client-built cart to PurchaseController. Both adapters ultimately use PurchaseNormalizer.

Observed defects:

- AbstractMonetaryEditService::detailMonetaryPayload omits entered price, entered discount, and pricing source. PurchaseDetail::MONETARY_FIELDS has the same omission for consignment guards.
- PurchaseMonetaryEditService::normalize omits is_tax_included. The normalizer defaults it to false.
- ProductCart::updateLineTotal leaves canonical_unit_price stale. updateUnit prefers that cached value. Several handlers fall back from stale hash row IDs to the first matching product ID.
- Price inputs commit on blur while Save runs in another component. Unit-price input is cast directly to float without invoking its declared validation rules.
- The normalizer can preserve supplied totals independently of price. Historical UOM precision preservation can retain mismatched entered/base prices.
- Alpine reverse calculation clamps quantity to at least one. Its submission omits manual-total intent and amount; the controller discards derived totals and forces automatic pricing, despite the visible total-edit control.
- Existing monetary tests use simplified carts without the snapshots and authority fields they need to assert. The observed database mismatch does not prove the original action that caused either investigated purchase.

Design is warranted because these defects cross browser interaction, cart identity, normalization, and protected persistence.

## Goals / Non-Goals

**Goals:** Normalize a complete monetary result from one validated pricing intent, serialize pending edits before saving, and persist the same commercial result across all Purchase adapters. Preserve existing conversion, tax, permission, payment-floor, and execution-fact contracts.

**Non-Goals:** No historical repair, scanner/repair command, backfill, migration, new permission, inventory replay, costing adjustment, correction-workflow redesign, Sales/POS pricing change, or broad purchase-form rewrite. An existing row changes only through an ordinary authorized explicit edit; viewing and unchanged saves do not repair it.

## Decisions

### 1. Use explicit pricing intent and a single normalized monetary result

Represent each explicit event as automatic calculation, manual unit price, or manual final row total. Carry the authoritative amount separately from derived subtotal and base-price hints. Add a purchase-specific calculation boundary, shared by the normalizer and Livewire calculation paths, using existing decimal arithmetic. Alpine previews implement the same formulas; server normalization remains authoritative.

For entered quantity q, entered price P, per-entered-unit monetary discount D, tax rate r:

- Inclusive or non-taxed forward total: round2((P - D) * q), with existing discount caps.
- Exclusive forward total: round2((P - D) * q * (1 + r)).
- Reverse net effective price: T/q in inclusive mode, otherwise T/(1+r)/q.
- Reverse fixed discount: add the fixed entered-unit amount. Reverse percentage: divide by (1-d), handling 100 percent as the existing zero-total special case.
- Manual total T is rounded to currency precision once; DPP and tax are allocated from T and must sum to T.
- Derive canonical price/discount using the server-resolved or trusted persisted conversion factor, never arbitrary client factor hints. Header total is the sum of authoritative subtotals minus document discount plus shipping. Active payments remain authoritative for outstanding balances.

For newly created or explicitly repriced rows, recompute dependent fields and ignore contradictory derived client totals in unit-price mode. In total mode accept an authorized, validated final amount as input, not a claim that the client calculated tax or canonical prices correctly. Do not trust a client recalculation flag as authorization.

Alternative rejected: merely synchronizing two displayed fields leaves save normalization and the alternate endpoint inconsistent.

### 2. Preserve the existing precision contract and distinguish a no-op from repricing

The durable purchase-manual-line-total-authority spec explicitly requires a two-decimal stored/displayed entered price, canonical price derived from that entered price, and preservation of a non-divisible committed total. Keep it; no six-decimal entered-price migration or new rational-price storage is proposed. Canonical price columns remain six decimals.

Example: T=100000, q=3 stores entered price 33333.33 but retains T=100000. An unchanged save, reload, or same-value quantity confirmation must not recalculate T as 99999.99. A genuine later quantity, discount, tax, or unit change recalculates using the established stored-price semantics; changing quantity does not hold the old total fixed. The total is allowed to change on those genuine pricing interactions. No hidden precision promise is introduced that cannot survive reload.

Track explicit changed inputs separately from hydration. Use persisted detail identity and locked snapshots to recognize unchanged historical rows; retain their full existing monetary representation, including pre-existing inconsistencies, on an unrelated save. Preserve legitimate high-precision historical canonical values. Explicit price/total edits replace the old monetary snapshot and bypass stale-price preservation. Never infer a universal repair rule from existing conflicting fields.

Alternative rejected: blindly recompute all stored prices or reject every row whose rounded entered price cannot reconstruct its total; both violate existing contracts and the no-repair scope.

### 3. Use stable cart-line identity and ordered mutations

Assign each cart line an immutable identifier independent of the shopping-cart package's options-derived row hash. Preserve persisted detail identity separately for monetary-only mapping. Add a mutation revision to reject superseded events and resolve each edit only to its intended stable line. Regenerated hash IDs may be used internally, but product-ID fallback must not target a sibling line. Reject unknown/stale identity rather than guessing.

Centralize cart result application so price, entered price, canonical cache, entered/canonical discounts, subtotal, DPP, tax, and authority update together. Route all price-affecting handlers through it, including tax-inclusion toggles. Re-key component state after cart updates. Update canonical cache after total back-solving so unit switching cannot restore the old price.

Alternative rejected: fixing only updateLineTotal's cache leaves delayed same-product events and other option mutations unsafe.

### 4. Make Save explicitly await cart commit

Replace reliance on blur ordering with an explicit child commit operation invoked and awaited by the parent Save orchestration. It commits pending controls in user-edit order, validates them, and returns the current cart revision. Only then call parent submission with the expected revision. The server verifies that revision before reading/normalizing the cart; a mismatch blocks saving and asks for retry instead of saving stale values. Both create and edit, including monetary-only edit, use this contract. A newer edit invalidates the earlier save snapshot.

Keyboard confirmation uses the same commit operation. Expose validation errors and retain invalid pending input; a rejected edit cannot silently revert to old values and allow an immediate save. Validate finite nonnegative numbers, supported locale syntax, bounds, and quantity precision consistently. Preserve existing idempotency and transaction guards.

Alternative rejected: a parent wire:loading attribute alone does not establish child-commit completion or cart revision correctness. Browser reproduction must verify the actual request ordering; the historical immediate-save cause remains a hypothesis.

### 5. Adapt the alternate creation endpoint explicitly

Include a validated pricing mode and authoritative price/total amount in Alpine's submit payload. Preserve total-edit authority in previews and payloads; use the actual supported fractional quantity rather than Math.max(1, qty). Server-side controller adaptation whitelists intent and inputs and delegates derived values to the purchase calculation boundary. Existing requests without explicit intent retain their automatic-recalculation compatibility behavior. Forged tax allocations, conversion factors, canonical costs, and subtotal hints remain untrusted.

Alternative rejected: accepting arbitrary supplied subtotal as a manual override would remove protections currently enforced by PurchaseController.

### 6. Extend Purchase monetary persistence without widening Sales behavior

Override the monetary payload in PurchaseMonetaryEditService to include entered_unit_price, entered_product_discount_amount, and pricing_source in addition to existing monetary fields. Extend PurchaseDetail's monetary allowlist for exactly those commercial fields. Derive tax inclusion from the locked document/business and pass it into normalization. Do not change the shared Sales payload contract as a side effect.

Persist changed rows in place and leave unchanged monetary rows untouched. Existing one-to-one row mapping, quantity/UOM immutability, document access, active-payment floor, and transaction rollback remain enforced. No stock, product price, historical cost, or receiving service is invoked. Detail/print continue using saved values; update hydration only where necessary to retain normalized authority and avoid treating load as an edit.

## Risks / Trade-offs

- [Existing inconsistent records remain visible] -> Intentional no-repair scope; do not silently alter them on read, deployment, or unrelated saves.
- [Rounded entered price differs from exact manual total] -> This is an existing supported representation; assert total authority, not an invalid universal price-times-quantity equality.
- [Client event ordering differs from component tests] -> Exercise immediate click, Enter/Tab, slow requests, alternating edits, and duplicate product/unit rows in browser verification.
- [New intent fields could trust fabricated derived values] -> Validate permitted intent and inputs; recompute all derived money and resolve unit/tax context on the server.
- [Shared services could affect Sales] -> Keep persistence extension purchase-specific and run shared monetary-guard regressions.
- [All quantity/tax/unit handlers mutate options-derived row hashes] -> Stable line identity and one result-application path replace product-only recovery; cover every handler.

## Migration Plan

Deploy the backend and frontend changes together after focused PHP, JavaScript, and browser checks. No data migration or repair step runs. In-flight carts lacking the new revision/identity contract must be rejected for refresh or initialized without repricing; they must never silently save an earlier value. Existing persisted purchases remain as stored until an authorized user explicitly edits them.

Rollback code and built assets together if verification fails. Rollback does not rewrite purchases created or explicitly edited after deployment. Record test commands and browser results in implementation completion notes; do not claim historical records were corrected.
