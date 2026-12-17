# global-sales-multi-payment Specification

## Purpose
TBD - created by archiving change add-global-sales-multi-payment. Update Purpose after archive.
## Requirements
### Requirement: Global sales payment navigation and authorization
The system SHALL expose an operational menu named `Pembayaran Penjualan Global` under the Sales menu and SHALL protect its list, detail, history, payment-form, and submission routes with sales-payment permissions.

#### Scenario: Authorized user sees the operational workspace
- **WHEN** an authenticated user has `salePayments.global.access`
- **THEN** the Sales menu contains `Pembayaran Penjualan Global`
- **AND** the menu links to the global sales-payment list

#### Scenario: Unauthorized user cannot discover or access the workspace
- **WHEN** an authenticated user does not have `salePayments.global.access`
- **THEN** the menu is hidden
- **AND** direct requests to global list, detail, history, form, and submission routes are forbidden

#### Scenario: Payment submission requires create permission
- **WHEN** a user has `salePayments.global.access` but does not have `salePayments.create`
- **THEN** the user can view the global list, read-only detail, and payment history
- **AND** create-payment actions are hidden
- **AND** direct form and submission requests are forbidden

### Requirement: Payment-focused global sales list
The system SHALL provide a sales-payment list using the established sales table behavior while querying eligible sales across all settings.

#### Scenario: List is independent of the active setting
- **WHEN** an authorized user opens `Pembayaran Penjualan Global`
- **THEN** eligible sales from every `setting_id` can be listed
- **AND** the active session setting does not restrict the results

#### Scenario: Eligible paid and payable sales are listed
- **WHEN** the global list is queried without a selected summary card
- **THEN** it contains non-archived sales whose exact status is `APPROVED`, `DISPATCHED PARTIALLY`, `DISPATCHED`, or `RETURNED PARTIALLY`
- **AND** both sales with a positive current live outstanding balance and fully paid sales with a live outstanding balance less than or equal to zero are listed
- **AND** draft, waiting-approval, rejected, fully `RETURNED`, and archived sales are excluded

#### Scenario: Summary card filters refine the selected list
- **WHEN** a user selects the outstanding, overdue, or paid summary card while other global list filters are active
- **THEN** the table retains the active business, document-date, and text-search filters
- **AND** the outstanding card lists only eligible sales with a positive current live outstanding balance
- **AND** the overdue card additionally lists only eligible sales whose due date is before today
- **AND** the paid card lists only eligible fully paid sales that have an active payment within the displayed recent 30-day period

### Requirement: Global sales payment summaries
The system SHALL provide payment-focused summary cards based on eligible sales across all settings.

#### Scenario: Outstanding and overdue summaries use live balances
- **WHEN** global summary cards are rendered
- **THEN** outstanding and overdue counts and totals use eligible sales and their positive live outstanding balances across all settings

#### Scenario: Recent collection summary uses active payments
- **WHEN** the recent collection card is rendered
- **THEN** it uses active sale payments in the defined recent period for eligible sales across all settings
- **AND** invalidated payments are excluded

#### Scenario: Summary filter updates the global list
- **WHEN** a user selects an outstanding, overdue, or recently paid summary
- **THEN** the global table applies the corresponding cross-setting payment filter

### Requirement: Dedicated cross-setting read-only sale inspection
The system SHALL provide dedicated global detail and payment-history contexts that match the normal sale detail presentation, permit existing inline metadata updates and independently authorized document actions, and do not apply the active session setting restriction.

#### Scenario: User opens a sale belonging to another setting
- **WHEN** an authorized user opens a base-eligible paid or payable sale whose setting differs from the active session setting
- **THEN** the global detail displays the sale and related dispatch, attachment, and payment information using the normal sale detail presentation
- **AND** the page presents company and validation context from the sale's actual setting

#### Scenario: Authorized user edits inline sale metadata globally
- **WHEN** a user has `salePayments.global.access` and `sales.edit` and views a non-archived sale through global detail
- **THEN** the existing inline editors for tax invoice number and sale note are available
- **AND** a saved value updates the viewed sale even when its setting differs from the active session setting

#### Scenario: Global access alone does not grant inline editing
- **WHEN** a user has `salePayments.global.access` but lacks `sales.edit`, or the viewed sale is archived
- **THEN** tax invoice number and sale note remain visible but read-only
- **AND** a direct or tampered inline update request is forbidden

#### Scenario: Unrelated sale mutations remain unavailable
- **WHEN** a global-payment viewer lacks independent document-business access or the required document action permission
- **THEN** unrelated sale mutation controls remain absent and direct requests are denied
- **AND** existing separately authorized inline metadata and payment capabilities remain available

#### Scenario: Sale actions require independent document authority
- **WHEN** an authorized user views a sale through the global detail route
- **THEN** full update, approval, dispatch, archive, delete, duplication, and attachment-management controls are available only with the corresponding document-business access, action permission, and lifecycle eligibility
- **AND** global-payment access alone grants none of those additional capabilities
- **AND** payment creation is available only when the sale has a positive current live outstanding balance and the user has `salePayments.create`
- **AND** a fully paid sale remains inspectable but cannot open or submit a new payment

#### Scenario: Global detail payment action opens multi-payment form
- **WHEN** an authorized user selects the payment action from a payable global sale detail
- **THEN** the system redirects to the same customer multi-payment page used by the global list action
- **AND** the viewed sale becomes the starting sale

#### Scenario: Normal sale routes remain setting-scoped
- **WHEN** a user requests an existing normal sale-detail or inline-edit context for a sale outside the active setting
- **THEN** the normal ownership behavior remains in force
- **AND** global payment access is granted only through dedicated routes protected by `salePayments.global.access`

#### Scenario: Detail-origin global payment returns to the sale
- **WHEN** an authorized user successfully submits a global multi-payment form launched from a sale detail
- **THEN** the response returns to the originating sale detail in its authorized scoped or global context
- **AND** other allocated sales do not replace the return target

### Requirement: Customer multi-invoice monetary payment interface
The system SHALL present a customer-based form for allocating one monetary payment across eligible sales.

#### Scenario: Shared payment fields are displayed
- **WHEN** an authorized user opens the form from an eligible starting sale
- **THEN** the page displays the customer as read-only, payment date, reference, payment method, memo, one optional attachment, allocation total, cancel, and save controls

#### Scenario: Candidate invoices use exact customer identity
- **WHEN** the allocation form loads
- **THEN** it lists eligible sales with the starting sale’s exact `customer_id` across all settings
- **AND** each row displays sale reference, setting or company context, due date, total, live outstanding balance, and editable monetary allocation
- **AND** available POS receipt or transaction identifiers are displayed for POS-originated sales

#### Scenario: Initial allocation selects the starting sale
- **WHEN** the form first loads
- **THEN** the starting sale defaults to its full live outstanding balance
- **AND** all other candidates default to zero
- **AND** the displayed total equals the sum of positive allocations

#### Scenario: Ineligible starting sale is rejected
- **WHEN** the requested starting sale has another lifecycle status, is archived, or has no positive live outstanding balance
- **THEN** the system does not render a payable allocation form
- **AND** no payment is created

### Requirement: Global workflow excludes customer credit
The system MUST process only monetary payment-method allocations and MUST NOT apply customer credit through the global workflow.

#### Scenario: Form does not offer customer credit
- **WHEN** the global allocation form is rendered for a customer with open credits
- **THEN** customer-credit balances and selectors are not displayed

#### Scenario: Submission creates no credit applications
- **WHEN** a valid global monetary payment is submitted
- **THEN** no `SalePaymentCreditApplication` is created
- **AND** no `CustomerCredit` balance or status is changed

#### Scenario: Existing single-sale credit workflow remains available
- **WHEN** an authorized user uses the existing single-sale payment flow
- **THEN** its existing customer-credit behavior remains unchanged

### Requirement: Server-authoritative allocation validation
The system MUST validate submitted allocations against current locked sale and active-payment data rather than trusting rendered balances or client metadata.

#### Scenario: Customer mismatch or changed eligibility rejects the batch
- **WHEN** a submitted sale belongs to another customer, is archived, has a status other than `APPROVED`, `DISPATCHED PARTIALLY`, `DISPATCHED`, or `RETURNED PARTIALLY`, or becomes fully paid
- **THEN** the complete submission is rejected
- **AND** no selected sale is partially settled

#### Scenario: Fully returned sale is rejected even with a legacy positive balance
- **WHEN** a submitted sale has exact status `RETURNED`
- **THEN** the complete submission is rejected regardless of its stored or live balance
- **AND** no sale payment is created

### Requirement: Canonical live sales balance
The system SHALL derive global eligibility and reconciliation from canonical active settlement data and SHALL not rely only on a previously stored `due_amount`.

#### Scenario: Invalidated payments do not reduce live due
- **WHEN** a sale has an invalidated sale payment
- **THEN** that payment is excluded from the active monetary paid total
- **AND** the global live outstanding balance reflects its exclusion

#### Scenario: Existing credit settlement is preserved
- **WHEN** a sale already has valid customer-credit applications from the single-sale workflow
- **THEN** global payment reconciliation preserves the effect of those existing credits
- **AND** it neither erases nor double-counts their settlement

#### Scenario: Header status is reconciled after payment
- **WHEN** a global allocation is committed
- **THEN** the affected sale’s paid amount, due amount, and payment status are reconciled from canonical settlement totals
- **AND** the status is `UNPAID`, `PARTIAL`, or `PAID` according to the remaining balance

### Requirement: Atomic reuse of existing sale payments
The system SHALL create one existing active `SalePayment` per positive allocation and commit the complete customer payment atomically.

#### Scenario: Successful multi-sale payment
- **WHEN** an authorized user submits valid allocations for multiple eligible sales
- **THEN** one active `SalePayment` is linked to each positively allocated sale
- **AND** every created payment receives the shared date, reference, payment method, and memo
- **AND** all affected sale balances and statuses are reconciled

#### Scenario: Database failure rolls back every allocation
- **WHEN** creating a payment or reconciling any affected sale fails
- **THEN** all database changes from the submission are rolled back
- **AND** no sale remains partially settled by the failed batch

### Requirement: Shared attachment replication
The system SHALL accept at most one supported attachment and SHALL give every generated sale payment an independently accessible copy.

#### Scenario: Attachment is copied to all payments
- **WHEN** one valid submission with an attachment creates multiple payments
- **THEN** each created payment contains the attachment through the existing media collection

#### Scenario: Attachment is optional
- **WHEN** a valid submission has no attachment
- **THEN** all allocated payments are created without media
- **AND** payment processing otherwise succeeds

#### Scenario: Attachment failure is atomic
- **WHEN** the attachment cannot be copied to any generated payment
- **THEN** no payment from the submission remains committed
- **AND** partial media artifacts are cleaned up

### Requirement: POS Kas Bon participates through ordinary sales
The system SHALL include POS Kas Bon receivables through their generated `Sale` records without creating a separate POS payment ledger.

#### Scenario: Unpaid POS Kas Bon is eligible
- **WHEN** a POS Kas Bon sale is `DISPATCHED`, non-archived, and has positive live due
- **THEN** it appears in the global sales-payment workspace

#### Scenario: Fully paid POS checkout is excluded
- **WHEN** a POS-originated sale has no positive live outstanding balance
- **THEN** it does not appear as a payable candidate

#### Scenario: POS and ordinary sales can share one customer payment
- **WHEN** an ordinary sale and a POS Kas Bon sale have the same exact customer ID and are both eligible
- **THEN** both can receive positive allocations in one atomic submission

#### Scenario: Split-owner POS sales remain independent
- **WHEN** one POS checkout generated multiple owner-aligned sales
- **THEN** each eligible generated sale appears and is validated as a separate allocation row
- **AND** settling one row does not implicitly settle another

#### Scenario: Payment is visible through the existing sale ledger
- **WHEN** a POS Kas Bon allocation is committed
- **THEN** it creates an ordinary `SalePayment` for the generated sale
- **AND** sale and POS views observe the reconciled outstanding balance

### Requirement: Explicit global sales payment filter application
The system SHALL present the global sales-payment business and document-date controls as a single filter panel with explicit application, reset, and applied-state feedback, and SHALL treat business selections as draft values until explicitly applied.

#### Scenario: User applies a sales document-date filter
- **WHEN** an authorized user selects zero or more businesses and/or enters one or both `Tanggal Dokumen` boundaries and selects `Terapkan Filter`
- **THEN** the global sales table and summary cards refresh using the applied values
- **AND** the table contains only otherwise eligible sales whose `setting_id` is selected when any businesses were selected and whose `date` satisfies every supplied inclusive boundary
- **AND** an empty applied business selection continues to include all businesses
- **AND** the workspace visibly identifies the active applied filters or filtered result state

#### Scenario: Draft values do not change the sales list prematurely
- **WHEN** an authorized user changes the multi-business selector or document-date controls before selecting `Terapkan Filter`
- **THEN** the existing table, summaries, URL state, and applied-state feedback remain based on the previously applied values

#### Scenario: User supplies an incomplete or reversed sales date range
- **WHEN** an authorized user applies only one date boundary or enters a from date later than the to date
- **THEN** the system applies the supplied single boundary or normalizes the two boundaries into chronological order
- **AND** the visible controls and applied-state feedback reflect the effective range

#### Scenario: User resets sales filters
- **WHEN** an authorized user selects `Reset semua filter` in the global sales-payment filter panel
- **THEN** business and document-date filters are cleared from draft and applied state
- **AND** the client-side multi-business selector visibly shows no selected businesses
- **AND** the table and summaries return to their unfiltered eligible global results

### Requirement: Durable global sales summary-card selection
The system SHALL preserve the visible selected summary-card state while global sales filters or summaries refresh.

#### Scenario: Selected card remains visible after filter application
- **WHEN** an authorized user selects an outstanding, overdue, or paid summary card and then applies a business or document-date filter
- **THEN** the same card remains visibly selected
- **AND** its payment-state condition remains composed with the applied filters, text search, and eligible-sales constraints

### Requirement: Global sales payment state survives page refresh
The system SHALL restore the full applied filter and summary-card selection state of the global sales-payment workspace from its shareable URL, so that after a page refresh the table results, summary-card totals, visible filter controls, and card highlight all match the restored state.

#### Scenario: Refresh with applied filters and card selection
- **WHEN** an authorized user refreshes a global sales-payment URL that encodes applied business selections, document-date boundaries, and a selected summary card
- **THEN** the table SHALL show only sales satisfying both the applied filters and the selected card's payment-state condition
- **AND** the summary cards SHALL compute their totals using the same applied filters
- **AND** every encoded business SHALL appear selected in the multi-business control
- **AND** the previously selected card SHALL remain visibly selected

#### Scenario: Refresh with no encoded state
- **WHEN** an authorized user loads the global sales-payment page without filter or selection parameters
- **THEN** the table and summary cards SHALL show the unfiltered eligible global results with no card selected
- **AND** the multi-business control SHALL visibly show no selection to represent all businesses

### Requirement: Global sales filter controls use the application form styling
The system SHALL render the global sales-payment filter controls using the application's loaded Select2 and CoreUI-compatible form styles so that all controls appear visually consistent with the Laporan Laba Rugi business selector and the rest of the application.

#### Scenario: Business selector renders as a searchable multi-select
- **WHEN** an authorized user views the global sales-payment filter panel
- **THEN** the business selector SHALL render as a searchable Select2/CoreUI multi-select rather than an unstyled native multi-select
- **AND** selected businesses SHALL render as individually removable choices
- **AND** the per-page selector and date inputs SHALL retain application-supported form styling

### Requirement: Customer detail global sales-payment workspace
The system SHALL display an additional full Pembayaran Penjualan Global workspace beneath an authorized customer detail page, SHALL constrain all workspace data to the displayed customer across all businesses, and SHALL leave the standalone Pembayaran Penjualan Global page available and unchanged.

#### Scenario: Authorized user sees the customer workspace
- **WHEN** a user with `customers.show` and `salePayments.global.access` opens a customer detail page
- **THEN** the page displays the global sales-payment summary cards, business and date filters, search, sorting, pagination, global detail and history actions, and any payment action authorized by existing permissions
- **AND** the existing customer detail information remains available

#### Scenario: Workspace is hidden without global payment access
- **WHEN** a user with `customers.show` but without `salePayments.global.access` opens a customer detail page
- **THEN** the customer detail remains accessible
- **AND** the embedded Pembayaran Penjualan Global workspace is not displayed

#### Scenario: Read-only permission remains read-only
- **WHEN** a user has `customers.show` and `salePayments.global.access` but does not have `salePayments.create`
- **THEN** the embedded workspace permits the same global read-only list, detail, and history access as the standalone workspace
- **AND** it does not expose or permit payment creation

### Requirement: Customer-constrained global sales results and summaries
The embedded customer workspace MUST apply the displayed customer's immutable identifier to every eligible-sale row and every summary calculation while composing that constraint with all existing global business, date, search, status-card, sorting, and pagination behavior.

#### Scenario: Empty business filter includes all businesses for one customer
- **WHEN** an authorized user opens the embedded workspace without selecting a business
- **THEN** eligible sales from every business are included only when their `customer_id` matches the displayed customer
- **AND** no sale belonging to another customer appears in the table or summary cards

#### Scenario: Selected businesses narrow one customer's results
- **WHEN** an authorized user applies one or more business filters in the embedded workspace
- **THEN** the table and every summary card include only the displayed customer's eligible sales from the selected businesses
- **AND** the customer constraint remains active through filter changes, card selection, searching, sorting, pagination, and page refresh

#### Scenario: Recent-payment summary remains customer constrained
- **WHEN** the embedded workspace calculates recent global sales payments
- **THEN** only active payments related to eligible sales for the displayed customer and applied businesses contribute to its count and total

#### Scenario: Client cannot change the customer constraint
- **WHEN** a client attempts to mutate the embedded Livewire workspace's customer identifier
- **THEN** the mutation is rejected or ignored
- **AND** data for another customer is not returned

### Requirement: Embedded customer payment workflow parity
The embedded customer workspace SHALL use the existing global sales-payment eligibility, global detail/history routes, candidate selection, monetary-payment-only rules, atomic allocation service, and permission checks.

#### Scenario: Payment action uses existing global workflow
- **WHEN** an authorized user starts payment from an eligible sale in the embedded customer workspace
- **THEN** the existing global sales multi-invoice form offers only eligible sales for that same customer
- **AND** submission uses the existing global sales-payment service and validation rules

#### Scenario: Standalone workspace remains global
- **WHEN** an authorized user opens the standalone Pembayaran Penjualan Global page after this change
- **THEN** it continues to show eligible sales across customers and businesses according to its existing filters and permissions

### Requirement: Global sales document notes and allocation priority
The system SHALL expose escaped sale transaction header notes beside their document identity in Global Payment contexts, SHALL present list notes in a compact and individually expandable form that preserves authored line breaks, and SHALL present payment candidates in entry-prioritized due-date order.

#### Scenario: Sale note is visible beneath the document number
- **WHEN** an eligible sale with a non-blank header note is rendered in a standalone or customer-embedded Global Payment list or in the sales allocation form
- **THEN** the escaped note is displayed directly beneath that sale's document number
- **AND** a blank note adds no placeholder beneath the document number

#### Scenario: Short sale note remains directly readable
- **WHEN** a sale header note fits within the configured compact preview
- **THEN** the Global Payment list displays the complete escaped note without an expansion control

#### Scenario: Long or multiline sale note can be expanded locally
- **WHEN** a sale header note exceeds the configured compact character or line limit in a Global Payment list
- **THEN** the list initially displays only the beginning of that note
- **AND** an accessible `Lihat selengkapnya` control expands the complete note for that sale row
- **AND** the expanded note can be collapsed with a `Tampilkan lebih sedikit` control
- **AND** expanding or collapsing one row does not change the presentation of notes in other rows

#### Scenario: Sale note formatting is preserved safely
- **WHEN** a displayed sale header note contains line breaks, long unbroken text, or HTML-like characters
- **THEN** authored line breaks are rendered as visual line breaks
- **AND** long text wraps without forcing the Global Payment table wider
- **AND** HTML-like characters remain escaped in both preview and expanded content

#### Scenario: Global sales list search matches the header note
- **WHEN** a user searches a standalone or customer-embedded Global Payment list for text contained only in an eligible sale's header note
- **THEN** that sale is included in the results using the complete stored note
- **AND** its matching note is visible beneath its document number

#### Scenario: Entry sale remains the first allocation candidate
- **WHEN** an authorized user opens the allocation form from an eligible sale
- **THEN** that entry sale is the first allocation row regardless of its due date or identifier
- **AND** it retains the existing default allocation of its full live outstanding balance

#### Scenario: Remaining sales use deterministic due-date order
- **WHEN** the sales allocation form contains candidates other than the entry sale
- **THEN** dated remaining candidates are ordered by due date ascending
- **AND** candidates with the same due date are ordered by identifier ascending
- **AND** candidates without a due date are placed after dated candidates and ordered by identifier ascending

### Requirement: Tokenized global sales-payment search
The system SHALL search standalone and customer-embedded global sales-payment results using the complete trimmed input as tokenized text criteria, with every non-empty whitespace-delimited token required to match at least one supported partial-search field on the same eligible sale.

#### Scenario: Tokens match across different sale fields
- **WHEN** a user enters multiple search tokens and each token partially matches at least one supported sale field, customer field, tag, POS identifier, bundle name, or current linked-product name or code for the same eligible sale
- **THEN** that sale is included even when the tokens match different fields

#### Scenario: One token is absent
- **WHEN** an eligible sale matches some but not all non-empty search tokens across its supported partial-search fields
- **THEN** that sale is excluded

#### Scenario: Search composes with global workspace constraints
- **WHEN** tokenized search is used with customer, business, date, summary-card, eligibility, sorting, or pagination constraints
- **THEN** every returned sale satisfies both the search criteria and all active workspace constraints

### Requirement: Current product catalog is authoritative for global sales text search
The system SHALL resolve product-name and product-code text matches from the current `products` row linked by each sale detail and SHALL NOT use persisted sale-detail product-name or product-code snapshots as a search fallback.

#### Scenario: Current product name differs from sale snapshot
- **WHEN** an eligible sale detail is linked to a product whose current name matches all applicable search tokens but whose persisted detail name does not
- **THEN** the sale is included

#### Scenario: Only the sale snapshot matches
- **WHEN** a search token matches only a persisted sale-detail product name or code and does not match the current linked product or another supported field
- **THEN** the sale is excluded

#### Scenario: Linked product is inactive
- **WHEN** an eligible sale detail remains linked to an inactive or merged product whose current name or code matches the tokenized search
- **THEN** the sale remains searchable by that current linked-product value

### Requirement: Exact barcode and serial search for global sales
The system SHALL compare the complete trimmed search input against primary product barcodes, product-unit-conversion barcodes, and serial numbers using exact case-insensitive identity matching, and SHALL associate a match only with sales linked to that product or serial dispatch provenance.

#### Scenario: Primary or conversion barcode matches exactly with different case
- **WHEN** the complete trimmed input differs only in letter case from a primary or unit-conversion barcode belonging to a product linked to an eligible sale detail
- **THEN** that sale is included

#### Scenario: Dispatched serial matches exactly with different case
- **WHEN** the complete trimmed input differs only in letter case from a serial associated with an eligible sale through persisted sale or dispatch provenance
- **THEN** that sale is included

#### Scenario: Barcode or serial matches only partially
- **WHEN** the complete trimmed input is only a substring of a sale product's barcode or dispatched serial number and no tokenized text field matches
- **THEN** the sale is excluded

#### Scenario: Same product without matching serial provenance
- **WHEN** a serial was dispatched for one sale and another eligible sale contains the same product without that serial provenance
- **THEN** only the sale carrying the matched serial provenance is included by the serial search

### Requirement: Global Sales allocations use standardized payment amount formatting
Every editable monetary allocation on the global Sales payment creation form SHALL follow the `payment-amount-input-formatting` focus, blur, canonical calculation, validation, and submission behavior.

#### Scenario: Operator edits a Sales allocation
- **WHEN** an operator focuses, edits, and blurs a global Sales allocation
- **THEN** the allocation SHALL transition between raw editing and localized display without changing its canonical value
- **AND** the total allocation SHALL use that canonical value.

#### Scenario: Global Sales payment is submitted
- **WHEN** the operator submits valid formatted allocations
- **THEN** the server SHALL receive canonical numeric allocation values
- **AND** existing customer, eligibility, live-balance, and atomic settlement validation SHALL remain authoritative.


### Requirement: Independent global Sales summary loading
The standalone and customer-embedded global Sales workspaces SHALL render their table and a summary placeholder without waiting for initial summary calculation. Summaries SHALL load automatically with visible pending, completion, and recoverable failure states, preserving authorization and the applied customer, business, date, and selection scope.

#### Scenario: Initial summary is slow
- **WHEN** an authorized user opens a global Sales workspace and summary calculation is slow
- **THEN** the initial page contains the table and visible summary placeholders without executing the expensive summary calculation
- **AND** summaries load automatically after initialization and replace placeholders when complete
- **AND** placeholders SHALL NOT present an unknown balance as zero

#### Scenario: Summary load fails
- **WHEN** a summary request fails
- **THEN** summary loading ends with a visible retry action
- **AND** the table remains usable
- **AND** retry uses current applied inputs and the immutable customer constraint

### Requirement: Global Sales refresh feedback follows the operation
The global Sales workspace SHALL show distinct summary and table pending states for their respective refresh work, including the complete card-selection-to-table-update sequence. Completion or failure SHALL release the relevant pending state without clearing unrelated in-flight work.

#### Scenario: Card selection updates the table
- **WHEN** a user selects or deselects a summary card
- **THEN** table feedback remains visible until the resulting table update completes or fails
- **AND** card highlighting and shareable URL selection match the resulting filter
- **AND** unchanged summary totals are not recalculated solely for selection

#### Scenario: Applied summary inputs change
- **WHEN** business or date scope changes through Apply Filter
- **THEN** both regions indicate their own pending work until each operation completes
- **AND** displayed results settle on the latest applied scope even if another filter is applied while a summary is pending

#### Scenario: Unchanged inputs and explicit reset
- **WHEN** Apply Filter is submitted with unchanged summary inputs
- **THEN** unchanged summaries are not recalculated
- **WHEN** Reset is explicitly selected, including from default state
- **THEN** summaries are recalculated from current settlement data

### Requirement: Global Sales summary reads scale without per-sale balance queries
The system SHALL calculate global Sales summary counts and monetary totals without issuing a separate balance query for each matching sale. Results SHALL retain canonical active-settlement effects, per-sale rounding and clamping, archive and eligibility exclusions, customer isolation, and existing summary date scope.

#### Scenario: Settlement components are combined once
- **WHEN** eligible sales contain multiple active or invalidated payments, credits, owner transfers, and committed return-debt reductions
- **THEN** outstanding and overdue counts and totals equal authoritative per-sale live balances
- **AND** joining multiple settlement records does not multiply their amounts
- **AND** increasing the matching-sale count does not introduce per-sale balance-query growth

#### Scenario: Recent collections retain their meaning
- **WHEN** recent collection totals are calculated
- **THEN** existing active-payment amount, distinct-sale count, fully-paid eligibility, and recent-period boundaries are retained
- **AND** loading and aggregation changes do not broaden summary scope

#### Scenario: Table return reductions use fresh read aggregates
- **WHEN** global Sales rows display live balances with committed return-debt reductions
- **THEN** each reduction is counted once without a separate reduction query per displayed row
- **AND** subsequent payment reconciliation revalidates current financial state rather than trusting previously loaded aggregates

### Requirement: Global Sales candidate search remains complete
Global Sales search SHALL preserve the complete union of tokenized text matches and full-input barcode or serial matches while avoiding repeated relationship traversal per eligible Sale. Every text token SHALL match a supported field on the same Sale, and the resulting distinct Sales SHALL retain all existing authorization, customer, business, date, lifecycle and archive constraints.

#### Scenario: Tokens match different sources
- **WHEN** tokens match different supported header, customer, tag, POS identifier, bundle or current-product fields on one Sale
- **THEN** that Sale is included only when every token matches
- **AND** repeated tokens do not duplicate rows or counts
- **AND** historical detail product snapshots do not replace current-product search authority

#### Scenario: Identity and text produce different Sales
- **WHEN** the complete input exactly identifies a barcode or serial for one Sale and also satisfies text criteria for other eligible Sales
- **THEN** the result includes both groups without duplication
- **AND** the identity match does not terminate text searching

#### Scenario: Exact identity preserves provenance
- **WHEN** search uses barcode or serial input with case differences, normalization, whitespace or partial identity text
- **THEN** complete-input exact matching and existing serial provenance rules are preserved
- **AND** a partial identity alone does not match through an exact-identity branch

#### Scenario: Search is absent or constrained
- **WHEN** search is empty or whitespace-only
- **THEN** existing non-search results remain unchanged
- **WHEN** nonempty search is combined with an embedded customer, business or date scope
- **THEN** candidate discovery does not expose Sales outside that scope

### Requirement: Exact global Sales financial pagination avoids duplicate evaluation
Nonempty financial-filtered global Sales pages SHALL obtain ordered rows and exact matching totals without a separate full financial-predicate evaluation solely for counting. Existing filter composition, reporting-date sort behavior, identifier tie-breaking, page sizes, URLs and normal non-global table behavior SHALL be preserved.

#### Scenario: Nonempty filtered page
- **WHEN** an outstanding, overdue or recently paid filter produces a nonempty page
- **THEN** its ordered Sale IDs and total match the existing scoped list
- **AND** counting does not independently repeat the full financial predicate
- **AND** detailed presentation data is loaded only for visible rows

#### Scenario: Last page and tied dates
- **WHEN** matching Sales have tied effective document dates or the last page is partially filled
- **THEN** identifier tie-breaking is deterministic and page boundaries neither skip nor duplicate Sales
- **AND** reporting-date overrides retain their existing sorting effect

#### Scenario: Empty or out-of-range page
- **WHEN** no Sale matches the filters
- **THEN** the page is empty with total zero
- **WHEN** a requested page lies beyond the last page of a nonempty result
- **THEN** it remains empty while reporting the correct positive total
- **AND** a fallback total calculation is permitted for this empty-page case

### Requirement: Global Sales summaries share fresh settlement aggregation
A global Sales summary refresh SHALL calculate all card counts and amounts from shared settlement aggregation rather than independently rebuilding the same eligible settlement set for each card. Existing per-Sale monetary rounding, clamping, credit and transfer effects, return reductions, recent-collection meaning and summary scope SHALL remain unchanged.

#### Scenario: Multiple ledgers and recent collections
- **WHEN** eligible Sales have multiple payments, credits, owner transfers or return adjustments
- **THEN** outstanding and overdue totals retain the existing live-balance values without multiplied ledger amounts
- **AND** recent collection totals retain active payment amounts and distinct eligible Sale counts within the existing period

#### Scenario: Refresh follows a financial change
- **WHEN** a new summary read follows a committed payment, invalidation, transfer or return adjustment
- **THEN** the refreshed cards observe current committed data without a persisted financial-result cache
- **AND** initialization, card selection, reset, retry and loading feedback retain their existing behavior

### Requirement: Global Sales multi-stage reads retain scoped consistency
Each global Sales list or summary read SHALL combine candidate discovery, settlement evaluation, totals and page hydration against mutually consistent scoped data. Optimized reads SHALL preserve immutable customer constraints and existing payment authorization without changing authoritative payment submission.

#### Scenario: Data changes between stages
- **WHEN** matching source records or settlement data change concurrently
- **THEN** the current operation does not combine incompatible candidate and financial snapshots
- **AND** a later read observes the committed update

#### Scenario: Existing payment validation remains authoritative
- **WHEN** a user starts a payment from an optimized page
- **THEN** existing payment permissions and fresh locked allocation validation remain in force
- **AND** no ledger, checkout or historical receipt is modified by the read
