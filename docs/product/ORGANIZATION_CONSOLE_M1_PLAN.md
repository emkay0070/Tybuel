# TYBUEL Organization Console — M1 Baseline

> Status: **Approved baseline** — product decisions locked before implementation.
> Scope: first Organization Console release (M1).
> Related: [Organization Console Product Direction](./ORGANIZATION_CONSOLE_PRODUCT_DIRECTION.md)

---

## 1. Approved product decisions

| Area                | Decision                                                                      |
| ------------------- | ----------------------------------------------------------------------------- |
| Access              | Organization Owner and Organization Admin                                     |
| Default landing     | All Organization owners land in the Console, including single-business owners |
| Businesses          | Read-only portfolio                                                           |
| People & Roles      | Later milestone                                                               |
| Provider Workspace  | Remains separate                                                              |
| Backend changes     | None planned for M1                                                           |
| Database migrations | None                                                                          |

**Authorization clarification.** Organization Admin access must still be enforced by the existing
organization membership authorization. Provider-level `owner`, `manager` or `employee` roles must
**not** grant Organization Console access automatically.

---

## 2. M1 — Console shell and Overview

The first release contains only three functional areas.

```
TYBUEL Organization Console
  ORGANIZATION WORKSPACE
    Overview              — M1
    Businesses            — M1
    Subscription & Billing — M1
    Locations             — Later
    People & Roles        — Later
    Reports               — Later
    Organization Settings — Later
```

### A. Overview

Landing page contents:

**Organization identity**

- Organization name.
- Organization profile information available from the existing API.
- Current user's Organization role.

**Organization summary**

- Total Providers.
- Total Locations.
- Total Organization members.
- Subscription status.

**Business portfolio preview**

- Business name.
- Business type.
- Primary location, where available.
- Enter Workspace action.

**Quick actions**

- View Businesses.
- Manage Subscription.
- Enter a Provider Workspace.

> Do not introduce fabricated group revenue, profit or financial metrics. Those belong to later
> reporting capabilities.

### B. Businesses

A read-only organization-wide business portfolio. Each business displays:

- Name.
- Provider type.
- Primary location.
- Workspace entry link.

The list must use `organization.providers`, **not** just `user.providers`. This distinction matters
because the Organization may own Providers that are not directly assigned to the current user.

No create, edit, delete or transfer actions in M1.

### C. Subscription & Billing

Reuse the existing Organization-owned membership and billing functionality.

The important product correction is that the subscription belongs to the Organization, even if the
existing membership interface is currently located under a Provider route.

Do **not** create a second subscription implementation. For M1, provide a Console entry into the
existing billing functionality. Do not duplicate its logic or alter subscription processing.

---

## 3. Landing and navigation behaviour

Approved behaviour:

1. After authentication, resolve the user's Organization context.
2. If the user is an Organization Owner or Admin, take them to `/console`.
3. This applies whether the Organization has one Provider or multiple Providers.
4. The user can enter an individual Provider Workspace from the Console.
5. Provider-level users without Organization authorization continue to their authorized Provider Workspace.
6. Multiple Organization memberships require explicit selection. Never silently select the first Organization.
7. If Organization context cannot be verified, do not assume access.

> The `/console` route must independently verify Organization authorization. Hiding a navigation
> link is not sufficient security.

---

## 4. Technical implementation boundaries

| Component          | Approach                                               |
| ------------------ | ------------------------------------------------------ |
| Organization API   | Reuse existing endpoints                               |
| Organization state | Reuse RoleContext where reliable                       |
| Console layout     | New dedicated layout                                   |
| Console navigation | New navigation, separate from Provider navigation      |
| Overview           | Consume existing Organization and membership APIs      |
| Businesses         | Consume Organization Providers API                     |
| Subscription       | Reuse existing membership functionality                |
| Database           | No changes                                             |
| Backend            | No new endpoints planned                               |
| Authorization      | Enforce existing server-authoritative membership rules |

**Attention item.** The existing membership page is under a Provider-scoped route. Do not assume it
can simply be linked from `/console`. Determine the smallest safe way to expose the existing
Organization billing experience without duplicating subscription logic or weakening Provider
context requirements.

---

## 5. M1 acceptance criteria

M1 is not complete until all of the following hold:

- An Organization Owner lands in `/console`.
- An Organization Admin lands in `/console`.
- This works for Organizations with one Provider.
- This works for Organizations with multiple Providers.
- Unauthorized Provider employees cannot access `/console`.
- Organization data comes from the authenticated Organization context.
- All Organization-owned Providers appear in Businesses.
- Provider workspace links open the correct business.
- Subscription status is accurate.
- Existing Provider dashboards and navigation remain functional.
- No subscription, RLS or database architecture regressions.
- Existing onboarding and post-onboarding routing continue working.

---

## 6. Subsequent milestones

| Milestone | Product capability                                      |
| --------- | ------------------------------------------------------- |
| M1        | Console shell, Overview, Businesses, Subscription entry |
| M2        | Organization-wide Locations                             |
| M3        | People & Roles and permission templates                 |
| M4        | Organization Settings                                   |
| M5        | Financial Entity management                             |
| M6        | Accounting and financial operations                     |
| M7        | Consolidated reporting                                  |

This keeps the Organization Console and TYBUEL Finance aligned without forcing finance
implementation into the first release.

---

## 7. Final implementation strategy

One controlled implementation task for M1, rather than building the whole Organization Console at
once.

The agent should first inspect the exact landing-route decision path and existing subscription page
routing, then implement the approved frontend experience. It must not revisit the already-established
Organization architecture.

**Next action:** prepare the coding-agent prompt for M1 using this plan as its scope and acceptance
criteria.
