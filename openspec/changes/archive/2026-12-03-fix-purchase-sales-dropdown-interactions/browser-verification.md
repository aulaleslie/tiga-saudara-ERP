# Browser & Verification Notes: `fix-purchase-sales-dropdown-interactions`

## 1. Automated Headless Browser Regression (Attribute-Level Coverage — Synthetic Fixtures + Real Livewire JS & Real Blade Templates)

- **Synthetic coverage scope:** Attribute-level regression coverage (proves Livewire's `morph.updated` restores `x-cloak` onto `.dropdown-menu` without `wire:ignore.self` and does not restore it with `wire:ignore.self`, plus verifies search-result morphing, selection, reopening, outside-click closing, and overlapping parent/child updates). These synthetic checks alone are not evidence of a persistent freeze. The separate authenticated comparison below now supplies that evidence.

- **Test file:** `tests/Browser/purchase-sales-dropdown-interactions.test.mjs`
- **Runnable command:**
  ```sh
  node --test tests/Browser/purchase-sales-dropdown-interactions.test.mjs
  ```
- **Setup:** Uses Node 22 (`node:test`, native `http`, `fetch`, `WebSocket`), `/usr/bin/google-chrome` (headless CDP), `vendor/livewire/livewire/dist/livewire.min.js`, and extracts the exact `<div class="dropdown-menu ...">` container markup from:
  - `resources/views/livewire/modules/people/supplier-search-dropdown.blade.php`
  - `resources/views/livewire/modules/people/customer-search-dropdown.blade.php`
  - `resources/views/livewire/modules/purchase/payment-term-search-dropdown.blade.php`
- **Before fix (original templates):** **FAIL** — `Livewire.hook('morph.updated')` observed 14 `x-cloak` restorations onto `.dropdown-menu` containers (`display: none`) across `supplier-dropdown`, `customer-dropdown`, and `payment-term-dropdown`.
- **After fix (`wire:ignore.self` on menu containers):** **PASS** — 0 `x-cloak` restorations; initially closed menus stay hidden (`display: none`), menus open visibly, search input morphs and filters child options, selecting an option updates the label and closes the menu, reopening stays visible, clicking outside closes the menu while preserving selection, and 400 ms bundled multi-component overlapping updates keep menus reopenable and visible. Verified `CHROME_BIN=/usr/bin/false` fails cleanly in ~73 ms without leaving the fixture server open.

### Authenticated original-versus-fixed comparison — 2026-12-03

- Ran against the user's running `http://localhost:8000` application with supplied credentials, using Chrome/CDP and its actual Livewire-served JavaScript, form, and reactive child components.
- **Original markup:** response interception removed only menu-level `wire:ignore.self` inside the browser. With 400 ms latency, repeated term/date updates, and supplier reopening, the payment-term menu remained `isOpen=true`, `display=none`, `x-cloak=true` after the response settled and on repeated reopen attempts. Server templates and mutation-observer behavior were not changed.
- **Fixed markup:** the same real-page sequence retained `isOpen=true`, `display=block`, `x-cloak=false` when opening the menu across repeated updates.
- This comparison is now a bounded opt-in test in the same file. It performs no document submissions and requires three active terms and purchase-create access. Run it with `ERP_BROWSER_URL`, `ERP_BROWSER_EMAIL`, and `ERP_BROWSER_PASSWORD` supplied in the environment, followed by `node --test tests/Browser/purchase-sales-dropdown-interactions.test.mjs`. Credentials are not stored in files. Without the URL, only this authenticated test is skipped.
- **Executed result with local environment supplied: 2 passed, 0 failed, 0 skipped** (synthetic test plus authenticated comparison, approximately 32 seconds).

## 2. Focused PHP Feature Suite

- **Command:**
  ```sh
  php artisan test --filter='(PurchaseCreateFormPaymentTermTest|PurchaseEditFormPaymentTermTest|SaleCreateFormPaymentTermTest|SaleEditFormPaymentTermTest)'
  ```
- **Result:** **36 passed, 1 failed** (183 assertions after strengthening due-date persistence coverage).
- **Pre-existing baseline failure (unchanged):** `PurchaseEditFormPaymentTermTest::test_manual_due_date_edit_switches_to_custom_and_preserves_due_date` — actual `due_date` is a `Carbon` instance (`2026-12-12 00:00:00`) while the existing assertion expects string `'2026-12-12'`. No date semantics were altered.
- **New coverage added:**
  - `PurchaseCreateFormPaymentTermTest::test_supplier_default_can_be_overridden_survives_unrelated_update_and_resets_on_supplier_switch`
  - `PurchaseCreateFormPaymentTermTest::test_manual_payment_term_override_persists_on_purchase_create_without_changing_supplier_default`
  - `PurchaseEditFormPaymentTermTest::test_edit_initialization_preserves_saved_override_differing_from_supplier_default`
  - `PurchaseEditFormPaymentTermTest::test_supplier_default_override_survives_unrelated_update_and_resets_on_supplier_switch`
  - `PurchaseEditFormPaymentTermTest::test_manual_payment_term_override_persists_on_purchase_edit_without_changing_supplier_default`
  - `SaleCreateFormPaymentTermTest::test_customer_default_can_be_overridden_survives_unrelated_update_and_resets_on_customer_switch`
  - `SaleCreateFormPaymentTermTest::test_manual_payment_term_override_persists_on_sale_create_without_changing_customer_default`
  - `SaleEditFormPaymentTermTest::test_edit_initialization_preserves_saved_override_differing_from_customer_default`
  - `SaleEditFormPaymentTermTest::test_customer_default_override_survives_unrelated_update_and_resets_on_customer_switch`
  - `SaleEditFormPaymentTermTest::test_manual_payment_term_override_persists_on_sale_edit_without_changing_customer_default`

### Additional defect caught by authenticated save/reopen

Sales edit calculated and submitted `2026-12-18` for a 15-day term on `2026-12-03`, but reopening retained the old `2026-12-17` due date. `SaleService::updateSale()` omitted the supplied `due_date` from its update array. It now saves that value and preserves the existing date when the caller omits it. The strengthened regression starts with an actual 30-day saved due date, chooses COD, and checks the persisted date: **failed before the service correction, passed after it**. The real sales-edit page then retained both term `858233` and due date `2026-12-18` after saving and reopening.

Additional focused checks:

- `php artisan test --filter='(SaleMonetaryEditTest|SaleDueDateAdjustmentFeatureTest)'`: **46 passed, 172 assertions**.
- `php artisan test --filter='MasterDataDeactivationTest::test_(customer|supplier)_deactivation_and_reactivation_lifecycle'`: **2 passed, 17 assertions**.

## 3. Four-Screen Acceptance Matrix

| Screen | Counterparty Default -> Override -> Unrelated Update -> Switch (PHP Feature) | Menu Visibility, Search, Select, Outside-Click (Headless Chrome Synthetic) | Live Authenticated Page (400 ms Latency, Save & Reopen) |
| --- | --- | --- | --- |
| Purchase Create (`/purchases/create`) | Passed (`PurchaseCreateFormPaymentTermTest`) | Passed (`supplier-dropdown` & `payment-term-dropdown`) | Passed locally: search/select suppliers 1 and 3, default `858231` (30 days), override to `858233` then `873940`, delayed updates and visible reopening, save/reopen term `873940`, due `2026-12-17` |
| Purchase Full Edit (`/purchases/{id}/edit`) | Passed (`PurchaseEditFormPaymentTermTest`, excl. baseline Carbon-vs-string assertion) | Passed (`supplier-dropdown` & `payment-term-dropdown`) | Passed locally: saved override preserved on mount; supplier switch resets default, override/delayed reopening works; save/reopen term `858233`, due `2026-12-18` |
| Sales Create (`/sales/create`) | Passed (`SaleCreateFormPaymentTermTest`) | Passed (`customer-dropdown` & `payment-term-dropdown`) | Passed locally: search/select customer 6776 (COD) and customer 1 (no configured term, COD fallback), override to `858233` then `873940`; delayed updates and visible reopening; save/reopen term `873940`, due `2026-12-17` |
| Sales Full Edit (`/sales/{id}/edit`) | Passed (`SaleEditFormPaymentTermTest`) | Passed (`customer-dropdown` & `payment-term-dropdown`) | Passed locally after the service correction: saved override preserved on mount, both customer/default/override flows work, delayed reopening works, save/reopen term `858233`, due `2026-12-18` |

All dates above use document date `2026-12-03`. Interaction delays used 400 ms network latency and approximately 1.4 Mbps throughput; normal-latency save/reopen was tested separately. Visible search results, selection labels, outside-click closing, and due-date recalculation were inspected on actual pages rather than inferred from the synthetic test. Supplier defaults remained `858231`; customer 6776 remained `858232`; customer 1 remained null.

Disposable local drafts were purchase `20119` and sale `217754`, labeled `LOCAL DROPDOWN VERIFICATION ... DISPOSABLE DRAFT - do not approve`. Both were deleted through the application's normal delete endpoints after verification and their absence was confirmed. Neither was submitted for approval, received, dispatched, or paid. Existing transactions were not edited.

## 4. Monetary-Only Locks, Eligibility, and Final Diff Audit

- **Template diff scope:** Only `wire:ignore.self` was added to the `<div class="dropdown-menu ...">` element in the three shared dropdown templates.
- **Persistence diff:** The additional service change saves the already validated full-edit due date; date-calculation, authorization, and monetary-only paths are unchanged.
- **Preserved behavior:** No changes were made to Livewire PHP components, form handlers, monetary-only edit locks, inactive-reference/replacement eligibility rules, permissions, or unrelated modals. Real `/purchases/1/edit` and `/sales/1/edit` pages displayed their monetary-only warning and exposed zero supplier/customer/payment-term dropdowns. Related monetary-edit and contact-lifecycle tests passed as noted above.
- **Out-of-scope note:** Any independently observed product-modal `$wire` initialization error remains out of scope for this change.
