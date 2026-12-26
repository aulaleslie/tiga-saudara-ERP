# Proposal

## Why

Operators can see notes in the POS transaction list but cannot find transactions using those notes. Include notes in the existing keyword search so operational details such as delivery instructions can locate historical transactions.

## What Changes

- Include the transaction's persisted note in case-insensitive partial keyword matching, retaining AND across words and OR across supported fields per word.
- Mention notes in the existing keyword input placeholder.
- Preserve existing business visibility, filters, historical date behavior, pagination, and exact barcode/serial search.
- Reuse the current query and escaping helper without new joins, search requests, database migrations, or search infrastructure; document performance verification for representative historical searches.

## Capabilities

### New Capabilities

None.

### Modified Capabilities

- `document-list-search`: Extend POS transaction keyword search to include the transaction-level note and advertise that support in the keyword control.

## Impact

Implementation targets `Modules/Pos/Services/PosTransactionListQuery.php`, `Modules/Pos/Resources/views/transactions/index.blade.php`, and focused coverage in `Modules/Pos/Tests/Feature/POSTransactionSearchTest.php` (plus existing list-render tests as appropriate). The existing `q` API and URL state remain compatible. No schema or dependency changes are planned. Leading-wildcard matching still requires text evaluation across eligible history; production-scale latency is unmeasured.
