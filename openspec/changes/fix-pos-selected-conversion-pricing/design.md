# Design

## Context

See proposal.md for the reproduced failure. `PosCartService::addLineWithinLock` validates the supplied conversion and multiplies quantity by its factor, but `buildPricingBasis` then independently picks the first enabled conversion. `PackedLinePricingService` correctly prices the resulting, incorrect basis. `repriceLineForCartCustomer` also calls the builder when a basis is absent.

`PosMergeKeyGenerator` explicitly assumes one conversion per product and excludes conversion identity for PACKED rows. Existing add/merge code can price a merged row with the incoming basis while retaining its older cached basis. Changing basis selection without addressing identity would leave inconsistent rows.

## Goals / Non-Goals

**Goals:** Carry effective conversion identity from selection through basis capture, merging, quantity updates, and customer repricing using existing cart infrastructure.

**Non-Goals:** Multi-pack price optimization, changing ordinary product-search candidate selection, changing tier discounts, bundle pricing, tax or rounding policy, repairing historical sales, or rewriting existing cached prices.

## Decisions

1. Extend basis construction with an optional selected conversion identity. Pass the validated selection from add and the stored row selection during missing-basis recovery. An explicit selection restricts the candidate lookup to that product/conversion; it must not fall through to a sibling pack. Resolve price and enabled state in the acting business. Retain existing missing-price base fallback and existing rejection of disabled, foreign-product, or invalid-factor selections. With no explicit selection, retain current candidate selection. Merely sorting candidates cannot fix arbitrary explicit selections.

2. Store the effective conversion ID in new pricing bases. Include effective basis identity in PACKED merge keys at every construction/reconstruction call site. Base-search rows may still merge with an explicit pack row when their effective conversion is the same. Different effective conversions remain separate even when blended prices match. Preserve tax, tier, and bundle key dimensions. Do not infer conversion identity from price alone. Legacy bases without an identity must not be merged ambiguously with another basis: use explicit row conversion where available; otherwise keep legacy identity distinct without re-querying or altering frozen pricing. Full legacy session migration is unnecessary.

3. Leave packed arithmetic, tier bypass, override precedence, and minor-unit conversions in their current services. Reuse the captured basis on quantity/customer changes. New identities must survive customer-driven merge-key rebuilding and override reset; adding a second pack must never overwrite a different row's basis.

4. Use focused verification. Add an HTTP/cart regression fixture with base price 5000, pack-50 price 50000, and pack-100 price 100000; vary creation and add order. Assert visible totals, base quantities, breakdown labels, row separation, repeated adds, cross-business prices, missing-price fallback, missing-basis recovery, and cached repricing. Track pricing-table queries only, since unrelated cart/permission queries are allowed. Reuse nearby fixtures and existing tests rather than connecting test writes to the local database.

## Risks / Trade-offs

- Multiple merge-key writers could drop identity -> update and check all generator callers, including customer changes and overrides, and verify both pack rows survive a tier change and return to non-tier pricing.
- Existing sessions retain the previously captured wrong basis -> preserve the frozen-price contract; affected unposted rows should be removed and re-added after deployment. Do not silently rewrite their prices.
- The durable packing spec's general cheapest-tier wording predates current explicit tier bypass -> preserve behavior covered by `PosTierBypassConversionPricingTest`; this delta adds selection semantics without changing tier policy.
- Unselected search can still choose a larger pack -> explicitly defer generalized multi-pack optimization; this change fixes explicit selection.

## Migration Plan

No schema or data migration. Deploy service/key changes together after focused SQLite checks. Re-add affected unposted rows to capture the corrected basis. Rollback reverts code; finalized transaction amounts remain untouched.
