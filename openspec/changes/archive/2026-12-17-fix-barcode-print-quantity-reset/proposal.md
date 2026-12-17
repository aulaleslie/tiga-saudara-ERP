# Proposal

## Why

The Print Barcode quantity field can return to 1 during editing, making ordinary quantity changes unreliable. The supplied video shows quantities 100 and 12 being entered and totals updating before the field returns to 1; fixing empty-input coercion alone is not sufficient acceptance evidence.

## What Changes

- Keep new-product quantity at 1 and preserve valid user-entered quantities through reactive updates.
- Permit a temporary empty field during editing without restoring 1 automatically.
- Reject invalid quantities at Preview and Print with clear feedback; preserve whole-number limits of 1–100 per product and 200 per batch.
- Ensure the visible quantity, settled total, preview labels and submitted print document use the same latest values, including immediate clicks after typing.
- Verify the reported 100/12 reset interactions in a browser alongside focused component and endpoint tests.

## Capabilities

### New Capabilities

None.

### Modified Capabilities

- `browser-batch-barcode-printing`: Specify stable quantity editing and consistent latest-value validation across workspace, preview and print.

## Impact

Targets BarcodeBatchWorkspace, its Blade view and browser print handoff, with focused BrowserBatchBarcodePrintingTest coverage. Existing BarcodeBatchService and BatchPrintBarcodeRequest remain authoritative validation boundaries. No schema change, printer layout redesign, business-price policy change or dependency addition is planned.
