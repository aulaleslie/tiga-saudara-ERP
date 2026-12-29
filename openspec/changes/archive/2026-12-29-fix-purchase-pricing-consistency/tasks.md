# Tasks

## 1. Authoritative Purchase monetary calculation

- [x] 1.1 Add a purchase-specific decimal-safe calculation boundary for explicit unit-price and final-total intent, including entered/canonical discount semantics and tax allocation; verify focused tests cover quantity three with price 2185000 and total 6555000 in both directions, inclusive/exclusive tax, fixed/percentage discounts, zero, and 100-percent discount.
- [x] 1.2 Integrate the result into PurchaseNormalizer so newly created or explicitly repriced rows derive all dependent monetary fields from validated intent and trusted conversion/tax context; verify contradictory unit-price/subtotal inputs cannot persist inconsistent money and forged factor/tax hints cannot steer the result.
- [x] 1.3 Preserve two-decimal entered prices, six-decimal canonical prices, and exact manual totals independently; verify total 100000 divided by quantity three saves/reopens as entered price 33333.33 with subtotal 100000, including same-value quantity confirmation and large/fractional quantities within existing bounds.
- [x] 1.4 Distinguish explicit monetary edits from hydration and unrelated saves using persisted detail baselines; verify unchanged historical mismatches and valid high-precision snapshots are not rewritten, explicit repricing replaces only the edited line's money, and no deployment/read path introduces repair or backfill behavior.
- [x] 1.5 Document pricing-intent and no-op/precision semantics alongside the calculation boundary; verify documentation matches tests and the existing manual-total and conversion specifications without changing Sales/POS rounding.

## 2. Cart identity and reciprocal editing

- [x] 2.1 Introduce immutable cart-line identity and mutation revision handling while retaining persisted detail IDs; remove product-only recovery from stale monetary events and verify a delayed edit cannot mutate a sibling BOX/PCS line for the same product.
- [x] 2.2 Centralize application of normalized row money and route unit-price/row-total handlers through it, including canonical cache synchronization; verify row-total override followed by unit switch and switch back retains the corrected canonical price and pricing authority.
- [x] 2.3 Apply consistent finite, nonnegative, bounded numeric validation and supported locale parsing to both inputs, keeping invalid pending input visible; verify blank, malformed, negative, non-finite, overflow, and zero cases do not partially mutate cart values.
- [x] 2.4 Update quantity, discount, tax, tax-inclusion, and unit-change handlers to preserve line identity, re-key state, and apply the latest validated price; verify same-value events preserve exact committed totals, actual quantity changes retain established unit-price semantics, and repeated converted-unit/tax recalculations are stable.
- [x] 2.5 Extend existing ProductCart line-total, discount/tax, UOM conversion, and row-total regression suites with full monetary-state assertions; verify entered/canonical prices, discount snapshots, subtotal, tax, and authority together rather than subtotal alone.

## 3. Commit pending edits before saving

- [x] 3.1 Add an awaited child-cart commit operation and parent create/edit Save orchestration, including monetary-only mode, returning and checking the expected cart revision; verify parent save runs only after pending edits validate and a stale revision blocks persistence.
- [x] 3.2 Make Enter, Tab, blur, and immediate Save use the same ordered commit path with visible pending/invalid state; verify integration tests cover alternating price-total-price edits, invalid pending input, duplicate submission protection, and interrupted/failed commit without saving stale money.
- [x] 3.3 Document the revision/commit contract near the form orchestration and add focused JavaScript or component tests for promise ordering and superseded responses; verify a delayed response cannot restore an earlier value or re-enable an invalid save.

## 4. Complete received-Purchase monetary persistence

- [x] 4.1 Extend PurchaseMonetaryEditService's purchase-specific detail payload with entered price, entered discount, and pricing source and extend PurchaseDetail's monetary allowlist accordingly; verify real UI-shaped cart fixtures save/reopen consistent money for ordinary, converted-unit, consignment, partial-received, and global monetary-edit paths.
- [x] 4.2 Pass trusted locked-document tax inclusion into normalization; verify inclusive price 111 with 11-percent tax stays total 111, exclusive price 100 becomes total 111, and non-PKP or forged client context cannot introduce tax.
- [x] 4.3 Preserve unchanged detail money and existing transaction/authorization/payment safeguards; verify row and receipt IDs, quantities, UOM, provenance, product prices, stock, and cost snapshots remain unchanged, insufficient permissions are denied, and a total below active payments rolls back every monetary field.
- [x] 4.4 Extend Purchase monetary-edit fixtures/assertions to include entered snapshots and pricing markers and verify detail/print/edit hydration reflects each explicit correction; run the existing shared monetary authorization and Sales monetary-edit guard suites to confirm purchase-specific persistence does not alter Sales behavior.

## 5. Alternate creation and downstream consistency

- [x] 5.1 Update the reachable Alpine creation page and calculator helper to retain validated explicit price/total intent and exact committed total, use supported fractional quantities, and submit those inputs; verify JavaScript tests cover quantity 0.500 with total 100000 yielding price 200000 and non-divisible total preservation.
- [x] 5.2 Update PurchaseController's client-cart adapter to whitelist/validate explicit intent and derive dependent money server-side while preserving automatic behavior for legacy payloads without intent; verify endpoint feature tests cover both intent modes, tax/discount combinations, invalid amounts, and forged derived totals/conversion fields.
- [x] 5.3 Verify create, full edit, approved edit, duplication, received edit, global edit, detail, and print consume the same normalized values; add focused regression coverage to PurchasePersistenceAndEditTest and existing print/hydration suites, including no repair of source documents during duplication or read.
- [x] 5.4 Document supported entry-point parity, refreshing incompatible in-flight carts, and the explicit absence of historical repair; verify deployment notes contain no data migration, bulk correction, or cost-replay step.

## 6. Integrated acceptance and verification

- [x] 6.1 Run the relevant focused PHP suites via the project's isolated SQLite workflow or focused php artisan test filters, plus JavaScript calculator tests and the frontend build; record commands/results and investigate failures before broadening verification.
- [x] 6.2 Verify the full browser flow with isolated test fixtures: price 2185000 and total 6555000 for quantity three, both directions, immediate Save, Enter/Tab, slow commit responses, alternating edits, sibling UOM rows, invalid input, and reopen/detail/print; record actual browser results and distinguish any unavailable browser check from completed verification.
- [x] 6.3 Review the final diff and integration results against both delta specs, confirming no historical repair/backfill/migration, no widened permissions, and no Sales/POS pricing change; verify all modified files serve the agreed forward-looking fix and document any remaining limitations.
