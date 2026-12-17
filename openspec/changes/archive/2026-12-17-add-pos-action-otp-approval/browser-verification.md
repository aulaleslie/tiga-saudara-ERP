# POS OTP browser verification

Date: 2026-12-04 (Asia/Makassar).

## Result

Task 6.3 browser smoke checks are complete. The payout modal CoreUI 3.2.2 lifecycle bug has been fixed and re-verified in headless Chrome against the installed `public/js/app.js` / `public/css/app.css` assets. The two OTP migrations are confirmed discoverable by `php artisan migrate` and verified on a disposable MySQL 8.0.46 database with existing-record preservation; applying them to the running application database remains a deployment prerequisite requiring separate authorization.

## Environment and isolation

- Authenticated successfully against the user's running `http://localhost:8000` application using the supplied Super Admin credentials. No credentials or authenticator secrets are included in this report or evidence.
- Used headless `/usr/bin/google-chrome` with Chrome DevTools Protocol and separate browser contexts for admin, cashier, and supervisor. Existing Chrome remote debugging was unnecessary.
- Performed mutations only on disposable fixtures: first an isolated SQLite copy at port 8001, then MySQL 8.0.46 at port 8002, using a separate database `tiga_saudara_otp_browser_test` cloned from the application's table definitions without application rows. Used separate sessions/cache paths.
- The isolated Super Admin copied the supplied account's password hash. Restricted cashier and OTP supervisor fixtures used separate accounts and disposable authenticator enrollments; the actual Super Admin account's permissions and authenticator were not modified.
- Applied the two OTP migrations only to the disposable MySQL database. Original application financial data was not mutated. Login/session audit records from authentication are expected.
- Closed test browser contexts/servers and removed disposable databases, sessions/cache, and credentials after verification.

## Observed browser checks

| Check | Result | Evidence / observed state |
| --- | --- | --- |
| Supplied Super Admin login | Passed | Real application authenticated and displayed Home. |
| Super Admin direct quantity reduction / clear | Passed on MySQL fixtures | Quantity 2 to 1, then empty cart; no approval dialogs and approval request count unchanged. |
| Restricted quantity reduction via queue | Passed on SQLite fixtures | Queue approval left quantity 3 unchanged; approved control contained quantity 2; Lanjutkan applied 2. |
| Invalid OTP / pending fallback | Passed on SQLite fixtures | Incorrect code left request pending and quantity 3 unchanged. Closing cleared the code. Rechecking pending offered OTP again. |
| No matching eligible supervisor | Passed on SQLite fixtures | Search with no match showed the explanation, disabled verification, and retained queue fallback. This checks no-match UI, not a store with every supervisor ineligible. |
| Unit-price OTP | Passed on SQLite fixtures | Approval left price 10,000 unchanged and exposed approved 9,000; explicit confirmation applied 9,000. |
| Row-total OTP | Passed on MySQL fixtures | Approval left total 20,000 unchanged with approved value 19,000; Lanjutkan applied exactly 19,000. |
| Row-total refresh failure / retry | Passed on SQLite fixtures | Blocked cart GET through CDP: pending control retained no execution token and showed retry guidance. Unblocking and rechecking restored exact approved value 17,000. |
| Batalkan after approval | Passed on SQLite fixtures | Row total remained 18,000 rather than applying approved 17,000. |
| Cross-action OTP replay | Passed on SQLite fixtures | Code accepted for removal was rejected for clear with the used-code message; cart stayed unchanged. |
| Line removal via OTP | Passed on SQLite fixtures | Approval left line present; Lanjutkan removed it. |
| Clear via OTP | Passed on SQLite fixtures | Approval left one line; Lanjutkan emptied cart. |
| Transaction cancellation via OTP | Passed on SQLite fixtures | Approval left DRAFT; explicit confirmation changed to CANCELLED. |
| Return payout via OTP (post-fix full-stack authenticated MySQL) | Passed on MySQL 8.0.46 (`tiga_saudara_otp_payout_e2e`, both OTP migrations applied, real served `/pos/sell`, exit code `0`) | Restricted cashier logged in and opened `#posReturnCashPayoutModal`: `RET-E2E-0001` loaded automatically (`listShown: true`, `backdrops: 1`). Requested approval and approved with supervisor OTP: claim stayed `unpaid` (`payout_count: 0`, `cash_event_count: 0`, `approval_status: APPROVED`, `approval_method: OTP`). Explicit handover confirmation closed list modal (`listShown: false`) before opening `#posReturnCashPayoutResultModal` (`resultShown: true`, `resultRef: PRP-20261204072524-SLQAK`, `backdrops: 1`) and recorded `claim_status: paid`, `payout_count: 1`, `cash_event_count: 1` (`RETURN_REFUND_OUT`), `approval_status: CONSUMED`. Closing result modal (`backdrops: 0`), reopening Pembayaran Retur (`listShown: true`, `backdrops: 1`), and closing via UI button (`backdrops: 0`) produced `jsErrors: []`. |
| Cash pickup via OTP | Passed on MySQL fixtures | Explicit confirmation created one SAFE_DROP_OUT event of 1,000. Opening float 100,000 minus return payout 10,000 minus pickup 1,000 reconciled to 89,000. |
| Partial staged debt via OTP | Passed on MySQL fixtures | Actual UI staged 3,000 against 10,000; approval did not post. Lanjutkan produced one POSTED checkout, one PARTIAL sale (paid 3,000, due 7,000), and CONSUMED approval. |
| Queue rejection | Passed on MySQL fixtures | Supervisor rejection displayed its reason and preserved the one cart line. |
| Pending-request expiry | Passed on MySQL fixtures | Backdated only a disposable pending request by 11 minutes; browser recheck required fresh approval, removed pending state, and preserved cart. |

The checks used the real served pages and their handlers (including the post-fix full-stack authenticated MySQL OTP payout run above). Browser API reads and isolated database queries verified authoritative results. These are smoke checks, not proof of concurrency behavior. Early automation retries were required to respect asynchronous dialog rendering; only completed observations are listed above.

## Resolved findings & deployment prerequisites

### Payout modal CoreUI lifecycle events (Fixed & Verified)

`Modules/Pos/Resources/views/sell/modals/return_cash_payout.blade.php` was updated to attach native DOM listeners for CoreUI 3.2.2 (`show.coreui.modal`, `shown.coreui.modal`, `hide.coreui.modal`, `hidden.coreui.modal`) alongside Bootstrap (`*.bs.modal`) listeners, deduplicated per open via `hasLoadedForCurrentOpen`, and to transition from the list modal to `#posReturnCashPayoutResultModal` via `onceListEvents(['hidden.coreui.modal', 'hidden.bs.modal'], showResult)`.

- Verified in headless Chrome 158 with the installed `public/js/app.js` CoreUI 3.2.2 bundle: automatic initial load (`indexFetchCount: 1`), repeated open/close (`indexFetchCount: 2`, `backdrops: 1`), and non-stacked result modal transition (`listShown: false`, `resultShown: true`, `backdrops: 1`).
- Regression test added in `Modules/Pos/Tests/Feature/PosReturnCashPayoutWorkflowTest.php` (`7 passed, 83 assertions`).

- [Initial loading screenshot (pre-fix)](evidence/payout-initial-loading.png)
- [Approved payout awaiting explicit confirmation](evidence/payout-approved-awaiting-confirmation.png)
- [Executed approved row total](evidence/row-total-executed.png)
- [Sanitized browser observations](evidence/browser-results.jsonl)

### Running application requires OTP migrations (Deployment Prerequisite)

Read-only `php artisan migrate:status` confirmed both migrations are discovered automatically as `Pending`:

- `Modules/Pos/Database/Migrations/2026_12_02_000001_create_pos_supervisor_otp_states_table.php`
- `Modules/Pos/Database/Migrations/2026_12_02_000002_add_authorization_method_to_pos_approval_tables.php`

Tested on a disposable MySQL 8.0.46 database (`tiga_saudara_otp_migration_test`, dropped after run) cloned from the application's schema with a pre-existing `pos_action_approval_requests` row: both migrations ran cleanly (`325ms` and `280ms`), created `pos_supervisor_otp_states`, added `authorization_method` to both approval tables, and preserved the existing row with `authorization_method = null` (historical queue fallback).

Required deployment command (run **before** serving the updated application code):
```bash
php artisan migrate --force
```

No migrations were applied to the original application database during these tests.

## Limits

- Some cart/queue cases ran on SQLite; MySQL financial flows, row-total execution, direct execution, rejection, and expiry ran on the production database engine.
- Remaining coverage limits (not exercised in browser/live concurrency): full ten-minute approved-token expiry in browser, concurrent financial checkout/payout races, and the 2 pre-existing expanded-suite failures (`PosRowOverrideCheckoutIntegrationTest.php:802` and `PosRowOverrideUiRenderingTest.php:375`).
