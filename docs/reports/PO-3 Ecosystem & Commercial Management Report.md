# PO-3 — Ecosystem & Commercial Management

Platform Owner Workspace • Local development only • No production changes, no commits/pushes.

PO-1 workspace access, PO-2 financial management and FW-3 sandbox integration are accepted. This report covers PO-3 only.

---

## 1. Implemented modules

Extends the existing `/platform` workspace and reuses the existing `platform.role` authorization architecture, audit infrastructure and both billing domains. No functionality was duplicated.

| Module | Status | Notes |
| --- | --- | --- |
| Organizations | New | Directory of all organizations (business/personal), status filters, status lifecycle mutation. |
| Specialists | New | Global Specialist directory, verification + account lifecycle mutations, provider/assignment context. |
| Customers | New | Read-only customer directory across both domains, privacy-masked contact data. |
| Plans | New | Plan catalogue CRUD (no DELETE), availability toggles, entitlement editing. |
| Subscriptions | New | **Read-only** union of Organization + Specialist subscriptions with a `domain` discriminator. |
| Platform Overview | Extended | New ecosystem stats section (organizations, specialists, customers, plans, subscriptions). |

---

## 2. Routes & navigation

### Backend (`backend/routes/api.php`, prefix `api/v1/`, `platform.role` middleware)

**`admin/platform-ecosystem`** → `PlatformEcosystemController` (10 routes)

- `GET  /overview` (`ecosystem_view`)
- `GET  /organizations`, `GET  /organizations/{id}`, `PATCH /organizations/{id}/status`
- `GET  /specialists`, `GET  /specialists/{id}`
- `PATCH /specialists/{id}/verification`, `PATCH /specialists/{id}/account-status`
- `GET  /customers`, `GET  /customers/{id}`

**`admin/platform-plans`** → `PlatformPlanController` (7 routes)

- `GET  /catalogues`, `GET  /plans`, `POST /plans`, `GET  /plans/{id}`, `PATCH /plans/{id}`, `PATCH /plans/{id}/availability`

**`admin/platform-subscriptions`** → `PlatformSubscriptionController` (2 routes, read-only by design)

- `GET  /` , `GET  /{domain}/{id}`

`php artisan route:list --path=admin/platform` → **37 platform routes** total (17 pre-existing + 20 PO-3).

Every route is gated by `platform.role:<capability>` **plus** inline capability re-checks inside each controller method. No new authority model was introduced; the capability matrix lives in `backend/config/platform.php` (PO-3 block).

### Frontend (Next.js App Router)

- `/platform/organizations`, `/platform/specialists`, `/platform/customers`, `/platform/plans`, `/platform/subscriptions`
- Sidebar: all five nav entries flipped to `implemented: true` with `isVisible` capability checks in `frontend/src/lib/platform.ts`
- Platform Overview (`frontend/src/app/platform/page.tsx`) extended with the ecosystem stats section and quick links.

### API client (`frontend/src/lib/api-client.ts`)

PO-3 method block added (~L1334+): organizations, specialists, customers, plans and subscriptions list/detail/mutation calls matching the backend envelope.

---

## 3. Response contracts

- **Lists** → `{ items, meta }` (paginated).
- **Details / mutations** → `{ data, ... }` (+ `message` on mutations).
- **Missing subjects** → HTTP 404; **unsupported domain / bad input** → HTTP 422/404, never 5xx.
- **All mutations require `reason`** — written into the audit record.
- **No plan DELETE endpoint** (availability toggle only).
- `listSubscriptions` unions both billing domains and returns a `domain` discriminator; cross-domain lookups return 404.
- Customers are privacy-masked (contact data never returned in full).
- `SPECIALIST_PROVIDER_TYPES` is now `public const` for reuse by controllers.

---

## 4. Confirmed defects corrected (found by the new tests)

1. **`listSpecialists` selected `sp.role`** — the `specialists` table has no `role` column (→ SQLSTATE 42703 / HTTP 500). Role is now derived from the specialist's primary/latest `specialist_assignments.role` via a correlated subquery (list) and a lookup (detail); the row presenter reads `assignment_role`.
2. **`providers.type` does not exist** — provider type is `provider_types.key` via `providers.provider_type_id`. Fixed in the specialist list select, the `independent_only` filter (`pt.key`) and the specialist detail provider projection.
3. **Plan create violated `support_level` NOT NULL** — `createPlan` now defaults `support_level` to `'email'` when null.
4. **`updatePlan` returned a shape without `found`** — produced false 404s; now returns `array_merge(['found' => true], $plan ?? [])`.
5. **`listSubscriptions` UNION failed on `json`** — PostgreSQL has no equality operator for `json`; the projection now selects `DB::raw('s.metadata::text as metadata')`.

---

## 5. Changed files & migrations

**Migration applied locally:** `backend/database/migrations/2026_12_11_000001_create_platform_ecosystem_audit_logs.php` → **DONE** (audit log table for `organization` / `specialist` / `plan` domains).

Backend:

- `backend/app/Services/PlatformEcosystemService.php` (added `listSubscriptions`, `getSubscriptionDetail`; fixed defects 1, 2, 5)
- `backend/app/Services/PlatformPlanManagementService.php` (defects 3, 4)
- `backend/app/Http/Controllers/Admin/PlatformEcosystemController.php` *(new)*
- `backend/app/Http/Controllers/Admin/PlatformPlanController.php` *(new)*
- `backend/app/Http/Controllers/Admin/PlatformSubscriptionController.php` *(new)*
- `backend/routes/api.php`
- `backend/config/platform.php`
- `backend/tests/Feature/PlatformEcosystemAdministrationTest.php` *(new)*

Frontend:

- `frontend/src/lib/api-client.ts`
- `frontend/src/lib/platform.ts`
- `frontend/src/components/platform/ecosystem/types.ts` *(new)*
- `frontend/src/components/platform/ecosystem/shared.tsx` *(new)*
- `frontend/src/components/platform/ecosystem/PlatformOrganizationsWorkspace.tsx` *(new)*
- `frontend/src/components/platform/ecosystem/PlatformSpecialistsWorkspace.tsx` *(new)*
- `frontend/src/components/platform/ecosystem/PlatformCustomersWorkspace.tsx` *(new)*
- `frontend/src/components/platform/ecosystem/PlatformPlansWorkspace.tsx` *(new)*
- `frontend/src/components/platform/ecosystem/PlatformSubscriptionsWorkspace.tsx` *(new)*
- `frontend/src/app/platform/{organizations,specialists,customers,plans,subscriptions}/page.tsx` *(new)*
- `frontend/src/app/platform/page.tsx`

All pre-existing modified and untracked work was preserved; nothing was reverted or overwritten.

---

## 6. Verification results

| Check | Result |
| --- | --- |
| `php -l` on every edited backend file | Clean |
| `npx tsc --noEmit` | **0 errors** |
| ESLint on `src/components/platform/ecosystem`, `src/app/platform`, `src/lib/platform.ts` | **0 errors** (`api-client.ts` `any` findings are pre-existing, none in the PO-3 block) |
| `php artisan test tests/Feature/PlatformEcosystemAdministrationTest.php` | **10 passed / 174 assertions** |
| `php artisan test --filter=Platform` | **58 passed / 509 assertions** |
| `php artisan test tests/Feature/AdminEndpointAuthorizationTest.php` | **17 passed / 93 assertions** |
| `php artisan route:list --path=admin/platform` | 37 routes registered |

The new PO-3 test asserts: list/detail envelopes for all five modules; privacy masking of customers; plan create/update/availability with required `reason` and audit writes; `support_level` default; subscription union across both domains with `domain` discriminator, 404 cross-domain and 422 unsupported domain; verification/account-status mutations writing audit records; `SUPPORT` blocked (403) on mutations.

Verification used isolated test users only. The Platform Owner's account and credentials were not touched.

---

## 7. Outstanding policy decisions

- **Subscription administration scope.** Subscriptions are deliberately **read-only** in PO-3: there are no cancel/reinstate/extend endpoints. Lifecycle control over live subscriptions is a commercial policy decision (refund/entitlement consequences) and is reported here rather than invented.
- **Plan deletion.** Plans are never deleted — only made unavailable — so historical invoices and entitlements stay resolvable. If hard deletion is ever required it needs a retention policy decision.

---

## 8. Remaining blockers

- **Pre-existing, unrelated:** `tests/Feature/CommercialLifecycleIntegrationTest.php::test_organization_full_commercial_lifecycle_with_scheduled_downgrade` and the pending migration `2026_12_03_000004_create_subscription_notification_logs_table` — both predate PO-3 and were deliberately left untouched.
- **Pre-existing lint baseline:** `frontend/src/lib/api-client.ts` carries repository-wide `no-explicit-any` violations that predate PO-3.

No production changes, no pricing changes, no commits or pushes were performed. Implementation stops after PO-3.
