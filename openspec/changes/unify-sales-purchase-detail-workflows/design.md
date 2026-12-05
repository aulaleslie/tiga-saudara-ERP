# Design

## Context

See proposal.md for motivation. Both HTTP controllers and Livewire create/edit forms already call `App\Support\Sale\SaleDetailRedirect` or `Modules\Purchase\Support\PurchaseSaveRedirect`. Purchase redirects fall back outside the active setting; Sale detail has a `globalSalesSearch.access` bypass. Purchase ownership guards reject cross-business requests. The existing global controllers render shared detail templates with `globalMode`, but query payment-eligible, non-archived documents; they cannot serve newly created drafts.

Scoped detail and list action partials have diverged. Global detail suppresses many document controls, and some visible controls do not consistently match list authorization. Payment creation, dispatch, and receiving still contain dedicated-list redirects. Existing tests include `PurchaseSaveRedirectTest`, `SaleMonetaryEditTest`, cross-business Livewire tests, global detail inline-editor tests, and global payment authorization/isolation tests.

## Goals / Non-Goals

**Goals:** Resolve business context once per request; reuse current mutation services, policies, edit modes, and validation; align rendered actions with server authorization; preserve navigation provenance across ordinary requests and Livewire submissions.

**Non-Goals:** No session business switching, ledger/schema changes, changes to payment candidates or allocation accounting, new document lifecycle transitions, or broad authorization refactoring outside Sales/Purchase document workflows. POS checkout and return-document workflows are excluded; existing Sale restrictions for POS-originated records continue to apply.

## Decisions

### 1. Separate general detail access from payment eligibility

Add dedicated general global detail endpoints for Sales and Purchases, using the canonical shared detail presentation and loading relationships needed by scoped detail. General cross-business access uses `documents.business.override` and existing accessible-business resolution (including Super Admin behavior); it allows the authorized creator to inspect the target document without requiring global-payment permission. Same-business inspection retains existing detail gates. An independently authorized user who cannot view detail gets the current authorized list/home fallback.

Retain existing global-payment URLs and their current access, eligible-document, inline-metadata, history, and projection checks. Their detail rendering shares the action resolver and presentation with general detail. A payment-only viewer retains inspection/payment capabilities but receives no new mutation authority. Existing `globalSalesSearch.access` inspection remains compatible, including its out-of-scope POS detail behavior; do not treat that read bypass as sufficient authorization for a document mutation.

Alternative rejected: redirect every save to `*.global-payments.show` or remove its eligibility scope. Either breaks draft saves or broadens payment-only access. Alternative rejected: change the active session business temporarily, which can affect other tabs and middleware.

### 2. Resolve document authority and business context server-side

Introduce small reusable document-context/authorization helpers used by general global reads and the covered mutation endpoints. They distinguish read access, legacy global metadata/payment privileges, and general document action authority. Cross-business general mutations require accessible document business plus the existing action gate/policy and status rules; override permission is not blanket action authority. Preserve existing explicitly granted inline-metadata capabilities on payment routes.

Derive company, PKP/tax, reference uniqueness, locations, stock ownership, and other business-scoped resources from the persisted document. For draft moves, use the existing effective-business resolver and allowed-business validation, then recalculate redirect context from the saved document. Client flags and route parameters never grant access. Scope this work to endpoints reachable from covered detail actions rather than relaxing ownership guards across the application.

Alternative rejected: simply remove ownership checks or add buttons pointing to endpoints that still reject another business.

### 3. Share action eligibility between list and detail

Create per-document action descriptors or capability helpers consumed by list partials and scoped/global detail. Reuse `resolveEditMode()` and existing policies, including monetary-only edit and Purchase correction rules. Render a clear action group on detail, with existing forms/modals and confirmation behavior. Avoid copying the teleported row dropdown wholesale into the page header.

Covered actions are existing edit modes, duplication where supported, submit/approval/rejection, payment/history, dispatch/receiving and their existing detail controls, correction, attachments, date/metadata updates, printing, delete, and archive. Rendering and direct requests must agree; server checks remain authoritative when status changes after page load. Global multi-payment actions remain global multi-payment operations and retain their existing permissions and live-balance eligibility. General document access does not grant global-payment access; retain or adapt authorized single-document payment operations against the document business when the user lacks global-payment permission.

Alternative rejected: independent conditionals in each detail template, which would perpetuate current drift.

### 4. Carry constrained return context

Pass an explicit detail-origin descriptor (document type/id and approved entry context) from links through form submissions, Livewire properties, redirects, and validation retries. Validate it against the authorized workflow and generate local URLs server-side. Never accept an arbitrary return URL or rely solely on Referer/session-global state. A global multi-payment returns to its original starting document even if other invoices are allocated.

Successful ordinary document saves always resolve the saved document's effective scoped/global detail. Related payment create/edit, dispatch, receiving, and correction operations use the validated detail origin; absent an origin, existing dedicated-list behavior stays intact. Existing inline and AJAX actions keep their response contracts and refresh the current detail rather than forcing unrelated redirects. After delete/archive or loss of detail access, select an authorized corresponding list, otherwise home. No new general global list is required: use the originating authorized global-payment list where applicable or the regular authorized list fallback.

### 5. Focus verification on behavior boundaries

Extend nearby feature/Livewire suites rather than introduce a full regression project. Exercise both document types with parameterized cases where patterns permit:

| Boundary | Focused assertions |
| --- | --- |
| HTTP and Livewire create/edit | Active-business detail; foreign-business draft detail; draft move; follow redirect successfully; session business unchanged |
| Read authority | Override user without global-payment permission; payment-only viewer retains eligible access but cannot inspect drafts; inaccessible business denied; independently missing detail permission uses fallback |
| Action parity | Compare eligible action identifiers on list/scoped/global detail for draft, waiting approval, approved, partial/fulfilled, and archived fixtures; monetary-only edit and Purchase correction remain distinct |
| Mutation authority | Allowed cross-business operation succeeds against document business; missing gate, inaccessible business, forged flags, and stale status reject without side effects |
| Return provenance | Payment create/edit including global batch, dispatch, receiving, correction, validation retry, dedicated-list origin, tampered origin, delete/archive fallback |
| Compatibility | Global payment candidate eligibility, projection detail source restriction, inline metadata access, and active business remain unchanged |

Run selected `php artisan test --filter=...` suites or `composer test:fresh-sqlite -- --filter=...` only if the existing wrapper forwards arguments. Include affected existing global-payment authorization/inline-editor, redirect, cross-business form, monetary-edit, and correction tests as appropriate. Broaden only for failures or additional touched behavior. Perform a small browser smoke pass for Sales/Purchase detail action groups, confirmation/modal behavior, one same-business save and one foreign-business draft save per type, and one related-action return per type. Record exact commands/results and any browser limitations during implementation; this planning change does not claim application tests have run.

## Risks / Trade-offs

- Cross-business buttons can expose hidden session assumptions -> verify document-business resources and direct requests, not just rendered controls.
- A global payment viewer could accidentally gain workflow authority -> separate legacy payment/metadata access from general business/action authorization and cover negative requests.
- List and detail rules can drift -> consume shared action eligibility and recheck on submission.
- Return context can become an open redirect or leak between tabs -> use validated document-bound context carried in each workflow.
- Archived or moved documents may invalidate the target -> resolve fresh context and use an authorized fallback.

## Migration Plan

Deploy code and focused tests together; no data migration or permission reassignment is planned. Keep existing global-payment and scoped URLs working. Roll back the application change to restore previous navigation; persisted documents and payments require no rewrite. Update affected tests that intentionally expect cross-business list redirects and unconditional global action suppression.
