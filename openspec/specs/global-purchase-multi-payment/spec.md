# global-purchase-multi-payment Specification

## Purpose
TBD - created by archiving change add-global-purchase-multi-payment. Update Purpose after archive.
## Requirements
### Requirement: Global purchase payment navigation and authorization
The system SHALL expose an operational menu named `Pembayaran Pembelian Global` beside `Semua Pembelian` under the `Pembelian` menu, and SHALL protect its list, detail, payment-form, and submission routes with defined purchase-payment permissions.

#### Scenario: Authorized user sees the operational menu
- **WHEN** an authenticated user has `purchasePayments.global.access`
- **THEN** the `Pembelian` menu contains `Pembayaran Pembelian Global` beside `Semua Pembelian`
- **AND** the menu links to the operational global purchase-payment list rather than the global purchase report under `Laporan`

#### Scenario: Unauthorized user cannot discover or access the workspace
- **WHEN** an authenticated user does not have `purchasePayments.global.access`
- **THEN** the `Pembayaran Pembelian Global` menu is hidden
- **AND** direct requests to its list, global purchase detail, and payment form are forbidden

#### Scenario: Payment submission requires create permission
- **WHEN** a user has `purchasePayments.global.access` but does not have `purchasePayments.create`
- **THEN** the user can view the global payment list and read-only purchase detail
- **AND** create-payment actions are hidden
- **AND** a direct multi-payment submission is forbidden

### Requirement: Payment-focused global purchase list
The system SHALL provide `Pembayaran Pembelian Global` using the same columns, search, sorting, pagination, status presentation, payment presentation, and general table layout as the operational `Semua Pembelian` list while querying eligible purchases across all settings.

#### Scenario: List is not scoped to the active setting
- **WHEN** an authorized user opens `Pembayaran Pembelian Global` while any setting is active in the session
- **THEN** the list can contain eligible purchases from every `setting_id`
- **AND** changing the active session setting does not restrict the list to that setting

#### Scenario: Eligible paid and payable purchases are listed
- **WHEN** the global payment list is queried without a selected summary card
- **THEN** it contains non-archived purchases whose exact status is `RECEIVED PARTIALLY`, `RECEIVED`, or `RETURNED PARTIALLY`
- **AND** both purchases with a positive current live outstanding balance and fully paid purchases with a live outstanding balance less than or equal to zero are listed
- **AND** purchases in `APPROVED`, drafted, waiting-approval, rejected, fully `RETURNED`, or archived states are excluded

#### Scenario: Summary card filters refine the selected list
- **WHEN** a user selects the outstanding, overdue, or paid summary card while other global list filters are active
- **THEN** the table retains the active business, document-date, and text-search filters
- **AND** the outstanding card lists only eligible purchases with a positive current live outstanding balance
- **AND** the overdue card additionally lists only eligible purchases whose due date is before today
- **AND** the paid card lists only eligible fully paid purchases that have an active payment within the displayed recent 30-day period

### Requirement: Dedicated cross-setting read-only purchase detail
The system SHALL provide a dedicated global purchase-detail context that matches the normal purchase detail presentation, permits existing inline metadata updates and independently authorized document actions, and does not apply the active session setting restriction, while leaving the normal setting-scoped purchase-detail route unchanged.

#### Scenario: User opens a purchase belonging to another setting
- **WHEN** an authorized user selects a base-eligible paid or payable purchase whose `setting_id` differs from the active session setting
- **THEN** the dedicated global detail route displays that purchase, its receiving information, attachments, and payment history using the normal purchase detail presentation
- **AND** company and validation context come from the purchase's actual setting
- **AND** the request is not rejected solely because the purchase belongs to another setting

#### Scenario: Authorized user edits inline purchase metadata globally
- **WHEN** a user has `purchasePayments.global.access` and `purchases.update` and views a non-archived purchase through global detail
- **THEN** the existing inline editors for supplier purchase number, tax invoice number, and purchase note are available
- **AND** a saved value updates the viewed purchase even when its setting differs from the active session setting
- **AND** business-scoped uniqueness validation uses the viewed purchase's `setting_id`

#### Scenario: Global access alone does not grant inline editing
- **WHEN** a user has `purchasePayments.global.access` but lacks `purchases.update`, or the viewed purchase is archived
- **THEN** supplier purchase number, tax invoice number, and purchase note remain visible but read-only
- **AND** a direct or tampered inline update request is forbidden

#### Scenario: Unrelated purchase mutations remain unavailable
- **WHEN** a global-payment viewer lacks independent document-business access or the required document action permission
- **THEN** unrelated purchase mutation controls remain absent and direct requests are denied
- **AND** existing separately authorized inline metadata and payment capabilities remain available

#### Scenario: Purchase actions require independent document authority
- **WHEN** an authorized user views a purchase through the global detail context
- **THEN** full update, delete, approval, receiving, correction, duplication, archive, and attachment-management controls are available only with the corresponding document-business access, action permission, and lifecycle eligibility
- **AND** global-payment access alone grants none of those additional capabilities
- **AND** payment creation is available only when the purchase has a positive current live outstanding balance and the user has `purchasePayments.create`
- **AND** a fully paid purchase remains inspectable but cannot open or submit a new payment

#### Scenario: Global detail payment action opens multi-payment form
- **WHEN** an authorized user selects `Tambah Pembayaran` from a payable global purchase detail
- **THEN** the system redirects to the same supplier multi-payment page used by the global list action
- **AND** the viewed purchase becomes the starting purchase

#### Scenario: Normal purchase routes remain setting-scoped
- **WHEN** a user requests an existing normal purchase-detail or inline-edit context for a purchase outside the active setting
- **THEN** the existing setting ownership guard continues to reject the request
- **AND** global access is granted only through the dedicated authorized global context

#### Scenario: Detail-origin global payment returns to the purchase
- **WHEN** an authorized user successfully submits a global multi-payment form launched from a purchase detail
- **THEN** the response returns to the originating purchase detail in its authorized scoped or global context
- **AND** other allocated purchases do not replace the return target

#### Scenario: Projection context retains its source restriction
- **WHEN** a user opens a purchase detail from a product projection drilldown
- **THEN** the existing product contribution restriction is revalidated
- **AND** additional document actions require independent business and action authority
- **AND** general detail access does not turn an approved unreceived purchase into a payment candidate

### Requirement: Sample-inspired supplier multi-payment interface
The system SHALL present a supplier payment form using the existing ERP Bootstrap/CoreUI conventions and supported purchase-payment fields.

#### Scenario: Eligible supplier purchases are displayed as allocation rows
- **WHEN** the multi-payment form loads
- **THEN** it lists non-archived purchases with the starting purchase's exact `supplier_id`, a status of `RECEIVED PARTIALLY`, `RECEIVED`, or `RETURNED PARTIALLY`, and a positive current outstanding balance
- **AND** the candidate query does not apply a `setting_id` restriction
- **AND** each row displays transaction number, description, due date, total, outstanding balance, an editable payment amount, and a multiple-file attachment control for that purchase

#### Scenario: Ineligible starting purchase is rejected
- **WHEN** the requested starting purchase is archived, has a status other than `RECEIVED PARTIALLY`, `RECEIVED`, or `RETURNED PARTIALLY`, or has no positive current outstanding balance
- **THEN** the system does not render a payable allocation form
- **AND** no purchase payment is created

### Requirement: Multi-purchase allocation validation
The system MUST validate the submitted allocation against current server-side purchase and active-payment data rather than trusting rendered balances or client-provided purchase metadata.

#### Scenario: Tampered or newly ineligible candidate is rejected
- **WHEN** a submitted purchase has another `supplier_id`, has a status other than `RECEIVED PARTIALLY`, `RECEIVED`, or `RETURNED PARTIALLY`, is archived, is not an allowed candidate, or becomes fully paid before submission
- **THEN** the complete submission is rejected
- **AND** no payment is applied to any selected purchase

#### Scenario: Fully returned purchase is rejected even with a legacy positive balance
- **WHEN** a submitted purchase has exact status `RETURNED`
- **THEN** the complete submission is rejected regardless of its stored or live balance
- **AND** no purchase payment is created

### Requirement: Atomic reuse of existing purchase payments
The system SHALL create one existing `PurchasePayment` record per positive allocation and SHALL update every affected purchase using the existing active-payment balance and payment-status semantics in one coordinated operation.

#### Scenario: Successful multi-purchase payment
- **WHEN** an authorized user submits valid positive allocations for multiple eligible purchases
- **THEN** one active `PurchasePayment` is created for each positive allocation and linked to its corresponding purchase
- **AND** every payment receives the shared transaction date, reference, payment method, and memo
- **AND** every affected purchase has its effective paid amount, outstanding amount, and payment status recalculated from active payments

#### Scenario: Database failure rolls back all allocations
- **WHEN** creating or recalculating any payment allocation fails
- **THEN** all database changes from the submission are rolled back
- **AND** no affected purchase is left partially settled by that submission

#### Scenario: Concurrent balance change is detected
- **WHEN** an outstanding balance changes after the form was rendered but before the submission is committed
- **THEN** the system locks and revalidates the affected purchases against their current active payments
- **AND** it rejects any now-invalid allocation without partially creating the remaining payments

### Requirement: Purchase-row attachments are associated with generated payments
For new global purchase payment submissions, the system SHALL accept zero or more supported attachments for each purchase allocation row and SHALL associate each accepted file only with the `PurchasePayment` generated for that row. The system MUST NOT replicate a submission-level attachment across generated payments. Existing payments and their stored attachments MUST remain unchanged.

#### Scenario: Different purchases have different files
- **WHEN** a valid submission allocates positive amounts to multiple purchases and each row has its own files
- **THEN** each generated payment contains only the files submitted on its corresponding purchase row
- **AND** each file remains separately accessible through that payment's existing attachment views

#### Scenario: One row has multiple files
- **WHEN** a positive allocation row has several accepted files
- **THEN** its generated payment contains a distinct attachment for each file
- **AND** other generated payments do not receive those files

#### Scenario: Positive allocation without files
- **WHEN** a valid positive allocation row has no attachments
- **THEN** its payment is created without media
- **AND** other rows may independently have attachments

#### Scenario: Files on a zero-amount row
- **WHEN** any row has staged attachments but its payment amount is zero
- **THEN** the complete submission is rejected with an error identifying that purchase row
- **AND** no payment from the submission is committed

#### Scenario: Unsupported or duplicated staged file reference
- **WHEN** a submitted row references an invalid file, or the same staged file is assigned more than once in the submission
- **THEN** the complete submission is rejected
- **AND** no payment from the submission is committed

#### Scenario: Attachment storage failure leaves no partial result
- **WHEN** storing an attachment for any generated payment fails
- **THEN** no payment from the submission remains committed
- **AND** media files and records already prepared for that failed submission are cleaned up

#### Scenario: Existing global payment remains intact
- **WHEN** a user views a global purchase payment created before this change
- **THEN** its previously stored attachments remain associated with and accessible from that payment

#### Scenario: Row attachments are not copied to other payments
- **WHEN** a new multi-purchase submission has files on one positive allocation row
- **THEN** those files are attached only to that row's generated payment
- **AND** they are not copied to other generated payments

#### Scenario: Submission without attachment remains valid
- **WHEN** a valid multi-purchase submission contains no attachments on any row
- **THEN** all allocated payments are created without media
- **AND** payment creation otherwise follows the same behavior

#### Scenario: Storage failure cleans up prepared media
- **WHEN** attachment storage fails during a new multi-purchase submission
- **THEN** no payment from the submission remains committed
- **AND** any media files or records already prepared for that failed submission are cleaned up

### Requirement: Explicit global purchase payment filter application
The system SHALL present the global purchase-payment business and document-date controls as a single filter panel with explicit application, reset, and applied-state feedback, and SHALL treat business selections as draft values until explicitly applied.

#### Scenario: User applies a purchase document-date filter
- **WHEN** an authorized user selects zero or more businesses and/or enters one or both `Tanggal Dokumen` boundaries and selects `Terapkan Filter`
- **THEN** the global purchase table and summary cards refresh using the applied values
- **AND** the table contains only otherwise eligible purchases whose `setting_id` is selected when any businesses were selected and whose `date` satisfies every supplied inclusive boundary
- **AND** an empty applied business selection continues to include all businesses
- **AND** the workspace visibly identifies the active applied filters or filtered result state

#### Scenario: Draft values do not change the purchase list prematurely
- **WHEN** an authorized user changes the multi-business selector or document-date controls before selecting `Terapkan Filter`
- **THEN** the existing table, summaries, URL state, and applied-state feedback remain based on the previously applied values

#### Scenario: User supplies an incomplete or reversed purchase date range
- **WHEN** an authorized user applies only one date boundary or enters a from date later than the to date
- **THEN** the system applies the supplied single boundary or normalizes the two boundaries into chronological order
- **AND** the visible controls and applied-state feedback reflect the effective range

#### Scenario: User resets purchase filters
- **WHEN** an authorized user selects `Reset semua filter` in the global purchase-payment filter panel
- **THEN** business and document-date filters are cleared from draft and applied state
- **AND** the client-side multi-business selector visibly shows no selected businesses
- **AND** the table and summaries return to their unfiltered eligible global results

### Requirement: Global purchase payment state survives page refresh
The system SHALL restore the full applied filter and summary-card selection state of the global purchase-payment workspace from its shareable URL, so that after a page refresh the table results, summary-card totals, visible filter controls, and card highlight all match the restored state.

#### Scenario: Refresh with applied filters and card selection
- **WHEN** an authorized user refreshes a global purchase-payment URL that encodes applied business selections, document-date boundaries, and a selected summary card
- **THEN** the table SHALL show only purchases satisfying both the applied filters and the selected card's payment-state condition
- **AND** the summary cards SHALL compute their totals using the same applied filters
- **AND** every encoded business SHALL appear selected in the multi-business control
- **AND** the previously selected card SHALL remain visibly selected

#### Scenario: Refresh with no encoded state
- **WHEN** an authorized user loads the global purchase-payment page without filter or selection parameters
- **THEN** the table and summary cards SHALL show the unfiltered eligible global results with no card selected
- **AND** the multi-business control SHALL visibly show no selection to represent all businesses

### Requirement: Global purchase filter controls use the application form styling
The system SHALL render the global purchase-payment filter controls using the application's loaded Select2 and CoreUI-compatible form styles so that all controls appear visually consistent with the Laporan Laba Rugi business selector and the rest of the application.

#### Scenario: Business selector renders as a searchable multi-select
- **WHEN** an authorized user views the global purchase-payment filter panel
- **THEN** the business selector SHALL render as a searchable Select2/CoreUI multi-select rather than an unstyled native multi-select
- **AND** selected businesses SHALL render as individually removable choices
- **AND** the per-page selector and date inputs SHALL retain application-supported form styling

### Requirement: Supplier detail global purchase-payment workspace
The system SHALL display an additional full Pembayaran Pembelian Global workspace beneath an authorized supplier detail page, SHALL constrain all workspace data to the displayed supplier across all businesses, and SHALL leave the standalone Pembayaran Pembelian Global page available and unchanged.

#### Scenario: Authorized user sees the supplier workspace
- **WHEN** a user with `suppliers.show` and `purchasePayments.global.access` opens a supplier detail page
- **THEN** the page displays the global purchase-payment summary cards, business and date filters, search, sorting, pagination, global detail and history actions, and any payment action authorized by existing permissions
- **AND** the existing supplier detail information and purchase content remain available

#### Scenario: Workspace is hidden without global payment access
- **WHEN** a user with `suppliers.show` but without `purchasePayments.global.access` opens a supplier detail page
- **THEN** the supplier detail remains accessible
- **AND** the embedded Pembayaran Pembelian Global workspace is not displayed

#### Scenario: Read-only permission remains read-only
- **WHEN** a user has `suppliers.show` and `purchasePayments.global.access` but does not have `purchasePayments.create`
- **THEN** the embedded workspace permits the same global read-only list, detail, and history access as the standalone workspace
- **AND** it does not expose or permit payment creation

### Requirement: Supplier-constrained global purchase results and summaries
The embedded supplier workspace MUST apply the displayed supplier's immutable identifier to every eligible-purchase row and every summary calculation while composing that constraint with all existing global business, date, search, status-card, sorting, and pagination behavior.

#### Scenario: Empty business filter includes all businesses for one supplier
- **WHEN** an authorized user opens the embedded workspace without selecting a business
- **THEN** eligible purchases from every business are included only when their `supplier_id` matches the displayed supplier
- **AND** no purchase belonging to another supplier appears in the table or summary cards

#### Scenario: Selected businesses narrow one supplier's results
- **WHEN** an authorized user applies one or more business filters in the embedded workspace
- **THEN** the table and every summary card include only the displayed supplier's eligible purchases from the selected businesses
- **AND** the supplier constraint remains active through filter changes, card selection, searching, sorting, pagination, and page refresh

#### Scenario: Recent-payment summary remains supplier constrained
- **WHEN** the embedded workspace calculates recent global purchase payments
- **THEN** only active payments related to eligible purchases for the displayed supplier and applied businesses contribute to its count and total

#### Scenario: Client cannot change the supplier constraint
- **WHEN** a client attempts to mutate the embedded Livewire workspace's supplier identifier
- **THEN** the mutation is rejected or ignored
- **AND** data for another supplier is not returned

### Requirement: Embedded supplier payment workflow parity
The embedded supplier workspace SHALL use the existing global purchase-payment eligibility, global detail/history routes, candidate selection, atomic allocation service, and permission checks.

#### Scenario: Payment action uses existing global workflow
- **WHEN** an authorized user starts payment from an eligible purchase in the embedded supplier workspace
- **THEN** the existing global purchase multi-invoice form offers only eligible purchases for that same supplier
- **AND** submission uses the existing global purchase-payment service and validation rules

#### Scenario: Standalone workspace remains global
- **WHEN** an authorized user opens the standalone Pembayaran Pembelian Global page after this change
- **THEN** it continues to show eligible purchases across suppliers and businesses according to its existing filters and permissions

### Requirement: Global purchase document notes and allocation priority
The system SHALL expose escaped purchase transaction header notes beside their document identity in Global Payment contexts, SHALL present list notes in a compact and individually expandable form that preserves authored line breaks, and SHALL present payment candidates in entry-prioritized due-date order.

#### Scenario: Purchase note is visible beneath the document number
- **WHEN** an eligible purchase with a non-blank header note is rendered in a standalone or supplier-embedded Global Payment list or in the purchase allocation form
- **THEN** the escaped note is displayed directly beneath that purchase's document number
- **AND** a blank note adds no placeholder beneath the document number

#### Scenario: Short purchase note remains directly readable
- **WHEN** a purchase header note fits within the configured compact preview
- **THEN** the Global Payment list displays the complete escaped note without an expansion control

#### Scenario: Long or multiline purchase note can be expanded locally
- **WHEN** a purchase header note exceeds the configured compact character or line limit in a Global Payment list
- **THEN** the list initially displays only the beginning of that note
- **AND** an accessible `Lihat selengkapnya` control expands the complete note for that purchase row
- **AND** the expanded note can be collapsed with a `Tampilkan lebih sedikit` control
- **AND** expanding or collapsing one row does not change the presentation of notes in other rows

#### Scenario: Purchase note formatting is preserved safely
- **WHEN** a displayed purchase header note contains line breaks, long unbroken text, or HTML-like characters
- **THEN** authored line breaks are rendered as visual line breaks
- **AND** long text wraps without forcing the Global Payment table wider
- **AND** HTML-like characters remain escaped in both preview and expanded content

#### Scenario: Global purchase list search matches the header note
- **WHEN** a user searches a standalone or supplier-embedded Global Payment list for text contained only in an eligible purchase's header note
- **THEN** that purchase is included in the results using the complete stored note
- **AND** its matching note is visible beneath its document number

#### Scenario: Entry purchase remains the first allocation candidate
- **WHEN** an authorized user opens the allocation form from an eligible purchase
- **THEN** that entry purchase is the first allocation row regardless of its due date or identifier
- **AND** it retains the existing default allocation of its full live outstanding balance

#### Scenario: Remaining purchases use deterministic due-date order
- **WHEN** the purchase allocation form contains candidates other than the entry purchase
- **THEN** remaining candidates are ordered by due date ascending
- **AND** candidates with the same due date are ordered by identifier ascending

#### Scenario: Supplier entry without a purchase uses due-date order
- **WHEN** an authorized user opens the purchase allocation form from supplier context without an entry purchase
- **THEN** candidates are ordered by due date ascending
- **AND** candidates with the same due date use identifier ascending

### Requirement: Tokenized global purchase-payment search
The system SHALL search standalone and supplier-embedded global purchase-payment results using the complete trimmed input as tokenized text criteria, with every non-empty whitespace-delimited token required to match at least one supported partial-search field on the same eligible purchase.

#### Scenario: Tokens match across different purchase fields
- **WHEN** a user enters multiple search tokens and each token partially matches at least one supported purchase field, supplier field, tag, or current linked-product name or code for the same eligible purchase
- **THEN** that purchase is included even when the tokens match different fields

#### Scenario: One token is absent
- **WHEN** an eligible purchase matches some but not all non-empty search tokens across its supported partial-search fields
- **THEN** that purchase is excluded

#### Scenario: Search composes with global workspace constraints
- **WHEN** tokenized search is used with supplier, business, date, summary-card, eligibility, sorting, or pagination constraints
- **THEN** every returned purchase satisfies both the search criteria and all active workspace constraints

### Requirement: Current product catalog is authoritative for global purchase text search
The system SHALL resolve product-name and product-code text matches from the current `products` row linked by each purchase detail and SHALL NOT use persisted purchase-detail product-name or product-code snapshots as a search fallback.

#### Scenario: Current product name differs from purchase snapshot
- **WHEN** an eligible purchase detail is linked to a product whose current name matches all applicable search tokens but whose persisted detail name does not
- **THEN** the purchase is included

#### Scenario: Only the purchase snapshot matches
- **WHEN** a search token matches only a persisted purchase-detail product name or code and does not match the current linked product or another supported field
- **THEN** the purchase is excluded

#### Scenario: Linked product is inactive
- **WHEN** an eligible purchase detail remains linked to an inactive or merged product whose current name or code matches the tokenized search
- **THEN** the purchase remains searchable by that current linked-product value

### Requirement: Exact barcode and serial search for global purchases
The system SHALL compare the complete trimmed search input against primary product barcodes, product-unit-conversion barcodes, and serial numbers using exact case-insensitive identity matching, and SHALL associate a match only with purchases linked to that product or serial provenance.

#### Scenario: Primary or conversion barcode matches exactly with different case
- **WHEN** the complete trimmed input differs only in letter case from a primary or unit-conversion barcode belonging to a product linked to an eligible purchase detail
- **THEN** that purchase is included

#### Scenario: Purchase receiving serial matches exactly with different case
- **WHEN** the complete trimmed input differs only in letter case from a serial associated with an eligible purchase through its receiving-detail provenance
- **THEN** that purchase is included

#### Scenario: Barcode or serial matches only partially
- **WHEN** the complete trimmed input is only a substring of a purchase product's barcode or receiving serial number and no tokenized text field matches
- **THEN** the purchase is excluded

#### Scenario: Same product without matching serial provenance
- **WHEN** a serial belongs to one purchase and another eligible purchase contains the same product without that serial provenance
- **THEN** only the purchase carrying the matched serial provenance is included by the serial search

### Requirement: Global Purchase allocations use standardized payment amount formatting
Every editable monetary allocation on the global Purchase payment creation form SHALL follow the `payment-amount-input-formatting` focus, blur, canonical calculation, validation, and submission behavior, including allocations managed across paginated table rows.

#### Scenario: Operator edits a Purchase allocation
- **WHEN** an operator focuses, edits, and blurs a global Purchase allocation
- **THEN** the allocation SHALL transition between raw editing and localized display without changing its canonical value
- **AND** the total allocation SHALL include the canonical values from all table pages.

#### Scenario: Global Purchase payment is submitted
- **WHEN** the operator submits valid formatted allocations, including allocations on a non-visible table page
- **THEN** the server SHALL receive canonical numeric values for every allocation
- **AND** existing supplier, eligibility, live-balance, and atomic settlement validation SHALL remain authoritative.

### Requirement: Global workspace supports projected-HPP source purchase drilldown
The standalone global purchase workspace SHALL accept a durable product projection filter. In this mode it SHALL list distinct non-archived `APPROVED` and `RECEIVED PARTIALLY` purchases having a positive outstanding line for that product across all businesses. The view SHALL identify the product and active projection scope, independent of payment status.

#### Scenario: Approved purchase without receipts is listed
- **WHEN** an authorized user opens the projection link for a product with an approved unreceived purchase
- **THEN** that purchase appears even though it is not eligible for the normal global payment list

#### Scenario: Only the selected product has to remain outstanding
- **WHEN** a purchase contains the selected product fully received and another product still outstanding
- **THEN** the purchase is excluded from the selected product's drilldown

#### Scenario: Multiple contributing lines do not duplicate documents
- **WHEN** one purchase has multiple positive outstanding lines for the selected product
- **THEN** the list displays that purchase once

#### Scenario: Paid purchases remain visible
- **WHEN** an otherwise contributing purchase is fully paid
- **THEN** it remains visible because this drilldown represents goods outstanding rather than money outstanding

#### Scenario: Source set changes after page load
- **WHEN** a contributing purchase is archived or its remaining quantity is approved as received
- **THEN** a refreshed drilldown excludes that purchase if it no longer contributes

### Requirement: Projection drilldown has durable and coherent filtering
The product projection filter SHALL survive refresh, search, sorting, pagination, and business/date filter changes. The initial link SHALL select all businesses without date, payment, or summary-card restrictions. The view SHALL hide payment summary cards in projection mode and SHALL show an empty state when no contributing purchase remains.

#### Scenario: Refresh and pagination retain product scope
- **WHEN** the user reloads or moves between pages in a product projection drilldown
- **THEN** only purchases contributing to that product remain eligible

#### Scenario: Additional filters narrow the source set
- **WHEN** the user applies business, date, or search filters
- **THEN** results satisfy those filters and the product's positive-outstanding constraint

#### Scenario: No source documents remain
- **WHEN** no eligible purchase has positive outstanding quantity for the product
- **THEN** the view shows no purchase rows and retains its product scope label

#### Scenario: Invalid product identifier
- **WHEN** a projection link names a missing product or an invalid identifier
- **THEN** the request returns a validation or not-found response rather than an unrestricted purchase list

### Requirement: Projection navigation preserves global purchase authorization and payment eligibility
Projection list and document detail access SHALL require `purchasePayments.global.access`. Approved unreceived source documents SHALL be readable in projection context without becoming payment candidates. Normal standalone and supplier-embedded global payment behavior SHALL retain existing eligibility, permissions, summaries, and allocation rules.

#### Scenario: User inspects an approved source document
- **WHEN** an authorized user opens an approved unreceived purchase from the product drilldown
- **THEN** the matching document is readable across businesses without changing the active business
- **AND** no payment action becomes available solely because it appears in projection mode

#### Scenario: Projection context cannot expose unrelated documents
- **WHEN** a projection-context detail request targets a purchase that does not contribute to the selected product
- **THEN** the system denies or returns not found for that projection-context request

#### Scenario: Unauthorized direct request
- **WHEN** a user without global purchase access directly requests the filtered list or source detail
- **THEN** access is denied

#### Scenario: Standard payment views are unchanged
- **WHEN** the standalone or supplier-embedded workspace is opened without projection context
- **THEN** existing payment eligibility and summary behavior apply
- **AND** approved unreceived purchases do not become payment candidates
