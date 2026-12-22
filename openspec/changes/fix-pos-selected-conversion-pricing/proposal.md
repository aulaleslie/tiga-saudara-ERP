# Proposal

## Why

POS charges Rp250,000 for RJ45 TEMBUS's selected 50-piece pack even though its business conversion price is Rp50,000. Pricing captures the first enabled conversion (the 100-piece pack), so the selected 50 pieces are incorrectly charged as loose units.

## What Changes

- Use the explicitly selected, validated conversion when capturing a non-bundle line's packing basis, including recovery when a basis is absent.
- Keep the selected pack factor, business price, and unit labels together through cached repricing.
- Merge packed rows only when their effective conversion basis matches; different pack selections remain separate.
- Add focused regression coverage with both 50-piece and 100-piece packs, reversed creation order, quantity updates, business scoping, and existing tier and override behavior.
- Preserve the current unselected product-search fallback; general optimization across multiple pack sizes is outside this fix.

## Capabilities

### New Capabilities

None.

### Modified Capabilities

- `pos-conversion-packing-pricing`: Explicit conversion selection determines the captured packing candidate rather than an unrelated enabled conversion.

## Impact

Implementation targets `Modules/Pos/Services/PosCartService.php`, `Modules/Pos/Support/PosMergeKeyGenerator.php`, their callers, and focused tests under `Modules/Pos/Tests/`. Existing request `conversion_id` remains sufficient; cached basis and merge identity need conversion identity. No database migration, product price edit, or historical transaction rewrite is needed. Verification uses isolated SQLite tests, never the local operational database. Existing packed tier bypass and manual override precedence remain in force.
