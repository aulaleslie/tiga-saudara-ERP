# Proposal

## Why

On the purchase receive form (`GET /purchases/{purchase}/receive`), replacing the native `<select required>` with the Livewire `location-search-dropdown` (which submits via `<input type="hidden" name="location_id">`) and submitting through `onclick="validateForm(this)"` (`btn.form.submit()`) removed immediate client-side missing-location feedback. Users only see the server-side error after a full POST round-trip and reload, and selecting a location afterward does not clear the red error state because `$error` is `#[Reactive]` and only set on mount.

## What Changes

- Add client-side missing-location validation to `validateForm(this)` in `Modules/Purchase/Resources/views/receive.blade.php`, collecting all client-side errors (missing location and zero quantity) together before blocking form submission.
- Add opt-in client/local error state (`$localError` + `$serverErrorDismissed`, `setClientError()`, and `displayError`) to `Modules\Setting\Livewire\LocationSearchDropdown` so client-side validation survives Livewire re-renders and selecting a location clears both client and server error displays immediately without changing the public `mount()` signature or affecting other callers.
- Keep the existing server-side `location_id.required` validation and message (`Lokasi wajib dipilih.`) unchanged as a fallback.
- Add focused feature and Livewire tests covering the server-side fallback rendering and `LocationSearchDropdown` error clearing.

## Capabilities

### New Capabilities

- `purchase-receive-location-feedback`: Immediate client-side missing-location validation and error clearing on the purchase receive form, backed by the existing server-side fallback.

### Modified Capabilities

None.

## Impact

- `Modules/Setting/Livewire/LocationSearchDropdown.php` and `resources/views/livewire/modules/setting/location-search-dropdown.blade.php`
- `Modules/Purchase/Resources/views/receive.blade.php`
- `tests/Feature/PurchaseStoreReceiveValidationTest.php` and `Modules/Setting/Tests/Feature/LocationSearchDropdownErrorStateTest.php`
- No schema, API, or permission changes; other `location-search-dropdown` callers behave unchanged unless they opt in.
