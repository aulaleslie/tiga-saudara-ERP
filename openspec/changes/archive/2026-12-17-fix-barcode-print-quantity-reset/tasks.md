# Tasks

## 1. Stable quantity editing

- [x] 1.1 Reproduce 100/12 resets and clear-and-pause behavior in the current barcode workspace using disposable browser fixtures; inspect input state, Livewire updates and totals to distinguish coercion from valid-value overwrites, and record baseline/version plus targeted findings in verification.md before choosing the final binding adjustment.
- [x] 1.2 Replace eager quantity clamping with draft-preserving updates and safe provisional total/merge handling in BarcodeBatchWorkspace; extend BrowserBatchBarcodePrintingTest for default 1, blank pause then valid entry, valid 12/100 retention, invalid drafts without arithmetic failures and existing duplicate-product behavior, verifying focused cases pass.
- [x] 1.3 Adjust quantity synchronization and stable input identity in the Blade workspace so typing and row updates cannot restore stale values; verify in browser that 12/100 remain after waiting, rapid edits and row removal, and record the results in verification.md.

## 2. Latest-value validation and print handoff

- [x] 2.1 Validate raw draft quantities before conversion or label expansion at Preview and Print, preserving existing endpoint enforcement; add focused cases for blank, 0, negative, fraction, non-numeric and 101, correction to 12, and total 200/201, verifying clear errors and no readiness event or successful stale preview on invalid input.
- [x] 2.2 Ensure immediate Preview/Print flushes the newest edit and submits the same validated batch after form synchronization; verify focused label-count/payload assertions and browser clicks immediately after typing 12/100, with identical field, settled total, preview and resulting print-document counts.

## 3. Focused acceptance

- [x] 3.1 Run composer test:fresh-sqlite -- --filter=BrowserBatchBarcodePrintingTest and record exact results in verification.md; broaden only for concrete failures or additional affected behavior, preserving authorization, selected-business pricing, merging, label layout and batch limits.
- [x] 3.2 Complete the browser matrix from design.md using disposable fixtures, including slow typing, clear-and-pause over 500ms, select-all, spinners, delayed responses, immediate actions, another row's removal and business-price refresh; record browser/environment and evidence that 100/12 no longer reset and final preview/print counts agree, without consuming physical labels or modifying existing product records.
- [x] 3.3 Run openspec validate fix-barcode-print-quantity-reset --strict and review the final diff; verify changes are scoped to quantity behavior and tests/evidence, with no unrelated implementation or open-change modifications.
