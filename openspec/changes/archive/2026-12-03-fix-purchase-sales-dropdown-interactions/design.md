# Design

## Context

See proposal.md for scope. Purchase and sales forms use the same payment-term Livewire component, with separate supplier/customer components that use the same menu pattern: `x-cloak`, `x-show`, and an entangled open property. Their reactive error props cause child refreshes during parent commits. Global `[x-cloak] { display: none !important; }` styling is intentional initial-load protection.

Exploration used the public recording at https://jam.dev/c/a3a9fab2-2023-4e48-b188-5f59ed62f6e6 and replayed its captured purchase responses with the installed Livewire JavaScript. Repeated selections and bundled updates restored `x-cloak` to the supplier menu. The reproduced state was `isOpen=true`, `display=none`, `x-cloak` present. Removing only the cloak restored visibility immediately. A temporary response/initial-markup patch adding `wire:ignore.self` to menu containers prevented the freeze in the same replay and allowed the payment-term menu to reopen afterward. This evidence proves the purchase replay failure and candidate boundary; it is not a claim that all four authenticated application pages have already passed browser acceptance.

The existing four form handlers apply supplier/customer defaults, accept `payment-term-changed`, calculate due dates, and persist the document's chosen term. Submit-time default fallback is used only when no term is set. Edit initialization loads the document's saved term. Authenticated acceptance subsequently exposed that `SaleService::updateSale()` omitted `due_date` from its update array, despite the form supplying it. This requires a persistence correction, not a change to date-calculation rules.

## Goals / Non-Goals

**Goals:** Give Alpine ownership of menu visibility attributes while preserving Livewire ownership of result contents, search state, selection labels, and existing events. Verify the user journey on purchase create/edit and sales create/edit with a bounded test matrix.

**Non-Goals:** Change the open-state protocol, event names, framework version, schema, payment-term eligibility, or edit permissions; refactor other dropdowns; fix the independent product-modal `$wire.$watch` error. Existing monetary-only locks remain intentional.

## Decisions

### Protect only each dropdown menu container

Add `wire:ignore.self` to the element carrying `dropdown-menu`, `x-cloak`, and `x-show` in:

- `resources/views/livewire/modules/people/supplier-search-dropdown.blade.php`
- `resources/views/livewire/modules/people/customer-search-dropdown.blade.php`
- `resources/views/livewire/modules/purchase/payment-term-search-dropdown.blade.php`

In the installed Livewire implementation this skips attributes on that element while continuing to morph its children. Alpine can still remove the initial cloak and control visibility; Livewire can still replace search results. Keep the directive away from the component root and do not use full `wire:ignore`, which would freeze result contents.

Alternatives: Removing `x-cloak` loses initial hidden-menu behavior. A local-only open-state rewrite changes the interaction protocol unnecessarily. Framework upgrades broaden compatibility risk. The menu-level protection is supported by the replay and limits the change to the affected attributes.

### Preserve document defaulting and override handlers

Keep `select`, supplier/customer events, `setPaymentTerm`, and `payment-term-changed` intact. An explicit change to another counterparty applies its default again; unrelated form updates do not count as counterparty changes. Document overrides must not update supplier/customer master data. Retain current Custom/manual due-date behavior and existing inactive-reference rules.

### Use focused, behavior-based verification

Authenticated local verification on 2026-12-03 completed the four-screen matrix. An opt-in test in the same browser file additionally reproduces the persistent freeze on the real application: response interception removes only menu-level protection inside the test browser, then repeats delayed date/term updates and reopening. The original markup leaves an open menu invisible; the unmodified fixed markup stays visible. No server templates or mutation-observer behavior are changed for that comparison. Set `ERP_BROWSER_URL`, `ERP_BROWSER_EMAIL`, and `ERP_BROWSER_PASSWORD` to run it; without the URL only the synthetic test runs. Credentials and recorded application payloads are not stored in the repository.

1. Add a bounded browser regression that exercises the restored-cloak failure through real Livewire updates, demonstrates failure before the template fix and success afterward, and verifies visibility plus interaction rather than only a PHP boolean or markup string. Use deterministic local fixtures; do not require Jam availability or copy recorded private payloads into the repository.
2. Verify menu contents still update: reopen, search, change the selected counterparty/term, clear or replace the search, and close outside. Check that closed menus remain hidden on initial load.
3. Run the existing four `tests/Feature/Livewire/{PurchaseCreateFormPaymentTermTest,PurchaseEditFormPaymentTermTest,SaleCreateFormPaymentTermTest,SaleEditFormPaymentTermTest}.php` suites. Extend them only for missing default-then-override, unrelated-update, and saved-override behavior; do not duplicate their existing date cases.
4. On each of the four real entry pages use counterparty A with a known term, override it, trigger another form update, save with valid existing fixtures, and reopen. Also switch to counterparty B and verify its default can be overridden again. Repeat the interaction portion with approximately 400 ms latency; 600-1000 ms responses or equivalent deterministic delays must overlap updates.

Focused PHP command:

```sh
php artisan test --filter='(PurchaseCreateFormPaymentTermTest|PurchaseEditFormPaymentTermTest|SaleCreateFormPaymentTermTest|SaleEditFormPaymentTermTest)'
```

Exploration baseline: 26 passed, one purchase-edit manual-date assertion failed because actual state was a Carbon date object while the assertion expected a date string. Record this separately from the dropdown regression. If encountered during apply, establish whether it remains the same date/type mismatch; do not change date semantics to make this UI fix pass. Report unresolved failures explicitly.

For create persistence, reuse existing valid cart/product setup and submit routes; for edit use a document eligible for full editing. Record actual browser coverage separately from component tests and replay coverage. Include a narrow check that monetary-only forms still expose read-only fields. No full ERP test sweep, browser framework migration, or benchmark suite is required for this template fix unless a new failure justifies it.

### Persist the due date already supplied by full sales edits

Add `due_date` to the service's existing full-edit update array, using the supplied value and retaining the current value if the caller omits it. Do not recalculate dates in the service: that would overwrite legitimate Custom dates. The regression starts with a 30-day saved due date, selects COD through the real edit component, saves, and checks the reloaded due date as well as term and unchanged customer default. It fails before this correction and passes afterward. The authenticated sales-edit draft also retained the corrected 15-day term and due date after save/reopen. Related due-date adjustment and monetary-only suites verify the existing authorization and correction workflows remain intact.

## Risks / Trade-offs

- Attribute protection could hide future server-driven menu-attribute changes -> keep it on the menu only and verify search, selection, closing, initial hiding, and displayed labels.
- A PHP-only test passes while the browser menu is invisible -> require DOM/computed-visibility and user-interaction evidence after updates, including delayed responses.
- Shared components can affect contexts outside these four pages -> leave their public API unchanged and inspect the final diff for unintended shared behavior changes.
- The separate product-modal initialization error can appear during browser verification -> record it without attributing it to this change or expanding implementation scope.

## Migration Plan

No data migration or dependency change. Deploy the three Blade changes through the existing release process and refresh compiled views if the deployment caches them. Rollback reverts those template changes and refreshes compiled views. Save/reopen verification uses test or staging documents rather than modifying production transactions.
