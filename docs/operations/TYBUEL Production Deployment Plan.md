# TYBUEL — Consolidated Production Deployment Plan

**Release:** `20f5280` (`feat(subscriptions): complete M7 checkout recovery and harden Flutterwave v4 webhook security`)
**Source of truth:** GitHub `main` — `github.com/emkay0070/Tybuel.git`
**Target:** Existing AWS EC2 `16.171.141.237` (eu-north-1, instance `i-095e52750b16844c7`)
**Objective:** Deploy the working TYBUEL application to EC2 and make it ready for the first trusted salon/barbershop pilot.
**Status:** PREPARATION ONLY — not executed. This document is the single plan; it replaces further audits/planning cycles.

> This plan does **not** merge, reconcile or preserve the obsolete EC2 checkout (664 changes). The old checkout is retained **only** as a rollback artifact and is never used as source.
> No secret values appear in this document — variables are identified by name only.

> **Revision note (corrections applied):** five technical corrections + one permissions fix are folded in below — (1) complete `tybuel_admin` provisioning incl. `BYPASSRLS`, password, schema/DDL ownership, and the superuser-only remainder (§4.3); (2) the actual RLS migrations and their verified table/policy coverage, with the tenant table that has **no** RLS flagged (§4.6); (3) schema-aware rollback, since a nginx repoint alone is invalid after migrations (§5.3, §7.3, §7.5); (4) Reverb bound privately to `127.0.0.1:8080` behind nginx (§6.3); (5) off-server backup/restore with an explicit disk guardrail, no scratch DB on EC2 (§4.4). Permissions: the blanket recursive `chmod 644` is removed so Git-recorded executable bits survive (§2.4). No phases or scope were added.

---

## 0. Baseline facts (already established — do not re-audit)

| Item | Value |
| --- | --- |
| Server | Ubuntu 24.04.4 LTS · PHP 8.3.6-FPM · nginx 1.24.0 · PostgreSQL 16 (`postgresql@16-main`) · Redis · Supervisor |
| Deployed commit | `801ad15` (2026-09-08, pre-rebrand) — 56 commits + uncommitted work behind; **obsolete** |
| App path (old) | `/var/www/tybuel` → `backend/` (Laravel root `backend/public`) |
| Nginx site | `/etc/nginx/sites-available/tybuel` → enabled; `listen 80; server_name _;` single HTTP block |
| PHP-FPM | socket `/run/php/php8.3-fpm.sock`, pool `www.conf` |
| PHP modules present | bcmath, ctype, curl, dom, exif, fileinfo, gd, intl, mbstring, openssl, pcntl, pdo_pgsql, pgsql, posix, redis, sodium, tokenizer, xml, xsl, zip, OPcache — **no missing extension identified** |
| Toolchain present | Composer 2.10.2 · Node v22.23.1 · npm 10.9.8 · git 2.43.0 |
| Disk / RAM | `/` 6.8 GB, **1.1 GiB free (85%)** · RAM 909 MiB total, **~400 MiB available** |
| Database | name `tybuel`, PostgreSQL 16, private (127.0.0.1 only) |
| Roles | `postgres` (superuser) · `tybuel_app` (LOGIN, NOBYPASSRLS) · **`tybuel_admin` MISSING** |
| RLS | **0 tables with RLS enabled** |
| Supervisor | `/etc/supervisor/conf.d/laravel.conf` → reverb, scheduler, worker_00, worker_01 (RUNNING, old paths) |
| TLS | **none** (no `443`, no `/etc/letsencrypt`) |
| Backups | **none** (no cron/timer/pg_dump) |
| Release connection model | `pgsql_tybuel` (runtime, `tybuel_app`) · `pgsql_tybuel_admin` (migrations/DDL, `tybuel_admin`) |

**Frontend placement (clarification):** the frontend stays on **Vercel** (`https://tybuel.vercel.app`). EC2 serves the **backend API + Reverb only**. Therefore **no frontend build is performed on EC2** — this conserves the scarce 1.1 GiB of disk.

**Env vars the release expects (names only):**
- App: `APP_ENV`, `APP_DEBUG`, `APP_URL`, `FRONTEND_URL`, `APP_KEY`
- DB runtime: `DB_CONNECTION=pgsql_tybuel`, `TYBUEL_DB_HOST|PORT|DATABASE|USERNAME=tybuel_app|PASSWORD`
- DB admin: `TYBUEL_ADMIN_DB_HOST|PORT|DATABASE|USERNAME=tybuel_admin|PASSWORD`
- Flutterwave: `FLUTTERWAVE_CLIENT_ID`, `FLUTTERWAVE_CLIENT_SECRET`, `FLUTTERWAVE_PUBLIC_KEY`, `FLUTTERWAVE_SECRET_KEY`, `FLUTTERWAVE_ENCRYPTION_KEY`, `FLUTTERWAVE_WEBHOOK_SECRET`, `FLUTTERWAVE_REDIRECT_URL` (+ optional `FLUTTERWAVE_BASE_URL`, `FLUTTERWAVE_SCENARIO_KEY`)
- Mail: `MAIL_MAILER|HOST|PORT|USERNAME|PASSWORD|FROM_ADDRESS|FROM_NAME`, `MAIL_ENCRYPTION`
- Queue/Redis: `QUEUE_CONNECTION`, `REDIS_HOST|PORT|PASSWORD|CLIENT`
- Reverb: `REVERB_APP_ID|APP_KEY|APP_SECRET`, `REVERB_HOST`, `REVERB_HOSTNAME`, `REVERB_PORT=8080`, `REVERB_SCHEME=https`
- Session/CORS: `SESSION_DOMAIN`, `SANCTUM_STATEFUL_DOMAINS`, `FRONTEND_URL`

**Scheduled tasks the release registers** (must run on the new release): `trending:refresh`, `ProcessSubscriptionRenewals`, `subscriptions:expire-trials`, `subscriptions:prune-abandoned-checkouts`, `subscriptions:send-trial-notifications`, `notifications:process`, `ProcessScheduledPayouts`, `ReconcileProcessingPayouts`, booking auto-approval, `bookings:process-time-states`, `payments:expire-pending`.

---

## 1. Information genuinely missing (must be supplied before/during execution)

| # | Missing input | Needed for | Who provides |
| --- | --- | --- | --- |
| M1 | Whether `16.171.141.237` is an **Elastic IP** (vs. auto-assigned) | Stable DNS/HTTPS | Verify via AWS console/CLI (§4.1) |
| M2 | Decision: **DDNS hostname** (e.g. `tybuel-api.duckdns.org`) vs an owned domain/subdomain | Let's Encrypt cert + `APP_URL` | User |
| M3 | Flutterwave **v4 credential values** | Payments | User |
| M4 | **SMTP** credentials + sender identity | Notifications/email | User |
| M5 | Confirmation that outbound **SMTP port** is allowed | Email delivery | Verify on host (§5) |
| M6 | Exact **pending migrations** on the live DB | Safe migration scope | `migrate:status` on host (§3.5) |
| M7 | `APP_KEY` handling (reuse existing vs regenerate) | Sessions/encryption | Decision (§2.3) |
| M8 | Whether anything depends on the old `/var/www/tybuel` path (cron, scripts) | Safe cutover | Verify (§6) |
| M9 | Which identity executes the **superuser-only** RLS DDL (definer roles with `BYPASSRLS`; `ALTER FUNCTION … OWNER TO`) | Migrations §4.3/§7.2 | Decision (§4.3 resolution a/b) |

---

## 2. SECTION 1 — Prepare the deployment

### 2.1 Confirm target host, paths and free space
- **Target:** EC2 `16.171.141.237`, deploy dir `/var/www/tybuel-release`.
- **Commands:**
  ```bash
  ssh -i <key> ubuntu@16.171.141.237
  df -h / ; free -m ; ls -la /var/www ; php -v ; composer --version ; git --version
  ```
- **Dependencies:** SSH access (present).
- **Impact:** none (read-only).
- **Approval:** not required (read-only).
- **Verify:** ≥ 700 MiB free; PHP/Composer/git present.
- **Rollback:** n/a.

### 2.2 Select clean deployment directory and check out exactly `20f5280`
- **Target:** `/var/www/tybuel-release` (fully separate from `/var/www/tybuel`).
- **Commands:**
  ```bash
  sudo mkdir -p /var/www/tybuel-release
  sudo chown ubuntu:www-data /var/www/tybuel-release
  git clone --depth 1 --branch main https://github.com/emkay0070/Tybuel.git /var/www/tybuel-release
  cd /var/www/tybuel-release && git fetch --depth 1 origin 20f5280 && git checkout 20f5280
  git rev-parse HEAD   # MUST equal 20f52801166a0a09df2110e7e46b365f977a8147
  ```
- **Dependencies:** 2.1; network egress to GitHub.
- **Impact:** creates an isolated new tree; old tree untouched.
- **Approval:** required (creates files on EC2).
- **Verify:** `git rev-parse HEAD` == `20f5280…`.
- **Rollback:** `rm -rf /var/www/tybuel-release` (only the new dir).

### 2.3 Backend dependencies + `.env` bootstrap
- **Target:** `/var/www/tybuel-release/backend`.
- **Commands:**
  ```bash
  cd /var/www/tybuel-release/backend
  composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
  cp .env.example .env      # then populate per §2.4 (never echo secrets)
  php artisan key:generate  # only if APP_KEY is not reused from the old env
  ```
- **Dependencies:** 2.2; Composer cache reusable.
- **Impact:** writes `vendor/` (~60–120 MiB) — the main disk consumer.
- **Approval:** required.
- **Verify:** `php artisan --version` runs; `vendor/autoload.php` exists.
- **Rollback:** delete `/var/www/tybuel-release`.

### 2.4 Ownership and permissions (preserve Git executable bits)
- **Target:** new tree.
- **Commands:**
  ```bash
  sudo chown -R ubuntu:www-data /var/www/tybuel-release
  # Directories only — do NOT blanket-chmod files.
  sudo find /var/www/tybuel-release -type d -exec chmod 755 {} \;
  # Restore executable bits exactly as Git recorded them (artisan, deploy scripts, vendor/bin helpers):
  cd /var/www/tybuel-release && git ls-files -s | awk '$1=="100755"{print $4}' | xargs -r chmod 755
  sudo chmod -R 775 /var/www/tybuel-release/backend/storage
  sudo chmod -R 775 /var/www/tybuel-release/backend/bootstrap/cache
  ```
- **Why not `find -type f -exec chmod 644 {} \;`:** a recursive 644 strips the executable bit from every file Git checked out as mode `100755` (Composer `vendor/bin/*` helpers, `artisan`, any `deploy.sh`), silently breaking script execution. Checkout already sets correct file modes; only directories need normalising, and any file Git marks executable must stay executable.
- **Dependencies:** 2.3.
- **Impact:** permissions only.
- **Approval:** required.
- **Verify:** files Git recorded as `100755` are still executable on disk (`git -C /var/www/tybuel-release ls-files -s | awk '$1=="100755"{print $4}' | xargs -r test -x && echo OK`); `www-data` can write `storage/logs`; `php artisan --version` succeeds.
- **Rollback:** n/a (cosmetic).

### 2.5 Extension / package pre-flight (no installs unless proven needed)
- **Target:** host.
- **Commands:** `php -m | tr '\n' ' '` (already captured — all required present). Confirm `pdo_pgsql`, `redis`, `intl`, `gd`, `zip`, `bcmath` only.
- **Dependencies:** 2.1.
- **Impact:** none (read-only).
- **Approval:** not required.
- **Verify:** every required extension present → **no `apt install` needed** (protects disk).
- **Rollback:** n/a.

### 2.6 Disk-safety guardrail
- **Commands (read-only first):**
  ```bash
  du -sh /var/www/tybuel/backend/node_modules /var/www/tybuel/backend/vendor 2>/dev/null
  du -sh /var/www/tybuel 2>/dev/null
  ```
- **Dependencies:** 2.1.
- **Impact:** informs whether the old tree must be trimmed.
- **Approval:** required **before any deletion** (no silent deletion).
- **Verify:** projected total stays below capacity; if not, stop and revise.
- **Rollback:** n/a.

---

## 3. SECTION 2 — Configure the production application

### 3.1 Author production `.env` (values never printed)
- **Target:** `/var/www/tybuel-release/backend/.env`.
- **Config (template — placeholders only):**
  ```dotenv
  APP_NAME=Tybuel
  APP_ENV=production
  APP_DEBUG=false
  APP_URL=http://<API_HOST>             # Public backend origin (EC2 API)
  APP_KEY=<reused-or-generated>
  FRONTEND_URL=https://tybuel.vercel.app

  DB_CONNECTION=pgsql_tybuel
  TYBUEL_DB_HOST=127.0.0.1
  TYBUEL_DB_PORT=5432
  TYBUEL_DB_DATABASE=tybuel
  TYBUEL_DB_USERNAME=tybuel_app
  TYBUEL_DB_PASSWORD=<SECRET>

  TYBUEL_ADMIN_DB_HOST=127.0.0.1
  TYBUEL_ADMIN_DB_PORT=5432
  TYBUEL_ADMIN_DB_DATABASE=tybuel
  TYBUEL_ADMIN_DB_USERNAME=tybuel_admin
  TYBUEL_ADMIN_DB_PASSWORD=<SECRET>

  FLUTTERWAVE_CLIENT_ID=<SECRET>
  FLUTTERWAVE_CLIENT_SECRET=<SECRET>
  FLUTTERWAVE_PUBLIC_KEY=<SECRET>
  FLUTTERWAVE_SECRET_KEY=<SECRET>
  FLUTTERWAVE_ENCRYPTION_KEY=<SECRET>
  FLUTTERWAVE_WEBHOOK_SECRET=<SECRET>
  FLUTTERWAVE_REDIRECT_URL=https://tybuel.vercel.app/settings/membership

  MAIL_MAILER=smtp
  MAIL_HOST=<SECRET>
  MAIL_PORT=587
  MAIL_USERNAME=<SECRET>
  MAIL_PASSWORD=<SECRET>
  MAIL_FROM_ADDRESS=<sender>
  MAIL_FROM_NAME=Tybuel

  QUEUE_CONNECTION=redis
  REDIS_HOST=127.0.0.1
  REDIS_PORT=6379

  REVERB_APP_ID=<id>
  REVERB_APP_KEY=<key>
  REVERB_APP_SECRET=<SECRET>
  REVERB_HOST=<API_HOST>
  REVERB_PORT=8080
  REVERB_SCHEME=https

  SESSION_DOMAIN=<API_HOST>
  SANCTUM_STATEFUL_DOMAINS=tybuel.vercel.app
  ```

For the current public deployment, set the URL values to the actual origins:

```dotenv
APP_URL=http://16.171.141.237
FRONTEND_URL=https://tybuel.vercel.app
```

In Vercel, keep `NEXT_PUBLIC_API_URL=/backend/api` so browser requests use the
same-origin proxy, and set the server-side `BACKEND_PROXY_URL` to the backend
origin (`http://16.171.141.237`). Public storage URLs use the same frontend
proxy at `/backend/storage`, avoiding browser mixed-content requests to the
HTTP-only backend. After changing backend environment values,
refresh Laravel's cached configuration:

```sh
cd /var/www/tybuel/backend
php artisan config:clear
php artisan config:cache
```

Payment redirects remain controlled independently by `FLUTTERWAVE_REDIRECT_URL`
and gateway callback configuration; do not replace those with `FRONTEND_URL`
as part of this URL correction.
- **Dependencies:** M2, M3, M4, M7; §4 provides `<API_HOST>`.
- **Impact:** defines runtime behaviour; wrong values break auth/payments.
- **Approval:** required (production config).
- **Verify:** `php artisan config:show database.default` → `pgsql_tybuel`; `php artisan about` shows `production`.
- **Rollback:** restore previous `.env` from backup.

### 3.2 Confirm secret presence without printing values
- **Commands:**
  ```bash
  cd /var/www/tybuel-release/backend
  for v in APP_KEY TYBUEL_DB_PASSWORD TYBUEL_ADMIN_DB_PASSWORD FLUTTERWAVE_CLIENT_ID FLUTTERWAVE_CLIENT_SECRET FLUTTERWAVE_WEBHOOK_SECRET MAIL_HOST MAIL_PASSWORD REVERB_APP_SECRET; do
    grep -q "^$v=.\+" .env && echo "$v: SET" || echo "$v: MISSING";
  done
  ```
- **Dependencies:** 3.1.
- **Impact:** none.
- **Approval:** not required.
- **Verify:** all list `SET` (or explicitly report `MISSING` by name).
- **Rollback:** n/a.

### 3.3 Session / CORS / Sanctum
- **Config:** `FRONTEND_URL=https://tybuel.vercel.app` (feeds `config/cors.php`); `SANCTUM_STATEFUL_DOMAINS=tybuel.vercel.app`; `SESSION_DOMAIN=<API_HOST>`; `SESSION_SECURE_COOKIE=true`.
- **Dependencies:** 3.1.
- **Impact:** cross-origin auth from Vercel.
- **Approval:** required.
- **Verify:** pre-flight `OPTIONS` returns the CORS headers for the Vercel origin (§7.1).
- **Rollback:** revert `.env`.

### 3.4 Laravel cache preparation
- **Commands:**
  ```bash
  cd /var/www/tybuel-release/backend
  php artisan config:clear && php artisan config:cache
  php artisan route:cache && php artisan view:cache
  ```
- **Dependencies:** 3.1 (after `.env` final).
- **Impact:** frozen config — **re-run after every `.env` change**.
- **Approval:** not required (app-local).
- **Verify:** `php artisan about` renders; no cache errors.
- **Rollback:** `php artisan optimize:clear`.

---

## 4. SECTION 3 — Establish the production database correctly

### 4.1 (also §4.1) Determine Elastic IP
- **Commands:** AWS console → EC2 → Elastic IPs; or `aws ec2 describe-addresses --filters Name=public-ip,Values=16.171.141.237`.
- **Dependencies:** AWS credentials or console access.
- **Impact:** determines whether DNS/HTTPS is stable across restarts.
- **Approval:** not required (read-only).
- **Verify:** EIP attached (preferred); if not, **associate an EIP first**.
- **Rollback:** n/a.

### 4.2 Verify database name/version
- **Commands:** `sudo -u postgres psql -c "SELECT version();"` ; `psql -l | grep tybuel`.
- **Dependencies:** 4.1.
- **Impact:** none.
- **Approval:** not required.
- **Verify:** DB `tybuel` exists on PostgreSQL 16.
- **Rollback:** n/a.

### 4.3 Provision roles: `tybuel_app` (runtime) + `tybuel_admin` (DDL), completely
- **Action:** provision **both** roles explicitly. `tybuel_app` stays `NOBYPASSRLS`. `tybuel_admin` is created with **`BYPASSRLS`**, an explicit **password** (set interactively — never echoed, never in this document), and the **schema/table ownership + DDL privileges** its migrations require. The previous SQL created `tybuel_admin` without any of these.
- **Commands** (run as `postgres`; password supplied out-of-band via `\password`):
  ```bash
  sudo -u postgres psql -v ON_ERROR_STOP=1 -d tybuel <<'SQL'
  -- Runtime role: no RLS bypass, no DDL.
  ALTER ROLE tybuel_app WITH LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE NOREPLICATION;

  -- Dedicated privileged DDL/migration role. BYPASSRLS lets it manage policies
  -- and read cross-tenant rows during maintenance. CREATEROLE is needed for the
  -- definer-role step below.
  DO $$
  BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'tybuel_admin') THEN
      CREATE ROLE tybuel_admin WITH LOGIN NOSUPERUSER BYPASSRLS
             NOCREATEDB CREATEROLE NOREPLICATION;
    END IF;
  END $$;
  ALTER ROLE tybuel_admin WITH NOSUPERUSER BYPASSRLS NOCREATEDB CREATEROLE NOREPLICATION;

  -- Set the password interactively (never echoed / never logged):
  --   \password tybuel_admin
  -- Then record the SAME value as TYBUEL_ADMIN_DB_PASSWORD in the release .env.

  GRANT CONNECT ON DATABASE tybuel TO tybuel_app, tybuel_admin;
  GRANT USAGE, CREATE ON SCHEMA public TO tybuel_admin;

  -- ENABLE/FORCE ROW LEVEL SECURITY and CREATE POLICY require TABLE OWNERSHIP
  -- (or superuser). Transfer the application objects from postgres to tybuel_admin.
  DO $$
  DECLARE r record;
  BEGIN
    FOR r IN SELECT tablename FROM pg_tables WHERE schemaname='public' LOOP
      EXECUTE format('ALTER TABLE public.%I OWNER TO tybuel_admin', r.tablename);
    END LOOP;
    FOR r IN SELECT sequencename FROM pg_sequences WHERE schemaname='public' LOOP
      EXECUTE format('ALTER SEQUENCE public.%I OWNER TO tybuel_admin', r.sequencename);
    END LOOP;
  END $$;

  -- New objects created by tybuel_admin must stay reachable by the runtime role.
  ALTER DEFAULT PRIVILEGES FOR ROLE tybuel_admin IN SCHEMA public
      GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO tybuel_app;
  ALTER DEFAULT PRIVILEGES FOR ROLE tybuel_admin IN SCHEMA public
      GRANT USAGE, SELECT ON SEQUENCES TO tybuel_app;
  SQL
  ```
- **Superuser-only remainder (must be reconciled before migrating — M9).** Two statements in the RLS migrations cannot run as a `NOSUPERUSER` role:
  1. `2026_12_01_000001` creates the NOLOGIN roles `tybuel_register_definer` / `tybuel_dependency_definer` **with `BYPASSRLS`** — PostgreSQL permits only a superuser to create a role with `BYPASSRLS`.
  2. The same migration runs `ALTER FUNCTION … OWNER TO tybuel_dependency_definer` — the executor must be a direct/indirect member of the new owning role.

  **Resolution — choose one at §7.2:**
  - **(a) Recommended — pre-provision as `postgres`, then migrate as `tybuel_admin`:** as `postgres`, create the two definer roles with `BYPASSRLS` and `GRANT` `tybuel_admin` membership in them. The migration's `IF NOT EXISTS` guard makes its own `CREATE ROLE` a no-op, and the membership satisfies the `ALTER FUNCTION … OWNER TO` requirement. Then run `php artisan migrate --database=pgsql_tybuel_admin` as `tybuel_admin`.
  - **(b) Run the privileged migrations as `postgres`:** set `TYBUEL_ADMIN_DB_USERNAME=postgres` for the migration run only, then re-run the ownership-transfer block above so `tybuel_admin` remains the steady-state DDL identity.
  - Do **not** make `tybuel_admin` a superuser; do **not** make it the default application connection.
- **Dependencies:** 4.2.
- **Impact:** **production role/ownership/grant change** — changes who can do what and who owns the tables.
- **Approval:** **required (explicit)**.
- **Verify:**
  ```bash
  sudo -u postgres psql -d tybuel -c "SELECT rolname, rolbypassrls, rolsuper, rolcreaterole, rolcanlogin FROM pg_roles WHERE rolname IN ('tybuel_app','tybuel_admin') ORDER BY rolname;"
  # expect: tybuel_app  bypass_rls=f super=f ; tybuel_admin bypass_rls=t super=f
  sudo -u postgres psql -d tybuel -c "SELECT tableowner, count(*) FROM pg_tables WHERE schemaname='public' GROUP BY tableowner;"
  ```
- **Rollback:** `ALTER ROLE tybuel_admin NOLOGIN` (never drop the DB); if resolution (a) was used, the definer roles/ownership are reverted by restoring §4.4 or by `ALTER … OWNER TO postgres`.

### 4.4 Backup + OFF-SERVER verified restore (BEFORE any schema change)
- **Capacity check first** (EC2 `/` has only **~1.1 GiB free** — must be verified before cloning/installing in §2 and before any dump is staged):
  ```bash
  df -h / ; free -m
  sudo -u postgres psql -d tybuel -tAc "SELECT pg_size_pretty(pg_database_size('tybuel'));"
  ```
  A `pg_dump -Fc` typically lands at 20–40% of the live DB size; do **not** write it on `/` unless the free space comfortably exceeds the dump **plus** any scratch copy. If it does not, stream the dump straight off-server.
- **Backup — streamed off-server** (nothing large written to EC2 disk):
  ```bash
  # run on the OPERATOR workstation, capturing the dump locally:
  ssh -i <key> ubuntu@16.171.141.237 'sudo -u postgres pg_dump -Fc --no-owner tybuel' \
      > "tybuel_$(date +%F_%H%M).dump"
  sha256sum "tybuel_$(date +%F_%H%M).dump"   # record the checksum
  # (alternative off-site target: pg_dump -Fc tybuel | aws s3 cp - s3://<bucket>/tybuel_<ts>.dump)
  ```
- **Verified restore — performed OFF EC2** (operator workstation / any host with PostgreSQL 16), so **no scratch database is created on the production instance**:
  ```bash
  createdb tybuel_restore_check
  pg_restore -d tybuel_restore_check tybuel_<ts>.dump
  psql -d tybuel_restore_check -c "\dt" | head
  dropdb tybuel_restore_check
  ```
- **Dependencies:** 4.2.
- **Impact:** read-only on production DB; creates only a local, off-server artifact — **no** new database or large file on EC2.
- **Approval:** **required**.
- **Verify:** dump file exists **off-server**; the off-server restore lists the application tables (proves restorability); SHA-256 recorded.
- **Rollback:** the backup **is** the rollback of record (see §7.5).
- **Note:** a scratch restore DB on EC2 is permitted **only** if `df` shows ≥ (dump size + restored DB size + WAL headroom) free; given the 1.1 GiB budget the default is off-server. This is the mandatory gate before §7.2 migrations.

### 4.5 Review schema against release `20f5280`
- **Commands:**
  ```bash
  cd /var/www/tybuel-release/backend
  php artisan migrate:status --database=pgsql_tybuel_admin
  ```
- **Dependencies:** 3.1, 4.3.
- **Impact:** none (read-only).
- **Approval:** not required.
- **Verify:** produces the exact list of pending migrations → satisfies M6.
- **Rollback:** n/a.

### 4.6 RLS migrations — actual coverage (verify; do not assume all tables are covered)
- **Action:** the release ships **four** migrations that touch RLS, all on the `pgsql_tybuel_admin` connection. **No other pending migration enables RLS.** Verified coverage from the release source (not assumed):
  | Migration | Tables it ENABLEs/FORCEs RLS on | Policies created / rewritten |
  | --- | --- | --- |
  | `2026_11_21_200000_enable_organization_rls_policies.php` | `organizations`, `organization_memberships`, `providers`, `subscriptions`, `locations`, `bookings`, `services`, `customer_providers`, `specialists`, `specialist_assignments`, `provider_users` (**11**) | `*_tenant_isolation` on all 11; narrow public `*_public_discovery` (providers, locations, services, specialists, specialist_assignments); guest `*_guest_insert` (bookings, customer_providers) |
  | `2026_12_01_000001_specialist_identity_security_foundation.php` | re-keys `specialists`, `specialist_assignments`; **new** RLS on `staff` | drops `specialist_tenant_isolation` / `specialist_public_discovery` / `specialist_guest_insert`; adds `specialist_assignment_select`, `specialist_tenant_insert`, `specialist_tenant_update_unclaimed`, `specialist_tenant_delete_unclaimed`, `specialist_self_select`, `specialist_self_update`, `specialist_public_discovery`; re-keys `specialist_assignment_*`; adds `staff_tenant_isolation`; also revokes/regrants **column-level UPDATE** on `specialists` and adds definer roles/triggers |
  | `2026_12_02_000001_specialist_identity_registration_and_claiming.php` | `specialist_claim_tokens` (FORCE RLS, **no policy**, full `REVOKE` — definer-only) | none (intentional) |
  | `2026_12_03_000001_create_organization_trials_table.php` | `organization_trials` | `organization_trial_tenant_isolation` |
- **Known coverage gap (do NOT assume full coverage):** `2026_12_03_000004_create_subscription_notification_logs_table.php` creates `subscription_notification_logs` with an `organization_id` FK **but enables no RLS and defines no policy** → that tenant-scoped table is **not** RLS-isolated. Confirm whether an application-layer scope compensates; it is a residual risk (§8.13). (Identity/platform tables `users`, `portal_accounts`, `specialist_accounts`, `reviews`, `plans` also have no RLS by design.)
- **Dependencies:** 4.3, 4.5.
- **Impact:** none (analysis).
- **Approval:** not required (read-only).
- **Verify / tenant-isolation evidence (run after §7.2):**
  ```bash
  sudo -u postgres psql -d tybuel -c "
    SELECT relname, relrowsecurity AS rls, relforcerowsecurity AS force
      FROM pg_class WHERE relkind='r' AND relnamespace='public'::regnamespace ORDER BY relname;"
  sudo -u postgres psql -d tybuel -c "
    SELECT tablename, policyname, cmd FROM pg_policies WHERE schemaname='public' ORDER BY tablename, policyname;"
  ```
  A genuine isolation proof must run as **`tybuel_app`** (`NOBYPASSRLS`), **not** `postgres`: with `SET app.current_organization_id = '<orgA>'`, org B rows must be invisible and all 11 protected tables must show `rls = t` / `force = t`; a query with no context must return zero tenant rows (§8.12).
- **Rollback:** restore the §4.4 dump.
- **Boundary:** **do not drop/truncate the database**; do **not** rely on `migrate:rollback` (see §7.5).

---

## 5. SECTION 4 — Public HTTPS, networking, Reverb

### 5.1 Choose hostname (DDNS if no owned domain) — M2
- **Options:** DuckDNS free subdomain (e.g. `tybuel-api.duckdns.org`) pointing to the EIP; or an owned API subdomain.
- **Approval:** **required** (decision + DNS change).
- **Verify:** `dig +short <API_HOST>` == EIP.

### 5.2 Let's Encrypt certificate (nginx plugin, auto-renew)
- **Commands:**
  ```bash
  sudo apt-get install -y certbot python3-certbot-nginx
  sudo certbot --nginx -d <API_HOST> --agree-tos -m <email> --redirect --non-interactive
  sudo systemctl list-timers | grep certbot   # confirm renewal
  ```
- **Dependencies:** 5.1; port 80 reachable (it is).
- **Impact:** issues cert, adds 443 + HTTP→HTTPS redirect to the site.
- **Approval:** **required**.
- **Verify:** `curl -I https://<API_HOST>` → 200/redirect; `certbot certificates` shows 1 valid cert.
- **Rollback:** `certbot delete --cert-name <API_HOST>`; restore prior nginx site file.

### 5.3 Nginx → new release (Laravel API over HTTPS)
- **Target:** `/etc/nginx/sites-available/tybuel`.
- **Config (post-certbot shape):**
  ```nginx
  server {
    listen 443 ssl http2;
    server_name <API_HOST>;
    root /var/www/tybuel-release/backend/public;
    index index.php;
    # ssl_certificate lines managed by certbot
    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \.php$ { include snippets/fastcgi-php.conf; fastcgi_pass unix:/run/php/php8.3-fpm.sock; }
    location ~ /\.ht { deny all; }
    # Reverb WebSocket proxy
    location /app {
      proxy_pass http://127.0.0.1:8080;
      proxy_http_version 1.1;
      proxy_set_header Upgrade $http_upgrade;
      proxy_set_header Connection "upgrade";
      proxy_set_header Host $host;
      proxy_set_header X-Forwarded-Proto $scheme;
    }
  }
  server { listen 80; server_name <API_HOST>; return 301 https://$host$request_uri; }
  ```
- **Dependencies:** 5.2, §2 (new tree present).
- **Impact:** **cutover of served code** (points to new release).
- **Approval:** **required**.
- **Verify:** `sudo nginx -t` then `curl -sS https://<API_HOST>/api/v1/health` (or `/` → 200).
- **Rollback:** **pre-migration only** — repoint `root` back to `/var/www/tybuel/backend/public`, `nginx -s reload`. Once §7.2 has run this is **not** a valid rollback; use the schema-aware procedure in §7.5.

### 5.4 Keep PostgreSQL private
- **Commands:** confirm `listen_addresses=localhost`; `ss -tlnp` shows `5432` only on 127.0.0.1; no SG rule for 5432.
- **Approval:** not required (read-only).
- **Verify:** external `nc <ip> 5432` fails.
- **Rollback:** n/a.

### 5.5 Flutterwave webhook reachability
- **Target:** `https://<API_HOST>/api/v1/webhooks/flutterwave`.
- **Verify:**
  ```bash
  curl -sS -o /dev/null -w "%{http_code}\n" -X POST https://<API_HOST>/api/v1/webhooks/flutterwave
  ```
- **Expected:** **401** (fails closed on missing/invalid signature) — **not** 500.
- **Approval:** not required.
- **Rollback:** n/a.

### 5.6 Preserve Vercel frontend
- **Action:** set the frontend's production API base to `https://<API_HOST>` (Vercel env, e.g. `NEXT_PUBLIC_API_URL`) and redeploy.
- **Approval:** **required** (Vercel change).
- **Verify:** browser console shows API calls to the HTTPS host succeed (§7.1).

---

## 6. SECTION 5 — Background services

### 6.1 Queue workers
- **Target:** `/etc/supervisor/conf.d/laravel.conf`.
- **Commands:** update program commands to
  `php /var/www/tybuel-release/backend/artisan queue:work redis --sleep=3 --tries=3 --max-time=3600`.
- **Dependencies:** 3.4, §2.
- **Impact:** workers switch to new code/env.
- **Approval:** **required**.
- **Verify:** `supervisorctl status` all RUNNING.
- **Rollback:** restore prior `laravel.conf`, three commands later `supervisorctl update`.

### 6.2 Scheduler
- **Commands:** ensure a program runs
  `php /var/www/tybuel-release/backend/artisan schedule:work`.
- **Dependencies:** 6.1.
- **Impact:** drives all §0 scheduled tasks.
- **Approval:** **required**.
- **Verify:** `php artisan schedule:list` and supervisor RUNNING.
- **Rollback:** revert config.

### 6.3 Reverb (private bind behind nginx)
- **Commands:** program
  `php /var/www/tybuel-release/backend/artisan reverb:start --host=127.0.0.1 --port=8080`;
  env `REVERB_SCHEME=https`, `REVERB_HOST=<API_HOST>`, `REVERB_PORT=8080`.
- **Binding:** Reverb must listen on **`127.0.0.1:8080` only**, proxied by nginx (`location /app`, §5.3). Do **not** bind `0.0.0.0` — there is no demonstrated requirement for direct external access, and the security group must not open 8080.
- **Dependencies:** 5.3 (WSS proxy).
- **Impact:** realtime channel switches to new code; the socket is unreachable off-host.
- **Approval:** **required**.
- **Verify:** `supervisorctl status` RUNNING; `ss -tlnp | grep 8080` shows `127.0.0.1:8080` (not `0.0.0.0`); WSS handshake to `wss://<API_HOST>/app` succeeds; external `nc <ip> 8080` fails.
- **Rollback:** revert config.

### 6.4 Lifecycle tasks confirmation
- **Action:** confirm `subscriptions:expire-trials`, `subscriptions:prune-abandoned-checkouts`, `subscriptions:send-trial-notifications`, `notifications:process`, `payments:expire-pending` appear in `schedule:list` (they are registered in the release).
- **Approval:** not required.
- **Verify:** all listed with next-due times.
- **Rollback:** n/a.

---

## 7. SECTION 6 — Deploy and cut over

### 7.1 Pre-cutover health check (new tree, before switching nginx)
- **Commands:**
  ```bash
  cd /var/www/tybuel-release/backend
  php artisan about
  php artisan migrate:status --database=pgsql_tybuel_admin
  curl -sS -o /dev/null -w "%{http_code}" -H "Host: <API_HOST>" http://127.0.0.1/index.php
  ```
- **Dependencies:** §2, §3.
- **Impact:** none (not yet serving).
- **Approval:** not required.
- **Verify:** app boots; no fatal errors.
- **Rollback:** n/a.

### 7.2 Run approved migrations (gated)
- **Identity decision (M9):** use §4.3 resolution **(a)** — definer roles pre-created by `postgres` + `tybuel_admin` membership — so the whole run executes as `tybuel_admin`; or resolution **(b)** — set `TYBUEL_ADMIN_DB_USERNAME=postgres` for this run only, then re-run the §4.3 ownership-transfer block.
- **Commands:**
  ```bash
  cd /var/www/tybuel-release/backend
  php artisan migrate --database=pgsql_tybuel_admin --force
  ```
- **Dependencies:** **4.4 backup verified (off-server)** + 4.5 scope reviewed + 4.6 coverage reviewed + 4.3 role/superuser decision made.
- **Impact:** production schema/RLS change.
- **Approval:** **required (explicit)**.
- **Verify:** exit 0; `migrate:status` shows Ran; §4.6 RLS queries show all 11 protected tables `rls=t`/`force=t` with policies.
- **Rollback:** restore the §4.4 dump (see §7.5) — **not** `migrate:rollback`.

### 7.3 Cutover (nginx + supervisor)
- **Action:** apply 5.3 (nginx root → new release) and 6.1–6.3 (supervisor paths).
- **Dependencies:** 7.2.
- **Impact:** user-visible traffic moves to the new release; brief reload window.
- **Approval:** **required**.
- **Verify:** §7.4.
- **Rollback:** schema-aware — see §7.5 (a nginx/supervisor repoint alone is invalid once §7.2 has run).

### 7.4 Post-cutover verification
- **Commands:** `curl -I https://<API_HOST>` ; webhook 401 check (§5.5); `supervisorctl status`; `tail storage/logs/laravel.log`.
- **Approval:** not required.
- **Verify:** HTTPS 200; webhook 401; all supervisor programs RUNNING; no error spikes.
- **Rollback:** §7.5 (schema-aware).

### 7.5 Rollback (schema-aware — a nginx repoint alone is NOT sufficient)
After §7.2 the database no longer matches the old checkout `801ad15`: RLS is enabled/forced on 11+ tables, `specialists` column `UPDATE` is revoked/regranted, new tables/policies/triggers/NOT-NULL/UNIQUE constraints exist. The old application cannot be assumed to run against it. There are therefore two modes:

- **A. Pre-migration rollback (no schema change yet):** repoint nginx `root` and supervisor programs back to `/var/www/tybuel`, reload. Valid **only** if §7.2 has not run.
- **B. Post-migration rollback (authoritative procedure):**
  1. Restore the verified §4.4 dump into `tybuel`, re-establishing the pre-migration schema:
     ```bash
     sudo -u postgres pg_restore --clean --if-exists --no-owner -d tybuel <off-server-dump>
     ```
     (Or drop/recreate `tybuel` from the dump; the backup was taken before any change, so the only data loss is writes made after the backup.)
  2. Repoint nginx + supervisor to `/var/www/tybuel`, reload, and re-run the old release's cache commands.
  3. Re-verify `/api/v1/health` and that the old app's DB user can read its tables.
- **Do NOT use `php artisan migrate:rollback` as the rollback of record.** The `down()` methods recreate policies/columns but cannot reliably unwind ownership transfers, the re-keyed specialist policies, or column-level privilege changes; partial reversal can leave a schema neither release supports. Restoration from the verified dump is the safe path.
- **Compatibility caveat:** code-only rollback (A) *after* migrations would require a proven backward-compatible schema; no such proof exists for this release and it must not be assumed.
- **Retention:** keep `/var/www/tybuel` untouched, and keep the §4.4 dump off-server until at least one stable pilot day has passed.
- **Approval:** rollback execution requires approval (it restores production data).

---

## 8. SECTION 7 — Verify the complete business journey

> Distinguish **verified** vs **unverified**. Repository tests (124 passing) are necessary but **not sufficient** for production readiness.

| # | Journey check | Method | Expected |
| --- | --- | --- | --- |
| 8.1 | Frontend↔backend connectivity + CORS | Browser from Vercel origin; `OPTIONS` preflight | Allowed origin, 200/204 |
| 8.2 | Organization onboarding + 30-day trial | Real signup in UI | Org created, trial active |
| 8.3 | Membership + permissions | Role matrix in UI | Correct entitlements |
| 8.4 | Business profile | UI save/reload | Persists |
| 8.5 | Services + staff | UI CRUD | Persists |
| 8.6 | Public booking + appointment mgmt | Book via public page | Booking created/visible |
| 8.7 | Customer flows | End-to-end | OK |
| 8.8 | Subscription lifecycle + checkout recovery | "Continue payment" banner path | Recovers pending checkout |
| 8.9 | Flutterwave signature + webhook | `POST` with valid v4 signature; invalid; missing | Valid→processed; invalid/missing→**401** |
| 8.10 | Notifications + email | Trigger reminder | Mail delivered (SMTP) |
| 8.11 | Queue / scheduler / Reverb | `supervisorctl status`, `schedule:list`, WSS | All RUNNING/live |
| 8.12 | RLS tenant isolation | Query as `tybuel_app` (NOBYPASSRLS) across orgs; check all 11 protected tables show `rls=t`/`force=t` | Rows filtered per org; no-context query returns zero tenant rows |
| 8.13 | `subscription_notification_logs` residual risk | Confirm the app-layer scope for this **non-RLS** tenant table (§4.6) | Scoped to the org in code; recorded as residual risk |

**Unverifiable here (must be marked unverified until executed on EC2):** all of §8.1–8.13 — they require the live deployment.

---

## 9. Execution summary (order)

```
§2  Prepare (clone 20f5280, composer --no-dev, perms preserving exec bits) [approval: yes]
§3  Configure .env + caches                                    [approval: yes]
§4.1 Determine Elastic IP                                      [read-only]
§4.3 Provision roles (tybuel_app NOBYPASSRLS; tybuel_admin BYPASSRLS + password + schema/table ownership) [approval: yes]
§4.3a Pre-create definer roles w/ BYPASSRLS + membership (as postgres) — M9 decision [approval: yes]
§4.4 OFF-SERVER backup + VERIFIED restore ── mandatory gate ── [approval: yes]
§4.5 migrate:status scope review                               [read-only]
§4.6 RLS migration inventory + coverage review                 [read-only]
§5  DDNS + Let's Encrypt + nginx HTTPS + Reverb WSS (127.0.0.1:8080) [approval: yes]
§6  Supervisor: workers/scheduler/reverb → new release         [approval: yes]
§7.2 Run migrations (admin conn; superuser decision M9)        [approval: yes]
§7.3 Cutover nginx + supervisor                                [approval: yes]
§8  Business-journey verification (incl. RLS-as-tybuel_app)    [mixed]
```

**Never:** drop/truncate the database · reset/clean the old checkout · merge the 664 obsolete changes · commit secrets · make unapproved production changes.

---

## 10. Approval gates (explicit sign-off required before each)

1. Creating `/var/www/tybuel-release` + `composer install` (§2).
2. Writing production `.env` (§3).
3. Role + ownership provisioning: `tybuel_admin` `BYPASSRLS`/password/schema ownership (§4.3) **and** the superuser-only definer-role step (§4.3, M9).
4. **Off-server backup + verified restore** (§4.4).
5. DNS/DDNS + Let's Encrypt + nginx HTTPS changes (§5).
6. Supervisor service re-pointing (§6, incl. Reverb bound to `127.0.0.1:8080`).
7. **Running migrations** (§7.2) — with the M9 superuser decision applied.
8. **Cutover** (§7.3) + Vercel API base change (§5.6).
9. **Rollback execution**, if needed (§7.5) — restores production data.

---

*End of plan. Awaiting approval — no EC2, DNS, Nginx, PostgreSQL, application configuration or service has been modified.*
