# Code Review — fix-receiving-after-purchase-cancellation

Scope reviewed: working-tree diff of `PurchaseController.php`, `ReceivingSerialNumberValidationService.php`, migration `2026_11_27_000001_replace_received_notes_external_delivery_unique_index.php`, and `design.md`.

Verified OK (do not change): delivery-number exclusion of `CANCELLED`; migration creates the new index before dropping the old one; validator keeps broken/return-in-process rejection ahead of the `RECEIVING_CANCELLED` branch; both approval allowlists updated consistently.

## Required fixes

### R1. Approval does not re-apply submit-time serial guards

- **Where:** `Modules/Purchase/Http/Controllers/PurchaseController.php` — locked precheck (~L1285-1298) and mutation branch (~L1444-1466) in `approveReceiving`.
- **Problem:** Both checks test only `status`. A serial that was valid at submit (`RECEIVING_CANCELLED`, `RETURNED`, `SOLD`) but became `is_broken = true` or `is_in_return_process = true` / `STATUS_RETURN_IN_PROCESS` before approval is reactivated to `ACTIVE`. The mutation also forces `is_in_return_process => false`, which hides the state.
- **Failure scenario:** submit receipt with serial S (status `RECEIVING_CANCELLED`, not broken) → S is flagged broken → approve → S becomes `ACTIVE` and counted in stock.
- **Fix:** In the locked precheck, reject with `ReceivingApprovalConflict('serial_conflict', ...)` when the locked serial has `is_broken` or `is_in_return_process` or status `RETURN_IN_PROCESS`, before the allowlist check. Keep the existing allowlist. Preferred: put the guard logic in one place, e.g. reuse `ReceivingSerialNumberValidationService` rules on the locked record, so submit and approval cannot drift. Don't change the validator's public signature, because consignment calls it.
- **Tests:** Add these to `tests/Feature/PurchaseApproveReactivatesReturnedSerialTest.php`:
  1. A pending receipt with a `RECEIVING_CANCELLED` serial that is then set `is_broken = true` is rejected at approval. Stock is unchanged, the receipt stays `PENDING`, and the serial status is unchanged.
  2. The same setup with `is_in_return_process = true` is rejected the same way.
  3. Existing `RETURNED`/`SOLD` reactivation tests still pass.

### R2. Concurrent duplicate delivery number surfaces as HTTP 500

- **Where:** `PurchaseController::storeReceive`, where the `ReceivedNote` is created (~L951).
- **Problem:** Two concurrent submissions can both pass the closure rule. The new unique index `received_notes_po_external_active_unique` then throws `QueryException` (SQLSTATE 23000), and the user gets a 500 instead of a validation error.
- **Fix:** Catch the `QueryException` when its constraint is `received_notes_po_external_active_unique` (or a unique violation on that insert). Convert it to `ValidationException::withMessages(['external_delivery_number' => 'Nomor pengiriman eksternal sudah digunakan untuk pembelian ini.'])`. Make sure the surrounding transaction rolls back. Rethrow any other exception.
- **Test:** Insert a non-cancelled `ReceivedNote` with number N directly, so the rule is bypassed. Then call the create path in a way that skips the closure check, or unit-test the catch/translate helper. Assert a session error on `external_delivery_number` and no new receipt row. If you can't simulate this cleanly, a focused unit test of the translation helper is acceptable.

## Documentation fixes

### D1. Record the rollback limitation and the approval guard in `design.md`

- Under **Migration Plan**, state that `down()` will fail once a cancelled delivery number has been reused, and that this change is effectively forward-only after use.
- Under **Decisions → Extend existing serial allowlists**, note that approval now re-checks broken/return-in-process under lock (R1).
- Remove the claim "Retain ... the validator's broken/return-process rejection ordering" as the only guard, or amend it to cover approval.

### D2. Optional cleanup (nit)

- In the migration, `'mariadb'` in `in_array($driver, ['mysql', 'mariadb'], true)` is dead code on Laravel 10, which reports MariaDB as `mysql`. Leave it or remove it; no behavior change either way.

## Tasks to append to `tasks.md`

- [ ] 4.1 Approval re-validates broken/return-in-process for reused serials under lock (R1) + tests
- [ ] 4.2 Translate unique-index violation on delivery number to validation error (R2) + test
- [ ] 4.3 Update design.md per D1

## Verification

Run focused suites only:

```
php artisan test --filter='PurchaseApproveReactivatesReturnedSerialTest|PurchaseStoreReceiveValidationTest|PurchaseStoreReceiveSerialPolicyTest|PurchaseSerialValidateReturnedReuseTest|PurchaseConversionReceivingTest|ConsignmentFeatureAndGovernanceTest|ReceiveSoldSerialNumberTest|HeldSerialConsumersTest'
```

Do not run migrations or destructive commands against the local MySQL database. The user will run the migration and test manually after these fixes.

---

# Round 2 Review

Verified OK: R1 (`validateExistingSerial` is used in both approval branches under `lockForUpdate`, and `$serialValidationService` is in scope for both), R2 (the transaction rolls back before the catch, and the error comes back as a validation error), D1. Focused suite: 78 passed, 4 failed. That matches the agent's report.

## R3. Approval conflict message no longer names the serial (must fix)

- **Where:** `PurchaseController::approveReceiving`, both `throw new ReceivingApprovalConflict('serial_conflict', $serialCheck['message'])` sites (~L1319, ~L1485).
- **Problem:** The old message was `"Serial number {$serialNumber} sudah ada ..."`. The validator messages ("Serial number rusak (broken).", "...sedang dalam proses retur.", "...(Status: ACTIVE).") have no identifier. A receipt for a roll can carry 100 serials, and the operator can't tell which one blocked approval.
- **Fix:** Prefix at the throw sites only, for example `"Serial number {$serialNumber}: {$serialCheck['message']}"`. Do not change the validator messages, because AJAX and consignment depend on them.
- **Test:** In the new broken and return-in-process approval tests, assert that the flashed or response message contains the serial number.

## R4. Four failing tests in files this change modifies (must fix; don't leave them red)

These failures come from stale legacy fixtures, not the production code. They are the only approval-path coverage for `RETURNED` reactivation, which now goes through `validateExistingSerial`, so they need to pass.

- `tests/Feature/PurchaseApproveReactivatesReturnedSerialTest.php`:
  - The `it_reactivates_existing_returned_serial_row_instead_of_duplicating`, `it_records_history_on_reactivation` and `it_throws_exception_on_conflict_with_active_serial` fixtures create `Purchase` with `'status' => 'Pending'` (~L146, ~L247, ~L308). Approval rejects that state, so it redirects (302) and nothing is reactivated. Change the fixtures to the purchase status that the passing tests in the same file use. Mirror the new tests' setup.
  - `it_throws_exception_on_conflict_with_active_serial` asserts HTTP 409 on a non-JSON `post()`, which gets a redirect. Use `postJson()` / an `Accept: application/json` header, or assert the redirect plus the session error, whichever the passing conflict tests in this file do.
  - L321 asserts the removed message `"...statusnya bukan RETURNED, SOLD, atau RECEIVING_CANCELLED."`. Update it to the R3 message for an ACTIVE serial.
- `tests/Feature/PurchaseSerialValidateReturnedReuseTest.php::it_blocks_active_serial_as_duplicate`: update the expected message to `"Serial number sudah ada untuk produk ini (Status: ACTIVE)."`. That is the current validator text and is unchanged by this change.

## Nit

- `isDuplicateExternalDeliveryNumberException` is `public` on a controller. Make it `private`/`protected`. If the test needs it, test it through the `storeReceive` path or move it to a small helper.

## Tasks to append

- [ ] 5.1 Include the serial number in approval conflict messages (R3) + assertions
- [ ] 5.2 Fix the 4 legacy test fixtures/assertions so the focused suite is fully green (R4)

## Exit criterion

The focused suite command above reports **0 failed**. After that, the user runs the migration and tests manually.
