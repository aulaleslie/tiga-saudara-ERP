# Design

## Context

See proposal.md for motivation and scope. This design is necessary because date intent, committed browser state, and SQL/JSON search must agree across several layers.

- `/pos/transactions` is Blade plus inline AJAX. Its controller prepopulates both dates with today; JavaScript sends those inputs on every request. The API currently accepts absent dates without imposing today.
- `PosTransactionService::list()` scopes by `setting_id`, ANDs status and owner, searches only `code LIKE %q%`, filters `created_at`, and paginates newest first. The response/table currently expose update time rather than creation time.
- `PosTransaction` relates to customer, completed checkout, and lines. Lines contain saved name/code, current product, conversion, serial rows, and JSON `line_meta`.
- `PosTransactionSnapshotMapper` persists captured barcode, bundle name, `bundle_items`, and `bundle_item_serials`. Components have saved product IDs/names; component codes are not guaranteed in old snapshots. Component serials can occur in item `assigned_serials` and the serial map. Search only available persisted fields and current linked products; do not invent absent snapshots or use today's bundle composition as historical membership.
- The report Blade view `resources/views/livewire/reports/sale-by-product-report.blade.php` demonstrates checkbox options, chips above inputs, selected counts, a fixed drawer footer, cancellation, and applied summary. `SaleByProductCategoryTreeResolver` already provides cycle-safe descendant expansion and path labels.
- `GlobalPaymentSearchQuery` demonstrates token AND/field OR and database-specific JSON predicates. Its public search includes additional fields and OR identity branches that do not match this contract; do not reuse that public search unchanged.
- Production uses MySQL/MariaDB; focused tests use SQLite. Existing POS scan resolution accepts primary/conversion barcodes case-insensitively and normalizes serials to uppercase trimmed values, but also checks saleability and stock, which are inappropriate for history.

## Goals / Non-Goals

**Goals:** keep one authoritative list query and request normalization path; filter before pagination; preserve loading/action guarantees; isolate new list behavior from global-payment and sell-flow searches; test observable results with small persisted fixtures.

**Non-Goals:** Livewire migration, a new search engine or dependency, transaction snapshot rewrites, current-stock checks, supplier/brand/tag filters, changed checkout/actions, or full-suite verification.

## Decisions

### 1. Normalize an additive request contract

Retain `q`, `status[]`, `owner_user_id`, `date_from`, `date_to`, `page`, and `per_page`. Add `identity` for the shared field, `customer_ids[]`, `product_ids[]`, `category_ids[]`, and `date_mode=today|all|range`. Put normalization/validation in a list-specific helper shared by page bootstrap and data requests rather than duplicated UI/server rules.

Deduplicate positive IDs, trim text, validate enum/array/date shapes, and reject invalid criteria with existing 422 error handling. Do not silently drop unknown selections into an unrestricted search. Bound input lengths and selection counts using existing filter conventions. Bind search values; treat `%` and `_` as literal input in keyword substrings and exact identity. Serial normalization uses `ProductSerialNumber::normalize()`; barcode equality follows existing case-insensitive POS handling and preserves leading zeros, punctuation, and internal spaces.

Compatibility: a legacy URL with date bounds and no mode means an explicit range, preserving the existing ability to specify one bound. A legacy bare data request retains its existing unbounded API behavior; the page always sends an explicit resolved mode. A bare page visit resolves to today. Explicit `today`/`all` modes ignore stale bounds. Invalid range dates must not become all-date queries.

Alternative considered: infer intent by comparing dates with today. Rejected because a deliberately selected today range is indistinguishable from the initial default.

### 2. Separate implicit scope from enabled range

The client tracks whether date restriction is explicitly enabled. While disabled, applying any nonempty keyword, identity, customer, product, or category criterion resolves to `all`; with none it resolves to `today`. Status/owner alone retain today's browse default. Enabling the range resolves to `range` even when both dates equal today. Preserve entered date values as draft values, but send them only in range mode.

| Action | Effective scope |
| --- | --- |
| Bare visit or Reset | Today |
| Apply keyword/identity/item/customer selection, range off | All dates |
| Apply criteria, range on | Selected range |
| Clear keyword with another historical criterion remaining | All dates unless range on |
| Remove last historical criterion, range off | Today |

Use the existing application's date/time convention and start/end-of-day creation boundaries. Add `created_at` to serialization and clearly label creation time in the list; update time can remain secondary. No change to persisted timestamps.

Alternative considered: clearing date fields automatically on search. Rejected because it loses explicit intent and makes UI/URL restoration fragile.

### 3. Compose independent transaction predicates

Introduce a focused query helper under `Modules/Pos` invoked by `PosTransactionService::list()`. Begin with existing setting scope; append a separate predicate for each token, identity group, and active filter. Conceptually:

```text
visible transaction
  AND status/owner
  AND effective creation-date scope
  AND token_1 anywhere AND token_2 anywhere ...
  AND (exact barcode anywhere OR exact serial anywhere)
  AND customer in selected customers
  AND contains any selected product
  AND contains any product in selected category trees
```

Use grouped EXISTS/whereHas or deduplicated candidate-ID subqueries, never broad top-level ORs. Product and category predicates are independent EXISTS checks: Drill + Paint category may match two different items. Count and paginate the final transaction query; retain existing descending creation order with ID as a deterministic tie breaker. Do not hydrate all historical transactions and filter in PHP, and do not join detail rows into the paginated result.

For receipt matching, keep the forward completed-checkout ID and reverse checkout transaction ID links as separate EXISTS predicates so each uses its index. In the MySQL/MariaDB bundle-product predicate, skip empty component arrays and materialize the product IDs matching the token/category/identity predicate once before correlated JSON membership checks. The unsigned-maximum LIMIT on that derived table deliberately prevents optimizer merging; it does not cap the result set. Local EXPLAIN demonstrated that the earlier correlated product scan and OR-linked receipt lookup caused long-running count queries even on about 15,000 visible transactions.

Alternative considered: one item-scoped predicate for product and category. Rejected because it excludes the user's confirmed Drill/Paint example. Separate ungrouped ORs are also wrong because they bypass customer/date/business constraints.

### 4. Search supported fields, including persisted bundles

Split keyword on Unicode whitespace, discard empty/duplicate tokens, and require every token. Each token ORs only transaction code, completed-checkout receipt number, customer name, saved/current line product names/codes, saved bundle name, and persisted/current component names/codes where available. Exclude barcode/serial attributes and unrelated payment, note, staff, or company fields.

Identity is one trimmed, untokenized value. OR exact captured barcode, current primary/conversion barcodes of represented products, ordinary line serials, and persisted component serials. Both barcode and serial hits are eligible when an identifier collides. Use the barcode/serial comparison conventions above, without sellable/stock/location/price constraints. The main keyword predicate and identity predicate are ANDed.

For bundles, use `line_meta.bundle_items[*].product_id` as historical membership, never the live bundle's current items. Join those IDs to products for current name/code/category/barcodes. Saved component names remain searchable if the product relation disappears. Missing arrays/relations are empty, not errors. Do not match numeric IDs, prices, unrelated metadata strings, or JSON key names by searching serialized JSON text.

Encapsulate field-scoped JSON scalar/array checks in a small database-aware helper: SQLite JSON iteration/extraction for tests, and supported MySQL/MariaDB JSON extraction/search/containment for deployment. Avoid requiring JSON_TABLE or a database upgrade. Validate both dialects against normal, absent/null, and bundle metadata. Avoid per-product or per-transaction SQL loops; candidate IDs remain subqueries where possible.

Alternative considered: reuse `GlobalPaymentSearchQuery::applyPosTransactionSearch()`. Rejected because its keyword includes unrelated fields and its identity OR branch can bypass keyword tokens. Reuse small neutral utilities only if it does not change other callers.

### 5. Provide protected historical selector lookups

Add a read-only `GET /pos/transactions/filter-options` route before `/pos/transactions/{transaction}`, using the same list middleware and feature gate. Accept selector type and tokenized option query; return bounded options, selected labels when restoring IDs, and `has_more`. Use the reporting convention of two characters and 25 results; do not add report bulk-select behavior in this change.

Build options from customers/products represented in transactions visible to the current business, including persisted bundle component product IDs. Category options include represented categories and their ancestors, with path labels. Option lookup is not narrowed by today's date or current stock and does not execute the full transaction list search. Selected values remain shown while searching for additional options. Preserve readable snapshot fallback labels for represented products whose current relation is missing where the ID is still usable; do not offer a category reconstructed from an absent historical category snapshot.

Alternative considered: call the sell-screen option endpoints. Rejected because they enforce stock/price/session eligibility and can hide historical matches.

### 6. Keep draft edits separate from applied state

Retain the page's existing AJAX bootstrap and request-concurrency protections. Hold committed request criteria separately from editable keyword/identity, drawer drafts, and the last successful result snapshot. Search, drawer Apply, and Enter in the keyword field run one commit path that normalizes criteria and resets page one. Applying commits request criteria even if the request subsequently fails, so retry uses those same submitted criteria. Typing or checkbox selection only changes drafts or option lookup. Pagination, retry, refresh, and post-action reloads use committed request criteria; displayed summary/URL reflect the last successful result snapshot.

Use the reporting drawer's visual pattern, adapted to Blade/JavaScript rather than importing a Livewire report component. Customer/product/category each have searchable checkboxes, removable chips above the input, and a selected count. Show the first few selected names and a count/expand control for large selections within a bounded area. Keep the footer fixed, the body scrollable, and the drawer usable at phone width and short heights. Include a clearly labeled `Batasi tanggal` toggle with range inputs. Cancel, Escape, close, or backdrop dismissal restore the prior drawer draft.

Keep keyword, identity, Cari, and Filter near the top. The compact result summary displays the committed keyword/identity, effective period, and grouped selected labels; clicking a group opens its drawer section. Render all labels as text using existing escaping. Do not show a summary describing an unapplied draft. Commit summary/URL alongside a successful data response; on failure keep prior result state identified as prior results and allow retry of the submitted criteria with a visible error, rather than silently presenting stale rows as new matches.

Alternative considered: apply on every change. Rejected because all-history tokenized searches can be expensive and the user explicitly chose Apply/Enter.

### 7. Restore canonical applied state through URL history

Serialize only committed criteria and page to the index URL, including `date_mode` so explicit today remains distinct from implicit browsing. Bootstrap controls and selected labels from validated URL state. Push history entries for successful search/page transitions and restore on `popstate`; use canonical replacement for initial normalization and reset as appropriate. Returning from details must restore the query/page, using history or a validated same-origin list return target without changing unrelated transaction flows.

On restore, keep current business and access checks authoritative; a shared URL does not widen visibility. Retain meaningful unknown/missing selected labels with validation feedback rather than clearing constraints. Canonicalize new criteria and reset to page one; pagination never reads uncommitted text.

Alternative considered: localStorage-only persistence. Rejected because refresh, sharing, and browser history would diverge.

## Risks / Trade-offs

- [All-history substring and bundle JSON searches can be costly] -> Apply explicitly, use server pagination/EXISTS, bound inputs/options, and inspect query count/plan on representative fixtures. No new search index/backfill is assumed; escalate measured production bottlenecks rather than introducing an unreviewed data projection.
- [SQLite success can conceal MySQL/MariaDB JSON differences] -> Include one focused target-engine smoke for bundle keyword, category/product IDs, and exact component serial/barcode predicates; report it as unverified if no test connection is available.
- [Current categories or barcodes change over time] -> Use current category classification as agreed; captured barcode and saved names supplement current values. Missing historical component codes cannot be reconstructed.
- [Updated report requirements are accidentally applied globally] -> Adapt presentation locally and leave report/global-payment search behavior and public helpers intact.
- [Legacy loading spec lacks main-spec structure and archive would refuse the delta] -> Plan a formatting-only repair of `openspec/specs/pos-transactions-list-loading/spec.md`: add its title and meaningful Purpose, replace the legacy delta heading with `## Requirements`, and retain all existing requirement/scenario bodies unchanged. Verify requirement inventory and strict spec validation before eventual archive. No other historical specs need cleanup for this change.
- [Pending requests display stale data or overwrite a newer search] -> Preserve the existing concurrency guard, associate responses with their submitted criteria, and verify delayed/error responses in focused browser acceptance.

## Migration Plan

No schema migration, snapshot backfill, permission change, or dependency addition is planned. Deploy controller/query/view/route changes together using the normal Laravel process and refresh compiled views/routes if cached. Existing dated links remain explicit ranges. Roll back the implementation changes together; data remains unchanged and old clients ignore new URL parameters.

Before eventual archive, complete the main loading-spec structural repair above so its modified requirement can be located. This planning workflow writes only change artifacts; the main-spec repair is a tracked future task and is not performed here.

## Focused Verification

Implementation verification is restricted to this change and directly affected behavior:

1. Extend `POSTransactionListTest` for revised bootstrap/date/serialization/validation while retaining feature-gate, setting isolation, status, and invalid-range coverage. Add `POSTransactionSearchTest` using `Support/PosTransactionFeatureTestCase` with small persisted normal/bundle fixtures; no full checkout fixture is needed for every case.
2. Cover token AND/field OR, partial identifiers, old/current names, exact identity success and fragment rejection, identity collisions, keyword+identity AND, conversion/captured barcode, component-only matches, customer/product/category composition on different items, descendants, duplicate-free pagination, absent metadata, and hidden-business nonmatches.
3. Add selector-option assertions in the focused search test: historical out-of-stock options, component membership, bounded options, restoration labels, middleware and route order.
4. Run `composer test:fresh-sqlite -- --filter='POSTransaction(List|Search|VisibilityAndMutability)Test'`. If a separately named new test class is used, include that class explicitly in this filter. Do not run or plan the full test suite or an unfiltered module suite.
5. Run a short authenticated browser check for initial today, historical search, explicit today/range, reset, Enter from keyword, drawer apply/cancel, bounded selections/footer, summary, pagination with draft edits, refresh/back/detail return, and failed/delayed request behavior. Perform the focused MySQL/MariaDB predicate smoke above when a test connection is available. Record commands and actual outcomes; do not claim acceptance that was not exercised.
