# M7 Phase 6 — Final Verification Report

Date: 2026-12-03
Scope: final verification of the M7 subscription/payment milestone (Phases 1–5).
Constraint honoured: verification only — no architecture change, no broad cleanup, no commits/pushes, all existing work preserved.

---

## 1. Consolidated backend regression suite

Command: `php artisan test` over the 17 M7 suites listed below.
Result: **143 passed / 557 assertions, 0 failures** (exit 0).

| Domain | Suite |
| --- | --- |
| Checkout lifecycle | `PlatformSubscriptionCheckoutTest` |
| Checkout entry-point consistency (Phase 4) | `CheckoutEntryPointConsistencyTest` |
| Canonical activation | `CheckoutCanonicalActivationTest` |
| Pending-checkout recovery (Phase 5) | `PendingCheckoutRecoveryTest` |
| Abandoned-checkout sweep (Phase 2) | `AbandonedCheckoutSweepTest` |
| Canonical selection | `SubscriptionCanonicalPerOrganizationTest` |
| Canonical selection / status | `SubscriptionStatusConsistencyTest` |
| Payment verification / integration | `PaymentIntegrationTest` |
| Payment security | `PaymentSecurityTest` |
| Payment expiry | `PaymentExpiryTest` |
| Gateway provider (incl. webhook signature) | `FlutterwaveProviderTest` |
| Trial lifecycle | `TrialExpiryLifecycleTest` |
| Trial lifecycle / RLS sweep | `TrialExpiryRlsSweepTest` |
| Trial durability | `OrganizationTrialDurabilityTest` |
| Subscription notifications | `SubscriptionNotificationTest` |
| Trial notifications | `TrialNotificationTest` |
| Membership journey API | `MembershipJourneyApiTest` |

Webhook coverage: valid-signature acceptance, forged-signature rejection (401), and idempotent replay are asserted in `PlatformSubscriptionCheckoutTest`, `CustomerPaymentControllerTest` and `FlutterwaveProviderTest`.

## 2. Frontend verification

- `npx tsc --noEmit -p tsconfig.json` → **exit 0**.
- `npm run build` (`next build`) → **exit 0**; full route manifest and prerender output emitted without errors.

## 3. Payment webhook signature & activation behaviour

**Entry points** (`backend/routes/api.php`, public, no auth):
`POST /api/v1/webhooks/flutterwave`, `/webhooks/platform`, `/webhooks/salon`, `/webhooks/mtn`, plus `/webhooks/disbursement/mtn|airtel`.

**Subscription webhook path:**
`WebhookController::handleFlutterwave` → reads header `verif-hash` → `FlutterwaveProvider::validateWebhookSignature` → routes on `data.metadata.type === 'subscription_payment'` → `PlatformPaymentService::handleSubscriptionWebhook` → `verifySubscriptionPayment`.

**Signature scheme used by the app:** `hash_hmac('sha256', json_encode($payload), FLUTTERWAVE_WEBHOOK_SECRET)` (hex), compared against the `verif-hash` header. If the secret is unset, verification fails closed (401). Verified by tests.

**Activation rail (single, verify-driven):** `PlatformPaymentService::verifySubscriptionPayment` is the only path that marks an invoice paid and activates a subscription. It:
1. Calls the gateway's server-side `verifyPayment` (a redirect/success query param never activates);
2. Resolves the invoice by `metadata->payment_reference` and enforces Organization isolation;
3. Scopes the RLS Organization context from the invoice's own data (webhooks are context-less);
4. Asserts the gateway amount **and** currency match the invoice exactly;
5. Locks the invoice row (`lockForUpdate`) so a single payment activates exactly once, then `InvoiceService::markAsPaid` activates the trialing/`past_due` subscription.

Only `charge.completed` / `transaction.successful` events with status `successful`/`completed` activate; anything else is logged and ignored (a failed payment emits `SubscriptionPaymentFailed`).

> **Known limitation (already noted in the spec):** the app's `verif-hash` + HMAC-over-`json_encode(payload)` scheme is **custom**. Flutterwave v4's native signing uses a `flutterwave-signature` header over the raw body. Real gateway callbacks will be rejected (401) unless the Flutterwave dashboard is configured to emit the app's scheme, or the verifier is aligned to v4. See Blocker B.

## 4. Gateway / production environment variables

Values below are **not** reproduced; only presence/status is recorded.

### Backend (`backend/.env.production`) — status as committed

| Key | Status |
| --- | --- |
| `APP_KEY` | Present (static, committed — rotate) |
| `APP_URL` | `https://tybuel.vercel.app` |
| `APP_DEBUG` | `false` (correct) |
| `DB_CONNECTION` | `pgsql` |
| `DB_USERNAME` / `DB_PASSWORD` | `postgres` / **placeholder** |
| `TYBUEL_DB_USERNAME` / `TYBUEL_DB_PASSWORD` | `tybuel_app` / **empty** |
| `TYBUEL_ADMIN_DB_USERNAME` / `TYBUEL_ADMIN_DB_PASSWORD` | `tybuel_admin` / **empty** |
| `FLUTTERWAVE_*` (client id/secret, public/secret/encryption key, webhook secret, base URL, redirect URL, scenario key) | **absent from the file** |
| `QUEUE_CONNECTION` | `redis` |
| `CACHE_STORE` / `SESSION_DRIVER` | `redis` |
| `SESSION_DOMAIN` | `.tybuel.com` |
| `MAIL_*` | `smtp` / `smtp.mailtrap.io` / **placeholder** credentials |
| `REDIS_HOST/PORT` | `127.0.0.1:6379` |

Required Flutterwave keys (per `backend/.env.example`): `FLUTTERWAVE_CLIENT_ID`, `FLUTTERWAVE_CLIENT_SECRET`, `FLUTTERWAVE_PUBLIC_KEY`, `FLUTTERWAVE_SECRET_KEY`, `FLUTTERWAVE_ENCRYPTION_KEY`, `FLUTTERWAVE_WEBHOOK_SECRET`, `FLUTTERWAVE_BASE_URL` (v4 production base, e.g. `https://api.flutterwave.com`), `FLUTTERWAVE_REDIRECT_URL` (public HTTPS frontend callback; the code defaults to `APP_URL + /billing/payment/callback`). `FLUTTERWAVE_SCENARIO_KEY` is sandbox-only and must be empty in production.

### Frontend (`frontend/.env.production.example`)

`NEXT_PUBLIC_API_URL`, `NEXT_PUBLIC_MAPBOX_TOKEN`, `NEXT_PUBLIC_ROOT_DOMAIN`, `NEXT_PUBLIC_REVERB_APP_KEY`, `NEXT_PUBLIC_REVERB_HOST/PORT/SCHEME` must be set. `api-client.ts` defaults `NEXT_PUBLIC_API_URL` to `/backend/api` (dev proxied to `localhost:8000`).

## 5. Scheduler & queue processes (operational requirements)

Defined in `backend/routes/console.php`. **Not scheduled ⇒ a scheduled task silently never runs.**

Scheduler (requires `* * * * * php artisan schedule:run` cron, or `php artisan schedule:work`):

| Cadence | Task |
| --- | --- |
| every minute | `notifications:process` (drains the notification queue), `bookings:process-time-states`, `payments:expire-pending` |
| every 15 min | booking auto-approval |
| hourly | `ProcessSubscriptionRenewals`, `subscriptions:expire-trials`, `subscriptions:prune-abandoned-checkouts`, `subscriptions:send-trial-notifications`, `ProcessScheduledPayouts`, `ReconcileProcessingPayouts` |
| daily | `trending:refresh` |

Queue: `QUEUE_CONNECTION=redis`. A worker **must** run (e.g. `php artisan queue:work --queue=default --tries=3`). Queued trial/subscription notifications and other transactional mail will not be delivered without it — even though `notifications:process` is scheduled, it only drains the durable notification store.

## 6. Remaining production blockers (accurate, as observed)

1. **Blocker A — Payment gateway not configured in `.env.production`.** No `FLUTTERWAVE_*` keys exist in the file. Consequences: checkout `initialize` throws (cannot obtain OAuth token), and every webhook is rejected 401 (empty webhook secret fails closed). Live subscriptions cannot be purchased until these are set.
2. **Blocker B — Webhook signature scheme mismatch.** The verifier expects `verif-hash` = HMAC-SHA256(`json_encode(payload)`, secret). Flutterwave v4 signs differently (`flutterwave-signature` over the raw body). Real callbacks will be rejected unless the dashboard/code is aligned. (Server-side `verify` polling still activates returning buyers, but not a buyer who pays and leaves before the browser returns.)
3. **Blocker C — Database credentials are placeholders/empty.** `DB_PASSWORD` is a placeholder; `TYBUEL_DB_PASSWORD` and `TYBUEL_ADMIN_DB_PASSWORD` are empty. The app cannot authenticate as-is. Additionally `DB_CONNECTION=pgsql` with `DB_USERNAME=postgres` uses the RLS-bypassing superuser as the default connection; the intended runtime path is the `tybuel_app`/`pgsql_tybuel` connection. Confirm the deployed values (the file may be a template) and that runtime traffic uses the NOBYPASSRLS role.
4. **Blocker D — Mail credentials are placeholders.** `MAIL_HOST=smtp.mailtrap.io` with placeholder credentials. Trial reminders/expiry and subscription notifications will not be delivered.
5. **Blocker E — Session/domain inconsistency.** `SESSION_DOMAIN=.tybuel.com` vs `APP_URL=https://tybuel.vercel.app`. Session cookies scoped to `.tybuel.com` will not be set for the `vercel.app` host, which can break authenticated sessions/webhooks-independent flows.
6. **Operational — Scheduler + queue worker must be running in production** (Section 5). Without them: abandoned checkouts are never swept, trials never expire, and no notifications are sent.
7. **Frontend — `NEXT_PUBLIC_API_URL` must point at the production API** (Section 4).

## 7. Status

Verified: backend M7 regression (143/557 green), frontend TypeScript green, frontend production build green. Phases 1–5 work intact; only Blocker B is a design-level item already flagged in the spec — no code changed in Phase 6.
