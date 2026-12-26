# Design

## Context

See proposal.md for motivation. `SplitPosCheckoutPostingAdapter` copies the full checkout payment context and replaces `payments` only when an owner slice exists. An absent slice therefore retains the original entries; `InlinePosCheckoutPostingAdapter` creates positive payments from those entries independently of the owner header amount. Its debt status branch also marks a zero-total, zero-paid Sale unpaid. `Sale::reconcileFromActivePayments()` already classifies zero due as PAID.

POS 16924 has checkout 16515, valid payment 215336 on Sale 221780, and an erroneous payment 215337 on zero-total Sale 221781. Original tender is Rp1,000,000, total Rp13,100,000, and live due Rp12,100,000. Its persisted checkout allocation rows are both zero although split summaries allocate Rp1,000,000 to the first Sale: stored allocation rows cannot be trusted alone. The original cart explicitly overrides accessory prices to zero. Preserve these prices and cost snapshots.

Existing POS repair commands provide explicit setting/transaction scope, actor/reason, and fingerprints. `SalePayment::reduceSpecificActivePayment()` supports targeted invalidation; broad reconciliation can remove the newest legitimate collection and is unsuitable for this repair. The existing manual payment-maintenance spec's last-payment scenario says unpaid; this change adds a POS-specific zero-total settlement rule without altering general manual maintenance. Debt proportional allocation and ownership-priority behavior remain as currently established; this work fixes slice isolation rather than changing allocation priority.

## Goals / Non-Goals

**Goals:** Conserve checkout-origin applied settlement per owner and payment entry, remove inherited lists, and offer evidence-based historical correction with bounded scans and per-checkout transactions.

**Non-Goals:** Reprice gifts, redistribute bundle revenue, rebuild original receipts or session cash, delete payment history, repair return accounting, or introduce a second POS payment ledger.

## Decisions

### Explicit slices and conservation

For multi-payment groups always replace the inherited list with the allocated slice or an empty array. Preserve method, reference, stage, and attachment identity on real slices. Handle the legacy single-payment branch using its allocated scalar amount. Distinguish a legitimate empty group from an allocation failure: missing or inconsistent positive allocation must fail, rather than silently dropping payment. Before commit compare planned owner/entry allocations against actual newly created SalePayment rows using integer minor units, and persist the same authoritative allocations for new checkouts. Keep original tender and change separate. Reuse the enclosing finalization transaction and idempotency behavior. Merely hiding zero-total Sales in the display would leave an incorrect financial ledger.

### Zero-total settlement

Use zero live due as PAID for generated POS Sales, with no synthetic payment. Positive-total zero-paid groups remain UNPAID. Preserve canonical casing and return-aware settlement semantics by reusing existing reconciliation where appropriate; do not independently rewrite global status rules. Overall POS remains based on canonical reachable Sale settlement.

### Audit command and classifier

Add `pos:repair-split-payments` with default dry-run, optional `--setting`, repeatable `--transaction`, `--from`, `--to`, and machine-readable `--json`. With no selection, scan posted split checkouts across originating settings by ID chunks. Include archived reachable Sales read-only so archiving cannot hide candidates. Classify as clean, verified-repairable, manual-review, or already-repaired. Expose IDs, original amounts, relevant evidence conflicts, exact proposed invalidations, projected paid/due/status, and an evidence fingerprint. Scope counts distinguish checkouts from payments. Filters use original posting dates with documented inclusive boundaries. Report all suspect inherited payments including positive-total zero-allocation groups; do not assume all overpayments are errors.

### Evidence and eligibility

Reconstruct original payment entry identities from captured checkout payments/stages, split summary/response and checkout-Sale links, validating against original checkout total, tender/change, and available allocation evidence. Identify exact checkout-origin SalePayment IDs through persisted links and stage mappings; matching amount or date alone is insufficient. POS 16924's zero allocation rows must be exposed as an inconsistency: only corroborated original posting evidence can establish the intended allocation. Current product prices or current allocator replay cannot replace historical proof. Missing provenance, contradictory intended split values, or unknown extra payments require manual review. Accept an isolated later collection only if its independent provenance is clear and it has no dependent settlement interaction. Return/refund activity, credit application, owner transfer, replacement chains, monetary edits that invalidate reconstruction, or ambiguous invalidation histories block automatic repair. Do not guess a retained amount or invalidate all payments on a Sale.

### Apply and audit persistence

Require `--apply --setting=<origin> --transaction=<id> --actor=<id> --reason=<text> --expected-fingerprint=<hash>`; one transaction per invocation keeps fingerprint selection unambiguous. Cross-owner child Sales are resolved through the selected checkout rather than active-setting visibility. Validate actor and business scope using existing repair conventions. In a database transaction lock the checkout, linked Sales and payments in stable ID order, use the existing settlement lock conventions, reload all dependency evidence, and compare the fingerprint. Competing collection paths must share the relevant Sale locks. Reject any stale or newly dependent history.

Add an additive `pos_split_payment_repair_audits` model/migration with checkout/transaction identity, actor, reason, versioned evidence fingerprint, affected payment IDs, evidence and before/after payloads, timestamps, and a uniqueness constraint for the successful checkout correction. Use targeted full-amount invalidation through existing SalePayment semantics, with repair source and audit ID, preserving original IDs, amounts, and attachments. Reconcile current Sale headers and reproject POS settlement. Assert exact intended delta and unchanged non-target settlements before commit. Keep original checkout allocations and snapshots immutable; report historical contradictions rather than rewriting them. Audit persistence and invalidation commit together. A failed checkout leaves no success audit. Reruns report already repaired; any new unrelated anomaly requires manual review.

## Risks / Trade-offs

- Incomplete historical provenance -> report manual review instead of applying a guessed correction; the 102-checkout scan is not a promised repair count.
- Concurrent collection or return -> stable lock order, shared Sale locking, evidence revalidation, fingerprint comparison, and atomic rollback.
- Existing helpers can affect credits/transfers -> block dependent cases and test exact selected-ID invalidation.
- Historical session reports may consume active Sale payments -> verify session cash facts remain unchanged and identify report changes as corrected settlement projections.
- Broad scans can be costly -> chunk by checkout ID, eager-load owner relationships, bound output, and offer filters.

## Migration Plan

1. Deploy the posting fix, audit schema, command, and passing regression tests; no data correction runs in migrations or application boot.
2. Run the audit across historical data and retain its JSON report. Revalidate POS 16924 and the sampled POS 16777/16750 patterns before selecting verified repairs.
3. Run explicitly selected corrections using current fingerprints; rescan and compare paid/due/status and unchanged receipt/session/stock facts.
4. Roll back a failed correction automatically. After a committed correction, retain the audit schema/history; application rollback must not reactivate erroneous payments. Any reversal is a separate reviewed, audited operation, not an automatic down migration.
