# Tasks

## 1. General document detail and business authority

- [x] 1.1 Add reusable Sales/Purchase document-context and action-authorization helpers using existing accessible-business resolution and Super Admin behavior; verify focused authorization cases for assigned/unassigned businesses, override inspection without global-payment permission, legacy global metadata privileges, and missing action permissions.
- [x] 1.2 Add general global Sales/Purchase detail routes and reuse canonical detail data loading with document-owned company/validation context; verify draft, waiting-approval, rejected, approved, fulfilled, and archive visibility cases, with session business unchanged.
- [x] 1.3 Integrate shared presentation/action context into existing global-payment detail endpoints without changing their eligibility, route gates, history, inline metadata, or Purchase projection source restrictions; verify affected global detail inline-editor and global-payment authorization/projection cases, including payment-only users denied draft inspection.

## 2. Save redirects

- [x] 2.1 Update `SaleDetailRedirect` and `PurchaseSaveRedirect` and all existing HTTP/Livewire save call sites to choose saved scoped/global detail from persisted business context; extend nearby redirect/cross-business form tests for create, ordinary edit, draft move, independent missing-detail permission fallback, and successful follow-up GET.
- [x] 2.2 Preserve target-business/reference success feedback and validation-error form behavior; verify HTTP and Livewire saves retain the active business and no longer land on an inaccessible list or detail after authorized cross-business saves.

## 3. Sales detail action parity

- [x] 3.1 Extract/reuse Sale action eligibility across list and scoped/global detail, including existing edit modes, approval, payment/history, dispatch, attachments, dates, printing, duplication where supported, and delete/archive; verify rendered eligible actions for representative draft, waiting, approved, fulfilled/monetary-only, and archived fixtures.
- [x] 3.2 Apply document-business authority and resources to Sales detail action endpoints and their forms, preserving legacy global metadata/payment privileges and POS-originated Sale restrictions; verify an authorized cross-business operation, missing gate, unassigned business, forged context, and stale status through direct requests without unintended data/stock effects.

## 4. Purchase detail action parity

- [x] 4.1 Extract/reuse Purchase action eligibility across list and scoped/global detail, including edit modes, duplication, approval, payment/history, receiving/completion/cancellation, correction, attachments, dates, printing, and delete/archive; verify rendered eligible actions for representative lifecycle/archive fixtures and distinguish monetary edit from receiving correction.
- [x] 4.2 Apply document-business authority and resources to Purchase detail action endpoints and forms; extend focused monetary-edit/correction/attachment authorization cases and verify cross-business receiving/location validation plus denied direct requests do not mutate purchase, payment, attachment, or stock records.

## 5. Detail-origin return paths

- [x] 5.1 Introduce validated document-bound return context and carry it through relevant links, forms, Livewire state, and validation retries; verify external/unrelated return targets are rejected or ignored, context is isolated per workflow, and generated targets require current access.
- [x] 5.2 Wire single-document and global payment create/edit paths to return to their originating detail while retaining dedicated-list defaults; verify both document types, global batch starting-document selection, validation retry, and unchanged payment candidate/allocation authorization.
- [x] 5.3 Wire Sales dispatch and Purchase receiving/correction success paths to return to originating scoped/global detail; verify one focused integration case per operation, dedicated-list defaults, and unchanged AJAX/inline response contracts.
- [x] 5.4 Wire delete/archive and no-longer-accessible detail fallbacks to an authorized corresponding list or home; verify confirmation feedback, fallback permission checks, and unchanged session business.

## 6. Focused integration verification

- [x] 6.1 Run only the new/updated feature and Livewire tests plus affected existing redirect, cross-business, global-payment authorization/inline-editor, monetary-edit, and correction cases using focused Artisan filters or the argument-compatible fresh-SQLite runner; record exact commands/results in this change's `verification.md`, broadening only for failures or additional affected behavior.
- [x] 6.2 Perform a focused browser pass on Sales and Purchase action groups: one active-business save, one foreign-business draft save, one related-action return per type, and applicable delete/archive confirmation/modal behavior; record resulting routes, actual business presentation, unchanged active business, and any unavailable checks in `verification.md`.
- [x] 6.3 Validate the change with `openspec validate unify-sales-purchase-detail-workflows --strict` and review the final diff for scope, untouched unrelated changes, unchanged payment eligibility, and excluded POS/return workflows; record results alongside the focused verification evidence.

## Verification confirmation

On 2026-12-17, the user confirmed the remaining browser verification had been completed and instructed that task 6.2 be checked. See verification.md for the confirmation alongside the earlier session evidence.
