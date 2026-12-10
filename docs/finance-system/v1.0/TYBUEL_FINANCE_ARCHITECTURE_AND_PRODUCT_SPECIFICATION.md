# TYBUEL Finance
## Architecture & Product Specification
**Version:** 1.0  
**Status:** Proposed architecture baseline  
**Product:** TYBUEL — The Beauty & Wellness Ecosystem  
**Studio:** EOXY STUDIO

---

## 1. Product Vision

TYBUEL Finance is a shared financial management and accounting capability within the TYBUEL ecosystem.

It enables beauty and wellness businesses to manage their financial operations, maintain accurate accounting records, manage payments and staff compensation, and understand business performance.

It must support both:

- Independent businesses operating as a single financial entity.
- Organizations operating multiple businesses or financial entities with independent accounting books and consolidated group reporting.

The architecture must be reusable across salons, barbershops, spas, wellness centres, beauty schools and future business verticals.

**Core principle:** One Organization may own or manage multiple Financial Entities. Each Financial Entity maintains independent accounting records, while the Organization receives consolidated financial visibility.

## 2. Foundational Domain Architecture

The existing TYBUEL hierarchy remains:

**Platform → Organization → Provider → Location**

Financial Entities introduce a separate accounting dimension. They do not replace or redefine the existing hierarchy.

### 2.1 Organization

The Organization is the group-level ownership and management boundary.

It provides:

- Group-wide financial oversight.
- Financial Entity administration.
- Consolidated reporting.
- Organization-level financial permissions.
- Subscription and billing management for TYBUEL itself.

An Organization is not automatically a single accounting or legal entity.

### 2.2 Provider

A Provider represents an operating business, such as a salon, spa or barbershop.

It owns or manages operational activities, including:

- Services and products.
- Bookings and sales.
- Customers.
- Operational staff.
- Business-level performance.

A Provider must be explicitly associated with its relevant Financial Entity or Entities.

### 2.3 Location

A Location represents a physical operating branch or service-delivery location belonging to a Provider.

It provides location-level operational and financial reporting where applicable.

A Location does not automatically become a Financial Entity.

### 2.4 Financial Entity

A Financial Entity is an independent accounting boundary within an Organization.

Each Financial Entity maintains its own:

- Chart of accounts.
- General ledger.
- Journal entries.
- Financial accounts.
- Income and expenses.
- Accounts receivable and payable.
- Accounting periods.
- Reconciliation records.
- Financial statements.
- Accounting audit history.

Financial Entities must remain independently reportable.

### 2.5 Relationship model

The intended conceptual model is:

- One Organization can have multiple Financial Entities.
- One Financial Entity can account for multiple Providers.
- A Provider is explicitly assigned to its Financial Entity.
- A Provider may potentially serve multiple Financial Entities through an explicit allocation arrangement.
- Locations inherit their Provider's financial association unless an approved, more specific allocation is configured.
- All associations must be traceable and auditable.

Do not assume that a Provider, Location and Financial Entity are interchangeable.

## 3. Financial Entity Management

Organization administrators must be able to:

- Create and configure Financial Entities.
- Set their names, descriptions and relevant identifiers.
- Associate Providers and Locations.
- Assign finance users and permissions.
- Configure currencies and accounting periods.
- View each entity's financial position.
- View consolidated group reports.

Financial Entity configuration should support future legal and accounting requirements without assuming that every entity has the same legal structure.

The system must distinguish:

- Legal ownership.
- Operational responsibility.
- Accounting responsibility.
- Financial reporting responsibility.

Changes to a Provider's Financial Entity association must preserve historical financial records. Historical transactions must not silently move into a new entity.

## 4. Shared Accounting Engine

The accounting engine is a shared platform capability, not a separate implementation for every business vertical.

### 4.1 Double-entry accounting

The engine must support:

- Debits and credits.
- Balanced journal entries.
- General ledger accounts.
- Journal posting and reversal.
- Accounting periods.
- Opening balances.
- Financial statements.
- Audit trails.

Posted accounting entries must not be silently overwritten or deleted. Corrections should use controlled reversals and replacement entries.

### 4.2 Chart of accounts

Each Financial Entity must have its own chart of accounts.

TYBUEL may provide configurable default templates for different business types, but each entity must be able to maintain its own accounting structure.

### 4.3 Accounting reports

At minimum:

- Profit and Loss Statement.
- Balance Sheet.
- Cash Flow Statement.
- Trial Balance.
- General Ledger.
- Accounts Receivable.
- Accounts Payable.
- Expense Reports.
- Revenue Reports.
- Financial Account Reconciliation.

Reports must respect the selected Financial Entity and accounting period.

## 5. Financial Accounts

TYBUEL Finance must support different types of financial accounts:

- Bank accounts.
- Mobile money accounts.
- Cash accounts.
- Payment-provider clearing accounts.
- Wallet or settlement accounts.
- Other configurable financial accounts.

Account ownership and settlement permissions must be explicit.

An Organization-level view does not mean that every Financial Entity automatically shares one unrestricted pool of money.

The system must distinguish:

1. **Accounting balance:** The balance recorded in the books.
2. **Wallet or provider balance:** The balance reported by the external payment provider.
3. **Available balance:** The amount currently available for permitted use or settlement.

These values may differ and must not be treated as interchangeable.

## 6. Payments Engine

The payments engine handles financial activity generated by TYBUEL business operations.

Core capabilities:

- Customer payment collection.
- Payment confirmation.
- Partial and full payments.
- Refunds.
- Transfers.
- Settlements.
- Payouts.
- Payment reconciliation.
- Payment-provider integration.

Every payment must have a traceable relationship to the relevant operational event, Provider, Location where applicable, Financial Entity and external payment reference.

A payment must not be counted as revenue merely because money has moved between accounts.

### 6.1 Payment-provider integration

TYBUEL should initially integrate with appropriately licensed payment providers.

TYBUEL must not assume that it can independently hold customer funds, operate a regulated wallet or transmit money without confirming the applicable regulatory requirements and partner capabilities.

Where a provider supports segregated accounts or subaccounts, TYBUEL can map these to Financial Entities.

Where one external collection account serves multiple entities, TYBUEL must maintain reliable internal attribution and reconciliation.

## 7. Expenses and Procurement

The shared expense-management capability must support:

- Expense recording.
- Expense categorization.
- Supplier records.
- Purchase requests.
- Approval workflows.
- Receipts and supporting documents.
- Recurring expenses.
- Expense allocation.
- Payment tracking.
- Expense reporting.

Shared costs must be allocatable between Financial Entities using explicit, auditable allocation rules.

The system must not automatically charge the same shared expense to multiple entities.

## 8. Team Finance

Team Finance is a shared capability across TYBUEL business verticals.

It should support:

- Compensation and salary records.
- Commission calculations.
- Staff advances.
- Deductions.
- Bonuses and incentives.
- Payout batches.
- Payment approvals.
- Compensation history.
- Financial reporting.

A person should have one identity even when working across multiple Providers or Locations.

Their Organization membership, Provider assignments, Location assignments, finance permissions and payment entitlements must remain distinct.

Payroll and statutory deduction rules must be configurable by jurisdiction. TYBUEL must not assume that one country's payroll rules apply everywhere.

## 9. Commissions and Compensation Rules

The commission engine should be reusable.

It must support configurable rules based on:

- Service completed.
- Product sold.
- Revenue collected.
- Staff role.
- Service category.
- Provider.
- Location.
- Commission percentage or fixed amount.
- Approved compensation arrangements.

Commission calculations must be traceable to their underlying transactions.

A commission must not be paid twice because an operational event was processed more than once.

## 10. Inter-Entity Accounting

Where an Organization operates multiple Financial Entities, TYBUEL must support legitimate financial relationships between them.

Examples include:

- Inter-entity receivables and payables.
- Internal sales and purchases.
- Transfers between financial entities.
- Shared service charges.
- Shared expense allocations.
- Reconciliation of inter-entity balances.
- Consolidation elimination entries.

Inter-entity transfers must be recorded in both relevant sets of books.

They must not create artificial group revenue or expenses.

## 11. Multi-Currency and Accounting Periods

Financial Entities must be capable of operating with different currencies and accounting periods.

The system must distinguish:

- Transaction currency.
- Financial Entity's functional or base currency.
- Organization reporting currency.
- Exchange rates used.
- Exchange-rate differences.
- Reporting-period conversion.

Currency conversion must be reproducible and auditable.

Consolidated reporting must preserve the original entity-level records and document conversion adjustments.

## 12. Consolidation Engine

The Organization's consolidated financial reporting is a separate reporting layer.

It must not merge or overwrite the underlying Financial Entity books.

The consolidation engine should support:

- Consolidated income statements.
- Consolidated balance sheets.
- Consolidated cash-flow reporting.
- Group revenue and expenses.
- Inter-entity balance matching.
- Elimination entries.
- Currency conversion.
- Consolidation adjustments.
- Entity-by-entity comparisons.
- Consolidation audit history.

Users must be able to move from a consolidated figure to its contributing Financial Entities and underlying transactions, subject to their permissions.

Consolidated reporting must avoid double-counting internal transfers, sales and balances.

## 13. Business Vertical Integration

The shared finance engine should not be rebuilt for every business category.

Business verticals generate financial events and provide business-specific rules. The shared finance engine processes the resulting financial records.

| Business vertical | Example financial events |
|---|---|
| Salon | Completed services, retail sales, commissions |
| Barbershop | Haircuts, grooming services, product sales |
| Spa | Treatments, packages, memberships |
| Beauty school | Tuition, enrolments, course payments |
| Wellness centre | Consultations, programmes, packages |

This creates a reusable financial foundation while allowing each vertical to retain its own operational workflows.

## 14. Organization Console and Finance Workspaces

TYBUEL Finance must integrate into the wider Organization Console and Provider Workspace.

### Organization Finance

Designed for CEOs, owners and authorized Organization administrators.

Provides:

- Group financial overview.
- Financial Entity management.
- Consolidated reports.
- Entity comparisons.
- Group-level cash and payment visibility.
- Inter-entity reporting.
- Finance permissions.
- Organization-level financial oversight.

### Financial Entity Finance

Provides independent accounting management for an individual Financial Entity.

Includes:

- Accounts.
- Transactions.
- General ledger.
- Journals.
- Expenses.
- Receivables and payables.
- Reconciliation.
- Financial statements.

### Provider Finance

Provides operational financial visibility for an individual business.

Includes:

- Sales and collections.
- Service and product revenue.
- Expenses.
- Staff commissions.
- Provider performance.
- Relevant financial summaries.

### Location Finance

Provides location-scoped financial reporting where configured.

All four views must reconcile to the same underlying financial records. They are permission-aware perspectives, not separate accounting engines.

## 15. Permissions, Approvals and Audit

Finance access must support scope-based permissions.

Possible scopes:

- Organization.
- Financial Entity.
- Provider.
- Location.

Permissions should distinguish:

- View financial information.
- Create transactions.
- Edit unposted records.
- Post journal entries.
- Approve expenses.
- Manage financial accounts.
- Process refunds.
- Approve payouts.
- Manage commissions.
- View reports.
- Manage accounting configuration.

Approval thresholds should be configurable.

Sensitive financial actions must be recorded in an audit history with the actor, action, affected record and timestamp.

A user with access to one Financial Entity must not automatically gain access to every other entity.

## 16. TYBUEL Subscription Billing Is Separate

TYBUEL's own commercial subscription system must remain separate from customer business accounting.

The Organization subscribes to TYBUEL.

The Organization's Financial Entities account for their own business activities.

Consequently:

- TYBUEL subscription charges are platform billing.
- Customer business revenue is business accounting.
- TYBUEL subscription status must not determine ownership of business funds.
- Financial Entity accounting must not be mixed with TYBUEL's internal subscription ledger.

The approved Organization-level subscription model remains unchanged.

## 17. Security and Data Integrity Principles

The implementation must preserve the existing TYBUEL security architecture.

Required principles:

- Organization isolation.
- Financial Entity scope enforcement.
- Provider and Location scope enforcement.
- Server-authoritative authorization.
- No trust in client-supplied tenant identifiers without authorization checks.
- Auditable financial changes.
- Idempotent financial event processing.
- Balanced accounting entries.
- Controlled journal reversals.
- No silent deletion of posted financial records.
- Traceable external payment references.
- Secure handling of financial documents and sensitive records.

Financial Entity isolation must be implemented in addition to, not instead of, existing Organization-level isolation.

## 18. Recommended Domain Boundaries

The following are logical modules. They do not necessarily require separate deployable applications or microservices.

1. Financial Entity Management
2. Accounting Engine
3. Chart of Accounts
4. Financial Accounts
5. Payments Engine
6. Expenses and Procurement
7. Team Finance
8. Commission Engine
9. Inter-Entity Accounting
10. Consolidation Engine
11. Finance Permissions and Audit
12. Financial Reporting

These modules should integrate through clearly defined domain services and financial events.

## 19. Important Decisions Still Requiring Formal Resolution

The following matters must be settled before their respective implementation work begins:

1. Whether Financial Entities can exist before any Provider is created.
2. Whether one Provider may be allocated across multiple Financial Entities and how revenue and expenses are apportioned.
3. How legal ownership differs from accounting responsibility.
4. How Provider-to-Financial Entity changes are effective-dated.
5. How shared costs are allocated and approved.
6. How payment-provider accounts and settlement arrangements map to Financial Entities.
7. Which currencies and accounting-period configurations are supported in the first release.
8. Which local statutory accounting and tax requirements must be supported for the initial market.

These are controlled design decisions, not reasons to redesign the existing Organization architecture.

## 20. Recommended Implementation Strategy

Implementation should be incremental and evidence-based.

### Phase 1 — Domain and Architecture Foundation

- Review existing Organization, Provider and Location models.
- Review existing finance-related tables, services and transactions.
- Confirm existing accounting functionality before introducing new structures.
- Define Financial Entity ownership and association rules.
- Define authorization and RLS boundaries.
- Approve the domain model before migrations.

### Phase 2 — Financial Entity Foundation

- Introduce Financial Entity management.
- Associate Providers and Locations explicitly.
- Implement entity-scoped permissions.
- Preserve historical associations and records.
- Test isolation and authorization.

### Phase 3 — Core Accounting

- Chart of accounts.
- Journal entries.
- Double-entry posting.
- General ledger.
- Accounting periods.
- Core financial statements.

### Phase 4 — Operational Finance

- Financial accounts.
- Payment collection and reconciliation.
- Expenses and procurement.
- Team Finance.
- Commissions and payouts.

### Phase 5 — Multi-Entity Accounting

- Inter-entity transactions.
- Shared-cost allocation.
- Inter-entity reconciliation.
- Multi-currency support where approved.

### Phase 6 — Consolidation and Organization Finance

- Consolidated reports.
- Elimination entries.
- Organization Finance workspace.
- Entity comparisons.
- Group-level reporting and audit trails.

Each phase requires focused acceptance criteria and targeted tests. Existing security and architecture evidence should be reused rather than repeatedly restarting broad audits.

## 21. Non-Negotiable Architectural Decisions

1. One Organization may contain multiple Financial Entities.
2. Each Financial Entity maintains independent accounting books.
3. Organization consolidation is a separate reporting layer.
4. Providers and Locations are not automatically Financial Entities.
5. Financial associations must be explicit and traceable.
6. Posted accounting records must remain auditable.
7. Inter-entity transactions must be represented correctly in both entities.
8. Shared finance infrastructure must serve all TYBUEL verticals.
9. Financial permissions must respect Organization, Entity, Provider and Location scopes.
10. TYBUEL subscription billing remains separate from customer business accounting.

---

**Architecture baseline conclusion**

TYBUEL Finance should be developed as a shared, modular financial platform capability supporting independent business accounting and Organization-wide consolidated reporting.

The existing Organization → Provider → Location architecture remains intact. Financial Entities introduce the accounting boundary needed to support more complex organizations without forcing every business, branch or operating unit into the same set of books.

**This specification establishes the intended product direction. It does not authorize schema migrations, production changes or implementation until the existing codebase has been checked against the approved domain model.**
