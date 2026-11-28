# Stale Serial Dispatch Link Repair Runbook

## Purpose
`serials:repair-stale-dispatch-links` inspects active serial numbers that still carry an obsolete `dispatch_detail_id` from an earlier sale after a later approved repurchase, and — only when explicitly invoked with `--apply`, `--actor`, and `--reason` — clears `dispatch_detail_id` atomically with a persisted audit record in `serial_dispatch_link_repair_audits`.

- **No stock quantities or financial balances are modified.**
- **No synthetic `RECEIVED` history is appended.**
- **Deployment never executes repairs automatically.**

## Usage

### 1. Targeted Dry-Run (Default, Read-Only)
Inspect a specific serial ID before doing anything else:
```bash
php artisan serials:repair-stale-dispatch-links --serial-id=2148
```

### 2. Full Candidate Dry-Run (Read-Only)
Scan all `ACTIVE` serials with a non-null `dispatch_detail_id` in bounded batches:
```bash
php artisan serials:repair-stale-dispatch-links
```

### 3. Authorized Apply
Apply only after reviewing dry-run evidence and obtaining operational approval:
```bash
php artisan serials:repair-stale-dispatch-links \
  --serial-id=2148 \
  --apply \
  --actor=admin@example.com \
  --reason="Approved incident ticket #1234: clear obsolete dispatch link after repurchase"
```
- `--actor` accepts an existing `users.id` or `users.email`.
- `--reason` must be a non-empty string.
- Re-running `--apply` on an already repaired serial is idempotent: it has no candidate link, makes no changes, and writes no duplicate audit.

## Evidence & Skip Reasons
| Outcome / Skip Reason | Meaning |
| --- | --- |
| `ELIGIBLE (dry-run)` / `REPAIRED (audit#N)` | Active serial with retained old dispatch evidence, a strictly later approved acquisition matching current location/tax/product, no blockers, and no later invalidating movement. |
| `not_active` | Serial status is not `ACTIVE`. |
| `no_dispatch_link` | `dispatch_detail_id` is already `NULL` (already repaired or never linked). |
| `broken_serial` / `in_return_process` | Serial is marked broken or in return process. |
| `blocked:<type>(<ref>)` | Serial has active held custody, transfer claim, consignment claim, or unresolved standard/POS return claim. |
| `missing_dispatch_evidence` | No retained `SOLD` history or dispatch snapshot proves the old dispatch link. |
| `missing_acquisition_provenance` | No approved receiving provenance found. |
| `dispatch_not_before_acquisition` | Linked dispatch did not occur before the latest acquisition. |
| `classification_mismatch` | Current `location_id` or `tax_id` disagrees with the supporting acquisition. |
| `later_invalidating_movement` | A later movement occurred after the supporting acquisition. |

## Rollback Constraints
- Retain `serial_dispatch_link_repair_audits` and all historical evidence.
- **Do not** blindly restore `old_dispatch_detail_id` after subsequent sales or inventory activity; any compensating correction requires a new locked evidence review.
