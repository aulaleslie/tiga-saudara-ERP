# Design

## Context

See proposal.md for motivation. `PosTransactionListQuery::applyKeywordSearch` groups an OR of supported fields within an AND for each deduplicated whitespace token. `PosTransactionJsonPredicateHelper::toLikePattern` lowercases tokens and escapes `!`, `%`, and `_`. Notes already exist as nullable strings of up to 1000 characters on `pos_transactions` and are displayed by the list. The service uses Laravel `paginate`, including a filtered count query. Current keyword searches broaden the default date scope to all dates.

The existing keyword regression test explicitly asserts that the note text `rahasia` does not match. That expectation must change; the neighboring barcode and serial exclusions remain valid.

## Goals / Non-Goals

**Goals:** Add note matching using the same grouping, escaping, database compatibility, and business restrictions as existing fields; keep the change small and measure its incremental cost.

**Non-Goals:** Checkout-only notes, item notes, searching arbitrary metadata, full-text infrastructure, new filters, index migrations, and changing pagination or date rules. The transaction-level note shown in the list is the search source.

## Decisions

1. Add a bound `LOWER(pos_transactions.note) LIKE ? ESCAPE '!'` alternative inside each existing token group, using the shared pattern helper. Null notes naturally do not match. This adds no joins or additional queries. A separate top-level OR would weaken business/filter restrictions and is rejected.
2. Update the Blade keyword placeholder to include `catatan`, retaining the existing `q` request and URL flow. A dedicated notes control would unnecessarily add state and alter composition semantics.
3. Retain substring matching without a new note index. Leading `%` prevents ordinary B-tree lookup for the substring predicate; full-text matching would change partial-word semantics. No latency guarantee is inferred from the small code change.
4. Extend the existing endpoint tests rather than introduce a parallel test harness. Cover notes alone, cross-field tokens, literal escaping, absent notes, historical results, business isolation, filters, and pagination totals. Keep existing identity-search tests intact.

## Risks / Trade-offs

- Additional text evaluation over all-date history increases work per token -> compare baseline and changed queries on the same representative MySQL/MariaDB dataset, including filtered count and result queries; record dataset size, query plans, repeated timing measurements, and query counts.
- Existing nested product/bundle predicates may dominate and optimizer evaluation order is not guaranteed -> measure common matches, rare note-only matches, multi-token searches, and no matches with and without an explicit date range. Do not assert that pagination bounds rows examined.
- Production-like data may be unavailable -> record that limitation and leave production-scale verification explicit rather than substituting tiny SQLite timings. Any broader search redesign requires a separate change.
- Broad OR grouping could leak unrelated records -> require business-isolation and combined-filter regression coverage for note-only matches.

## Migration Plan

Deploy the query, placeholder, and tests through the normal application release. No migration, backfill, or historical note mutation is required. Roll back the query and placeholder if needed; stored notes remain intact.
