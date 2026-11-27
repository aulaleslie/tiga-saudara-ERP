# Tasks

## 1. Release cancelled receipt delivery numbers

- [x] 1.1 Exclude `ReceivedNote::STATUS_CANCELLED` from the existing supplier delivery-number duplicate query in `PurchaseController::storeReceive` and add a migration replacing `received_notes_po_external_unique` with a non-cancelled-only unique constraint (MySQL generated column unique index / SQLite partial unique index); add focused submission regressions proving reuse creates a new receipt, leaves cancelled history intact, and still rejects numbers held by pending, approved, or rejected receipts. Verify the selected tests pass on an isolated test database.

## 2. Reuse cancelled serials consistently

- [x] 2.1 Add `STATUS_RECEIVING_CANCELLED` to shared receiving validation and both purchase approval allowlists, and correct status-specific feedback. Extend nearby serial-policy/approval tests to verify same- and different-purchase reuse through approval, the same serial ID, new location/tax and received provenance, preserved old receipt links and cancellation history, and rejection when a serial becomes active before approval. Run the focused tests and existing active/broken/return-process and returned/sold policy regressions.
- [x] 2.2 Verify the shared AJAX validation endpoint accepts eligible cancelled serials, and add a focused consignment receiving regression proving submission and approval reactivate a purchase-cancelled serial with correct custody provenance while preserving purchase history; include rejection for broken/returning serials and a serial reactivated elsewhere before approval. Verify selected endpoint and consignment tests pass without adding a purchase-only switch.

## 3. Verify the complete recovery flow

- [x] 3.1 Extend existing cancellation/conversion coverage with actual receive, approve, cancel, receive, approve calls without editing Purchase lines, using the original delivery number and serials. Cover non-serialized 1 roll = 100 meters, serial-only, and serialized conversion with 100 distinct serials; verify stock `0 -> 100 -> 0 -> 100` for conversion, expected Purchase statuses, exact effective quantities, preserved cancelled history, and no duplicate serial records. Run only affected regression classes or focused filters on an isolated test database.
- [x] 3.2 Repeat those three controller-level flows against the existing local MySQL database using dedicated fixtures and an outer transaction rolled back in `finally`; verify original delivery-number and serial reuse now succeed, already cancelled state needs no repair, and no fixtures remain. Do not run migrations, `RefreshDatabase`, or destructive test commands against the user's database. Record observed outcomes and the controller-level rather than browser-level limitation in the completion report.

## 4. Review follow-ups

- [x] 4.1 Approval re-validates broken/return-in-process for reused serials under lock (R1) + tests
- [x] 4.2 Translate unique-index violation on delivery number to validation error (R2) + test
- [x] 4.3 Update design.md per D1

## 5. Round 2 review follow-ups

- [x] 5.1 Include the serial number in approval conflict messages (R3) + assertions
- [x] 5.2 Fix the 4 legacy test fixtures/assertions so the focused suite is fully green (R4)
