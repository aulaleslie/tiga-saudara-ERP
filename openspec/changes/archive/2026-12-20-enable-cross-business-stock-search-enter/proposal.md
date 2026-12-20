# Proposal

## Why

The main Pencarian field in Stok Lintas Bisnis sends live debounced Livewire requests while typing and does not execute a search when Enter is pressed. Typing should stay purely client-side draft input without network requests or loading indicators, and operators should be able to apply their keyword with Enter or Terapkan Filter.

## What Changes

- Switch the main Pencarian field from live debounced syncing to deferred `wire:model="search"` so typing does not send Livewire requests or trigger loading indicators.
- Make Enter in the main Pencarian field invoke the existing `applyFilters` action with default submission prevented.
- Ensure both Enter and clicking Terapkan Filter immediately submit the latest visible keyword (without requiring blur) together with all current draft filters and return to page one through the existing action.

## Capabilities

### New Capabilities

None.

### Modified Capabilities

- `cross-business-stock-inventory`: Require keyboard submission of the main search field with the same semantics as Terapkan Filter.

## Impact

The change targets `resources/views/livewire/reports/cross-business-stock-inventory.blade.php` and verification of its interaction with `App\Livewire\Reports\CrossBusinessStockInventory::applyFilters`. Existing filter tests in `tests/Feature/Reports/CrossBusinessStockFilterAndPaginationTest.php` provide regression coverage. No database, dependency, or API changes are expected.
