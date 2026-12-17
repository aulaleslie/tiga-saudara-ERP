# Proposal

## Why

Sales and Purchase saves can return users to a list that cannot show the document they just saved for another business. Detail pages also omit eligible actions, and current global-payment detail routes cannot display new drafts.

## What Changes

- Land successful regular Sales/Purchase create and edit flows on accessible document detail, using global context when the saved business differs from the active business, without changing the session business.
- Provide general global document inspection across lifecycle states independently of payment eligibility; preserve existing global-payment access and allocation rules.
- Expose all applicable list and existing detail actions on scoped and global detail, using consistent server-side business, permission, status, and archive checks.
- Return successful payment create/edit, dispatch, receiving, and correction operations launched from detail to their parent detail. Preserve dedicated-list return behavior and use an authorized list/home fallback when detail is unavailable after deletion or archival.
- Render company information and validate business-specific controls against the document's business.
- Limit verification to focused feature/Livewire authorization and navigation tests plus a small browser matrix. POS checkout and Sales/Purchase Returns remain outside scope.

## Capabilities

### New Capabilities

- `sales-purchase-detail-workflows`: Document detail navigation, shared action eligibility, business context, and detail-origin return paths for regular Sales and Purchases.

### Modified Capabilities

- `cross-business-purchase-sale-documents`: Replace cross-business list redirects with authorized global document detail redirects.
- `global-sales-multi-payment`: Replace unconditional suppression of non-payment detail actions with independently authorized document actions while preserving payment-only access.
- `global-purchase-multi-payment`: Apply the same independently authorized detail actions while preserving payment/projection eligibility and existing payment-only access.

## Impact

Affected areas include `SaleDetailRedirect`, `PurchaseSaveRedirect`, Sales/Purchase controllers and Livewire forms, scoped/global detail views and list action partials, payment controllers/forms, dispatch/receiving/correction flows, business authorization helpers, and focused tests. Existing global-payment URLs remain compatible; no database migration or new dependency is expected. Historical specifications that mandate list redirects or payment-only detail controls are explicitly revised by this change.
