# PR-1 — Regression Remediation Report

**Phase:** PR-1 (first production-readiness phase, immediately after PO-1…PO-5 acceptance and closure of the Platform Owner Workspace programme)
**Date:** 2026-12-13
**Input backlog:** `docs/reports/PO-5 Integrated Platform Workspace Acceptance Report.md` §7 — *35 non-passing full-suite results* (`31 proven pre-existing · 3 unconfirmed · 1 environment skip`)
**Scope applied:** remediation of that backlog only — no re-audit, no rediscovery, no new features, no PO-1…PO-5 reopening, no commits or pushes.

---

## 1. Outcome

| | PO-5 backlog (input) | PR-1 final full suite |
| --- | ---: | ---: |
| Tests | 1465 | **1467** |
| Passed | 1430 | **1466** |
| Failed | 24 | **0** |
| Errors | 10 | **0** |
| Skipped | 1 (environment) | **1 (same environment skip)** |
| Non-passing | **35** | **1** (documented intentional skip) |

**34 of the 35 backlog results are remediated and green; the 35th is the pre-existing, intentionally skipped test that was already classified as an environment skip.**

- Targeted re-runs were executed **once per remediated group** (§3). The **full backend suite was executed exactly once, at the end**.
- **No test was skipped, excluded or weakened** to reach green; every original assertion in the corrected tests still executes.
- **No frontend file was modified**, therefore TypeScript/ESLint was not run (per the PR-1 verification rule).
- One genuine **production defect** was found and fixed (Group C); the remaining four groups were **test-side defects** (incomplete fixtures and stale expectations) against product behaviour that is correct under the approved rules.

---

## 2. Original failing tests (as carried by PO-5 §7.2)

| # | Test(s) | Count | Reported failure |
| --- | --- | ---: | --- |
| A | `SessionApiTest` (9 failures + 6 errors) | 15 | `403` instead of `200/422`; downstream `Undefined array key "expected_end_at" / "overrun" / "session_status"` |
| A | `SpecialistPortalCustomersTest` | 11 | `403 This feature requires a Starter or Pro subscription.` from `SpecialistCapabilityMiddleware` instead of `200/400/404/422` |
| B | `MembershipJourneyApiTest` (4 errors) | 4 | `Too few arguments to function MembershipController::index()/invoices(), 1 passed … exactly 2 expected` |
| C | `CheckoutCanonicalActivationTest::test_cash_confirmation_cannot_activate_or_record_twice` | 1 | `Failed asserting that 2 is identical to 1` (invoice carries two payment rows) |
| D | `CheckoutEntryPointConsistencyTest::test_both_entry_points_expose_their_distinct_contracts_but_both_surface_the_gateway_link` | 1 | exact-key list drift — actual payload carries an extra `payment_id` |
| D | `CheckoutEntryPointConsistencyTest::test_a_live_subscription_blocks_a_duplicate_checkout_from_either_entry_point` | 1 | expected `500`, got `409` on re-initialising a paid invoice |
| E | `CommercialLifecycleIntegrationTest::test_organization_full_commercial_lifecycle_with_scheduled_downgrade_renewal_and_expiry` | 1 | `assertSame($starter->id, $sub->plan_id)` — renewal→scheduled-downgrade keeps the wrong plan |
| — | Environment-dependent skip (`markTestSkipped`, WAVE_4_7) | 1 | intentional external-dependency skip |
| | **Total** | **35** | |

---

## 3. Root causes and corrections

Each group was investigated only as far as its failing implementation and expected contract, re-run after the correction, and never revisited.

### Group A — specialist capability gate vs. incomplete fixtures (26 tests) — *test defect*

**Root cause.** `specialist-portal/sessions/*` sits behind `specialist.capability:SPECIALIST_APPOINTMENTS` and `specialist-portal/customers` behind `specialist.capability:SPECIALIST_CLIENTS` (`backend/routes/api.php`). `SpecialistCapabilityResolver::allows()` returns `false` for a specialist with **no** `SpecialistSubscription`, so `SpecialistCapabilityMiddleware` returns `403 This feature requires a Starter or Pro subscription.` before any controller logic runs. `SessionApiTest` and `SpecialistPortalCustomersTest` created specialists (and the "wrong specialist" accounts used by the authorization assertions) **without any subscription**.

The 403 is **correct**: "no permanent Free package" is an approved rule and an unsubscribed specialist must not reach paid functionality. The **fixtures** were incomplete, not the gate.

**Correction.** Added `grantStarterEntitlements(Specialist)` to both test classes: creates an active `SpecialistSubscription` on the seeded `specialist-starter` plan (factory default `specialist-free` is deliberately *not* used) and clears the resolver cache. Applied in `setUp()` for the subject specialist **and** to the three "wrong specialist" accounts in `test_start_authorization_remains_unchanged`, `test_complete_authorization_remains_unchanged` and `test_cancel_authorization_remains_unchanged` — those accounts must pass the billing gate so the tests continue to assert the *authorization* rule (`422 You are not the assigned specialist for this booking.`).

**Safeguard preserved:** the capability middleware, resolver and the 403 contract are untouched; no assertion was relaxed.

**Re-run:** `SessionApiTest` **15/15**, `SpecialistPortalCustomersTest` **11/11**.

### Group B — direct controller invocation missing the injected argument (4 tests) — *test defect*

**Root cause.** `MembershipController::index()` and `invoices()` take a second parameter, `OrganizationBillingCheckoutService`. Under HTTP the container injects it; `MembershipJourneyApiTest` deliberately invokes the controllers **directly** (documented in its own docblock — no HTTP/middleware stack), so the argument was never supplied → `Too few arguments`.

**Correction.** Test-only: added an `orgCheckout()` helper returning `app(OrganizationBillingCheckoutService::class)` and passed it at the four call sites. No controller signature was changed.

**Re-run:** `MembershipJourneyApiTest` **9/9**.

### Group C — duplicate payment row on cash confirmation (1 test) — **production defect, fixed**

**Root cause.** `InvoiceService::confirmCashPayment()` located the reusable pending payment with a `payment_method = 'cash'` filter. A subscription checkout had already created a pending attempt through the canonical rail (`PlatformPaymentService::initializeInvoicePayment()` → `payment_method = $gatewayChannel ?: 'mobile_money'`), so no cash row was found and a **second** `InvoicePayment` row was created for the same invoice: the invoice ended with 2 payment rows (1 live + 1 stale pending gateway attempt that could later be settled — a double-recording path). The sibling `verifyManualPayment()` has no such method filter and passed its equivalent test.

**Correction (production code).** `confirmCashPayment()` now settles the invoice's **existing** `pending` / `pending_verification` attempt instead of minting a new row: it selects any pending row for the invoice (preferring a cash row, newest submission first — same ordering as `verifyManualPayment()`), records the confirmation as cash, and preserves the existing external reference when the caller supplies none. Exactly one payment row remains per confirmation.

**Safeguard preserved and re-verified:** the shared settlement-reference registry is still enforced on this legacy path — `PlatformPaymentAdministrationTest` (which asserts `confirmCashPayment` **cannot** reuse an already-settled reference and must throw `ConflictHttpException`) was re-run after the change: **6/6 passed**.

**Re-run:** `CheckoutCanonicalActivationTest` **9/9** (both "cannot activate or record twice" tests, cash *and* manual).

### Group D — stale response/status expectations against HEAD contracts (2 tests) — *test defect*

Both failures predate this phase: the test file is byte-identical to `HEAD`, and the behaviour it contradicts is **also** at `HEAD` (verified with `git show HEAD:…`).

1. **`payment_id` key drift.** Both entry points surface the `InvoicePayment` row they just created — `PlatformPaymentService::startSubscriptionCheckout()` (`'payment_id' => $result['payment_id'] ?? null`) and `PlatformPaymentController::initializeSubscriptionPayment()` (`'payment_id' => $result['payment_id'] ?? null`) — and both do so at `HEAD`. The test's exact-key lists omitted it.
   **Correction:** the key was added to **both** expected lists (entry point A after `invoice_number`, entry point B after `success`) with an inline justification. It is an additive field that identifies the payment attempt for resume/verification; no response was narrowed and no consumer (frontend or backend) reads a key that disappeared.
2. **`500` vs `409`.** Re-initialising an already-paid invoice raises `ConflictHttpException('Invoice is already paid.')` in the canonical rail, and `PlatformPaymentController` maps `ConflictHttpException` → **409** at `HEAD` (with `\Exception` → 500 reserved for genuine server errors).
   **Correction:** expectation changed `500` → `409`, with an inline comment. 409 is the semantically correct status for a deliberate conflict **and** matches entry point A, which already returns 409 for the same condition; reporting it as 500 would misclassify a guard as a server failure. The `already paid` message assertion and every duplicate-checkout/subscription-count assertion are unchanged.

**Re-run:** `CheckoutEntryPointConsistencyTest` **5/5**.

### Group E — renewal-boundary fixture vs. early-renewal downgrade deferral (1 test) — *test defect*

**Root cause.** The test set `renews_at = now()->subHour()` but left `ends_at = now()->addDays(2)`. `SubscriptionService::applyPaidRenewal()` deliberately distinguishes the two cases: when `ends_at` is still in the future the verified renewal **extends the paid period and defers the scheduled downgrade** (`metadata.paid_pending_downgrade`, billing event `downgrade_scheduled_paid`, higher tier retained until the period closes); the plan switch happens only when the paid period has actually ended.

That deferral is the **accepted scheduled-downgrade integrity behaviour** documented in FW-3 §14.21/14.22 and locked in by the passing `FlutterwaveGatewayCheckoutTest::test_21` (*early paid scheduled downgrade renewal keeps higher tier entitlements*) and `test_22` (*scheduled downgrade applies only after the paid period ends*), plus `SubscriptionService::applyDuePaidDowngrades()` which applies the deferred plan at the period boundary. The `+2 days` fixture therefore did not represent the "renewal boundary" its own comment describes (`renews_at` and `ends_at` are written together by the activation/upgrade/renewal paths), and it silently exercised the early-renewal path instead.

**Correction (test fixture only).** The fixture now closes the paid period (`ends_at = now()->subHour()`, matching `renews_at`) so the scenario is the genuine renewal boundary its comment describes. **No assertion was changed** — the test still requires the immediate switch to Starter, the cleared schedule, the `downgrade_applied` billing event, the extended `ends_at` and the entitlement drop. The early-renewal deferral remains covered by `test_21`/`test_22`.

**Re-run:** `CommercialLifecycleIntegrationTest` **4/4** (56 assertions in the remediated test).

### Group summary

| Group | Tests | Root cause | Side corrected | Production code changed |
| --- | ---: | --- | --- | --- |
| A | 26 | missing paid-subscription fixture behind a correct capability gate | test fixtures | no |
| B | 4 | direct controller call missing container-injected argument | test call sites | no |
| C | 1 | `payment_method = 'cash'` filter minted a second payment row | **service** | **yes — `InvoiceService::confirmCashPayment()`** |
| D | 2 | stale key/status expectations vs. contracts already at `HEAD` | test expectations (justified, §4) | no |
| E | 1 | fixture did not represent the renewal boundary it describes | test fixture | no |
| | **34** | | | |

---

## 4. Justified test-expectation changes

Four expectation changes were made. Each is listed with its justification; **none** weakens a safeguard, removes an assertion or hides a failure.

| # | Test | Change | Justification |
| --- | --- | --- | --- |
| 1 | `CheckoutEntryPointConsistencyTest` — entry point A contract | expected keys + `payment_id` | The field is returned by `startSubscriptionCheckout()` at `HEAD`; additive, identifies the created `InvoicePayment` attempt. Removing it from the product instead would delete an existing contract field consumed by API clients. |
| 2 | `CheckoutEntryPointConsistencyTest` — entry point B contract | expected keys + `payment_id` | Same, for `PlatformPaymentController::initializeSubscriptionPayment()` at `HEAD`. |
| 3 | `CheckoutEntryPointConsistencyTest` — paid-invoice re-initialisation | `assertSame(500, …)` → `assertSame(409, …)` | `ConflictHttpException` → 409 is the deliberate, HEAD behaviour and matches entry point A. 500 misreports a guard as a server error; the message and all state assertions are unchanged. |
| 4 | `CommercialLifecycleIntegrationTest` — Step 10 fixture | `ends_at` `+2 days` → `−1 hour` | The comment and every assertion describe the **renewal boundary**; the fixture's future `ends_at` described an *early* renewal instead, which is governed by the separately tested and accepted deferral rule (FW-3 §14.21/14.22). All original assertions retained. |

**Approved rules explicitly preserved:** organization-owned subscriptions; Independent Specialist subscriptions; one 30-day trial per eligible identity; no permanent Free package (Group A fixtures grant a *paid* Starter plan, never a free one); verified payment before paid activation; scheduled-downgrade integrity (Group E now asserts the boundary rule exactly as `test_21`/`test_22` define it); tenant isolation and RLS; approved package pricing; Platform Owner authority; administrative permission enforcement.

---

## 5. Final full-suite results

**Command:** `php artisan test` (backend, run once, at the end of the remediation)
**Result:** `1467 tests · 1466 passed · 6153 assertions · 1 skipped · 0 failed · 0 errors · exit 0` (≈ 446 s)

**Reconciliation with the PO-5 backlog figure (1465):** PO-5 re-read PO-4's earlier output rather than re-running it. Measured against `HEAD`, the working tree carries three regression tests that do not exist at `HEAD` — `FlutterwaveGatewayCheckoutTest::test_24` / `test_25` (FW-3 §8, the file's `+134` lines) and `PlatformPaymentAdministrationTest::test_po2_unified_invoice_domain_resolution_and_duplicate_activation_reconciliation`. The final count is therefore two tests higher than the backlog snapshot; all three pass.

**Targeted verification performed during PR-1 (one run per group, failing groups only):**

| Run | Result |
| --- | --- |
| `--filter=SessionApiTest` | 15/15 |
| `--filter=SpecialistPortalCustomersTest` | 11/11 |
| `--filter=MembershipJourneyApiTest` | 9/9 |
| `--filter=CheckoutCanonicalActivationTest` | 9/9 |
| `--filter=CheckoutEntryPointConsistencyTest` | 5/5 |
| `--filter=CommercialLifecycleIntegrationTest` | 4/4 |
| `--filter=PlatformPaymentAdministrationTest` (regression guard for the Group C fix) | 6/6 |
| **Full suite (once, at the end)** | **1466 passed / 1 skipped / 0 failed** |

No successful suite was re-run repeatedly, and no suite was run outside this list.

---

## 6. Remaining environment limitations

1. **1 intentional skip — unchanged:** `RevenueDistributionReversalTest::test_refund_after_payout_paid_state` → `markTestSkipped('Paid state reversal requires full payout setup')`. Documented as the single intentional skip in `docs/reports/STABILIZATION_REGISTER.md` (§ *Suite progression*) and carried by PO-5 as the environment skip. It requires full payout setup, not a code defect; it was **not** unskipped, and no assertion was added around it.
2. **Test database:** PostgreSQL `pgsql` → `yo_salon_test` on `127.0.0.1:5433` (configured in `backend/phpunit.xml`; `CACHE_STORE=array`, `SESSION_DRIVER=array`). The suite depends on this instance being reachable; the real PostgreSQL RLS tests skip themselves if it is not (they did **not** skip in this run).
3. **Pending migration `2026_12_03_000004_create_subscription_notification_logs_table`** — pre-existing, deliberately untouched throughout PO-1…PO-5 and PR-1; it does not affect any test result.
4. **Frontend lint/type gate not run:** no frontend file was modified in PR-1, so TypeScript/ESLint was out of scope for this phase. The pre-existing `no-explicit-any` baseline in `api-client.ts` / `RoleContext.tsx` remains untouched.
5. **Operational (from PO-5 §9, unchanged):** Flutterwave is in **Sandbox**; live keys, webhook URL/secret and the sandbox→production switch must be configured server-side before any production payment. Not a test blocker.

---

## 7. Changed files (PR-1)

**Production code (1 file):**

| File | Change |
| --- | --- |
| `backend/app/Services/InvoiceService.php` | `confirmCashPayment()` reuses the invoice's existing pending payment attempt (prefer cash, newest first) instead of creating a duplicate row; records the confirmation as cash. `+7 / −2` |

**Tests (6 files):**

| File | Change |
| --- | --- |
| `backend/tests/Feature/SessionApiTest.php` | `grantStarterEntitlements()` helper + calls in `setUp()` and the three "wrong specialist" blocks. `+26 / −0` |
| `backend/tests/Feature/SpecialistPortalCustomersTest.php` | same fixture helper in `setUp()`. `+23 / −0` |
| `backend/tests/Feature/MembershipJourneyApiTest.php` | `orgCheckout()` helper; second argument passed at 4 direct controller calls. `+14 / −4` |
| `backend/tests/Feature/CheckoutEntryPointConsistencyTest.php` | `payment_id` added to both exact-key expectations; `500` → `409` with justification comments. `+10 / −1` |
| `backend/tests/Feature/CommercialLifecycleIntegrationTest.php` | Step 10 fixture: `ends_at` moved to the renewal boundary; explanatory comment. `+7 / −2` |

**Removed within PR-1:** `backend/tests/Feature/ScratchPr1DebugTest.php` — a temporary diagnostic test created only to isolate the Group D 409/500 path and deleted before the final run; it is not part of the deliverable.

**Deliberately untouched:** every other modified/untracked file already present in the working tree at the start of PR-1 (including `PlatformPaymentService`, `ManualDepositReferenceService`, `PlatformPaymentVerificationService`, `routes/api.php`, `config/platform.php`, the Platform Owner controllers/services/migrations, all frontend changes, the PO-2…PO-5 reports and `windsurf-doc` deletions) is preserved exactly as it was. No PO-1…PO-5 artefact was reopened or edited.

---

## 8. Unresolved blockers

**None for PR-1.** All 34 remediable backlog results are corrected and green in the final full-suite run; the 35th is the documented intentional skip.

Items that remain open but are **outside PR-1 scope** (carried from PO-5 §8, unchanged, no action taken here):

| Item | Classification |
| --- | --- |
| Disposition of genuinely received duplicate / late funds (refund vs credit vs reversal) | Policy decision |
| Destination handling for payments recorded before a collection account changed | Unverified behaviour |
| Production payment configuration (live keys, webhook, sandbox→production switch) | Operational configuration |
| Admin security hardening / audit retention policy | Policy decision |
| Pending migration `2026_12_03_000004_create_subscription_notification_logs_table` | Confirmed outstanding technical item (pre-existing) |

---

## 9. Scope compliance

- ✅ Used the existing PO-5 backlog only; no new audit or rediscovery.
- ✅ Remediated confirmed failures in dependency-aware order (capability gate → controller contract → payment row → response contract → scheduled downgrade), investigating only the failing implementation and its expected contract; grouped by root cause; no module rewritten.
- ✅ Approved business rules preserved; where an expectation contradicted an approved rule it was corrected **and justified in §4** — no safeguard weakened, no test skipped, excluded or de-asserted.
- ✅ Verification: one targeted run per failing group, full backend suite **once** at the end; TypeScript/ESLint not run (no frontend changes); no repeated runs of successful suites; environment limitations reported separately (§6).
- ✅ Scope limits: PO-1…PO-5 not reopened; no new features; no Platform Owner account modification; no commercial policy change; no migrations/deployments/real-money transactions; existing modified and untracked work preserved.
- ✅ **No commits and no pushes** — all PR-1 work remains uncommitted in the working tree, as required.
- ✅ **PR-1 complete — this phase stops here.**
