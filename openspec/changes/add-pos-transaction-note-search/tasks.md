## 1. Extend keyword search

- [x] 1.1 Add transaction-level note matching inside the existing per-token OR group in `PosTransactionListQuery`, using the bound and escaped pattern from `toLikePattern`; preserve existing outer restrictions and exact identity search.
- [x] 1.2 Add `catatan` to the keyword placeholder in `transactions/index.blade.php` without adding client state or requests.

## 2. Verify behavior

- [x] 2.1 Update the existing note-exclusion assertion in `POSTransactionSearchTest` to expect a note match, retaining barcode and serial exclusion assertions.
- [x] 2.2 Add focused endpoint coverage for note-only partial/case-insensitive matches, cross-field tokens, missing tokens, literal `%`/`_`/`!`, and null/empty notes.
- [x] 2.3 Verify older note matches without explicit dates, explicit date restrictions, business isolation, combined status/customer/product filters, and pagination totals without duplicate transactions.
- [x] 2.4 Verify the rendered keyword input advertises `catatan`; run `php artisan test --filter=POSTransactionSearchTest` and `php artisan test --filter=POSTransactionListTest` using the established isolated SQLite test setup, or `composer test:fresh-sqlite` as appropriate. Record results.

## 3. Assess incremental performance

- [x] 3.1 Confirm note matching adds no database requests or relation joins and leaves keyword-free browsing unchanged. Compare baseline and changed filtered count/result query plans and repeated timings on the same representative MySQL/MariaDB dataset for common, rare note-only, multi-token, and no-match searches, with all dates and an explicit range. Record dataset size, database version, query counts, and timing differences. If representative access is unavailable, document that limitation and the pending staging check without claiming production performance was validated.
