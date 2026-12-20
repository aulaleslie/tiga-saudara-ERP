# Spec Delta

## ADDED Requirements

### Requirement: Main search SHALL remain draft on typing and support Enter submission
Typing or pasting in the main Pencarian field SHALL keep the keyword as local draft input without sending Livewire requests or triggering loading indicators. Pressing Enter in the main Pencarian field or clicking Terapkan Filter SHALL immediately submit the latest visible keyword (without requiring blur) and all current draft filters with the same validation and results. Successful submission SHALL reset pagination to page one and load the applied result page once.

#### Scenario: Enter applies a keyword and other draft filters
- **WHEN** the user edits the main search keyword and other draft filters and presses Enter in the main Pencarian field
- **THEN** the report applies the keyword and all current draft selections exactly as Terapkan Filter would
- **AND** the applied summary and result rows reflect those criteria

#### Scenario: Immediate Enter or Terapkan Filter after typing
- **WHEN** the user types or pastes a keyword and immediately presses Enter or clicks Terapkan Filter without blurring the input
- **THEN** the report applies the complete keyword currently visible in the input in a single submission
- **AND** no delayed synchronization reverts the applied keyword or triggers another report load

#### Scenario: Enter from a later result page
- **WHEN** the user is on a result page after page one and submits a valid keyword with Enter
- **THEN** the report returns to page one and loads the applied result page once

#### Scenario: Enter with no selected business
- **WHEN** the user deselects every business and presses Enter in the main Pencarian field
- **THEN** the report displays the same business-selection validation error as Terapkan Filter
- **AND** the previously applied report remains unchanged

#### Scenario: Empty keyword submission
- **WHEN** the user clears the main keyword and presses Enter or clicks Terapkan Filter with valid draft filters
- **THEN** the report applies those filters without a keyword restriction

#### Scenario: Typing remains local draft without network requests
- **WHEN** the user edits the keyword without pressing Enter or clicking Terapkan Filter
- **THEN** no Livewire request is sent and no loading indicator is triggered
- **AND** the currently applied report remains unchanged
- **AND** Cancel and Reset continue to restore or clear the draft keyword accurately
