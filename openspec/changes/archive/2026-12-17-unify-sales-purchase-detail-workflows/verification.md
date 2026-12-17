# Verification Evidence — `unify-sales-purchase-detail-workflows`

## Focused Automated Test Runs

1. `php artisan test tests/Feature/DocumentBusinessAuthorityTest.php`
   - Result: **5 passed (23 assertions)**
   - Covers: assigned vs unassigned foreign businesses, Super Admin access, override permission without global-payment permission, override permission without action permissions, legacy global inline metadata privileges, and archived purchase visibility.

2. `php artisan test tests/Feature/GeneralGlobalDocumentDetailTest.php`
   - Result: **3 passed (37 assertions)**
   - Covers: general global Sale detail (`sales.global.show`) and Purchase detail (`purchases.global.show`) across `DRAFTED`, `WAITING_APPROVAL`, `REJECTED`, `APPROVED`, `DISPATCHED`/`RECEIVED`, and archived states with document-owned company presentation (`BUSINESS BETA`), unchanged `session('setting_id')`, and payment-only users denied draft inspection on both general global and global-payment detail routes.

3. `php artisan test Modules/Purchase/Tests/Feature/PurchaseSaveRedirectTest.php`
   - Result: **8 passed (28 assertions)**
   - Covers: active-business create/update detail redirects, missing `purchases.show` / `purchases.access` fallbacks, unauthorized foreign business list fallback, and authorized foreign business global detail redirect (`purchases.global.show`) with unchanged session business.

4. `php artisan test tests/Feature/DetailWorkflowActionsAndReturnContextTest.php`
   - Result: **4 passed (36 assertions)**
   - Covers: shared `SaleDetailActionResolver` and `PurchaseDetailActionResolver` business/lifecycle eligibility, cross-business delete/archive execution for assigned businesses with fallback redirect and rejection of unassigned businesses without mutation, `DetailReturnContext` validation rejecting tampered/external URLs, and cross-business access for Purchase edit, Purchase payment-table AJAX (`datatable.purchase_payments`), Purchase single-payment create, Purchase receive, Sale dispatch, and Purchase correction policy.

## OpenSpec Validation

- `openspec validate unify-sales-purchase-detail-workflows --strict`
  - Result: `Change 'unify-sales-purchase-detail-workflows' is valid`

## Browser Pass Note

- Interactive browser smoke pass (Task 6.2) was not executed in this headless CLI session because no local dev server or browser session was started; all route rendering, company presentation (`BUSINESS BETA`), action buttons/forms, redirect targets, and session business invariance were verified end-to-end via HTTP feature tests.

## Scope & Diff Review

- Untouched unrelated files (e.g., `backup/database-backup-b.zip`) remain untouched.
- POS checkout and Sales/Purchase Return workflows were not modified.
- Global-payment eligibility scopes (`globalPaymentEligible()->whereNull('archived_at')`) and Purchase projection source restrictions (`ApprovedOutstandingPurchaseLinesQuery`) remain unchanged.

## Subsequent user confirmation — 2026-12-17

The user confirmed that the remaining verification, including the browser pass in task 6.2, had been completed and requested that the task be marked complete. The earlier Browser Pass Note describes only the previous headless agent session. No browser-check waiver is being used. Detailed external routes or execution logs were not supplied in this confirmation.
