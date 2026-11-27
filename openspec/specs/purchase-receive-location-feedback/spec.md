# purchase-receive-location-feedback Specification

## Purpose

Ensure the Purchase receive form gives immediate, clear client-side and server-side feedback when a required receiving location is not selected, and clears the invalid state as soon as a valid location is chosen.

## Requirements

### Requirement: Purchase receive form blocks missing location on the client
When a user clicks **Konfirmasi Penerimaan** on `GET /purchases/{purchase}/receive` without selecting a location, the form SHALL block submission on the client before any POST request is sent. The location dropdown button SHALL display the `is-invalid` state, `"Lokasi wajib dipilih."` SHALL appear directly beneath the dropdown and inside `#validation-summary` alongside any other client-side errors (such as zero received quantity), and the dropdown SHALL be scrolled into view and focused.

#### Scenario: Submit with no location selected
- **WHEN** the user clicks **Konfirmasi Penerimaan** with no location selected and a positive received quantity
- **THEN** no POST request is sent
- **AND** the location dropdown shows `is-invalid` and `"Lokasi wajib dipilih."` directly below it
- **AND** `#validation-summary` displays `"Lokasi wajib dipilih."`
- **AND** the location dropdown is scrolled into view and focused

#### Scenario: Submit with both missing location and zero quantity
- **WHEN** the user clicks **Konfirmasi Penerimaan** with no location selected and total received quantity equal to 0
- **THEN** no POST request is sent
- **AND** `#validation-summary` displays both `"Lokasi wajib dipilih."` and `"Minimal satu produk harus memiliki jumlah diterima lebih dari 0."`

### Requirement: Selecting a location clears the invalid state without reload
Once a valid location is selected in `LocationSearchDropdown`, any displayed client-side or mount-time server error on that dropdown SHALL be cleared immediately across Livewire re-renders without requiring a page reload.

#### Scenario: User selects a location after a validation error
- **WHEN** `LocationSearchDropdown` is displaying either a client-side error or a mount-time server `$error`
- **AND** the user selects an in-scope location
- **THEN** the `is-invalid` class and error message beneath the dropdown are cleared

### Requirement: Server-side fallback remains intact
`PurchaseController::storeReceive` SHALL continue rejecting submissions with a missing `location_id` using `"Lokasi wajib dipilih."`, and redirecting back to `purchases.receive` SHALL render `is-invalid` and `"Lokasi wajib dipilih."` on the location dropdown.

#### Scenario: Direct POST without location_id
- **WHEN** a POST to `purchases.storeReceive` omits `location_id`
- **THEN** the response redirects back with a `location_id` validation error of `"Lokasi wajib dipilih."`
- **AND** rendering the redirected receive page shows `is-invalid` and `"Lokasi wajib dipilih."` near the dropdown
