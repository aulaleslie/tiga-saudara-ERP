# Design

## Context

See proposal.md for motivation. Previously, the main input used `wire:model.live.debounce.400ms="search"` and had no Enter binding, causing live Livewire requests and loading indicators while typing and introducing a 400 ms debounce race on immediate Enter. Both existing Terapkan Filter buttons call `applyFilters`, which validates business scope, snapshots every draft filter, resets pagination with reload suppression, and loads page one. Existing feature tests cover draft/apply isolation and validation.

## Goals / Non-Goals

**Goals:** Keep typing in the main Pencarian field purely local (no Livewire requests or loading indicators), reuse the existing `applyFilters` path for both Enter and Terapkan Filter, and preserve a single result-page load while reliably submitting the latest visible text without requiring blur.

**Non-Goals:** Change selector autocomplete, serial-dialog search, matching rules, authorization, exports, or database structure.

## Decisions

- Use deferred `wire:model="search"` (without `.live` or `.debounce`) on the main Pencarian input. In Livewire v3, deferred `wire:model` binds Alpine's `x-model` synchronously to `$wire.search` on every `input` event without sending network requests, so typing never triggers Livewire commits or loading indicators, and both Enter and clicking Terapkan Filter immediately include the latest visible text without requiring blur.
- Bind `wire:keydown.enter.prevent="applyFilters"` only on the main search input so default browser submission is prevented and Enter invokes the exact same action as Terapkan Filter.
- Toggle and handle the clear (`×`) button client-side with Alpine (`x-show="$wire.search && $wire.search.length > 0"` and `$wire.set('search', '', false)`) so showing or clearing the draft keyword does not require a server roundtrip, while keeping the server `clearSearch()` method intact for compatibility.
- Preserve existing validation, applied summary, Cancel, Reset, and pagination behavior.
- Use existing focused feature tests for server behavior and keep browser verification unchecked until performed in a live browser.

## Risks / Trade-offs

- [Cancel or Reset fails to sync the input DOM] → Livewire's `wire:model="search"` reacts to server state changes from `cancelFilters()` and `resetFilters()`, and `resetFilters()` also dispatches `clear-search-inputs`. Verify both in browser checks.
- [A new handler submits twice] → Keep one Enter action (`wire:keydown.enter.prevent="applyFilters"`), prevent browser default submission, and verify a single result-page load.
- [Existing unrelated working-tree edits] → Limit implementation to the stock report view and any necessary focused verification.

## Migration Plan

Deploy through the normal application release process. No data migration is needed. Revert the input binding and any associated synchronization adjustment to roll back.
