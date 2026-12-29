# Purchase Pricing Consistency & Deployment Notes

## Supported Entry-Point Parity

All supported Purchase creation and editing entry points share the same decimal-safe pricing contract (`Modules\Purchase\Services\PurchaseLinePricingCalculator` + `Modules\Purchase\Services\PurchaseNormalizer`):

- **Livewire Create (`CreateForm` + `ProductCart`)**: Supports reciprocal `manual_unit_price` and `manual_line_total` edits, immutable `cart_line_id` targeting, and awaited child-cart commit with `expectedCartRevision` verification before saving.
- **Livewire Full / Approved Edit (`EditForm` + `ProductCart`)**: Uses the same cart commit/revision contract while preserving unchanged historical rows verbatim via persisted detail baselines.
- **Livewire Received / Partial-Received / Global / Consignment Monetary Edit (`EditForm` + `PurchaseMonetaryEditService`)**: Persists complete commercial snapshots (`entered_unit_price`, `unit_price`, `price`, `entered_product_discount_amount`, `product_discount_amount`, `sub_total`, `product_tax_amount`, `tax_id`, `pricing_source`) in place using the locked document's trusted `is_tax_included` and business PKP status, without modifying protected execution, receipt, stock, product-cost, or payment records.
- **Alternate Alpine Creation (`/purchases/create-alpine` -> `PurchaseController::store`)**: Submits whitelisted `pricing_intent` (`automatic`, `manual_unit_price`, `manual_line_total`) and `manual_line_total` using supported fractional quantities. Legacy payloads omitting `pricing_intent` retain `automatic` server-side recalculation. Derived totals, tax allocations, and conversion factors are always computed server-side.
- **Duplication, Detail, and Print**: Consume persisted normalized values directly without repairing or mutating source documents on read.

## Deployment & In-Flight Cart Handling

- **Deploy backend PHP and built Vite frontend assets together** (`npm run build`).
- **In-flight carts**: Existing browser sessions opened before deployment may hold carts without the new revision/line-identity contract. If a parent Save submits a stale or missing cart revision, the server rejects the save cleanly and prompts the user to refresh/retry rather than persisting stale values.
- **No historical repair or data migration**: This release contains **no database migration, no backfill script, no bulk correction command, and no cost-replay step**. Existing persisted Purchases remain unchanged as stored until an authorized user explicitly reprices an eligible row.
- **Rollback**: Roll back code and built frontend assets together if needed. Rollback does not rewrite Purchases created or explicitly edited after deployment.
