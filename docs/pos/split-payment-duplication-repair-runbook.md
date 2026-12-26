# POS Split-Payment Duplication Audit & Repair Runbook

## Overview

Historical owner-split POS checkouts posted before the per-owner payment slice isolation fix could copy the entire checkout payment list onto zero-allocation owner Sales (including Rp0 free-accessory Sales and positive-total Sales allocated Rp0).

> **Important:** No historical data repair runs automatically during database migrations or application boot. All production repairs must be previewed first and applied explicitly one POS transaction at a time.

> **Candidate population note:** An earlier read-only historical scan observed **102 checkouts** with **117 suspicious active payment rows** on zero-total, zero-allocation Sales. Those figures are a **candidate population**, **not** an automatic repair count—every candidate must be classified by `pos:repair-split-payments` and reviewed before applying any correction.

---

## Classification Meanings

| Classification | Meaning | Action |
|---|---|---|
| `verified-repairable` | Captured checkout payments, `pos_checkout_sales`, `split_summary`, `response_payload`, and persisted payment links consistently prove exact inherited checkout-origin `SalePayment` ID(s) on zero-allocation split Sale(s) (both zero-total and positive-total), with no blocking dependency history. | Eligible for explicitly selected `--apply` using the preview `evidence_fingerprint`. |
| `manual-review` | Missing or contradictory provenance, amount/timestamp-only match without persisted checkout-origin link, monetary drift on a linked Sale, returns/refunds, credit applications, owner payment transfers, replacement chains, prior invalidations/splits, ambiguous later collections, or a post-repair anomaly. | **Automatic repair is refused.** Inspect `blocking_reasons`, `blocking_messages`, and `evidence_inconsistencies` manually. |
| `clean` | Split checkout has no inherited/erroneous checkout-origin payments. | No action needed. |
| `already-repaired` | A committed `pos_split_payment_repair_audits` row (`status = APPLIED`) already exists for this checkout and no new anomaly is present. | No action needed; rerunning `--apply` is a safe no-op. |

---

## 1. Read-Only Dry-Run Audit (Default)

`pos:repair-split-payments` defaults to **read-only dry-run** (zero business or audit DB writes).

### Broad scan across all originating settings (bounded by `--chunk`)

```bash
php artisan pos:repair-split-payments --chunk=100 --json > split-payment-audit.json
```

### Filter by originating setting and inclusive posting date range

Date filters (`--from`, `--to`) use **inclusive local-day boundaries** on the checkout's original posting date (`COALESCE(finalized_at, created_at)` from `00:00:00` to `23:59:59`).

```bash
php artisan pos:repair-split-payments \
  --setting=1 \
  --from=2026-01-01 \
  --to=2026-06-30 \
  --json
```

### Inspect specific POS transactions (by numeric ID or code)

```bash
php artisan pos:repair-split-payments \
  --transaction=16924 \
  --transaction=16777 \
  --transaction=16750 \
  --json
```

### Example Dry-Run JSON Output

The fields below match `PosRepairSplitPaymentsCommand` / `PosSplitPaymentRepairService::audit()`:

```json
{
  "mode": "dry-run",
  "fingerprint_version": "v1",
  "filters": {
    "setting_id": null,
    "transactions": ["16924"],
    "from": null,
    "to": null,
    "date_boundary": "inclusive_posting_date_local_day (COALESCE(finalized_at, created_at) between 00:00:00 and 23:59:59)",
    "chunk_size": 100,
    "include_clean": true,
    "limit": null
  },
  "summary": {
    "scanned_checkouts": 1,
    "classifications": {
      "verified-repairable": 1,
      "manual-review": 0,
      "clean": 0,
      "already-repaired": 0
    },
    "candidate_checkouts": 1,
    "verified_repairable_checkouts": 1,
    "verified_repairable_payments": 1,
    "manual_review_checkouts": 0,
    "manual_review_suspect_payments": 0,
    "zero_total_candidate_sales": 1,
    "positive_total_zero_alloc_candidate_sales": 0,
    "total_proposed_invalidation_amount": 1000000,
    "truncated": false
  },
  "unmatched_transactions": [],
  "items": [
    {
      "found": true,
      "pos_checkout_id": 16515,
      "pos_transaction_id": 16924,
      "pos_transaction_code": "POS-...",
      "setting_id": 1,
      "classification": "verified-repairable",
      "blocking_reasons": [],
      "evidence_inconsistencies": [
        {
          "code": "PLACEHOLDER_ZERO_ALLOCATIONS",
          "message": "Persisted pos_checkout_payment_allocations are all zero placeholders; intended split is corroborated by pos_checkout_sales, split_summary, and checkout tender/change."
        }
      ],
      "proposed_invalidations": [
        {
          "sale_id": 221781,
          "setting_id": 2,
          "sale_payment_id": 215337,
          "amount": 1000000,
          "provenance_reason": "direct_checkout_sale_and_stage_links"
        }
      ],
      "retained_payments": [
        {
          "sale_id": 221780,
          "setting_id": 1,
          "sale_payment_id": 215336,
          "amount": 1000000
        }
      ],
      "current_summary": {
        "total_amount": 13100000,
        "effective_paid": 2000000,
        "live_due": 12100000,
        "payment_status": "Partial"
      },
      "proposed_summary": {
        "total_amount": 13100000,
        "effective_paid": 1000000,
        "live_due": 12100000,
        "payment_status": "Partial"
      },
      "fingerprint_version": "v1",
      "evidence_fingerprint": "<64-char-sha256>"
    }
  ]
}
```

---

## 2. Applying a Reviewed Correction

Apply requires **all** of the following:
- `--apply`
- `--setting=<originating_setting_id>`
- Exactly **one** `--transaction=<id|code>`
- `--actor=<numeric_user_id>`
- `--reason="<non-empty audit justification>"`
- `--expected-fingerprint=<sha256_from_preview>`

### Step-by-Step Preview -> Apply -> Verify

```bash
# 1. Preview the exact transaction and record its evidence_fingerprint
php artisan pos:repair-split-payments --setting=1 --transaction=16924 --json

# 2. Apply with the reviewed fingerprint
php artisan pos:repair-split-payments \
  --apply \
  --setting=1 \
  --transaction=16924 \
  --actor=42 \
  --reason="Invalidate inherited duplicate payment 215337 on zero-total accessory Sale 221781 per incident review" \
  --expected-fingerprint="<64-char-sha256-from-step-1>" \
  --json

# 3. Re-run preview to confirm classification is now already-repaired
php artisan pos:repair-split-payments --setting=1 --transaction=16924 --json
```

### What `--apply` Mutates vs Preserves

- **Mutates atomically (under stable ascending ID row locks):**
  - Invalidates **only** the verified erroneous `sale_payments` ID(s) (`status = INVALIDATED`, `invalidation_source = POS_SPLIT_PAYMENT_REPAIR`, `invalidation_source_id = <audit_id>`, `invalidated_by = <actor_id>`), preserving their original `id`, `amount`, and attachments.
  - Reconciles affected `sales` headers (`paid_amount`, `due_amount`, `payment_status`) via `Sale::reconcileFromActivePayments()`.
  - Persists one `pos_split_payment_repair_audits` record with `before_values`, `after_values`, `evidence_payload`, `invalidated_payment_ids`, `retained_payment_ids`, and `evidence_fingerprint`.
- **Preserves immutably:**
  - Original checkout tender, change, `pos_checkout_payments`, `pos_checkout_payment_allocations`, `response_payload`, `split_summary`, and `original_cart_snapshot`.
  - Original `pos_session_cash_events` and session cash totals.
  - Legitimate checkout-origin payments and independently traceable later collections.
  - Sale product prices, totals, inventory movements, dispatches, and HPP/cost snapshots.

---

## 3. Manual-Review Handling

When a transaction is classified as `manual-review`:
1. Inspect `blocking_reasons` and `blocking_messages` in the JSON output.
2. Common causes:
   - `HAS_POS_OR_SALE_RETURNS`, `HAS_CREDIT_APPLICATIONS`, `HAS_OWNER_PAYMENT_TRANSFERS`, `HAS_REPLACEMENT_CHAIN`: settle or reconcile the dependent return/credit/transfer history first.
   - `MISSING_CHECKOUT_PAYMENT_PROVENANCE` / `CONTRADICTORY_*`: original checkout provenance cannot uniquely prove which payment row was inherited; review accounting records manually.
   - `AMBIGUOUS_LATER_PAYMENT`: an extra active payment on the zero-allocation Sale cannot be unambiguously separated from checkout-origin posting.
3. Never bypass the classifier or manually delete `sale_payments` rows.

---

## 4. Audit Inspection & Post-Commit Recovery

### Inspect committed repair audits

```sql
SELECT id, setting_id, pos_transaction_id, pos_checkout_id, actor_id, status,
       fingerprint_version, evidence_fingerprint, invalidated_payment_ids,
       retained_payment_ids, reason, created_at
FROM pos_split_payment_repair_audits
ORDER BY id DESC;
```

### Failure & Recovery Policy

- **Failure during apply:** All invalidations, Sale header updates, and audit persistence execute inside one database transaction; any error or concurrent fingerprint drift rolls back completely with zero partial state.
- **After a committed correction:**
  - Do **not** roll back the `pos_split_payment_repair_audits` migration (its `down()` refuses to drop a non-empty audit table).
  - Application rollback must **not** reactivate invalidated erroneous payments.
  - If a committed correction ever needs reversal, handle it as a separate reviewed, audited operational action—never an automatic down migration.
