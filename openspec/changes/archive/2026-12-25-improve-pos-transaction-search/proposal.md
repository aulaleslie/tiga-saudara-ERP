# Proposal

## Why

The POS transaction list searches only transaction codes, and its prefilled date inputs silently constrain every search to today. Operators need to find historical transactions by customer, products, receipt identifiers, barcode, or serial and combine filters without unrelated criteria broadening the result.

## What Changes

- Add a partial, case-insensitive, whitespace-tokenized keyword search for transaction code, receipt number, customer name, saved/current product names and codes, and bundle/component names and codes. Every token must match somewhere within the same transaction.
- Add one exact-match `Barcode / Nomor Seri` field, separate from keyword search, covering transaction items and bundle components. Recognize captured barcodes and current primary/conversion barcodes; serial lookup uses persisted transaction history, without current-stock restrictions.
- Add customer, product, and category multi-select filters. Use OR within each selection group and AND between groups, keyword, identity, status/owner, and explicit dates. Each group may match different items in the same transaction; return the complete transaction once.
- Include category descendants using current product categories, including bundle components.
- Show today on initial browsing; keyword, identity, or customer/product/category filters search all dates unless a range is explicitly enabled. Reset restores today. Continue filtering by creation date and display it clearly.
- Adapt reporting's searchable multi-select drawer, bounded selected-value areas, fixed actions, and applied summary. Apply/Search or Enter in the keyword field commits criteria; URL state preserves applied criteria, pagination, and explicit date mode.

## Capabilities

### New Capabilities

- `pos-transaction-list-filters`: Transaction-wide filter composition, implicit/explicit date scope, report-style filter interaction, and restorable applied state.

### Modified Capabilities

- `document-list-search`: Add POS transaction tokenized keyword and separate exact barcode/serial search with bundle and historical coverage.
- `pos-transactions-list-loading`: Refine explicit apply/retry behavior to use committed criteria and preserve current status and loading guarantees.

## Impact

- `Modules/Pos/Http/Controllers/PosTransactionController.php`, `Modules/Pos/Services/PosTransactionService.php`, list-specific query/state helpers, `Modules/Pos/Routes/web.php`, and `Modules/Pos/Resources/views/transactions/index.blade.php`.
- Extend the list data endpoint and add protected filter-option lookup if existing endpoints cannot safely serve history. Reuse Eloquent relationships, persisted line metadata, and reporting category-tree behavior; no new runtime dependency or historical data rewrite is planned.
- Focused verification: POS list/search feature tests and a short browser acceptance matrix for drawer, keyboard, URL restoration, pagination, and date modes. Do not run or plan the full test suite.
- Before eventual archive, repair only the existing `pos-transactions-list-loading` main spec's document structure (Purpose/Requirements headings), preserving every current requirement and scenario; validation identified its legacy delta header as an archive blocker. This proposal does not perform that repair.
- Existing business scope, permissions, status semantics, transaction actions, checkout, and global-payment/report search behavior remain in force. Supplier filters, new reporting features, and a Livewire conversion are outside this change.
