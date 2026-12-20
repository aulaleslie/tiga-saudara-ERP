# Tasks

## 1. Enable and verify keyboard submission

- [x] 1.1 Switch the main Pencarian input to deferred `wire:model="search"` (no live requests or loading indicators while typing), bind `wire:keydown.enter.prevent="applyFilters"`, and keep the clear button client-side so typing/clearing stays draft until Enter or Terapkan Filter is triggered.
- [x] 1.2 Run `php artisan test --filter=CrossBusinessStockFilterAndPaginationTest` and `php artisan test --filter=CrossBusinessReportPerformanceAndModeTest`; confirm draft isolation, business validation, pagination reset, and bounded report loading remain covered and pass. Add focused behavioral coverage only if a changed server behavior lacks coverage.
- [x] 1.3 Verify the browser interaction manually or in a browser harness:
  - Verification: User confirmed local testing passed on 2026-12-20.
  - Typing or pasting in Pencarian sends no Livewire requests and shows no loading indicators.
  - Immediate Enter after typing or pasting applies the complete keyword in a single report-page load.
  - Clicking Terapkan Filter immediately after typing or pasting applies the latest text without requiring blur.
  - Submitting with other draft filters, from a later page (resets to page 1), with an empty/cleared keyword, and with no businesses selected matches expected behavior.
  - Cancel and Reset restore or clear the draft keyword accurately.
