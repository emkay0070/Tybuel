# Organization Console — Product Direction

- **Status:** Proposed — awaiting approval (product + architecture decision)
- **Area:** Product direction / information architecture
- **Date:** 2026-12-04
- **Supersedes:** nothing (new)
- **Related:** [ARCHITECTURE.md](../architecture/ARCHITECTURE.md), provider-type docs (see [`../architecture/`](../architecture/))

> This document formalizes a **product direction**, not an implementation plan.
> No tables, APIs or subscription code are changed by this decision. Section 8
> lists the audit that must happen before anything is built.

---

## 0. Why this document exists

These decisions were already approved individually but are not yet expressed as
one coherent owner-facing experience:

- Subscriptions belong to **Organizations**, not Providers.
- Organizations have **memberships** separate from Provider users.
- An Organization can own **multiple Providers**.
- **Locations** belong to a Provider.
- Organization roles and Provider operational roles are **separate**.

The missing piece is the **management experience** that makes this architecture
understandable and useful to the business owner.

**The disconnect to close:**

| Layer | Thinks in terms of |
| --- | --- |
| Database | Organizations → Providers → Locations |
| Subscription system | Organizations |
| Business owner | Their business, branches, teams, services, money |
| Dashboard today | An individual Provider |

Those perspectives have to meet.

---

## 1. Terminology (locked)

The previously approved hierarchy is correct and is **not** changing.

```
TYBUEL PLATFORM
  Platform Owner · Super Admin · Support

  ORGANIZATION              <- business ownership & management layer
    CEO · Owner · Organization Admin · Billing · Subscription · Memberships

    PROVIDERS               <- the operating businesses / business units
      Salon
      Spa

      LOCATIONS             <- physical branches of a Provider
        Main branch
        Ntinda branch
```

| Concept | Meaning |
| --- | --- |
| **Organization** | The entity that owns and manages the business ecosystem |
| **Provider** | An operating business identity, with its own category and service operations |
| **Location** | A physical branch of a Provider |
| **Organization Member** | Someone who belongs to the organization |
| **Provider User** | Someone assigned to work within a particular Provider |

**Example.** One owner could have an Organization containing a salon *and* a spa,
each with its own branches, teams, services and operations. An independent barber
could have a personal Organization containing just one Provider.

> We are onboarding **an Organization and establishing its first operating
> business (Provider)**. We are not choosing one instead of the other.

---

## 2. Are we onboarding an Organization or an actual business?

**Both — but at different levels.**

When someone registers a new business:

1. They create an **Organization**.
2. They provide the details of their **actual business**.
3. TYBUEL creates the **first Provider** under that Organization.
4. TYBUEL creates its **primary Location**.
5. The owner becomes **Organization Owner** and is assigned operational
   ownership of the Provider.
6. They enter their **business workspace**.

The owner should **not** have to understand Organizations, Providers and
Locations just to register a salon. The technical structure is invisible during
ordinary onboarding.

The owner thinks: *"I'm registering my salon."*
TYBUEL handles Organization, Provider and Location creation behind the scenes.

---

## 3. Commercial model — should every location pay independently?

**No.** We keep Organization-owned subscriptions (already approved).

### One Organization subscription · one billing account

The **Organization Owner** controls the subscription and payments.

**What a subscription can cover:**

- Number of Providers / business units.
- Number of Locations / branches.
- Staff seats and organization members.
- Features and operational entitlements.

**Expansion** — additional Providers, Locations or staff capacity is handled
through plan upgrades or paid add-ons.

**Example.** An Organization owns a salon with 3 branches, a spa with 2 branches,
and a team of 18. The CEO manages **one subscription**, not five location
subscriptions.

> Whether a plan includes a set number of branches or charges for additional ones
> is a **pricing decision**, defined separately.

### Two separate financial flows

- **Organization subscription billing** — what the owner pays TYBUEL.
- **Business revenue** — a booking payment made by a customer stays associated
  with the **Provider that delivered the service**.

These must never be conflated.

---

## 4. The Organization Console

**Organization Console** is the proposed name for the central owner experience —
where a CEO or Organization Owner manages the entire business ecosystem.

### Illustrative layout

> The figures below are an **illustration of the proposed experience**, not a
> claim that those numbers or features already exist.

```
Organization Overview
Management

My Business Group
  2  Businesses / Providers
  5  Locations
 18  Team members
Trial  Organization subscription

Business portfolio
  My Salon    3 locations · 12 team members
  My Spa      2 locations ·  6 team members

Management navigation
  Businesses
  Locations
  People & Roles
  Subscription & Billing
  Group Reports
  Organization Settings
```

### Key sections

| Section | Purpose |
| --- | --- |
| **Overview** | How the entire organization is performing |
| **Businesses** | Create and manage Providers |
| **Locations** | See branches across the organization |
| **People & Roles** | Manage staff and permissions |
| **Subscription & Billing** | Plans, trial, payments, invoices, entitlements |
| **Reports** | Organization-wide performance |
| **Settings** | Organization profile and administration |

---

## 5. What happens to the existing Owner Dashboard?

It is **not** thrown away. These are two different jobs.

| Organization Console | Provider Dashboard |
| --- | --- |
| Manage the entire organization | Run an individual business |
| Manage multiple Providers | Manage services |
| Manage branches across Providers | Manage bookings |
| Manage organization members | Manage operational staff |
| Manage subscription and billing | Manage daily business activity |
| View group performance | View business performance |

The CEO should be able to manage the whole organization **without being forced to
navigate through an individual salon's dashboard**. When they want to *operate*
the salon, they enter that **Provider's workspace**.

This separation is also what makes TYBUEL scale.

---

## 6. The CEO, managers and permissions

Default roles that can be edited, not hardcoded.

### Organization roles

| Role | Responsibility |
| --- | --- |
| **Organization Owner** | Full authority, billing and ownership |
| **Organization Admin** | Organization management |
| **Finance Manager** | Subscription, billing and financial access |
| **Operations Manager** | Manage assigned business operations |
| **Organization Member** | Limited organizational access |

### Provider operational roles (separate)

- Provider Manager
- Branch Manager
- Receptionist
- Stylist / Barber / Specialist
- Other staff roles

### The CEO should be able to

- Invite team members.
- Assign default roles.
- Change permissions.
- Assign people to specific Providers.
- Restrict managers to particular Locations.
- Revoke access.

**Example.** A person could be an Organization Operations Manager but only manage
the salon, not the spa.

**Implementation guidance:** use **permission templates with editable
permissions** rather than hardcoding every possible role. Organization
membership and Provider operational assignments must remain **separate**.

---

## 7. Recommended product direction — three experiences

| # | Experience | Audience | Scope |
| --- | --- | --- | --- |
| 1 | **Organization Console** | CEO / Owner / Organization Admin | Manage the entire business group: people, subscriptions, branches, administration |
| 2 | **Provider Workspace** | Business Owner / Provider Manager | Run a salon, spa, barbershop or other operating business |
| 3 | **Location Operations** | Branch Manager / Staff | Day-to-day activities of a particular branch |

> These should **not** necessarily be three separate applications. They can be
> different workspaces within the same TYBUEL platform, with **permissions**
> determining what each person sees.

### Entry point recommendation

- An **Organization Owner who manages multiple businesses** opens into the
  **Organization Console**.
- A **single-business owner** is taken directly into their **Provider
  Workspace**, with access to Organization Management when needed.

That gives one coherent platform without making a salon owner deal with
unnecessary organizational complexity.

---

## 8. What to do before building anything

**Do not** move subscription code around or create new tables just because a new
page is being introduced.

First establish what the existing APIs and screens already support:

1. Audit the current Organization / Provider / Location APIs and what they expose.
2. Audit the existing owner dashboard to see which pieces are already
   Organization-scoped vs Provider-scoped.
3. Confirm subscription ownership is already Organization-level end to end
   (model, billing, entitlements).
4. Map existing roles/permissions to the templates proposed in Section 6.
5. Identify gaps, then scope the Organization Console against real capability.

Only after that audit should implementation be planned.

---

## 9. Open decisions

- Pricing: are branches/Providers included in a plan, or charged as add-ons?
- Does the Organization Console replace `/dashboard` for multi-provider owners,
  or sit alongside it?
- How does a single-business owner reach Organization Management?
- What is the minimum viable Organization Console for the first release?
- Which Organization permissions are templates vs fully custom?

---

## 10. Design reference

- Layout inspiration: [Flinkk](https://www.flinkk.io/)
- Moodboard / mockup reference:
  `https://images.openai.com/static-rsc-4/gIdFAJzZbWqJ8tNnrgRYO5fLbEBBnZjUwWy4A8Ui56dj6vgmWbMbGSseTpX-TDthHPV9arI2IMkMFSNTz2jSw4-y7G110TUlfifgErFd8GnH66j53BKSh42vf03Hu9PZxzu0ZxIIGanuV8AjCRXJBfzs9ViHzAdqbT628L7YjhM?purpose=inline`

*The layout in Section 4 is an illustration of the proposed experience and does
not represent existing data or shipped features.*
