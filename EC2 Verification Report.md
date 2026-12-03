# EC2 Verification Report

> **Classification:** Production-readiness incident (not a routine deployment task)
> **Workspace:** `e:\Year 2026\Feb\codding\websites\Tybuel`
> **Report date:** 2026-12-03
> **Prepared from:** read-only inspection of the local working tree + live EC2 host
> **Related history (unchanged):** `Debug 403 Forbidden Error-03.md`, `M7 Phase 6 - Final Verification Report.md`

---

## 0. Scope, method and safety constraints

This report records the findings of a **read-only verification** of the Tybuel deployment
target and of the local working tree, so that a safe, reproducible path from the current
working tree to the EC2 deployment can be established before any change is made.

**Method**
- Local evidence: `git` against the local clone at `e:\Year 2026\Feb\codding\websites\Tybuel`.
- Live evidence: SSH (read-only commands only) to the EC2 host using the existing key.

**Constraints honoured (nothing was changed):**
- No commit, no push, no deploy.
- No migration or seeder executed.
- No server working tree reset, clean, pull or overwrite.
- No production configuration changed; no services restarted/reloaded.
- No DNS, security-group, certificate or PostgreSQL role/grant changes.
- `.env` **values** were never displayed — only variable names / presence and non-secret role names.

**Secret redaction:** all secrets are redacted. The only non-secret operational values quoted
are the public IP, hostnames, commit hashes, service names and database **role names**.

---

## 1. Executive summary

The live server is running a **pre-rebrand, ~3-month-old build** of the application, and it
is **completely missing the subscription/payment work (M4–M7)** and the Flutterwave v4 webhook
security fix. All of that work exists **only locally**, and part of it is **still uncommitted**.

The server also carries a **large, un-owned body of uncommitted work** (664 entries:
286 modified files with real content changes plus 378 untracked files), which makes any blind
reset, pull or deploy **unsafe**.

Combined with a **production database that has zero RLS-enabled tables**, a **missing
`tybuel_admin` role**, **no TLS listener** and **no verified automated database backups**, this
is a **production-readiness incident**, not a deployment task.

**Route to value:** first freeze and evidence the current state (done here), then establish the
exact Git ancestry and a verified backup/restore procedure, then prepare a controlled
deployment and hardening plan. No code should be pushed and no production configuration
changed until those are in place.

---

## 2. Part A — Code changes: confirmed present locally (uncommitted)

All M7 / payment-security changes are **on disk in the local working tree**, but they are
**not committed and not pushed**, and therefore **not deployed**.

| Area | File | Evidence |
| --- | --- | --- |
| Flutterwave v4 signature (Base64 HMAC-SHA256 over **raw body**) | `backend/app/Services/Payments/FlutterwaveProvider.php` | `validateWebhookSignature(..., ?string $rawBody)` → `base64_encode(hash_hmac('sha256', $rawBody, secret, true))` |
| Raw body + `flutterwave-signature` header (all 3 entry points) | `backend/app/Http/Controllers/Api/V1/WebhookController.php` | `$request->getContent()` + `header('flutterwave-signature')` at L43/L110/L139 |
| CORS tightened (localhost only off-prod, `FRONTEND_URL`) | `backend/config/cors.php` | env-gated origin list |
| `pending_payment` / `abandoned` lifecycle + `scopeCanonical` | `backend/app/Models/Subscription.php` | `STATUS_PENDING_PAYMENT`, `STATUS_ABANDONED`, `scopeCanonical()` excludes both |
| Shared `initializeInvoicePayment()` + `getPendingCheckout()` | `backend/app/Services/Payments/PlatformPaymentService.php` | methods present |
| `GET /membership/checkout/pending` | `backend/app/Http/Controllers/Api/V1/MembershipController.php`, `backend/routes/api.php` | `pendingCheckout()`, route registered |
| Pending-checkout lookup | `backend/app/Services/SubscriptionService.php` | `getPendingCheckoutSubscription()` |
| Frontend recovery hooks + "Continue payment" banner | `frontend/src/hooks/useMembership.ts`, `frontend/src/app/(business)/settings/membership/page.tsx`, `frontend/src/lib/api-client.ts`, `frontend/src/lib/subscription.ts` | `usePendingCheckout`, `useResumeCheckout`, banner UI |
| New tests | `backend/tests/Feature/CheckoutCanonicalActivationTest.php`, `CheckoutEntryPointConsistencyTest.php`, `PendingCheckoutRecoveryTest.php` | present (untracked) |

**Local `git status` (2026-12-03):** 16 modified files, 3 untracked test files, 2 untracked
documentation files. `git diff --shortstat` → **16 files changed, 761 insertions(+), 119 deletions(-)**.

**Local Git position**
- `main` … `81f2561` — **3 commits ahead of `origin/main` (`94ce3b9`)**, nothing pushed.
- Unpushed commits:
  - `8e19cfa` feat(m5): integrate organization-owned trial and subscription experience — 2026-12-02 22:17
  - `3946d77` feat(subscriptions): add M6 trial notifications and M7 paid checkout — 2026-12-03 11:14
  - `81f2561` feat(subscriptions): retire unpaid checkouts via pending_payment lifecycle and abandon sweep — 2026-12-03 11:44

> Correction to earlier assumptions: the M7 phases 3–5 and the Flutterwave v4 fix were **never
> committed** — they remain in the working tree only.

---

## 3. Part B — Live EC2 verification

**Host:** `ubuntu@16.171.141.237` (eu-north-1), instance `i-095e52750b16844c7`
**App path:** `/var/www/tybuel` (repo) → `backend/` (Laravel root); nginx root `/var/www/tybuel/backend/public`

### 3.1 Verified (live EC2 evidence)

| Check | Result |
| --- | --- |
| Host / OS | `ip-172-31-32-11.eu-north-1.compute.internal`, Ubuntu 24.04.4 LTS, kernel `7.0.0-1009-aws`, up 127 days |
| Public IP | `16.171.141.237` = IMDS public IPv4; public hostname `ec2-16-171-141-237.eu-north-1.compute.amazonaws.com` |
| SSH | Reachable with existing key; `.pem` ACL now restricted to the current user only |
| PHP | 8.3.6 FPM, unit `php8.3-fpm.service` running; extensions include `pdo_pgsql`, `pgsql`, `redis`, `intl`, `gd`, `bcmath`, `zip` |
| Nginx | 1.24.0, site `tybuel` enabled, `listen 80`, `server_name _` |
| Services running | `nginx`, `php8.3-fpm`, `postgresql@16-main`, `redis-server`, `supervisor` |
| Supervisor programs | `laravel-reverb` RUNNING, `laravel-scheduler` RUNNING, `laravel-worker_00`/`_01` RUNNING |
| Scheduler active | `php artisan schedule:list` returns live tasks ("Next Due: 6 seconds") |
| Listening ports | `80` (public, nginx), `22` (public, sshd), `5432` (127.0.0.1 only), `6379` (127.0.0.1), `8080` (127.0.0.1, Reverb). **No `443`.** |
| Postgres exposure | `listen_addresses = localhost`; `pg_hba` localhost-only → **not publicly reachable** |
| Postgres roles | `postgres` (superuser, BYPASSRLS), `tybuel_app` (LOGIN, NOSUPERUSER, **NOBYPASSRLS**) |
| DB name | `tybuel` (owner `postgres`) |
| App health | `GET http://localhost/` → **200** |
| `.env` var names | `DB_*`, `TYBUEL_DB_*`, `TYBUEL_ADMIN_DB_*`, `REVERB_*`, `MAIL_*`, `REDIS_*`, `SESSION_*`, `AWS_*`, `QUEUE_CONNECTION` present |
| Non-secret `.env` values | `APP_URL` host = `tybuel.vercel.app`; `DB_USERNAME` = `tybuel_app` |

### 3.2 Not verified / failing (live EC2 evidence)

| Check | Result |
| --- | --- |
| Deployed commit | HEAD = `801ad15` (2026-09-08) — **56 commits behind local `main`**, and **older than the Tybuel rebrand** |
| Deployed code vs new work | `flutterwave-signature` / `getContent()` NOT FOUND in deployed `FlutterwaveProvider.php` and `WebhookController.php`; `checkout/pending` NOT FOUND in `routes/api.php`; `STATUS_PENDING_PAYMENT` NOT FOUND |
| Webhook behaviour | `POST http://localhost/api/v1/webhooks/flutterwave` → **500** (the new code fails closed with **401**) |
| Gateway config | **0** `FLUTTERWAVE_*` lines and **0** `FRONTEND_URL` lines in server `.env` |
| TLS | **0** certbot certificates; **no `443`** listener (`certbot.timer` is active but manages nothing) |
| Database backups | No root crontab, no postgres crontab, no `pg_dump` job, no backup directory — **no verified automated DB backup** |
| RLS | **0** tables with `relrowsecurity`; **0** with `relforcerowsecurity` |
| `tybuel_admin` role | **Does not exist** (only `postgres`, `tybuel_app`) |
| Scheduled tasks | Old set only: `trending:refresh`, `ProcessSubscriptionRenewals`, `ProcessScheduledPayouts`, `ReconcileProcessingPayouts`, booking auto-approval, `bookings:process-time-states`, `payments:expire-pending`. **Missing:** `subscriptions:prune-abandoned-checkouts`, `subscriptions:expire-trials`, `subscriptions:send-trial-notifications`, `notifications:process` |
| Nginx | No Reverb WebSocket proxy `location` block |
| Capacity | Disk `/` **85% used (1.1 GiB free)**; RAM 909 MiB total, ~393 MiB available |
| Runtime DB roles in use | Active connections from both `postgres` **and** `tybuel_app` |

---

## 4. Part C — Git ancestry (established)

Remote: `https://github.com/emkay0070/Tybuel.git` (renamed from `emkay0070/yo.salon`)

```
server HEAD ........ 801ad15  (2026-09-08)  "Fix: use salon->specialists() relation ..."   ← pre-rebrand
        │
        │  56 commits
        ▼
origin/main ........ 94ce3b9  (2026-12-02)  feat(database): establish dedicated TYBUEL admin role and complete M4
        │
        │  +3 unpushed
        ▼
main (local) ....... 81f2561  (2026-12-03)  feat(subscriptions): retire unpaid checkouts via pending_payment ...
        │
        │  + working tree (uncommitted)
        ▼
                    16 modified files + 3 new test files  (M7 ph3–5 + Flutterwave v4 fix)
```

Verified facts:
- `801ad15` **is an ancestor** of `94ce3b9`, of the rebrand commit `1f05b57`, and of local `main`.
- `git rev-list --count 801ad15..HEAD` = **56**.
- The server's local clone **does not contain** `94ce3b9` or `81f2561` (`fatal: Not a valid object name`).
- Server remote-tracking ref `origin/main` is stale at `801ad15`; `git status -sb` reports `## main...origin/main` with **no ahead/behind** because its ref matches its HEAD.

**Conclusion:** the deployment is on the same lineage but **frozen at an old commit**; the gap is
**56 committed commits + 16 uncommitted files (+ 3 new test files)**, i.e. the entire M4–M7 body of work.

---

## 5. Part D — Why the deployed checkout diverged (664 server-side changes)

**Server working-tree status (read-only):**

| Metric | Value |
| --- | --- |
| Total entries | **664** |
| Modified | **286** |
| Staged | 0 |
| Deleted | 0 |
| Untracked | **378** |
| Diff scale | **286 files changed, 15,515 insertions(+), 5,508 deletions(-)** |
| Diff scale ignoring whitespace | 286 files, 14,805 insertions(+), 4,798 deletions(-) (so the changes are **real content**, not line-ending noise) |
| `core.filemode` | `true`; `core.autocrlf` unset |
| Changed files by area | `backend/app` 322 · `backend/database` 215 · `backend/tests` 106 · `backend/config` 5 · `backend/routes` 2 · `backend/bootstrap` 2 · `backend/deploy.sh` 1 |

**Evidence of the divergence cause:**
- `.git/FETCH_HEAD` (mtime **2026-09-07 23:44 UTC**) contains:
  `801ad15 … branch 'main' of https://github.com/emkay0070/yo.salon`
  → the server's **last fetch/pull was 2026-09-07/08**, from the **old `yo.salon` remote**.
- `.git/HEAD` and `.git/packed-refs` mtimes are **2026-07-28**.
- `git reflog` shows only historical `pull … Fast-forward` entries ending at `801ad15` — **no local commits**.
- `git log --all --oneline` shows `801ad15` as the newest commit the server knows.

**Interpretation:** the deployed checkout was **last synced in early September 2026** and has been
frozen since. The 286 modified / 378 untracked files are **in-place edits made on the server that
were never committed or pushed** (appears to be a large un-merged refactor across
`Domain/Availability`, `Domain/Finance`, `database/migrations`, and `tests`, plus operational artifacts).

**⚠️ Secret-hygiene concern (server):** untracked files include multiple environment backups —
`backend/.env.save`, `.env.save.1`, `.env.save.2`, `.env.bak_1795323764`, `.env.backup_pre_cutover`.
These are untracked and therefore **not yet in Git history**, but they exist on disk and must be
treated as sensitive. The server remote URL has since been pointed at `Tybuel`, but no fetch has
reconciled the divergence.

**Implication:** a reset/clean/pull of the server tree would **destroy** this uncommitted work, and a
blind deploy would collide with it. The state must be **preserved and reviewed** first.

---

## 6. Part E — Local working-tree inspection (16 modified + 3 untracked code files)

Every local change maps to the **M7 subscription/payment + Flutterwave v4 security** workstream —
**no unrelated code changes were found**, so the commit boundary is clean.

| File | Δ | Category |
| --- | --- | --- |
| `backend/app/Services/Payments/PlatformPaymentService.php` | +157 | M7 (Phases 3–5) |
| `backend/app/Http/Controllers/Api/V1/MembershipController.php` | +47 | M7 (pending checkout) |
| `backend/app/Services/Payments/FlutterwaveProvider.php` | +28 | Flutterwave v4 fix |
| `backend/app/Http/Controllers/Api/V1/WebhookController.php` | +17 | Flutterwave v4 fix |
| `backend/app/Services/SubscriptionService.php` | +17 | M7 (pending lookup) |
| `backend/app/Models/Subscription.php` | +14 | M7 (lifecycle) |
| `backend/config/cors.php` | +14 | Security hardening |
| `backend/app/Services/InvoiceService.php` | +4 | M7 (activation gate) |
| `backend/routes/api.php` | +1 | M7 (route) |
| `backend/tests/Feature/PlatformSubscriptionCheckoutTest.php` | +104 | M7 tests |
| `backend/tests/Feature/FlutterwaveProviderTest.php` | +70 | Flutterwave tests |
| `backend/tests/Feature/CustomerPaymentControllerTest.php` | +62 | Webhook tests |
| `frontend/src/app/(business)/settings/membership/page.tsx` | +190 | M7 recovery UI |
| `frontend/src/hooks/useMembership.ts` | +92 | M7 hooks |
| `frontend/src/lib/api-client.ts` | +35 | M7 client |
| `frontend/src/lib/subscription.ts` | +28 | M7 types |

**Untracked:** the 3 new test files (M7) + 2 documentation artifacts
(`Debug 403 Forbidden Error-03.md`, `M7 Phase 6 - Final Verification Report.md`).

**Not present locally:** any change unrelated to M7/payment-security. Nothing needs to be
separated out before a commit, provided the work is reviewed as one batch.

---

## 7. Part F — Production blockers (accurate, as observed)

1. **Deployment gap** — server runs `801ad15` (2026-09-08), **56 commits + uncommitted work behind**; the entire M4–M7 subscription/payment work and the Flutterwave v4 fix are absent. *(root blocker)*
2. **Server working-tree divergence** — 286 modified + 378 untracked files, un-owned; blind reset/deploy is unsafe.
3. **Payment gateway unconfigured** — no `FLUTTERWAVE_*` and no `FRONTEND_URL` in server `.env`; webhook `POST` returns 500 instead of the intended 401.
4. **No TLS** — no `443` listener and no certificates; the API endpoint is HTTP-only over a raw IP.
5. **No verified database backups** — no schedule, no dump artifacts, no restore procedure.
6. **RLS not enforced** — 0 RLS-enabled tables despite the role model.
7. **Missing `tybuel_admin` role**; scheduler lacks the subscription/notification tasks.
8. **Environment hygiene** — untracked `.env` backup copies on the server; `DB_CONNECTION` default role must be confirmed as `tybuel_app` (NOBYPASSRLS).
9. **Capacity** — disk at 85%, ~390 MiB RAM available.

---

## 8. Part G — Recommended next actions (dependency order, non-destructive)

> Nothing below is executed by this report. No commit / push / deploy / migrate / reset /
> production-config change should happen until steps 1–5 are complete and reviewed.

1. **Preserve and record (done in this report).** Freeze the current server tree; take a
   read-only snapshot of the 664 changed files and the `.env*` backups for review. Do **not**
   reset, clean, pull or overwrite.
2. **Establish exact Git ancestry and a reconciliation decision.** Confirm whether the server's
   286 modified files contain work that must be captured (e.g. cherry-pick / branch / patch)
   or discarded. Decide the canonical target commit before any push.
3. **Capture the server tree safely.** Before anything touches the working tree, archive it
   (e.g. a read-only `tar` of `/var/www/tybuel` excluding secrets, or a `git stash`-equivalent
   capture) so the uncommitted work is recoverable.
4. **Establish a verified database backup/restore procedure.** Take a `pg_dump` of `tybuel`,
   verify it restores into a scratch database, and record the exact commands + evidence — **before**
   any migration or RLS change.
5. **Confirm the RLS prerequisite gap.** Reconcile why 0 tables have RLS enabled and why
   `tybuel_admin` is missing (the M4 migration set may not have run on this database).
6. **Commit the local work.** Commit the 16 modified + 3 new test files locally (no push yet)
   as a single reviewed M7 / payment-security batch.
7. **Prepare a controlled deployment plan** (checkout reconciliation → deploy the current
   `main` → run pending migrations → verify health), including rollback.
8. **Prepare a production-hardening plan** (TLS for the API hostname, `FLUTTERWAVE_*`,
   `FRONTEND_URL`, real DB/mail credentials, `tybuel_admin` role, Reverb WSS proxy, backups,
   capacity).

---

## 9. Part H — Unresolved checks / open questions

- **Server uncommitted work ownership:** unknown author/date; whether it is deployable or
  abandoned is unverified.
- **`tybuel_admin` absence vs the `.env` `TYBUEL_ADMIN_DB_*` vars:** the role is referenced in
  config but not present in Postgres — unverified how the app handles this at runtime.
- **Default runtime DB role:** active connections show both `postgres` and `tybuel_app`;
  whether the app's primary connection uses the NOBYPASSRLS role has not been confirmed.
- **RLS mismatch:** 0 RLS-enabled tables is inconsistent with the M4 role/RLS design; cause not yet established.
- **Certbot:** timer active but 0 certificates — whether a certificate was ever issued/renewed is unverified.
- **Backups:** no mechanism found; whether one exists elsewhere (e.g. AWS RDS/snapshot or off-host) is unverified.
- **Elastic IP:** the public IP matches IMDS output but whether it is an *Elastic* IP (vs. a dynamic
  public IP) was not confirmed.
- **Vercel `/backend` rewrite dependency:** not verified against the live frontend.

---

## 10. Appendix — raw evidence (redacted)

### A. Server Git
```
$ git remote -v
origin  https://github.com/emkay0070/Tybuel.git

$ git rev-parse HEAD
801ad15fce5088cbd5d8273f4fa21dcaf8414149

$ git status -sb | head -1
## main...origin/main

$ git status --porcelain | wc -l
664        # modified 286, untracked 378, staged 0, deleted 0

$ git diff --shortstat
286 files changed, 15515 insertions(+), 5508 deletions(-)

$ cat .git/FETCH_HEAD
801ad15…   branch 'main' of https://github.com/emkay0070/yo.salon

$ git show -s --format="%H %ci %s" 801ad15
801ad15… 2026-09-08 02:42:49 +0300 Fix: use salon->specialists() relation instead of non-existent specialists.salon_id column

$ git cat-file -t 81f2561   → fatal: Not a valid object name 81f2561
$ git cat-file -t 94ce3b9   → fatal: Not a valid object name 94ce3b9
```

### B. Server runtime
```
PHP 8.3.6 (cli) (NTS)
nginx version: nginx/1.24.0 (Ubuntu)      # sites-enabled: tybuel ; listen 80 ; server_name _
php8.3-fpm.service / nginx / postgresql@16-main / redis-server / supervisor  → active running

# supervisorctl status
laravel-reverb                     RUNNING
laravel-scheduler                  RUNNING
laravel-worker:laravel-worker_00   RUNNING
laravel-worker:laravel-worker_01   RUNNING

# ss -tlnp (abridged)
127.0.0.1:6379 redis   127.0.0.1:5432 postgres   0.0.0.0:80 nginx   0.0.0.0:22 sshd   127.0.0.1:8080 php (Reverb)
# (no :443)

# psql: roles
postgres | super=t bypassrls=t login=t
tybuel_app | super=f bypassrls=f login=t
# tybuel_admin  → absent
# rls_enabled tables = 0 ; force_rls tables = 0
# listen_addresses = localhost ; port = 5432 ; pg_hba = localhost only

# backups
/var/backups contains only OS files (alternatives/apt) ; no pg_dump ; no root/postgres crontab
# disk: /dev/root 6.8G 5.7G 1.1G 85% ; mem: 909Mi total, 393Mi available

# certbot
certbot certificates → 0 certificates
```

### C. Local Git
```
$ git log origin/main..main --oneline
81f2561 feat(subscriptions): retire unpaid checkouts via pending_payment lifecycle and abandon sweep
3946d77 feat(subscriptions): add M6 trial notifications and M7 paid checkout
8e19cfa feat(m5): integrate organization-owned trial and subscription experience

$ git merge-base --is-ancestor 801ad15 HEAD   → ancestor (56 commits behind)
$ git rev-parse origin/main                    → 94ce3b9
$ git rev-list --count 801ad15..HEAD           → 56

$ git diff --name-status   # 16 modified (see Part E)
$ git ls-files --others --exclude-standard
Debug 403 Forbidden Error-03.md
M7 Phase 6 - Final Verification Report.md
backend/Debug 403 Forbidden Error-03.md
backend/tests/Feature/CheckoutCanonicalActivationTest.php
backend/tests/Feature/CheckoutEntryPointConsistencyTest.php
backend/tests/Feature/PendingCheckoutRecoveryTest.php
```

---

## 11. Status

**Verification only — no code, commits, pushes, deploys, migrations, resets, or production
configuration were changed.** The original debugging history (`Debug 403 Forbidden Error-03.md`)
is preserved intact; this report is a new, separate artifact.

Next gate: review this report, then approve steps 1–5 of Part G (preserve → reconcile ancestry →
capture server tree → verify backup/restore → confirm RLS gap) **before** any deployment activity.
