# Proposal

## Why

POS transaction TNC-TXN-2026-12-2104 completes serial A to B across owners, but the pending B to A return is blocked by `dispatch_context_mismatch`: its stored source is the original sale while B belongs to a generated replacement sale. Existing repeated-replacement requirements need explicit current-sale resolution and compatibility for pending returns created with original source references.

## What Changes

- Resolve the current customer-held serial occurrence together with its proven sale, detail, dispatch, owner and location, preserving original POS provenance.
- Use that context consistently for preview, claim checks, linked Sales Returns, receiving, replacement dispatch and owner payment allocation.
- Revalidate existing pending returns such as #254 without recreation; apply any required execution-context synchronization atomically at approval, never during preview.
- Preserve completed return history and customer charge, effective paid, debt and collection totals as value moves back to the original owner.
- Verify with focused isolated regressions and read-only local preview inspection; do not execute the real pending return as verification.

## Capabilities

### New Capabilities

None.

### Modified Capabilities

- `pos-return-serial-claim-eligibility`: Resolve a proven current fulfillment context across replacement-owner sales and safely revalidate pending returns with original source references.
- `pos-return-cross-owner-replacement`: Execute a return to an earlier owner against the current owner's sale and allocation chain without duplicating customer charges or collections.

## Impact

Targets Modules/Pos return submission, serial lineage resolution, approval preview, plan persistence and lifecycle execution, plus existing owner payment transfer services as needed. Extend nearby feature tests using isolated SQLite fixtures. No public API change, historical rewrite, automatic approval, stock repair or database migration is planned. Preserve unrelated working-tree content, including backup/.
