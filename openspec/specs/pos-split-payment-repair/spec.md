# pos-split-payment-repair Specification

## Purpose

Detect and correct inherited checkout payments on owner-split POS Sales while preserving genuine collections and a complete correction audit trail.

## Requirements

### Requirement: Historical audit defaults to read-only
The system SHALL provide a historical audit that defaults to dry-run, scans across owner settings in bounded batches, supports transaction and date filters, and reports candidate checkout, Sale, and payment identities, evidence, current and proposed balances, and classification without modifying business or audit records.

#### Scenario: Scan past split checkouts
- **WHEN** the audit is run without an apply option
- **THEN** it reports verified-repairable, manual-review, clean, and already-repaired results or summary counts without database writes
- **AND** candidates include both zero-total and positive-total Sales receiving zero original payment allocation

### Requirement: Repair eligibility requires checkout provenance
The system MUST identify exact erroneous checkout-origin payment rows from consistent captured payment, split allocation, and posting evidence. Zero Sale total, matching amount, matching timestamp, or aggregate overpayment alone MUST NOT establish eligibility. Missing, contradictory, or dependent settlement evidence MUST yield manual review.

#### Scenario: Verified free-accessory duplicate
- **WHEN** captured checkout evidence establishes a Rp1,000,000 payment to the Rp13,100,000 owner Sale and none to the Rp0 accessory Sale, but both received that payment
- **THEN** the accessory payment is proposed for invalidation and the legitimate payment is retained

#### Scenario: Positive-total unpaid group
- **WHEN** reliable original evidence establishes zero allocation to a positive-total owner Sale but that Sale inherited the original payment entries
- **THEN** those exact inherited entries are candidates even though the Sale total is positive

#### Scenario: Dependent or ambiguous history
- **WHEN** original evidence conflicts or the candidate has returns, refunds, credit applications, owner transfers, replacement history, or ambiguous later collections
- **THEN** automatic repair is refused with a reason and the records remain unchanged

### Requirement: Apply is explicitly selected and audited
The system SHALL require explicit transaction selection, originating business setting, actor, reason, and a matching preview evidence fingerprint for apply. It MUST invalidate only verified erroneous payment rows, retain their identity and original amount, preserve legitimate later collections, and record the evidence and before/after settlement values.

#### Scenario: Apply POS 16924 correction
- **WHEN** unchanged verified evidence selects payment 215337 for correction
- **THEN** payment 215337 is invalidated and payment 215336 stays active
- **AND** POS paid becomes Rp1,000,000 and due remains Rp12,100,000
- **AND** the Rp0 Sale is settled while the POS remains partially paid

#### Scenario: Unselected or stale apply
- **WHEN** apply lacks required selection or audit metadata, or the evidence differs from the preview
- **THEN** the correction is rejected without settlement changes

### Requirement: Repair preserves original checkout facts
Repair MUST preserve checkout tender, payment allocations, response and receipt snapshots, original session cash facts, product prices, Sale totals, stock, dispatches, and costs. It SHALL recalculate current Sale and POS settlement from canonical active data after invalidation.

#### Scenario: Genuine later collection remains
- **WHEN** a verified erroneous checkout payment can be distinguished unambiguously from an independent later collection without dependent settlement history
- **THEN** only the erroneous row is invalidated and the later collection remains active in recalculated balances

### Requirement: Repair is atomic and repeatable
Each checkout correction SHALL lock and revalidate relevant settlement evidence and commit invalidation, balance reconciliation, and audit together. Any failure MUST roll back the entire checkout correction. Repeating a successful repair MUST NOT invalidate additional payments or create duplicate success audits.

#### Scenario: Failure after invalidation
- **WHEN** reconciliation or audit persistence fails
- **THEN** payment state, Sale headers, and audit data remain as before the correction

#### Scenario: Rerun completed correction
- **WHEN** the same checkout is processed after successful repair
- **THEN** it reports already repaired without further financial mutations
