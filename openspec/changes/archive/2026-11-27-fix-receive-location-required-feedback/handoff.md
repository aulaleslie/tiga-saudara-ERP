# Handoff — Purchase receive form: missing-location feedback not visible

## Problem

On the purchase receive form (`GET /purchases/{purchase}/receive`), a user can click **Konfirmasi Penerimaan** without choosing **Lokasi** and sees no validation feedback on the dropdown. Users previously got the browser's native "please select an item" bubble pointing at the dropdown.

## Root cause (verified)

1. **The native `required` was lost.** Before commit `4d78dbcc` ("Replace static location dropdown with Livewire search…"), the field was:
   ```html
   <select name="location_id" id="location_id" class="form-control" required>
   ```
   The browser blocked the submit and highlighted the select. The Livewire `location-search-dropdown` replaced it. That component submits through
   `<input type="hidden" name="location_id">` (`resources/views/livewire/modules/setting/location-search-dropdown.blade.php`). Hidden inputs never take part in native constraint validation.
2. **The submit bypasses native validation anyway.** The button is `type="button"` with `onclick="validateForm(this)"` (`Modules/Purchase/Resources/views/receive.blade.php` ~L227). `validateForm` checks only that the total quantity is above 0 and then calls `btn.form.submit()` (~L250-270). `form.submit()` skips constraint validation entirely.
3. **The server-side fallback works but is easy to miss.** `PurchaseController::storeReceive` returns `location_id.required` → "Lokasi wajib dipilih.". I rendered the redirected page in a scratch test and it contains:
   - a red border (`is-invalid`) and a small "Lokasi wajib dipilih." under the dropdown
   - the same message in `#validation-summary`

   This only appears after a full POST round trip and page reload. The user's view jumps back to the top of the page, and the text is `small`. In practice users don't notice it.
4. **The error stays red after a valid selection.** In `Modules/Setting/Livewire/LocationSearchDropdown.php`, `$error` is `#[Reactive]` and set only at mount. Selecting a location afterwards does not clear the error.

## Required behavior

- Submitting with no location selected is blocked on the client, before any POST:
  - the dropdown button shows the invalid state (red border, `is-invalid`)
  - "Lokasi wajib dipilih." appears directly under the dropdown
  - the dropdown is scrolled into view and focused
  - the same message is added to `#validation-summary`, together with any other client-side errors (for example the zero-quantity message), not instead of them
- Once the user selects a location, the invalid state and the message under the dropdown are cleared without a page reload.
- The server-side rule and message stay unchanged as a fallback.
- Other users of `location-search-dropdown` behave the same as now unless they opt in: adjustment create/edit, breakage create/edit, transfer, purchase return settlement, and dispatch sale.

## Suggested approach (agent may refine)

- **`receive.blade.php` → `validateForm`:**
  - collect all errors into one array instead of returning on the first one
  - read `form.querySelector('input[type=hidden][name="location_id"]').value`
  - if it is empty, push "Lokasi wajib dipilih.", mark the field invalid, and don't submit
  - render every collected message into `#validation-summary` and scroll to the first invalid field
- **Clearing the invalid state** must survive Livewire re-renders, because the component re-renders on toggle and select. Two options:
  - Preferred: add an opt-in client-side error state to the component, e.g. a `setClientError` listener or a plain `$clientError` property. Set it from JS with `Livewire.find(id).set(...)` or a dispatch, and clear it in `select()`. Clear the server `$error` on select too. Note that `$error` is `#[Reactive]`, so a top-level instance may not be able to mutate it; use a separate non-reactive property such as `$localError`, or drop `#[Reactive]` only if no parent passes it reactively (check all callers first).
  - Alternative: a wrapper element in `receive.blade.php` that is outside the Livewire root. Toggle a class/message on it, and clear it on the component's selection event or on change of the hidden input (`wire:ignore` wrapper or a `MutationObserver`).
- Don't reintroduce a `<select>`, and don't change the component's public mount signature.

## Tests

- **Feature (server fallback, keep):** `tests/Feature/PurchaseStoreReceiveValidationTest::it_rejects_receiving_with_missing_location` already asserts the session error. Add an assertion that a follow-up GET of the receive page (`from(route('purchases.receive', $purchase))->followingRedirects()`) renders "Lokasi wajib dipilih." near the dropdown and marks it `is-invalid`.
- **Livewire component:** if you add a client/local error property, add a test under `Modules/Setting/Tests/Feature/` showing that `select()` clears it and the server `$error` display. Also show that callers which don't opt in are unchanged; `LocationSearchDropdownScopeTest` already exists nearby.
- **JS behavior:** there is no JS test harness. Document a manual check instead:
  - submit with no location → blocked, red dropdown and message, no network POST
  - select a location → red state clears
  - submit with location and zero quantity → only the quantity message shows
  - submit with both missing → both messages show

## Verification

```
php artisan test --filter='PurchaseStoreReceiveValidationTest|LocationSearchDropdown'
```

Do not run migrations or destructive commands against the local MySQL database. The user will verify manually in the browser.

## Process

This is a new, separate fix, not part of `fix-receiving-after-purchase-cancellation`. Run `/opsx:propose fix-receive-location-required-feedback` using this handoff as input, then `/opsx:apply`.
