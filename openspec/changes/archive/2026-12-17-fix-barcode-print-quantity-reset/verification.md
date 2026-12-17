# Verification — `fix-barcode-print-quantity-reset`

## Environment & Baseline

- **Baseline commit:** `cc915354`
- **PHP:** `8.2.36`
- **Livewire:** `v3.0.5`
- **Browser:** Headless Google Chrome `Chrome/159.0.8154.58` via Chrome DevTools Protocol (CDP)
- **Fixture setup:** Disposable SQLite database migrated fresh and seeded with isolated test operator (`barcode-operator@fixture.test`), two businesses (`Fixture Business A`, `Fixture Business B`), and three disposable products (`Fixture Alpha`, `Fixture Beta`, `Fixture Gamma`). No existing database or product records were modified, and no physical print dialog was triggered.

## Task 1.1 — Baseline Browser Reproduction Findings

Running the baseline workspace (`wire:model.live.debounce.500ms="rows.{{ $index }}.quantity"` + eager `(int)` clamping in `BarcodeBatchWorkspace::updatedRows()`):

| Case | Observed Input `.value` | Observed `[data-testid="total-labels"]` | Diagnosis |
| --- | --- | --- | --- |
| Initial add (`Fixture Alpha`) | `"1"` | `"1"` | Expected default quantity 1. |
| Clear and pause 800ms (`""`) | `""` → `"1"` | `"1"` | **Eager coercion:** `updatedRows()` casts `""` to `0` and clamps to `1`, writing `1` back to the active input. |
| Clear, pause 510ms, then type `100` | `"100"` → `"1"` (settled) | `"1"` (settled) | **Valid-value overwrite:** In-flight debounced `""` update returns coerced `1` from the server and overwrites `"100"` back to `"1"`. |
| Direct select-all `100`, wait 1000ms | `"100"` | `"100"` | Survives only when no prior `""` update is in flight. |
| Direct select-all `12`, wait 1000ms | `"12"` | `"12"` | Survives only when no prior `""` update is in flight. |
| Throttled (350ms latency) clear → pause 520ms → type `12` | `"12"` → `"1"` (during in-flight) → `"1"` (settled) | `"12"` → `"1"` → `"1"` | **Valid-value overwrite under latency:** Stale coerced response for `""` overwrites `"12"` back to `"1"` and settles at `"1"`. |

### Conclusion for Implementation

1. Removing eager clamping from `updatedRows()` eliminates server-side `"" → 1` coercion, preserving draft values during editing.
2. Switching the quantity input from `wire:model.live.debounce.500ms` to `wire:model.blur` (with stable `wire:key="barcode-quantity-{{ $row['product_id'] }}"` on the input) prevents background server-driven writes while typing.
3. Because `wire:model.blur` defers syncing until blur/change, clicking **Pratinjau Batch** or **Cetak Batch** immediately after typing will naturally blur the input or flush pending Livewire model updates — we will explicitly verify and ensure immediate clicks flush the newest value before `preview()` / `print()` runs and before `#barcode-batch-print-form` submits.

## Task 3.1 — Focused PHPUnit Verification

Command:
```bash
composer test:fresh-sqlite -- --filter=BrowserBatchBarcodePrintingTest
```

Result:
- **Tests:** `92 passed (420 assertions)`
- **Duration:** `29.93s`
- Covers: default quantity `1`, blank draft pause then valid entry, `12`/`100` retention, invalid drafts (`""`, `0`, `-1`, `1.5`, `abc`, `101`) without arithmetic failures, duplicate-product merge without coercing invalid drafts, raw draft rejection at Preview & Print (clearing stale preview and never dispatching `barcode-batch-ready`), correction to `12` with matching hidden form payload, batch total `200` allowed / `201` rejected, and all existing authorization, selected-business pricing, merging, SKU truncation, symbology, and endpoint validation tests.

## Tasks 1.3, 2.2 & 3.2 — Post-Fix Browser Verification Matrix

Environment: Headless Google Chrome `Chrome/159.0.8154.58` via CDP against disposable SQLite fixture server (`http://127.0.0.1:8099`), `#barcode-batch-print-form` submission intercepted so no physical labels or print dialogs were triggered.

| Scenario | Input `.value` | Settled Total | Preview / Print Evidence | Status |
| --- | --- | --- | --- | --- |
| Initial add (`Fixture Alpha`) | `"1"` | `"1"` | — | PASS |
| Clear and pause > 500ms (800ms) | `""` | `"1"` (provisional) | Did not reset to `"1"` | PASS |
| Slow typing `"1"` → 600ms → `"10"` → 600ms → `"100"` | `"100"` | `"100"` | Retained `"100"` | PASS |
| Select-all replacement to `"12"` | `"12"` | `"12"` | Retained `"12"` | PASS |
| Spinner `stepUp()` | `"13"` | — | Incremented cleanly | PASS |
| Repeated rapid edits (`""`, `100`, `""`, `12`, `50`, `12`) | `"12"` | `"12"` | Settled at `"12"` | PASS |
| Throttled network (350ms latency): clear → pause 550ms → `"12"` | `"12"` | `"12"` | No reset to `"1"` | PASS |
| Immediate **Pratinjau Batch** click after typing `"12"` | `"12"` | `"12"` | `Pratinjau (12 label)`, 12 rows | PASS |
| Immediate **Cetak Batch** click after typing `"100"` | `"100"` | `"100"` | `Pratinjau (100 label)`, form `items[0][quantity]="100"`, POST document `<svg` count = `100` | PASS |
| Another row's removal (remove row 0, keep Beta=12, Gamma=7) | Beta `"12"`, Gamma `"7"` | `"19"` | Surviving rows retained exact quantities | PASS |
| Business-price refresh (switch Business A → Business B) | Beta `"12"`, Gamma `"7"` | `"19"` | Surviving rows retained exact quantities | PASS |
