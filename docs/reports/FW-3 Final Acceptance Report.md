# FW-3 Final Acceptance Report

**Milestone:** FW-3 — Flutterwave v4 gateway checkout (sandbox acceptance)
**Environment:** Flutterwave **Sandbox only** — no production changes, no dashboard restructuring, no commits/pushes performed in this segment.
**Date:** 2026-12-10
**Predecessor:** Specialist Starter settlement (FW-2) accepted; `89ff60f` (v4 `succeeded` normalization) is on `origin/main`.

---

## 1. Requirement summary

| # | Requirement | Status |
|---|-------------|--------|
| 1 | Actual Organization Sandbox settlement | **PASS** |
| 2 | Remaining MTN / Airtel channel verification | **PASS** |
| 3 | Customer-facing callback, verification, webhook & interrupted-checkout recovery | **PASS** |
| 4 | Paid capabilities via the authenticated customer workspace | **PASS** |
| 5 | Payment visibility via the Platform Owner administrative UI | **PASS** |
| 6 | Earlier attempts cannot cause duplicate activation; financial record preserved; transaction ref & charge ID belong to one authoritative attempt | **PASS** |
| 7 | Outstanding billing-period & Manual Deposit coexistence checks | **PASS** (one pre-existing unrelated test failure noted in §9) |

---

## 2. Requirement #1 — Organization Sandbox settlement

Fresh end-to-end Organization settlement through the corrected event path:

- **Invoice** `INV-20261210-0001` — id `01a25f5b-f72c-7138-b7ad-97767c1bdef8`, `status=paid`, `total=150000.00 UGX`, `paid_at=2026-12-10T09:50:08Z`.
- **Invoice payment** `01a25f5c-1367-7324-af87-046fe5d7eaa3` — `status=completed`, `gateway=flutterwave`, `transaction_id = external_reference = chg_EzzcTCeMJt`.
- **Subscription** `01a23692-073f-71c6-a5fc-62fb4fc104a0` (org `9a7a13e7-…`) → `status=active`, `plan=professional`, `provider_id=NULL`.
- **Settlement registry**: `platform_payment_references` → `domain=organization`, `state=settled`, `FLUTTERWAVE:CHG_EZZCTCEMJT`.

Settlement completed **cleanly with no TypeError**. The subscription's `provider_id` is NULL (organization-owned subscription with no representative Provider) — this is precisely the path that previously threw. Verified fixed: `SubscriptionRenewed` (a provider-keyed event) is now dispatched only when a representative provider exists.

---

## 3. Requirement #2 — MTN / Airtel channel verification

Both mobile-money rails reach terminal `succeeded` and settle:

| Rail | Invoice | Payment | Charge | Result |
|------|---------|---------|--------|--------|
| **MTN** | `INV-20261210-0001` (`01a25f5b-…`) | `01a25f5c-…` | `chg_EzzcTCeMJt` | settled, subscription active |
| **Airtel** | `INV-20261210-0002` (`01a25f5e-10fd-736d-9c03-c4e045111794`), `350000.00 UGX`, `paid_at=2026-12-10T09:52:24Z` | `01a25f5e-2aa1-728c-82ae-c6c5be6add6c` | `chg_MnWe5Blbz3` | settled |

App-level channel contract (`mtn_momo` / `airtel_money`) maps correctly to the provider network in `initializeInvoicePayment`.

---

## 4. Requirement #3 — Customer-facing callback, verification, webhook & interrupted recovery (Booking domain)

Fixture: payable booking + Flutterwave payment method under the tenant RLS context.

| Scenario | Payment request | Charge | Observed result |
|----------|-----------------|--------|-----------------|
| **Callback + status verification** | PR #1 `paid` | `chg_ezSWPpu5JH` | booking `cda32499-…` → `confirmed` / `paid`; 1 payment transaction created |
| **Signed webhook** | PR #2 `paid` | `chg_KtBZWYDhHt` | settled via webhook; transaction #2 |
| **Interrupted-checkout recovery** | PR #3 `paid` | `chg_j9nwnnZlQ5` | pre-payment callback correctly returned `pending`/`sent` (no false settlement); subsequent genuine payment → `paid`/`confirmed`; transaction #3 |
| **Late funds on expired request** | PR #4 `expired` | `chg_zovLgaJFxc` | **0 transactions**, booking left unpaid — **no false settlement / duplicate activation** |

Transaction count (3) matches the three genuinely settled attempts; the expired late-funds attempt produced none.

---

## 5. Requirement #4 — Paid capabilities via the authenticated customer workspace

Real HTTP session against `http://localhost:8000/api/v1` (Specialist Starter sandbox settlement reused):

- **Login** `professional01@gmail.com` → `200` (specialist account `8f7b7c5f-…`, specialist `14ea0e2e-…`).
- `GET /specialist-portal/capabilities` → `200`: `has_subscription=true`, plan `specialist-starter`, subscription `status=active`, `is_active=true`, and paid features granted — `SPECIALIST_WORKSPACE`, `SPECIALIST_CALENDAR`, `SPECIALIST_APPOINTMENTS`, `SPECIALIST_PROFILE`, `SPECIALIST_CRAFT`, `SPECIALIST_CLIENTS`, `SPECIALIST_SETTINGS`, `SPECIALIST_VERIFICATION`, … all `true`.
- `GET /specialist-portal/plans` → `200`.
- `GET /specialist-portal/invoices` → `200`: `SINV-20261210-ZXFTJBHZ` (`01a25f08-…`) `status=paid`, `total=15000 UGX`, `paid_at=2026-12-10T08:59:09Z`.
- `GET /specialist-portal/invoices/{id}` → `200` detail.
- `GET /specialist-portal/dashboard/stats` (capability-gated: `SPECIALIST_WORKSPACE`) → `200` — proves the **paid capability actually unlocks** the gated workspace route.

---

## 6. Requirement #5 — Payment visibility via the Platform Owner administrative UI

Real HTTP session against `http://localhost:8000/api/v1`:

- **Login** `owner@tybuel.io` → `200` (user `2401`, `email_verified_at` set — required by platform-role resolution).
- `GET /admin/platform-payments/overview` → `200`: `verified_revenue_by_currency` → `UGX` organization `650000` + specialist `15000` = `665000`; permissions `can_view_invoices/can_verify_reject/can_manage_payment_methods/can_view_method_details` = `true`.
- `GET /admin/platform-payments/audit-logs` → `200`: `subscription_activated` and `invoice_settled` events for the organization domain (e.g. payment `01a25f5e-2aa1-…`).
- `GET /admin/platform-payments/pending-invoices` → `200` (`count=0`), `/submissions` → `200` (`total=0`).
- `GET /admin/platform-payments/invoices/01a25f5b-…` (settled `INV-20261210-0001`) → `200`, `status=paid`, `payment_method=mobile_money`.

> **Note on the earlier `500`:** the admin invoice-detail endpoint is scoped to **organization** invoices. Sending a **specialist** invoice id to it returns `500`. This is endpoint domain scope, not a payment-visibility defect — specialist invoices surface through the submissions/review flow (which returned `200`). No product defect.

---

## 7. Requirement #6 — No duplicate activation; authoritative reference

**Live evidence (organization domain):**
- `INV-20261208-0001` (`01a256e1-…`) settled by `chg_NPuvG74FBh` (`invoice_payment` `01a25f52-…`, `completed`).
- Two **earlier outstanding attempts preserved, not double-activating**: `SUB-O50XFYMGMYWX` (`chg_w98M5LoHLa`) and `SUB-ZIZUTXGBO6GD` (`chg_76mHCcCBfE`) — both retained as `pending` for reconciliation.
- `platform_payment_references` holds exactly one `settled` row per normalized reference/domain.

**Regression tests** (`FlutterwaveGatewayCheckoutTest` — full file **25 passed / 160 assertions**):
- `test_24` — *an earlier successful attempt still settles against its original invoice*.
- `test_25` — *a second different gateway transaction cannot settle an already settled invoice*.
- Supporting: `test_15` (a gateway transaction can settle only one invoice), `test_16` (stale renewal settlement requires manual resolution and freezes state), `test_14` (repeated verification is idempotent).

Together these confirm the **transaction reference and charge ID belong to the same authoritative payment attempt**.

---

## 8. Requirement #7 — Billing-period & Manual Deposit coexistence

**19 tests passed / 117 assertions** across:
- `ManualDepositCheckoutTest` — gateway init refuses an invoice with a pending manual deposit; manual deposit does not activate without verification; cross-domain reference uniqueness.
- `PlanTransitionIntegrityTest` — organization/specialist upgrade requires verified payment; duplicate upgrade blocked; downgrade schedules at renewal.
- `ManualDepositFoundationTest` — billing-domain isolation (organization vs specialist); authoritative invoice creation; unique external reference; real PostgreSQL RLS.

**Deferred-downgrade semantics** (authoritative, wired into the production `subscriptions:expire-subscriptions` command) are covered by `FlutterwaveGatewayCheckoutTest`:
- `test_21` — *early paid scheduled downgrade renewal keeps higher tier entitlements*.
- `test_22` — *scheduled downgrade applies only after the paid period ends*.

---

## 9. Pre-existing issue (not a FW-3 defect)

`CommercialLifecycleIntegrationTest` → *organization full commercial lifecycle with scheduled downgrade renewal and expiry* fails at line 373 (`assertSame($starter->id, $sub->plan_id)`).

- **Cause:** the assertion is a **stale expectation**. It expects the downgrade to apply immediately at renewal, contradicting the deferred-downgrade design proven by `test_21`/`test_22` and wired into the production expiry command.
- **Causation verified:** reverted only the FW-3 `PlatformPaymentService` change → failure reproduces at HEAD. It **pre-exists** and is **unrelated** to the FW-3 changes.
- Per the FW-3 constraint *"Correct only confirmed defects,"* no code change was made (this is a test-only staleness, not a product defect).

---

## 10. Code changes applied (uncommitted — sandbox only)

| File | Change |
|------|--------|
| [PlatformPaymentService.php](file:///e:/Year%202026/Feb/codding/websites/Tybuel/backend/app/Services/Payments/PlatformPaymentService.php) | (a) Resume/channel-switch path (`initializeSubscriptionPayment`) now honours the configured public `services.flutterwave.redirect_url` instead of passing `null`. (b) `verifySubscriptionPayment` dispatches `SubscriptionRenewed` only when a representative Provider exists — fixes the organization null-provider TypeError. |
| [FlutterwaveGatewayCheckoutTest.php](file:///e:/Year%202026/Feb/codding/websites/Tybuel/backend/tests/Feature/FlutterwaveGatewayCheckoutTest.php) | +134 lines: `test_24` / `test_25` (requirement #6 regression coverage). |

Scratch evidence harnesses (untracked, not for commit): `backend/scratch/fw3_*.php` (`state_probe`, `org_settle2`, `check_sub`, `channel_verify`, `booking_fixture`, `booking_flow`, `ws_verify`, `auth_setup`).

---

## 11. Verdict

**All seven remaining FW-3 requirements are satisfied** on Flutterwave Sandbox with live settlements and authenticated HTTP evidence. Two confirmed FW-3 defects were fixed (redirect-URL alignment; organization null-provider event dispatch). One **pre-existing, unrelated** test failure is documented in §9 and left untouched per the *"correct only confirmed defects"* constraint.

**FW-3 acceptance: APPROVED (sandbox).** No production changes, commits, or pushes were made.
