# Tasks

## 1. Capture the selected conversion

- [x] 1.1 Add a focused multi-conversion cart regression in `POSPhase2ConversionPricingTest` (or a dedicated neighboring test), creating both pack sizes in either order; demonstrate the current failure for pack 50 and assert corrected totals, quantities, and labels for both selections after the fix.
- [x] 1.2 Pass explicit conversion identity into `buildPricingBasis` from add and missing-basis recovery; capture effective conversion identity and acting-business price. Verify pack 50 totals Rp50,000 and pack 100 totals Rp100,000 through the cart endpoint, plus cross-business pricing and missing-selected-price fallback cases.
- [x] 1.3 Extend the focused fixture to cover selected basis recovery, 51-piece quantity updates at Rp55,000, and frozen prices after a master-price change; assert no product/conversion/price/tax lookup queries during cached repricing and preserve disabled/foreign-product/invalid-factor rejection coverage.

## 2. Preserve pack identity through merging

- [x] 2.1 Update PACKED merge identity and every generator caller/rebuilder to use the effective conversion while preserving other key dimensions and safe legacy-basis behavior. Verify different packs remain two rows totaling Rp150,000 in either add order, and repeated pack-50 adds produce one 100-piece row totaling Rp100,000.
- [x] 2.2 Add focused coverage for customer tier changes and return to non-tier pricing, override reset, and legacy bases lacking conversion identity; verify rows retain the right cached basis and distinct pack identities without additional pricing lookups. Keep existing base/search merging when the effective candidate matches and test that case.

## 3. Focused integration verification

- [x] 3.1 Run `php artisan test --filter='POSPhase2ConversionPricingTest|PosCartUnitConversionTest|PosTierBypassConversionPricingTest|PackedLinePricingServiceTest'` plus the new regression class if separate; verify SQLite isolation through the repository test bootstrap and record results. Run only directly affected merge-key or packed-override tests additionally if they are outside this filter; broaden verification only for an unresolved failure or new affected behavior.
- [x] 3.2 Review the diff for accidental changes to bundle pricing, tier bypass, tax/rounding, or operational data; run `openspec validate fix-pos-selected-conversion-pricing --strict` and document that affected existing unposted rows require removal/re-addition to capture corrected prices.
