# Proposal

## Why

Supplier and payment-term menus can become invisible after Livewire updates on purchase entry, preventing users from changing selections. Sales shares the payment-term component and the customer menu uses the same vulnerable markup, so the fix must cover purchase and sales create/edit with focused browser verification.

## What Changes

- Protect Alpine-controlled dropdown menu attributes from Livewire morphing in the supplier, customer, and payment-term components, while keeping search results and selections live.
- Make explicit the existing document flow: selecting a supplier/customer applies its default term; the user can override that term for the document; saving and reopening preserves the override.
- Verify all four entry screens, including delayed updates, repeated reopening, searching, due-date calculation, and persisted selections.
- Persist the validated due date on full sales edits; authenticated acceptance exposed that the service previously saved the new term but discarded its calculated due date.
- Preserve existing lifecycle eligibility and monetary-only edit restrictions.
- Exclude the separately observed product-modal currency `$wire` error, unrelated dropdowns, framework upgrades, and broader form-state rewrites.

## Capabilities

### New Capabilities

- `purchase-sales-payment-term-selection`: Reliable counterparty and payment-term selection on eligible purchase and sales create/edit forms, including automatic defaults, document-specific overrides, and persistence.

### Modified Capabilities

None. Existing purchase tax, master-data lifecycle, quick-add, and post-fulfillment edit requirements remain authoritative and unchanged.

## Impact

- Three shared Blade templates: `resources/views/livewire/modules/people/{supplier,customer}-search-dropdown.blade.php` and `resources/views/livewire/modules/purchase/payment-term-search-dropdown.blade.php`.
- Focused verification around the four existing `tests/Feature/Livewire/*FormPaymentTermTest.php` suites and browser interaction on purchase/sales create/edit.
- `Modules/Sale/Services/SaleService.php`: include the supplied due date in full-edit persistence, preserving the saved value for callers that omit it. Existing form validation, permissions, schema, APIs, and dependencies remain unchanged.
