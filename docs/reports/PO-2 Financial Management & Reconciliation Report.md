# PO-2 — Financial Management & Reconciliation

Platform Owner Workspace • Local development only • No production changes, no real-money transactions, no commits/pushes.

PO-1 workspace access is confirmed and FW-3 sandbox integration is accepted. This report covers PO-2 only.

---

## 1. Implemented financial modules

Extends the existing `/platform` workspace and reuses existing payment components, services, APIs and the `platform.role` authorization architecture. No functionality was duplicated.

| Module | Status | Notes |
| --- | --- | --- |
| Payments & Revenue | Extended | Existing workspace + new **Currency** and **Payment environment** filters on the review/transaction queue. |
| Invoices | New | Unified directory across **both** billing domains, domain-aware detail resolution. |
| Collection Accounts | Preserved | Existing MTN MoMo / Airtel Money / bank / other manual methods + Flutterwave configuration, unchanged. |
| Verification Queue | Preserved | Existing Manual Deposit verification flow intact (exact amount/currency, reference uniqueness, atomic settlement, idempotency, entitlement enforcement). |
| Reconciliation | New | Queue of received funds whose entitlement activation is blocked, plus evidence-only resolution. |
| Financial Audit History | Preserved | Existing platform payment audit log surface. |

---

## 2. Routes & navigation

### Backend (`backend/routes/api.php`, prefix `admin/platform-payments`, `platform.role` middleware)

- `GET  /v1/admin/platform-payments/invoices` → `listInvoices` (`invoices_view`)
- `GET  /v1/admin/platform-payments/invoices/{invoiceId}` → `getInvoice` (`invoices_view`) — Organization domain, domain-aware (see §6)
- `GET  /v1/admin/platform-payments/invoices/{domain}/{invoiceId}` → `getInvoiceDomain` (`invoices_view`)
- `GET  /v1/admin/platform-payments/reconciliation` → `reconciliationQueue` (`invoices_view`)
- `POST /v1/admin/platform-payments/reconciliation/{domain}/{paymentId}/resolve` → `resolveReconciliation` (`invoices_verify_reject`)

Authorization is enforced on the backend via the existing `EnsurePlatformRole` middleware and `PlatformAuthorizationService` capabilities. No new authority model was introduced.

### Frontend (Next.js App Router)

- `/platform/invoices` → `PlatformInvoicesWorkspace.tsx`
- `/platform/reconciliation` → `PlatformReconciliationWorkspace.tsx`
- Sidebar: `Invoices` nav item added (`implemented: true`); `Reconciliation` promoted from a PO-2 "upcoming" badge to `implemented: true` (both gated by `can_view_invoices`).
- Platform Overview quick-access now links to Invoices and Reconciliation; the scope notice reflects PO-2 as active.

### API client (`frontend/src/lib/api-client.ts`)

Added `getAdminInvoices`, `getAdminInvoiceDetail`, `getAdminReconciliationQueue`, `resolveAdminReconciliation`; extended `getAdminPaymentQueue` with `currency` and `environment` filters.

---

## 3. Financial ownership boundaries

- **TYBUEL platform revenue** = Organization subscriptions + Independent Specialist subscriptions only. Revenue aggregation reads only `invoice_payments` / `specialist_invoice_payments`; **business-owned booking payments are never counted as TYBUEL revenue.**
- Money is always **grouped per currency and never combined into one total**.
- Metrics distinguish: verified revenue, outstanding invoices (pending-expected, not revenue), pending payments, rejected payments, unresolved received funds, sandbox transactions and production transactions.
- Sandbox gateway settlements remain **segregated** from verified revenue (existing FW-3 behaviour preserved).
- Historical records that cannot be reliably classified by environment are **labelled `unclassified`** (CASE projection on the transaction reference/gateway metadata) rather than assumed production.
- No financial statistics are fabricated — empty states render explicit zero/empty messaging.

---

## 4. Reconciliation behaviour

- A **second successful payment** against an already-settled invoice is **preserved** as `VERIFIED` with `resolution_status = requires_manual_resolution`; the invoice remains settled, **no duplicate subscription activation occurs**, an immutable `payment_resolution_required` audit record is written, and the item appears in the reconciliation queue.
- Received funds arriving **after cancellation/expiry** follow the same preservation path instead of being discarded.
- A **conflicting settled transaction reference** short-circuits via `hasSettledConflict()`; the reference/charge pairing is validated against the shared `platform_payment_references` registry (`claim_state`), so a transaction reference and charge ID always belong to the same authoritative attempt.
- **Resolution is evidence-only**: `resolveReconciliation()` records the outcome (`resolved` / `dismissed`), notes, administrator identity and timestamp into `metadata.reconciliation` plus audit history. It never refunds, credits, tops up a wallet, transfers balances, or changes entitlements.
- Received funds stay **separate from entitlement activation** until an administrator records the resolution.

---

## 5. Governance

- Authority boundaries between Platform Owner / Platform Super Admin / Developer / Support are preserved; `SUPPORT` retains `invoices_view` only and is rejected (403) on any financial mutation.
- Every financial mutation is attributable to an authenticated, authorized administrator (verified_by / resolved_by + audit log actor).
- Existing immutable records and the existing audit infrastructure are reused; administrator delegation was **not** implemented (belongs to PO-4).

---

## 6. Confirmed defect corrected

`Admin\PlatformPaymentController::getInvoice` previously resolved the invoice with an Organization-only `findOrFail`, so submitting a **Specialist invoice identifier returned an HTTP 500**. It now delegates to the domain-aware `PlatformPaymentVerificationService::getInvoiceDetail(DOMAIN_ORGANIZATION, $invoiceId)`, which throws `NotFoundHttpException` → **HTTP 404**. The new `{domain}` route variant also returns **404** for an unknown domain or a mismatched identifier. No 5xx is produced. Covered by an automated assertion.

---

## 7. Changed files & migrations

**No migrations were required.** The reconciliation columns (`resolution_status`, `resolution_reason`), the `pending` / `verified` payment statuses and the existing `metadata` JSON column were reused.

Changed / created:

- `backend/app/Services/PlatformPaymentVerificationService.php`
- `backend/app/Http/Controllers/Admin/PlatformPaymentController.php`
- `backend/routes/api.php`
- `backend/tests/Feature/PlatformPaymentAdministrationTest.php` (new PO-2 test method)
- `frontend/src/lib/api-client.ts`
- `frontend/src/lib/platform.ts`
- `frontend/src/components/admin/platform-payments/types.ts`
- `frontend/src/components/platform/payments/PlatformPaymentsWorkspace.tsx`
- `frontend/src/components/platform/payments/PlatformInvoicesWorkspace.tsx` *(new)*
- `frontend/src/components/platform/payments/PlatformReconciliationWorkspace.tsx` *(new)*
- `frontend/src/app/platform/invoices/page.tsx` *(new)*
- `frontend/src/app/platform/reconciliation/page.tsx` *(new)*
- `frontend/src/app/platform/page.tsx`

All pre-existing modified and untracked work was preserved; nothing was reverted or overwritten.

---

## 8. Verification results

| Check | Result |
| --- | --- |
| `php -l` on the 3 changed backend files | Clean |
| `npx tsc --noEmit` (frontend) | Pass |
| ESLint on changed frontend files | New/edited components clean; `api-client.ts` reports only **pre-existing** `no-explicit-any` baseline violations (all outside the new methods) |
| `php artisan test --filter=PlatformPaymentAdministrationTest` | **6 passed** (101 assertions) — includes the new PO-2 test |
| Adjacent suites: `PlatformSubscriptionCheckoutTest`, `PlanTransitionIntegrityTest`, `ManualDepositCheckoutTest`, `ManualDepositFoundationTest`, `PlatformWorkspaceFoundationTest`, `AdminEndpointAuthorizationTest` | **66 passed** (368 assertions) |
| `FlutterwaveGatewayCheckoutTest`, `SpecialistFlutterwaveGatewayCheckoutTest` | Pass |

The new PO-2 test asserts: both billing domains visible; correct per-domain detail; **Specialist invoice id → 404 (not 500)** and unknown domain → 404; second successful payment does **not** duplicate activation (invoice stays paid, no extra subscription); received funds preserved as `requires_manual_resolution` and surfaced in the reconciliation queue; evidence-only resolution recorded and audited; `SUPPORT` blocked (403). Tenant isolation remains enforced by the existing real-PostgreSQL RLS test.

Verification used isolated test users only. The Platform Owner's account and credentials were not touched.

---

## 9. Outstanding policy decisions

- **Disposition of genuinely received duplicate/late funds.** PO-2 preserves the funds and records an attributable resolution, but intentionally introduces **no automatic refunds, wallets, credits or balance transfers**. Deciding whether such funds should be refunded, credited against a future period, or reversed in the bank requires a new **commercial policy decision** and is reported here rather than invented.

---

## 10. Remaining blockers

- **Pre-existing, unrelated failure:** `tests/Feature/CommercialLifecycleIntegrationTest.php` → `test_organization_full_commercial_lifecycle_with_scheduled_downgrade` fails on the renewal→scheduled-downgrade switch. This reproduces identically with the PO-2 service change stashed, so it is not caused by PO-2. It lies outside PO-2 scope (FW-1/FW-2/FW-3 were not reopened).
- **Pre-existing lint baseline:** `frontend/src/lib/api-client.ts` carries repository-wide `no-explicit-any` violations that predate PO-2.

No production changes, no real-money transactions, no commits or pushes were performed. Implementation stops after PO-2.
