# Design

## Context

See proposal.md for motivation. BarcodeBatchWorkspace stores rows with quantities, defaults new rows to 1 and merges repeated selections by incrementing the existing row up to 100. The Blade input uses wire:model.live.debounce.500ms. updatedRows casts every row quantity to int and clamps it to 1–100 on every update. That demonstrably coerces an empty intermediate edit to 1. Existing tests set completed values directly, so they do not exercise the browser's editing and response timing.

The supplied 40.885-second video (WhatsApp Video 2026-12-14 at 6.02.51 PM.mp4) additionally shows 100 around 4 seconds and 12 around 7–8 seconds before a return to 1. Some sampled moments show the field and aggregate total temporarily disagreeing. The exact cause of valid-value overwrites remains unproven: browser reproduction and response/input inspection must distinguish update timing, input morphing and deployment-version differences. Do not claim the clamp alone explains the whole recording.

The workspace validates through BarcodeBatchService and submits server-rendered hidden fields only after barcode-batch-ready. BatchPrintBarcodeRequest independently enforces integer quantities 1–100 and total 200. Any editing change must preserve that validated handoff without a stale form payload.

## Goals / Non-Goals

**Goals:** Use ordinary editable quantity fields with consistent latest-value actions and explicit validation, covering both temporary empty edits and valid-value resets.

**Non-Goals:** New printer controls, changed limits, label layout changes, pricing/authorization changes, database writes or a workspace rewrite.

## Decisions

### 1. Separate editing from validation

Remove eager integer coercion/clamping from updatedRows. Preserve draft values in row state and invalidate stale previews whenever edits synchronize. Keep totals safe when draft values are blank or invalid; count only valid whole-number drafts in the provisional total and treat that total as informational while errors or unfinished edits exist. Validate raw values before any integer conversion at Preview/Print, rejecting invalid values rather than turning 0 into 1, 101 into 100 or 1.5 into 1. Use existing shared limits and validation facilities. New products still default to 1; repeated selection must not coerce an invalid draft into a valid printable count and should surface a correction error for that row.

### 2. Commit edits reliably and keep row identity stable

Prefer Livewire blur synchronization for quantity edits to avoid server-driven writes during typing. Ensure Preview/Print also flush pending model changes so an immediate click uses the value the user just typed; do not assume blur alone proves this. Keep product-based row keys and give each editable quantity control stable product identity where browser inspection shows morphing reuses stale state. Retain the existing row structure unless reproduction establishes a smaller targeted correction is insufficient.

Increasing the debounce or adding a value attribute alone is not an accepted fix: either can mask the timing issue without proving correct final state. Avoid introducing a separate JavaScript quantity store unless the existing Livewire binding cannot satisfy browser acceptance.

### 3. Keep one validated batch through print handoff

Preview, Print and form fields must reflect the same latest validated rows. The ready event must submit the corresponding updated form after the DOM is synchronized; invalid actions must clear stale successful preview state and never dispatch readiness. Preserve direct POST endpoint validation against bypassed client controls. Validate both quantity boundaries and the aggregate limit before expanding labels.

### 4. Verify narrowly at both component and browser levels

Extend BrowserBatchBarcodePrintingTest with blank-to-valid editing, valid 12/100 stability, invalid raw values, corrected input, total 200/201 and rendered payload/label counts. Preserve existing merge, row removal, business pricing and authorization coverage. Run composer test:fresh-sqlite -- --filter=BrowserBatchBarcodePrintingTest; broaden only for an actual affected dependency or failure.

Use a real browser on disposable test fixtures to reproduce the video's 100 and 12 interactions before implementation, inspecting input values, requests/responses and total during delayed updates. Then verify clear-and-pause longer than 500ms, slow typing, select-all replacement, spinner changes, repeated rapid edits, immediate Preview/Print, another row's removal and a business price refresh. Include a throttled-network pass to expose stale responses. Check the final field, settled total, preview count and print POST/document count; stub or dismiss physical printing so no labels are consumed. Record environment/version, steps, outcomes and browser evidence in verification.md. Browser evidence is required because direct component assignments do not prove the reported input issue fixed.

## Risks / Trade-offs

- Unsynchronized draft on immediate action -> verify model flush and print payload in browser, not only server state.
- Blank/non-numeric state breaks totals or merge arithmetic -> handle drafts explicitly and validate before arithmetic that accepts a count.
- Correcting only empty-input coercion misses valid resets -> reproduce video interactions and investigate response/input behavior before selecting the final binding/morph adjustment.
- Row reindexing changes binding targets -> verify surviving product identities and quantities after removal.
- Preview invalidation happens after synchronization -> never submit stale preview or hidden fields while a newer edit is pending.

## Migration Plan

Deploy view/component changes after focused tests and browser acceptance. No data migration is required. Rollback restores the previous component/view together. Do not use printer output or mutate existing product records to verify this UI fix.
