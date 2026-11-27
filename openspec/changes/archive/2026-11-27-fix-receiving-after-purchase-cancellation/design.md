# Design

## Context

See proposal.md for motivation and the delta specs for the agreed behavior. Local MySQL `tiga_saudara` reproduction used current controllers and super-admin authorization with rollback: conversion-only, serial-only, and conversion-plus-serial purchases all received and cancelled successfully. Retrying the same delivery number failed in every case. Changing the delivery number succeeded for conversion-only, but serial reuse still failed with `RECEIVING_CANCELLED`.

The remaining-quantity service already counts approved receipts only, and cancellation already restores `APPROVED` and reverses stock correctly. The faults are the unfiltered delivery-number query and three serial allowlists: the shared validator and two purchase approval checks. Existing purchase reactivation updates status/location/tax, retains receipt pivots, and appends `RECEIVED` history. Consignment submission and approval call the shared validator and already support serial reactivation and provenance.

## Goals / Non-Goals

**Goals:** Make the smallest behavior change at the existing validation and approval boundaries; use existing reactivation, transaction, locking, and audit behavior. Verify observable recovery through submission, cancellation, and approval, including existing affected records.

**Non-Goals:** Redesign receiving, introduce a serial policy abstraction, rewrite conversion arithmetic, repair historical data, change other serial status policies, alter cancellation eligibility, or run a broad unrelated test campaign.

## Decisions

### Filter only cancelled receipts from delivery-number uniqueness

Add a `CANCELLED` exclusion to the existing per-purchase duplicate query and replace the database-level `received_notes_po_external_unique` index on `(po_id, external_delivery_number)` with a non-cancelled-only unique constraint (in MySQL, a virtual generated column `active_external_delivery_number` that is `NULL` when `status = 'CANCELLED'` indexed as `UNIQUE (po_id, active_external_delivery_number)`; in SQLite, a partial unique index `WHERE status != 'CANCELLED' AND external_delivery_number IS NOT NULL`). Pending, approved, and rejected receipts continue to reserve numbers at both application and database layers. Keep cancelled numbers on their original receipt rows and create a new pending receipt for reuse. Removing identifiers or imposing a new numbering scheme would damage history or add operator work.

### Extend existing serial allowlists consistently

Add `STATUS_RECEIVING_CANCELLED` to `ReceivingSerialNumberValidationService` and share its existing-serial guard (`validateExistingSerial`) across submission and both locked checks in `PurchaseController::approveReceiving` (the precheck and the existing-record mutation branch). Update status-specific feedback to accurately describe cancelled-serial reuse. Both submission and approval now enforce the same broken (`is_broken`) and return-process (`is_in_return_process` / `STATUS_RETURN_IN_PROCESS`) rejection ordering under lock before checking the `RETURNED`/`SOLD`/`RECEIVING_CANCELLED` allowlist.

Changing submission alone leaves approval broken; changing approval alone leaves both form validation and submission broken. A new policy abstraction is unnecessary for this narrow correction.

### Apply the shared policy to consignment

The agreed scope includes consignment and another eligible purchase. Keep the shared validator signature and callers unchanged. Existing reactivation supplies current location/tax and receiving history; do not delete old serial records, receipt links, or cancellation events. Use focused verification to establish current provenance and confirm rejection if another receipt has already reactivated the serial.

### Verify with focused regressions and local MySQL reproduction

Extend nearby tests rather than create a broad new framework. Cover delivery-number reuse with cancelled versus non-cancelled receipts; same- and different-purchase serial reuse through approval; shared validator/AJAX parity; consignment reuse; and serial conflict rollback. Reuse existing guard tests for active, broken, and returning serials and existing returned/sold behavior.

Exercise the actual receive, approve, cancel, receive, approve sequence without replacing purchase lines. Assert stock, Purchase status, effective quantity, serial IDs, receipt links, and history. For 1 roll = 100 meters assert the canonical stock sequence `0 -> 100 -> 0 -> 100`; a serialized roll requires 100 distinct base-unit serials.

Run selected `php artisan test` filters using an isolated test database. Separately repeat the controller-level reproduction against the user's existing local MySQL using dedicated fixtures inside an outer transaction and rollback in `finally`; never invoke `RefreshDatabase`, migrations, or destructive test commands against that database. Keep reproduction credentials out of artifacts. A browser walkthrough is not required for this backend validation correction; report that limitation explicitly.

## Risks / Trade-offs

- Shared validator changes affect consignment -> Include one successful consignment reactivation and one approval-time conflict regression.
- Submission and approval rules can drift -> Check all three allowlists and test through approval, not just validation.
- Historical links could be mistaken for current provenance -> Preserve links but assert the newest received event resolves the new source and cancelled receipts stay ineffective.
- Identifier duplicates among simultaneous submissions remain governed by existing behavior -> Do not add a new concurrency or schema redesign to this quick fix; retain existing serial locks and test stale serial approval rejection.
- Focused verification omits unrelated workflows -> Run affected regression classes and the three reproduced MySQL flows; broaden only for a failure or newly discovered impact.

## Migration Plan

Run the non-cancelled-only unique index migration and deploy the code after focused checks pass. No backfill or manual data repair is required; existing cancelled records become reusable once the migration is applied. Note that `down()` will fail once any cancelled delivery number has been reused on the same Purchase (because restoring `received_notes_po_external_unique` cannot index duplicate `(po_id, external_delivery_number)` rows), so this migration is effectively forward-only after use.
