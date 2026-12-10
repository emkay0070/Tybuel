# TYBUEL Documentation

All project documentation lives here, in one place, organised by **category** (not by where the file happened to be written). The folders are the source of truth for where a document belongs.

> Convention: pick the category that describes **what the document is**, not the team that wrote it.

---

## Categories

| Folder | What goes here |
| ------ | -------------- |
| [`product/`](product/) | Product direction, strategy, customer journeys, feature specs, pricing/economics research. **What we are building and why.** |
| [`finance-system/`](finance-system/) | Finance & accounting architecture and product specifications, versioned per release (e.g. [`v1.0/`](finance-system/v1.0/)). **How money, accounting and financial entities are modelled.** |
| [`architecture/`](architecture/) | System and domain architecture, designs, contracts, domain models, platform foundations. **How the system is built.** |
| [`audits/`](audits/) | Investigations, forensic audits, root-cause reports, schema/legacy inventories, onboarding status snapshots. **What we found was wrong or unclear.** |
| [`reports/`](reports/) | Implementation / verification / completion reports and phase (WAVE, PHASE) outcomes. **What was delivered and verified.** |
| [`plans/`](plans/) | Implementation plans, migration plans, phased delivery plans. **What we intend to do next.** |
| [`operations/`](operations/) | Deployment plans, infrastructure runbooks, environment verification. **How we run and ship it.** |
| [`archive/`](archive/) | Superseded / historical documents kept for reference. Sub-folder [`archive/debug/`](archive/debug/) holds resolved debugging transcripts. **Not current.** |

---

## Start here

| Document | Why |
| -------- | --- |
| [ORGANIZATION_CONSOLE_PRODUCT_DIRECTION.md](product/ORGANIZATION_CONSOLE_PRODUCT_DIRECTION.md) | Formal product + architecture direction for the Organization Console. **Awaiting approval before implementation.** |
| [TYBUEL_FINANCE_ARCHITECTURE_AND_PRODUCT_SPECIFICATION.md](finance-system/v1.0/TYBUEL_FINANCE_ARCHITECTURE_AND_PRODUCT_SPECIFICATION.md) | **v1.0** architecture & product specification for TYBUEL Finance (Financial Entities, accounting, payments, consolidation). |
| [ARCHITECTURE.md](architecture/ARCHITECTURE.md) | High-level platform architecture. |
| [PLATFORM_ARCHITECTURE_OVERVIEW.md](architecture/PLATFORM_ARCHITECTURE_OVERVIEW.md) | Platform overview. |
| [layered_domain_architecture.md](architecture/layered_domain_architecture.md) | Layered domain model. |
| [PROVIDER_CENTRIC_ARCHITECTURE.md](architecture/PROVIDER_CENTRIC_ARCHITECTURE.md) | Provider-centric model (read alongside the Organization direction). |
| [TYBUEL Production Deployment Plan.md](operations/TYBUEL%20Production%20Deployment%20Plan.md) | Authoritative deployment baseline. |
| [STABILIZATION_REGISTER.md](reports/STABILIZATION_REGISTER.md) | Known issues / stabilization tracking. |

---

## Notes on this reorganisation

- Documents were relocated from the repo root, `backend/`, and `frontend/` (including the previously separate `frontend/docs/` and `frontend/doc/`) into the categories above.
- Tool/convention files were intentionally **left in place**: root `README.md`, `backend/README.md`, `frontend/README.md`, `frontend/AGENTS.md`, `frontend/CLAUDE.md`.
- No `.md` filename is referenced from source code, so these moves do not affect the application.
- When adding a new document, put it in the most fitting category folder and, if it is a primary reference, link it from the **Start here** table.
