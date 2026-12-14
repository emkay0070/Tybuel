# PR-2 — Business & Customer Journey Readiness Report

**Phase:** PR-2 (business & customer journey readiness; PR-1 accepted)
**Date:** 2026-12-13
**Pass type:** **read-only inspection of the business side first** — no code was changed, no test was run, no file was created other than this report. Per the owner's instruction, onboarding was walked end-to-end in the code *before* deciding what to fix.
**Baseline carried forward:** PR-1 final backend suite `1467 tests · 1466 passed · 0 failed · 0 errors · 1 intentional skip` (unchanged; the full suite was **not** re-run — PR-2 requires targeted tests only).

---

## 1. The business onboarding journey as built

### 1.1 Entry

| Stage | Where | Evidence |
| --- | --- | --- |
| Register + business-type choice | `frontend/src/app/register/page.tsx:68-144`; chosen type carried as `?category=<slug>` | `register/page.tsx:103-113` |
| Post-auth routing | `AuthController::resolveNextRoute` — `'/onboarding'` default; `salon`/`business` → `/onboarding` | `AuthController.php:336-373` (esp. :355, :367-368) |
| Launch gate (only 2 types offered) | `config/onboarding.php:23-26` → `hair_salon ⇒ Salon`, `barbershop ⇒ Barbershop` | both categories map to `provider_type = salon` (`BusinessCategorySeeder.php:18-33`) |
| Frontend middleware | **no auth/onboarding gate** — `frontend/src/middleware.ts` performs tenant rewrites only | `middleware.ts:44` |

### 1.2 The 10 wizard scenes (authoritative order)

`OnboardingContext.tsx:64-75`:

1. `welcome` → 2. `provider-identity` (name/logo/slug) → 3. `provider-story` (description) → 4. `provider-contact` (phone/email/address/lat-lng/timezone/currency) → 5. `services` → 6. `team` → 7. `workspace` (days/hours/duration/payment methods) → 8. `launch-preview` → 9. `membership` (plan + "Start My Free Trial") → 10. `celebration`.

### 1.3 Completion — one transaction

`POST /v1/onboarding/complete` (`routes/api.php:502-507`) → `OnboardingService::complete()`:

`Organization` (:104-119) → `Provider` (:123-135) → primary `Location` **only if address or lat-lng present** (:142-170) → owner `provider_user` attach `role owner / provider_wide` (:193-198) → user status `active` (:198) → **30-day trial** (:208-224) → team `Specialist`/`SpecialistAssignment` (:237-319) → slug generation (:386-404).

### 1.4 The gates

| Gate | Behaviour | Evidence |
| --- | --- | --- |
| **`provider.context` → `ResolveProviderContext`** (the single API gate) | `isOnboarding()` → **403 `redirect:/onboarding`** for *every* API route except `/onboarding/*`, `/membership/plans`, `/check-slug`, `/locations/*/staff`; active user **without** a provider → **403 `User is not associated with a provider` (no redirect)**; wrong provider → 403 no redirect | `ResolveProviderContext.php:22,42-44,46-58,61-84` |
| Status predicates | `isOnboarding()` = `registered \| email_verified \| onboarding_started`; `isActive()` = `active \| onboarding_completed` | `User.php:91-99` |
| Completion guard | already-completed session rejected | `OnboardingController.php:86-90,120-124` |
| Trial guard | one-time `organization_trials` consumption + replay of an existing trial | `MembershipController.php:548-624`; `SubscriptionService.php:35,162` |
| Dashboard page | checks login + provider context only, **not** onboarding completion | `[slug]/(business)/dashboard/page.tsx:57-68` |

---

## 2. Which steps are missing (your question #1)

| # | Capability | Status | Evidence |
| --- | --- | --- | --- |
| 1 | **Branch / Location creation** | ❌ **No wizard step.** Primary Location is created as a side effect of completion, **only when address or lat-lng is present** | `OnboardingService.php:142-170` |
| 2 | **Branch count question** | ❌ **Collected nowhere.** `defaultProviderData` already declares `branches: 'one'` and `teamSize: ''` (`OnboardingContext.tsx:147-148`) but **no scene reads or writes either field** | grep across `components/onboarding` returns only `MembershipScene.tsx:160` displaying `plan.branches_limit` |
| 3 | **Post-onboarding "add branch" path** | ❌ Read-only locations console (`console/locations/page.tsx:20-38`); `apiClient.createProvider` has **zero callers**; **no `POST /locations` route exists** (only `LocationService::createLocation`, called from onboarding) | `routes/api.php:675-819`, `api-client.ts:447` |
| 4 | **Provider-type selection in wizard** | ⚠️ Intentionally absent — chosen pre-account and carried as `?category=` (documented in-code) | `OnboardingContext.tsx:62-63`, `OnboardingFlow.tsx:52-63` |
| 5 | **Organization creation step** | ⚠️ Automatic at completion, not a user step | `OnboardingService.php:104-119` |
| 6 | **Staff invitation step** | ⚠️ Team scene adds members locally only; email invitations exist **later** in `staff/page.tsx:639`, not in the wizard | `TeamScene.tsx:45-60` |
| 7 | **Staff role clarity** | ❌ Broken in two places — see D6 | `staff/page.tsx:1015-1023`, `api-client.ts:1166` |
| 8 | **Trial activation** | ✅ Present (membership scene + server-side start) | `MembershipScene.tsx:69,81`, `OnboardingService.php:208-224` |
| 9 | **Resume after interruption** | ❌ Draft is saved server-side but position and field values are **not** restored — see D1 | `OnboardingContext.tsx:169,191-206` |

**Net: the journey is 10 scenes but has no branch concept, no resumability, and no post-onboarding way to add the branches/staff that the plan already sells.**

---

## 3. Confirmed defects found in this pass (read-only)

Severity: **H** = blocks a first real customer, **M** = confusing/wrong, **L** = hygiene.

| ID | Defect | Sev | Evidence | Recommended correction |
| --- | --- | --- | --- | --- |
| **D1** | **Refresh returns to step 1.** `sceneIndex` is `useState(0)`; the debounced autosave POSTs draft data (800 ms) but nothing hydrates position or field values. The server *does* store `current_step` (`OnboardingSession.php:27-34`) and returns it plus `draft_data` from `GET /v1/onboarding` (`OnboardingController.php:53-54`), and the frontend reads **only the business category** (`OnboardingFlow.tsx:65-73`) | **H** | `OnboardingContext.tsx:169,191-206` | Hydrate on mount: map `draft_data` back into `providerData/staff/services/workspaceData` and restore the scene index from `current_step` (plus a `localStorage` scene key as offline fallback). Requires a scene↔draft-step mapping fix (see D9). |
| **D2** | **Post-onboarding dashboard redirect is fragile.** `CelebrationScene` pushes `` `/${providerData.draftSlug}/dashboard` `` after 4 s; `draftSlug` defaults to `''` (`defaultProviderData` :149) and is only re-derived from the name in memory — so after a refresh the push becomes `` `//dashboard` ``. It also bypasses `resolveLandingRoute` used by login/register | **H** | `CelebrationScene.tsx:47-60`, `OnboardingContext.tsx:149`, `organization.ts:587-617` | Use the **slug returned by `completeOnboarding()`** (server generates it, `OnboardingService.php:386-404`) and route through `resolveLandingRoute`; drop the hard-coded 4 s delay or keep it only as a visual flourish. |
| **D3** | **One gate answers three different questions with the same 403.** (a) onboarding incomplete → 403 `redirect:/onboarding` (good); (b) `onboarding_completed`/`active` but **no provider** → 403 with **no redirect** = dead end for the dashboard; (c) provider mismatch → 403 no redirect. The dashboard page itself never checks onboarding completion, so it relies entirely on this middleware | **H** | `ResolveProviderContext.php:46-84`, `User.php:91-99`, `dashboard/page.tsx:57-68` | See §4-Q7 — split the *response*, not necessarily the middleware. |
| **D4** | **Duplicate Organization risk.** `createForBusinessOwner()` always creates a new row with no "this user already owns an Organization" guard; `organizations.owner_user_id` is `index`ed, never `unique` | **M** (runtime confirmation pending) | `OrganizationService.php:28-63`, `2026_11_20_100000_create_organizations_table.php:33,50` | Guard in the service (reuse existing owner org) and/or a partial unique index on `owner_user_id WHERE owner_specialist_account_id IS NULL`. Completion already rejects completed sessions (D-guard), and trial consumption is one-time — so exposure is limited to concurrent double-submits. |
| **D5** | **A provider can be created with zero Locations.** Primary Location is conditional on address/lat-lng; downstream `location.context` then rejects location-scoped calls | **M** | `OnboardingService.php:142-170` | Always create the primary Location at completion (name from business name + branch answer), using the address only as optional enrichment. |
| **D6** | **Staff role assignment is inconsistent in three places.** (a) Staff page uses a **free-text** "Role / Title" defaulting to `Stylist`, accepted as `nullable|string`; (b) `apiClient.createInvitation` types roles `customer\|staff\|specialist\|manager\|receptionist` while the backend canonical set is `owner\|manager\|staff\|receptionist`; (c) `SpecialistController::updateAssignment` accepts **any** string; (d) the wizard's Team scene sends `role: profession.name` (a craft label) which the server silently normalises | **M** | `staff/page.tsx:1015-1023,605-618`, `StaffController.php:148-156`, `api-client.ts:1166`, `ProviderUserAccessService.php:28-29,263,270`, `SpecialistController.php:373-374`, `TeamScene.tsx:54`, `OnboardingService.php:426-441` | See §4-Q4: canonical role select + a **separate** free-text "job title (Stylist, Barber…)" field, and enum validation server-side. |
| **D7** | **No way to add a branch or second provider after onboarding**, although `branches_limit` and the `EXTRA_BRANCH`/`EXTRA_STAFF_SEAT` add-ons are already seeded and priced | **M** | `PlatformProductSeeder.php:94-116`, `PlanEntitlementSeeder.php:36-45`, `console/locations/page.tsx:20-38`, `api-client.ts:447` | See §4-Q3. |
| **D8** | Dead route constant `'/onboarding/create-provider'` (route does not exist) | **L** | `RoleContext.tsx:398-406` | Remove the dead branch. |
| **D9** | **Draft vocabulary mismatch:** backend `step` enum is `salon,business,team,services,wallet,membership` while scenes are 10 different names, bridged by `SCENE_TO_DRAFT_STEP` (4 scenes collapse into `salon`). The checklist maps on the same legacy vocabulary | **L→M** (blocks a clean D1 fix) | `OnboardingController.php:71`, `OnboardingContext.tsx:80-89`, `OnboardingChecklist.tsx:92` | Persist the **scene id** (new draft key) alongside the legacy step, so resume can restore an exact scene. |

**Not defects (verified):** trial activation is idempotent and one-time; already-completed onboarding is rejected; provider slug is unique (`ProviderController.php:268`); the launch type filter (Salon/Barbershop) is an intentional commercial gate.

---

## 4. Your questions — answers and recommendations

### Q1 — Which steps are missing?
Branch/Location creation (and branch count), staff-role clarity, and **resume** (§2 rows 1, 2, 3, 7, 9). Everything else in the journey exists.

### Q2 — How should we handle these first?
Recommended order (dependency-driven, smallest first):

1. **D1 resume + D9 scene key** — nothing else is trustworthy until a refresh stops destroying progress.
2. **D2 dashboard redirect** — uses the server-returned slug; independent of 1.
3. **D3 gate split** — unblocks correct behaviour for "completed but no provider" and gives the dashboard an explicit check.
4. **D5 always-create primary Location** + **Q3 branch step** — one coherent change (onboarding completion + a Branches scene).
5. **D6 staff roles** — then the Team scene and staff page agree.
6. **D4 duplicate-Organization guard** — defensive hardening.
7. **D7 post-onboarding add-branch** — last; it needs the branch step's data shape.

### Q3 — "I need branch creation" — how?
The schema, plan entitlement (`BRANCH`), the `EXTRA_BRANCH` add-on and `LocationService::createLocation()` **all already exist**; only the UI and one endpoint are missing:

- **In wizard:** a `branches` scene between `provider-contact` and `workspace`: *"How many locations does {business} have?"* (1 / 2–5 / 6+, mapped to what the plan allows) → collect name + address for the primary branch, and list the extra ones as "add after launch" when they exceed the plan limit.
- **Backend:** a `POST /v1/organization/locations` (or `POST /locations` under `provider.context`) that enforces the `BRANCH` entitlement, creates non-primary locations (`LocationService.php:19-26` already distinguishes primary vs subsequent), and rejects over-limit with the standard conflict shape.
- **After launch:** an "Add branch" action in `console/locations` (currently read-only) calling the same endpoint, gated by `branches_limit` with the existing `EXTRA_BRANCH` upsell.

*Structural note:* no redesign of the shared booking architecture is required for this — locations are already first-class and bookings are already location-scoped.

### Q4 — Staff roles / "stylist" dropdown
Recommend **two separate fields**, because the product needs both:

- **Access role** → fixed select `owner | manager | staff | receptionist` (the canonical `ASSIGNABLE_ROES`), enforced by `Rule::in` on `StaffController::store`, `SpecialistController::updateAssignment` and the invitation API, and typed correctly in `api-client.ts`.
- **Job title** → free text (`Stylist`, `Barber`, `Nail tech`) displayed on profiles/roster — this is what the current free-text box really is, and it must stop being written into `provider_users.role`.

The wizard's Team scene can then send the craft/label as `job_title` and the access role as a separate explicit choice (today it sends `role: profession.name` and relies on silent normalisation).

### Q5 — Should we ask "how many businesses do you have?"
**Ask "how many locations (branches) does this business have?" — not how many businesses.**

- One **Organization = one subscription** (trial, invoice, downgrade all hang off it). Asking "how many businesses?" would push an owner into N Organizations, each with its own trial and its own subscription — a different commercial model that is not approved and would multiply trial abuse surface.
- The data fields for this question already exist unused (`branches`, `teamSize` in `OnboardingContext.tsx:147-148`), so the question costs one scene, not one architecture.

### Q6 — Should the number of businesses determine the subscription package?
**No automatic determination. Recommend, don't assign.**

- The existing model already prices this correctly: `branches_limit` (starter/pro = 1, higher tiers = 2 and 5, top = unlimited) and `staff_limit` (1 → 25 → unlimited), plus `EXTRA_BRANCH` / `EXTRA_STAFF_SEAT` add-ons (`PlanSeeder.php`, `PlatformProductSeeder.php:94-116`).
- Auto-selecting a package from a count would silently change approved pricing behaviour (banned in PR-2 scope) and would quote a price before the owner has seen the plan.
- **Recommended pattern:** the branch/team answers *pre-select a suggested plan* in the `membership` scene (already shows `branches_limit` per plan at `MembershipScene.tsx:160`), with the owner free to pick any package. Over-limit branches are then an add-on, not a forced upgrade.

### Q7 — "Should we introduce a new gate just for the dashboard?"
**Don't add a second competing middleware — split the *answers* the existing gate gives, and add an explicit dashboard-entry check.**

Today `ResolveProviderContext` returns the same bare 403 for three different situations, which is exactly why navigation feels confused (D3). Recommended:

1. Keep `provider.context` as the single API context resolver (no duplicate gate to keep in sync).
2. Return a **typed code** alongside the message: `ONBOARDING_REQUIRED` (with `redirect:/onboarding`), `PROVIDER_CONTEXT_MISSING` (with a recovery redirect, e.g. `/onboarding` or a "finish setting up" screen), `PROVIDER_ACCESS_DENIED` (no redirect).
3. On the dashboard, add an **explicit entry check** (client guard using the typed code, mirroring the login check already at `dashboard/page.tsx:61-64`): `ONBOARDING_REQUIRED → /onboarding`, `PROVIDER_CONTEXT_MISSING → recovery`, otherwise render.

That gives the dashboard its own decision without a second gate that can disagree with the API's.

### Q8 — Refresh loses progress (D1) — the fix shape
1. On wizard mount, call `GET /v1/onboarding` (already returns `current_step` + `draft_data`).
2. Restore `providerData`, `staff`, `services`, `workspaceData` from `draft_data`.
3. Restore the scene index from a **scene id** persisted in the draft (D9) — not from the legacy 6-value `step` enum, which cannot distinguish 10 scenes.
4. Keep a `localStorage` fallback (`onboarding_scene`) for the brief window before the GET resolves, mirroring the existing `onboarding_checklist` pattern (`OnboardingChecklist.tsx:128`).
5. Guard scene entry: never resume into `celebration`/`membership` unless completion prerequisites are met.

---

## 5. Readiness verdicts (business side only, this pass)

| Area | Verdict | Notes |
| --- | --- | --- |
| Business onboarding | **Not ready for first real customers** | Journey is complete in content but **not resumable** (D1) and its exit redirect is unreliable (D2) |
| Branch/location readiness | **Missing** | No creation step, no post-onboarding path, primary Location conditional (D5, Q3) |
| Staff & permissions | **Partially ready** | Works, but role values are inconsistent across three surfaces (D6) |
| Duplicate/trial protection | **Mostly ready** | Trial one-time + completion guard verified; Organization-level dedupe still open (D4) |
| Dashboard entry | **Confused, not broken-by-design** | One gate, three meanings (D3/Q7) |
| Membership/trial visibility | **Ready (unchanged from PR-1)** | Not re-tested in this pass |

---

## 6. Verification results (this pass)

- **Method:** read-only code inspection with `file:line` evidence; one background code-mapping pass plus first-hand verification of every fact that drives a recommendation (`ResolveProviderContext.php` in full, `OnboardingContext.tsx` state/autosave/defaults/scenes, `CelebrationScene.tsx:47-60`, `User.php:91-99`, `OnboardingController` draft endpoints, plan entitlements/add-ons).
- **No test suite was run** (PR-1 baseline stands: `1467/1466/0/0/1`), **no file was modified**, **no browser pass was performed** — the §8 acceptance pass (A–G) is scheduled for the remediation phase once the fixes above are agreed.
- **Runtime-unconfirmed items:** D4 (duplicate Organization under concurrent double-submit) and D5's downstream `location.context` rejection need a targeted test when remediation starts.

## 7. Changed files (this pass)

None. Read-only, as instructed.

## 8. Constraints acknowledged for the remediation phase

- `frontend/AGENTS.md`: this Next.js version has breaking changes — **read the relevant guide in `node_modules/next/dist/docs/` before writing any frontend code.**
- No new provider types, no new packages/pricing, no architectural redesign, no real-money transactions, no commits or pushes; all previous uncommitted work preserved.
- Frontend changes ⇒ run TypeScript and targeted ESLint; backend defects ⇒ targeted tests plus regression coverage only (no unnecessary full-suite runs).

## 9. Remaining commercial launch blockers (business side)

1. **Onboarding is not resumable** — a refresh discards position and field state (D1).
2. **Launch → dashboard handoff is unreliable** (D2).
3. **No branch creation anywhere in the product** despite it being a priced plan entitlement (D3/D7/Q3).
4. **Staff role values are not enforced consistently** — access control depends on which screen wrote the value (D6).
5. **Dashboard entry ambiguity** for "finished onboarding but no provider context" (D3/Q7).

Sections 2–8 of the PR-2 brief (operational readiness, public booking, customer workspace, specialist workspace, membership journey, UX integration, targeted browser acceptance A–G) are **not yet executed** — this pass covered the business onboarding side first, by instruction, so that the fixes can be agreed before the wider journey pass.

---

## 10. Open questions for the owner (decisions needed before remediation)

Written out rather than prompted — answer any of these in the thread when ready; each carries my recommendation from this pass.

| # | Question | Recommendation |
| --- | --- | --- |
| Q1 | **Should onboarding ask "how many businesses will you operate?"** | **No — ask "how many locations (branches) does this business have?"** One Organization = one subscription; asking about businesses pushes owners into N Organizations, each with its own trial and subscription (an unapproved model and a trial-abuse multiplier). The `branches` / `teamSize` fields already exist unused in `OnboardingContext.tsx:147-148`. |
| Q2 | **Should that count determine the subscription package?** | **Recommend, never auto-assign.** Pre-select a suggested plan in the `membership` scene from the branch/team answers; let the owner choose freely; over-limit branches use the existing `EXTRA_BRANCH` add-on. Auto-assignment would change approved pricing (out of PR-2 scope). |
| Q3 | **Should we add a new gate just for the dashboard handoff?** | **No second middleware.** Split the *answers* of the existing `provider.context` gate into typed codes (`ONBOARDING_REQUIRED` / `PROVIDER_CONTEXT_MISSING` / `PROVIDER_ACCESS_DENIED`) and add an explicit entry check on the dashboard page itself, so the page and the API can never disagree. |
| Q4 | **Where should branch creation live?** | A `branches` scene in the wizard (count → primary branch name/address → extras queued as "add after launch"), **plus** a `POST` location endpoint enforcing `BRANCH`, **plus** an "Add branch" action in the currently read-only `console/locations`. |
| Q5 | **What happens when the branch count exceeds the plan limit?** | Do not block onboarding: create up to the limit, queue the rest, and show the existing `EXTRA_BRANCH` upsell at the membership scene (mirrors how staff seats already behave). |
| Q6 | **Staff roles — confirm the two-field model?** | Canonical access role (`owner`/`manager`/`staff`/`receptionist`, enum-validated server-side) **+** free-text "job title" (`Stylist`, `Barber`, …). The current free-text box must stop writing into `provider_users.role`. |
| Q7 | **Should the wizard send real staff invitations?** | Keep the wizard local-only (faster onboarding); invitations stay where they already exist (`staff/page.tsx:639`). Adding email invites in-wizard is a feature, not a fix. |
| Q8 | **Order of work** | D1 resume + D9 scene key → D2 redirect → D3 gate split → D5 always-create primary Location + Q4 branch step → D6 roles → D4 duplicate-Organization guard → D7 add-branch path. |
| Q9 | **Browser acceptance pass (A–G)** | Run **after** D1–D3 + D5 are fixed — otherwise the pass will simply rediscover the refresh and redirect defects on every attempt. |

---

## 11. PR-2 implementation results (remediation phase, per `TYBUEL — PR-2 IMPLEMENTATION AUTHORIZATION`)

All authorized corrections **D1–D9** were implemented without reopening PR-1/PO-1…PO-5, without commits or pushes, and without changing pricing, provider types, packages, or the Organization → Providers → Locations architecture (onboarding remains single-Provider with one primary Location).

| Defect | Correction applied | Where |
| --- | --- | --- |
| **D1 + D9** | Server-backed rehydration on wizard mount: scene cursor **and** all draft slices (salon/business identity+location, team, services, wallet, membership plan) restored from `GET /v1/onboarding` before autosave is enabled — an empty initial state can never overwrite a saved draft. Canonical **11-scene** vocabulary (`business-profile` placed after `provider-contact` per §4-Q3) with `SCENE_TO_DRAFT_STEP` / `LEGACY_STEP_TO_SCENE` bridges; scene cursor persisted server-side and validated against `config('onboarding.scenes')`. Interrupted/failed saves: hydration enables autosave in a `finally` even on failure, and resume falls back to the legacy step vocabulary. | Backend: migration `2026_12_13_000001_add_current_scene_to_onboarding_sessions.php`, `OnboardingSession::setScene()`, `config/onboarding.php` `scenes`, `OnboardingController::show` (`current_scene`) + new `scene()` action, `POST /v1/onboarding/scene`. Frontend: `OnboardingContext.tsx`, `OnboardingFlow.tsx` |
| **D2** | Celebration handoff uses the **authoritative slug from the completion response** (never `draftSlug`) and routes through `resolveLandingRoute(getCurrentUser())` with slug fallback; `router.replace` after the 4 s flourish (visual only, never in history); 422 validation messages surfaced instead of a generic error. Backend `complete()` returns `slug`. | `CelebrationScene.tsx`, `OnboardingController::complete()` |
| **D3** | No second gate. `ResolveProviderContext` now returns **typed codes**: `ONBOARDING_REQUIRED` + `redirect:/onboarding`, `PROVIDER_CONTEXT_MISSING` + `redirect:/onboarding`, `PROVIDER_ACCESS_DENIED` / `PROVIDER_CONTEXT_INVALID` (no redirect — never moved into another workspace). Frontend: api-client interceptor acts only on the two recovery codes (pathname-guarded, loop-proof); the dashboard page performs its own explicit entry check and renders a denied state with the authorized-businesses chooser. | `ResolveProviderContext.php`, `api-client.ts`, `[slug]/(business)/dashboard/page.tsx` |
| **D4** | Completion is idempotent: user-row `lockForUpdate`, replay of an existing Provider, reuse of the existing Organization by `owner_user_id` (no duplicate Org/membership/trial), completed-session guard → 400 on repeated completion. | `OnboardingService::complete()`, `OnboardingController::complete()` |
| **D5** | Address required before completion (`ValidationException` → **422**, ahead of the generic 500); primary Location **always** created with its schedules; coordinates optional and never fabricated (null stays null). New `business-profile` scene asks *"How many locations do you operate?"* / *"How many people work in your business?"* reusing `branches`/`teamSize`, with a pending-setup note for extras beyond plan capacity. `provider-contact` now requires the address; map pin demoted to optional. | `OnboardingService.php`, `OnboardingController.php`, `BusinessProfileScene.tsx` (new), `ProviderContactScene.tsx` |
| **D5 — package advice** | Advisory only: cheapest plan from the **live catalogue** fitting the stated branches/staff intent is labelled *"Suggested for you"* with a "Recommended" badge; **nothing is activated or charged**; selecting a smaller plan shows an over-capacity note with `EXTRA_BRANCH` / `EXTRA_STAFF_SEAT` options and preserves intended extras as pending setup. | `MembershipScene.tsx` |
| **D6** | Three independent concepts: canonical access role (enum-validated server-side), profession (registry → real Specialist + SpecialistAssignment, **no fake User, no access grant**), free-text job title. `StaffController` rejects `role` (`prohibited`), accepts `job_title` + `profession_id`; both staff pages replace "Role / Title" with a profession select + job-title input; wizard Team scene sends `assignment_role` (canonical enum) + `job_title`; invitations remain optional/deferred and always carry the canonical `staff` role; `api-client` invitation enum matches the backend. Migration `2026_12_13_000002_add_job_title_to_staff_table.php`. | `StaffController.php`, `InvitationController.php`, `TeamScene.tsx`, both `staff/page.tsx`, `api-client.ts` |
| **D7** | Functional **Add location** in the Organization Console: `POST /v1/organization/locations` enforces Organization membership + admin authority, provider-belongs-to-org, required address, slug generation, `BRANCH` entitlement **inside the Provider row lock**, primary-Location integrity, RLS/tenant scoping, and returns `BRANCH_LIMIT_EXCEEDED` 403 with authoritative `limit/current/remaining`; primary schedules are copied to the new branch. **No new Provider per branch, no limit bypass, no auto-charge.** Console page renders the typed 403 with upgrade/add-on guidance while preserving entered details. | `LocationService::addBranch()`, `OrganizationController::storeLocation()`, `routes/api.php`, `console/locations/page.tsx` |
| **D8** | Dead `/onboarding/create-provider` route constant removed; provider-less non-platform users fall back to `/onboarding`. | `RoleContext.tsx` |

**Migrations applied** to dev DB `tybuel` and test DB `yo_salon_test` (`2026_12_13_000001`, `2026_12_13_000002`).

## 12. Verification results (implementation phase)

- **Backend targeted regression tests — all green (no full-suite run, per instruction):**

  | Suites | Result |
  | --- | --- |
  | `Pr2CorrectionsTest` (new, 13 tests: D2 slug/idempotency, D3 typed 403s ×4, D4 replay, D5 address/coordinates, D6 staff role/job-title/profession ×2, D7 branch happy/capacity/admin/ownership/address, D9 scene validate/resume/after-completion) + `BusinessCategoryOnboardingTest` + `LocationPrimaryIntegrityTest` | **46/46** |
  | `Pr2CorrectionsTest` (incl. D6 additions) + `ProviderContextResolutionTest` + `InvitationTest` + `StaffControllerReadIntegrityTest` | **110/110** |
  | `OrganizationFoundationTest` + `LocationAuthorizationTest` | **32/32** |

- **TypeScript:** `tsc --noEmit` → **0 errors**.
- **Targeted ESLint (all PR-2-modified files):** **0 errors in every file PR-2 created or meaningfully rewrote** (BusinessProfileScene, MembershipScene, TeamScene, ProviderContactScene, CelebrationScene, OnboardingFlow, console/locations, OnboardingContext, dashboard entry check, api-client interceptor). Remaining reported errors are **pre-existing baseline debt in untouched code** (`api-client.ts` ≈74 `no-explicit-any`, `RoleContext.tsx` ≈35, legacy booking-mapping/`set-state-in-effect`/unescaped-entity hits in both staff pages) — identical before this PR and deliberately left out of scope.
- **Known test rewritten:** `test_onboarding_without_address_or_coordinates_creates_no_location` → split into `…_without_address_is_rejected_and_creates_no_location` (422, nothing created) and `…_with_address_but_no_coordinates_creates_location_with_null_coordinates`; `BusinessCategoryOnboardingTest` fixtures gained `address` (category/launch-gate error tests unaffected — those checks run before the address check).
- **No commits, no pushes, no production changes, no pricing changes.** All prior uncommitted work preserved.

## 13. Browser acceptance pass A–G — status: NOT RUN (handed to the owner)

**Honest status: no journey below has been executed or marked as passed by the agent.** The in-app browser could not complete a navigation during this session (the desktop browser tab stalled at `about:blank`; `navigate` was aborted), and per the owner's instruction the pass is being run by the owner directly.

Environment left ready for that run: backend `http://127.0.0.1:8000` (`php artisan serve`), frontend `http://localhost:3000` (`next dev`), test DB migrations applied. Use isolated test identities (one worker / existing Chrome per the authorization).

| # | Acceptance item | Status | What to verify |
| --- | --- | --- | --- |
| 1 | Refresh restore (D1/D9) | **Pending owner run** | Mid-wizard reload returns to the same scene with address/selections/team intact; autosave never wipes the draft |
| 2 | Exactly-one Organization / Provider / primary Location (D4/D5) | **Pending owner run** | After completion: 1 Org, 1 Provider, 1 primary Location; a repeated completion attempt is a safe no-op (400), no duplicates |
| 3 | Dashboard handoff (D2) | **Pending owner run** | Celebration → `router.replace` to `resolveLandingRoute` result (fresh org owner → `/console`), never `//dashboard` |
| 4 | Interrupted-completion recovery (D1/D2/D4) | **Pending owner run** | Interrupted/failed save then reload resumes; completed session revisiting `/onboarding` routes out without a loop |
| 5 | Advisory package recommendation (D5) | **Pending owner run** | "Suggested for you" from live `branches_limit`/`staff_limit`; nothing auto-activated; over-capacity plan shows EXTRA_BRANCH/EXTRA_STAFF_SEAT note |
| 6 | Profession / access-role / job-title independence (D6) | **Pending owner run** | Staff page: profession select + free-text job title, no access-role field; member card shows job title; invitation optional |
| 7 | Additional-location creation (D7) | **Pending owner run** | Console → Locations → Add location creates a non-primary branch of an existing business (no new Provider), schedules copied |
| 8 | Capacity enforcement (D7) | **Pending owner run** | At `BRANCH` limit: typed 403 with limit/current/remaining, entered details preserved, nothing created or charged |
| 9 | Public booking + customer journeys | **Pending owner run** | Wider-journey segment of the pass (unchanged code paths, not re-verified this phase) |
| 10 | Cross-provider / cross-location booking integrity | **Pending owner run** | Foreign provider/location ids rejected; no workspace leakage |
| 11 | Specialist workspace | **Pending owner run** | Independent-specialist workspace entry unaffected by the gate changes |

**Blocker reported:** desktop browser connection failure during this session (only blocker; all code and test verification completed). Sections 2–8 of the original brief remain covered only to the extent listed above — nothing beyond §11–§12 was verified by automated means.
