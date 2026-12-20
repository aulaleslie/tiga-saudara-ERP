# Design

## Context

See proposal.md for motivation. `ApprovalManager` in `sell.blade.php` currently prompts for a reason, creates a request, then offers OTP. `applyApprovedState` refreshes the cart and presents later continuation. Quantity and row-override dialogs also collect optional reasons before this shared flow. Quantity execution closures reference mutable modal state, and cart rendering replaces button elements.

The shared `action_otp_approval.blade.php` is also used by transaction screens and return payout. `PosCartApprovalController` already accepts a nullable reason. Existing request, approval, and execution endpoints provide the necessary lifecycle; backend OTP verification remains unchanged.

Existing `pos-supervised-cart-actions` and `pos-supervisor-otp-approval` contracts require later confirmation. The deltas explicitly replace that requirement only for the selected cart OTP route. Cart-wide overrides are retired in `pos-total-price-override`; this change covers active unit-price and line-total actions only.

## Goals / Non-Goals

**Goals:** Use one route-aware UI coordinator, preserve exact approved intent across asynchronous calls, and keep queue and excluded callers compatible.

**Non-Goals:** New OTP algorithms, schema changes, permission changes, reactivation of retired actions, or a combined server approval-and-mutation endpoint.

## Decisions

### Select the route before collecting reasons

Offer `Dengan OTP` / `Tanpa OTP` when an action needs approval. For value-changing actions, capture and validate the requested value in the OTP dialog or a value-only step before verification; never display a reason first. Only the queue branch reveals existing optional reason controls. Directly authorized actions retain their current flow. Dismissing the chooser creates no request.

A separate reason screen followed by OTP was rejected because it preserves the delay this change addresses.

### Keep approval and execution endpoints separate

Create a reasonless request on entering the OTP branch and retain its ID. Show authoritative requested-change context. Submitting `Verifikasi & Jalankan` confirms that context, calls the existing approval endpoint, then calls the existing action-specific mutation endpoint with the returned token and exact approved value. The approval API remains approval-only. Report completion only after mutation succeeds and the cart is refreshed.

A new combined endpoint would expand transaction and error-handling changes unnecessarily. Separate calls have an interruption window; an approved request can remain unexecuted and must be recoverable through existing status and explicit continuation rather than silently replayed.

### Capture immutable action context

Retain request ID, action type, session, target, requested value, and an execution callback independent of DOM nodes and mutable quantity/override modal globals. Await callback completion, disable repeated submissions while running, and clear only the relevant line/action pending state after success. Use existing endpoint validation and token consumption; never substitute a new cart value when execution rejects a stale request.

### Make shared-modal behavior explicit and opt-in

Add caller-supplied context, submit label, and an awaited post-approval callback for fast cart mode. Reset these on each opening. Default shared-modal behavior stays approval-only with existing later confirmation. Gate fast mode to quantity reduction, line removal, clearing, and the two active row overrides; do not change excluded callers through a global callback default.

### Preserve fallback and cancellation

A failed verification keeps the pending request retryable and offers queue fallback. Reuse that request when switching; reason remains absent rather than creating a duplicate request just to collect one. Choosing queue initially retains the existing optional reason behavior. Closing OTP must not execute; an already-created request remains recoverable using existing pending status/cancellation controls. Failed or uncertain execution refreshes authoritative cart and request status, displays the actual result, and does not automatically resubmit.

## Risks / Trade-offs

- Shared dialog affects unrelated consumers -> Opt-in mode and regression checks for excluded callers.
- Cart render detaches controls or another modal changes global state -> Capture stable intent and resolve current controls after rendering.
- Approval succeeds but execution fails or the response is lost -> Distinguish approval from execution, reconcile authoritative status, and require deliberate recovery.
- Queue behavior accidentally changes -> Preserve its reason, pending, approved, rejected, cancel, expiry, and final-confirmation paths.
- Older specs contain inconsistent historical cart-wide override statements -> Limit this delta to active action types and preserve retirement rules.

## Migration Plan

Deploy Blade/JavaScript changes with focused tests; clear compiled views through the normal deployment process. No data migration is needed. Existing pending approvals retain the status-check and explicit continuation route. Roll back the UI changes to restore the previous multi-prompt flow; request and token storage remain compatible.
