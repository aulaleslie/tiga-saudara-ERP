# Design

## Context

`LocationSearchDropdown` replaced a native `<select required>` on the purchase receive form, and `validateForm(this)` calls `btn.form.submit()`, bypassing browser constraint validation. Additionally, `$error` on `LocationSearchDropdown` is `#[Reactive]`, so selecting a location does not clear a mount-time server error.

## Decisions

### Opt-in local error state on `LocationSearchDropdown`
Keep `#[Reactive] public ?string $error = null;` and the `mount()` signature unchanged so existing callers (adjustment, breakage, transfer, purchase return settlement, dispatch sale) are unaffected. Add:
- `public ?string $localError = null;`
- `public bool $serverErrorDismissed = false;`
- `public function setClientError(?string $message): void`
- `public function getDisplayErrorProperty(): ?string` returning `$this->localError ?? ($this->serverErrorDismissed ? null : $this->error)`.

In `select()` (when an in-scope location is chosen), clear `$this->localError = null` and set `$this->serverErrorDismissed = true`. Update `location-search-dropdown.blade.php` to bind `is-invalid` and the inline error message to `$this->displayError`.

### Collect all client-side errors in `receive.blade.php`
Update `validateForm(btn)` in `Modules/Purchase/Resources/views/receive.blade.php` to collect errors into an array:
1. Check `form.querySelector('input[type="hidden"][name="location_id"]')?.value`. If empty, push `'Lokasi wajib dipilih.'`, call `setClientError('Lokasi wajib dipilih.')` on the dropdown's Livewire instance (if mounted), and immediately apply `is-invalid` + scroll/focus the dropdown trigger button.
2. Check total received quantity; if `<= 0`, push `'Minimal satu produk harus memiliki jumlah diterima lebih dari 0.'`.
3. If any errors exist, render all of them into `#validation-errors-list`, unhide `#validation-summary`, scroll to the first invalid target (location dropdown if missing, otherwise `#validation-summary`), and return without submitting.

Listen to `locationDropdownSelected` in `receive.blade.php` so selecting a location also removes `'Lokasi wajib dipilih.'` from `#validation-summary` (and hides `#validation-summary` if empty).

## Verification
- Feature test in `tests/Feature/PurchaseStoreReceiveValidationTest.php` verifying the server-side redirect renders `is-invalid` and `"Lokasi wajib dipilih."` on the receive page.
- Livewire test in `Modules/Setting/Tests/Feature/LocationSearchDropdownErrorStateTest.php` verifying `setClientError()`, `select()` clearing both client and server errors, and unchanged default behavior for non-opting callers.
- Manual browser verification checklist for client-side JS interactions (no JS test harness exists in this repo).
