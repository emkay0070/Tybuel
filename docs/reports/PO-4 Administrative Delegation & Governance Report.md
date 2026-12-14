# PO-4 — Administrative Delegation & Governance

Platform Owner Workspace • Local development only • No production changes, no commits/pushes.

PO-1 workspace access, PO-2 financial management, FW-3 sandbox integration and PO-3 ecosystem/commercial management are accepted. This report covers PO-4 only.

---

## 1. Implemented modules

PO-4 extends the **existing** `PlatformRole` / `PlatformAuthorizationService` / `platform.role` middleware / capability config / Platform Gate / `/platform` workspace. No competing authorization system, no second role store, no separate permission engine was introduced.

| Module | Status | Notes |
| --- | --- | --- |
| Administrators & Permissions | New | `/platform/administrators` — directory, search, effective permissions, invitation status, assignment history, activity, role + permission editing with confirmation and reason. |
| System & Operations | New | `/platform/system` — approved operation registry, execution with explicit confirmation, locking, execution history with sanitised output. |
| Audit Logs | New | `/platform/audit-logs` — centralised **read-only** projection across financial, ecosystem, administrator, settings and system-operation records. |
| Platform Settings | New | `/platform/settings` — editable allowlist / read-only environment / operational status / server-access-required, strictly separated. |
| Platform Overview | Extended | New "Delegation & Governance" section (protected owners, active, invited, awaiting verification, suspended, removed + four workspace links). |
| Sidebar (GOVERNANCE) | Extended | All four nav entries flipped to `implemented: true` with capability-driven `isVisible`. `PLATFORM_ROUTES.seeders` now points at `/platform/system`. |

---

## 2. Authorization model (no new authority system)

### Capability additions (`backend/config/platform.php`)

| Capability | Owner | Super Admin | Developer | Support |
| --- | --- | --- | --- | --- |
| `overview_view` | ✔ | ✔ | — | — |
| `reconciliation_view` | ✔ | ✔ | ✔ | ✔ (baseline mirrors `invoices_view`) |
| `audit_logs_view` | ✔ | ✔ | ✔ | ✔ |
| `administrators_view` | ✔ | ✔ | — | — |
| `administrators_manage` | ✔ | **never grantable** | — | — |
| `system_operations_view` | ✔ | ✔ | ✔ | — |
| `system_operations_execute` | ✔ | ✔ | — | — |
| `platform_settings_view` / `_manage` | ✔ | ✔ | — | — |

### Permission catalogue

**11 named groups** in `permission_groups` — the 10 core groups (`platform_overview`, `ecosystem_management`, `plans_packages`, `subscription_visibility`, `financial_visibility`, `payment_verification`, `collection_accounts`, `reconciliation`, `system_operations`, `audit_visibility`) **plus** `platform_administration`. Each capability exposes `baseline_roles` and `grantable_roles`; the `grantable` map defines the approved boundary per delegated role. `administrators_manage` appears in **no** grantable list, which is what makes escalation through the workspace impossible.

### Effective-permission resolution (server-side, per request)

Order: in-memory `platform_role` claim → `PLATFORM_OWNERS` bootstrap (verified) → database assignment (verified) → environment allowlists.

- For an **active** DB assignment: `revoked` ⇒ `false`, `granted` ⇒ `true` (only when the capability is grantable for that role), otherwise the role baseline.
- A **non-active** assignment returns `null` *except* `invited`, which deliberately falls through to the env allowlists so an invitee keeps their baseline.
- `effectiveCapabilities()` returns `[]` for suspended/revoked and the role baseline for `invited`.
- **No request-crossing memo.** `assignmentFor()` performs one indexed query per resolution, so a revocation is effective on the *next* request with no logout.
- Because a verified DB assignment short-circuits before the env allowlists, **a legacy `PLATFORM_*` allowlist can no longer restore revoked authority.**

### Owner protection

`PLATFORM_OWNERS` bootstrap identities resolve before any DB row. They are never stored in `platform_admin_assignments` (`DELEGATABLE_ROLES` = super_admin/developer/support only), are not removable, not demotable, not suspendable, have no account/password/email/token edit path, cannot be produced by public registration, and no workspace operation can create another Owner.

### Delegation rules

- Only **existing** Users can be invited (422 otherwise — no user is ever created and **no password is generated or exposed**).
- The invitation is stored as an `invited` assignment with `invite_token_hash` (hidden from serialization); the token is returned exactly once.
- The invitee accepts from their own authenticated, non-platform-gate session; status becomes `active` **only if the email is verified**. The token hash is retained after acceptance so a replay yields `409` (already used) rather than `404`.
- No Organization/Provider/Location membership is required or implied; administrative suspension lives on `platform_admin_assignments.status`, completely separate from `users.status` (the business account).

---

## 3. Routes & navigation

### Backend (`backend/routes/api.php`, prefix `api/v1/`)

**`admin/platform-administrators`** → `PlatformAdministratorController` (10 routes)

- `GET /catalogue` (`administrators_view`), `GET /overview` (`overview_view`), `GET /` , `POST /`
- `GET /{userId}`, `PATCH /{userId}/role`, `PATCH /{userId}/permissions`
- `POST /{userId}/suspend`, `POST /{userId}/reinstate`, `POST /{userId}/revoke` (all `administrators_manage`)

**`admin/platform-system`** → `PlatformSystemOperationController` (3 routes)

- `GET /`, `GET /history` (`system_operations_view`), `POST /{key}/execute` (`system_operations_execute`)

**`admin/platform-audit`** → `PlatformAuditLogController` (2 routes, read-only)

- `GET /`, `GET /{domain}/{id}` (`audit_logs_view`)

**`admin/platform-settings`** → `PlatformSettingsController` (2 routes)

- `GET /` (`platform_settings_view`), `PATCH /{key}` (`platform_settings_manage`)

**Invitation endpoints** (authenticated group, deliberately **not** behind `platform.role` because the invitee holds no authority yet)

- `GET  /platform-administrators/invitation`
- `POST /platform-administrators/accept`

`GET /admin/platform-payments/reconciliation` middleware changed from `invoices_view` to `reconciliation_view` — identical baseline, zero behaviour change.

`php artisan route:list --path=admin/platform` → **54 platform routes** total (37 pre-existing + 17 PO-4).

Every route is gated by `platform.role:<capability>` **plus** an inline capability re-check inside the controller method.

### Frontend (Next.js App Router)

- `/platform/administrators`, `/platform/system`, `/platform/audit-logs`, `/platform/settings`
- `/platform/audit-logs` page content replaced: it previously rendered `PlatformPaymentsWorkspace mode="audit-logs"` and now renders the new governance workspace.
- Sidebar GOVERNANCE section in `frontend/src/lib/platform.ts`: administrators / system / audit-logs / settings all `implemented: true`, `isVisible` driven by `can_view_administrators`, `can_view_system_operations || can_view_seeders`, `can_view_audit_logs || can_view_invoices`, `can_view_settings` (executive-role fallback preserved).
- Platform Overview gains a "Delegation & Governance" section with the six governance counters and four workspace links, gated by the same capabilities.

### API client (`frontend/src/lib/api-client.ts`)

PO-4 method block added after the PO-3 block: administrator list/detail/overview/catalogue, invite, role, permissions, suspend/reinstate/revoke, system registry/history/execute, audit list/detail, settings show/update.

---

## 4. Workspace behaviour

### `/platform/administrators`

- Overview tiles: protected owners, active, invitations pending, **awaiting verification**, access suspended, access removed.
- Directory with search (name/email), role filter, access-state filter (`active / invited / suspended / revoked / none`), pagination.
- Row shows role badge, access badge, unverified badge, effective/granted/revoked permission counts and — explicitly — the **business account status** alongside the administrative access state, so admin suspension is never confused with `users.status`.
- Detail modal: identity block (source = bootstrap vs database, invited/accepted/activated/suspended/removed timestamps, last reason), effective permissions with granted/revoked overrides, and assignment + activity history.
- Management panel (Owner only): role change, permission overrides and access lifecycle (suspend/reinstate/revoke). **Every mutation requires a reason and an explicit confirmation checkbox.** The protected Owner row shows a read-only notice instead of the panel.
- Invitation modal: existing account email only, delegated role, reason, confirmation; on success the single-use token is displayed exactly once with a warning that no password is created or shared.

### `/platform/system`

- Card per registered operation: name, description, purpose, risk badge, type, required permission, allowed environments (with an explicit "blocked here (production)" marker), execution count and last run.
- Execution status per operation: `available / blocked_environment / blocked_disabled / blocked_permission / running`.
- Execute modal requires typing the operation key, a reason and an acknowledgement; the target is resolved **server-side from the registry** — no command, class name, query or user-supplied seeder class can be entered.
- Execution history with actor, environment, timing, duration, exit code, status and sanitised output; a detail modal shows the record and output with a note that escape sequences are stripped and paths redacted.
- Banner states: operations disabled by settings, and hard-blocked in production.

### `/platform/audit-logs`

- Filters: free-text search (subject/actor/action), domain (`financial / ecosystem / administrator / settings / system_operation`), action, date range, pagination.
- Detail modal shows the record plus previous/new values; a client-side `SENSITIVE_KEY_PATTERN` redacts any credential-shaped key as defence in depth on top of the server-side stripping.
- Explicit read-only notice — no edit or delete affordance exists anywhere in the surface.

### `/platform/settings`

- **Editable application settings** (exhaustive allowlist, 3 keys: `workspace_notice`, `support_contact_email`, `system_operations_enabled`) with edit modal requiring reason + confirmation.
- **Environment configuration (read-only)** — 14 diagnostic entries; no credential, key or secret is returned.
- **Operational status** — 6 live probes (database, cache, storage, queue, migrations, system operations).
- **Requires server access** — 9 key *names* only (`APP_KEY`, `DB_PASSWORD`, gateway keys, token expiry, `PLATFORM_*` allowlists); values are never read or displayed.
- Scope notes state plainly that commercial policy, pricing and trial duration are not configurable here. There is no generic environment editor.

---

## 5. Confirmed defects corrected (found by the new tests)

1. **`PlatformAdministrationService::overview()` called `->all()` on an array** — `countGroup()` already returns an array, so the governance overview returned HTTP 500. Fixed (`array_sum($byStatus)`, `$byRole` used directly).
2. **Ambiguous column `status`** in the `unverified_pending` join — qualified as `platform_admin_assignments.status`.
3. **Invitation replay returned 404 instead of 409** — `accept()` nulled `invite_token_hash`, destroying the evidence that a token had been used. The hash is now retained; the status check enforces single-use, so replay is a clean `409`.
4. **`platform_admin_audit_logs.subject_id` was `uuid`** — administrator subjects are integer `users.id` (and settings subjects are key strings). Migration changed to `string(64)`; local and test databases reconciled.
5. **Frontend `react-hooks/set-state-in-effect`** in the permission editor — the catalogue could resolve after the modal opened, so state was synced in an effect. Replaced with derived state (only explicit user overrides are stored), which is also correct if the catalogue arrives late.

---

## 6. Changed files & migrations

**Migration applied locally:** `backend/database/migrations/2026_12_12_000001_create_platform_administration_tables.php` → **DONE** (4 tables: `platform_admin_assignments`, `platform_admin_audit_logs`, `platform_system_operation_runs`, `platform_settings` + `tybuel_app` grants).

Backend:

- `backend/app/Services/PlatformAuthorizationService.php` (DB-aware resolution, `canPerform` overrides, `isGrantable`, `effectiveCapabilities`, `capabilitiesForRole`, PO-4 `canView*` / `canManage*` helpers)
- `backend/app/Services/PlatformAdministrationService.php` *(new)*
- `backend/app/Services/PlatformSystemOperationService.php` *(new)*
- `backend/app/Services/PlatformAuditService.php` *(new)*
- `backend/app/Services/PlatformSettingsService.php` *(new)*
- `backend/app/Http/Controllers/Admin/PlatformAdministratorController.php` *(new)*
- `backend/app/Http/Controllers/Admin/PlatformSystemOperationController.php` *(new)*
- `backend/app/Http/Controllers/Admin/PlatformAuditLogController.php` *(new)*
- `backend/app/Http/Controllers/Admin/PlatformSettingsController.php` *(new)*
- `backend/app/Http/Controllers/Api/V1/PlatformAdministratorInvitationController.php` *(new)*
- `backend/app/Models/PlatformAdminAssignment.php`, `PlatformAdminAuditLog.php`, `PlatformSystemOperationRun.php`, `PlatformSetting.php` *(new)*
- `backend/app/Http/Controllers/Admin/SeederController.php` (approved-target guard on `run` / `runMultiple`; `register` / `discover` now return `410`)
- `backend/app/Http/Controllers/Api/V1/AuthController.php` (`/me` platform capability payload)
- `backend/app/Http/Controllers/Api/V1/PlatformAuthController.php` (PO-4 capability flags)
- `backend/config/platform.php` (PO-4 block — purely additive, **0 deletions**)
- `backend/routes/api.php` (PO-4 route block + invitation endpoints + reconciliation middleware — **91 insertions, 0 deletions**)
- `backend/tests/Feature/PlatformAdministrationDelegationTest.php` *(new, 25 tests)*

Frontend:

- `frontend/src/lib/platform.ts` (capability flags, routes, GOVERNANCE nav)
- `frontend/src/lib/api-client.ts` (PO-4 method block)
- `frontend/src/contexts/RoleContext.tsx` (PO-4 capability fields)
- `frontend/src/components/platform/governance/types.ts` *(new)*
- `frontend/src/components/platform/governance/PlatformAdministratorsWorkspace.tsx` *(new)*
- `frontend/src/components/platform/governance/PlatformSystemWorkspace.tsx` *(new)*
- `frontend/src/components/platform/governance/PlatformAuditLogsWorkspace.tsx` *(new)*
- `frontend/src/components/platform/governance/PlatformSettingsWorkspace.tsx` *(new)*
- `frontend/src/app/platform/{administrators,system,audit-logs,settings}/page.tsx` *(new; audit-logs replaced)*
- `frontend/src/app/platform/page.tsx`

All pre-existing modified and untracked work was preserved; nothing was reverted or overwritten.

---

## 7. Verification results

| Check | Result |
| --- | --- |
| `php -l` on every edited backend file | Clean |
| `php artisan test --filter=PlatformAdministrationDelegationTest` | **25 passed / 161 assertions** |
| `php artisan test --filter=Platform` | **83 passed / 670 assertions** (58 pre-existing + 25 PO-4) |
| `php artisan test tests/Feature/AdminEndpointAuthorizationTest.php` | **17 passed / 93 assertions** (production seeder `403` message still asserted first) |
| `npx tsc --noEmit` | **0 errors** |
| ESLint on `src/components/platform/governance`, `src/app/platform`, `src/lib/platform.ts` | **0 errors** |
| `npx next build` | **Succeeds**; `/platform/administrators`, `/platform/system`, `/platform/audit-logs`, `/platform/settings` all present |
| `php artisan route:list --path=admin/platform` | 54 routes registered (37 + 17) |
| `php artisan test` (full suite) | 1465 tests, 1430 passed, 35 failed — **all in domains PO-4 never touches** (see §9) |

The 25 PO-4 tests use isolated `po4.*@tybuel.test` identities and cover, end to end:

- **Protected Owner** — cannot be managed, cannot be re-created through the workspace, only the Owner holds `administrators_manage`.
- **Appointment** — invite → accept → active; activation blocked without a verified email; unknown / non-registered / duplicate targets rejected.
- **Role & permission grant + revocation** — role changes audited and grants bounded; grant/revocation effective on the *next* request.
- **Revocation cannot be restored** by a legacy environment allowlist.
- **Suspension and reinstatement** of delegated access (distinct from the business account).
- **Escalation denied**, **role spoofing** via a forged `platform_role` claim still validated.
- **System operations** — unregistered keys and missing confirmation rejected, missing permission denied, duplicate concurrent execution blocked, registered operation executes and is recorded, production blocks every registered operation.
- **Audit logs** readable but never mutable; Support cannot view administrative audit logs.
- **Settings** authorised, read-separated and allowlisted.
- **Financial permissions preserved**, **ordinary business access unchanged**.
- **Catalogue** exposes the approved groups and boundaries; **governance overview** reports protected owner + assignments; **administrator detail** exposes effective permissions and history.

Verification used isolated test identities only. **The existing Platform Owner account was never overwritten or modified.** No browser downloads were used and no verification loop was repeated.

---

## 8. Outstanding policy decisions

- **Developer / Support boundaries.** `system_operations_execute` is Owner + Super Admin only, and `platform_settings_manage` is Owner + Super Admin only. Widening either is a policy decision, not a code change.
- **`administrators_manage` is Owner-only forever.** Making it delegatable would allow a Super Admin to mint another administrator with the same authority — deliberately not offered.
- **Registered operations are `local` / `testing` only.** Adding a production-eligible operation would need an explicit risk decision; none is registered today and the production block is unconditional.
- **Audit retention / immutability at the storage layer.** The workspace exposes no delete or edit path; whether the tables themselves should be append-only (revokes/trigger) is a retention-policy decision.

---

## 9. Remaining blockers

- **Full-suite baseline.** `php artisan test` reports 1465/1430 with 35 failures concentrated in `Checkout*`, `SessionApiTest`, `SpecialistPortalCustomersTest`, `MembershipJourneyApiTest` and `CommercialLifecycleIntegrationTest`. None of these files, routes or controllers were touched by PO-4 (`routes/api.php` is 91 insertions / 0 deletions; `config/platform.php` is 395 insertions / 0 deletions; `MembershipController` and its routes are unchanged in the working tree), and the repository already documents a non-green full-suite baseline in `docs/reports/STABILIZATION_REGISTER.md`. They are reported here rather than fixed, per the scope constraint.
- **Pre-existing, unrelated:** the pending migration `2026_12_03_000004_create_subscription_notification_logs_table` and the `CommercialLifecycleIntegrationTest` downgrade failure — both predate PO-4 and were deliberately left untouched.
- **Pre-existing lint baseline:** `frontend/src/lib/api-client.ts` and `frontend/src/contexts/RoleContext.tsx` carry repository-wide `no-explicit-any` / effect violations that predate PO-4; none are in the PO-4 blocks.

No production changes, no pricing changes, no commits or pushes were performed. Implementation stops after PO-4 — PO-5 was not started.
