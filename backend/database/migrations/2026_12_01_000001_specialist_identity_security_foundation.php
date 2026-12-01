<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 1 — Specialist Global Identity: Database Security Foundation
 *
 * Implements the approved v3 architecture + v3 Final Security Corrections (F15–F18)
 * at the database layer only. Application integration (SetSpecialistDbContext,
 * registration/claim functions, controller reworks) lands in Phases 2–4.
 *
 * Contents:
 *   1. Two isolated NOLOGIN SECURITY DEFINER roles:
 *        tybuel_register_definer   — identity-table writes for registration/claim (Phase 3).
 *        tybuel_dependency_definer — cross-tenant reads + rating aggregate maintenance.
 *   2. Specialist identity-anchor column privileges:
 *      table-level UPDATE revoked from tybuel_app; re-granted per column for every
 *      column EXCEPT the denylist {id, email, created_at, rating, review_count,
 *      is_verified, verified_at}. Derived from live schema (no hand-maintained list).
 *      handle is deliberately grantable — it may be set exactly once from NULL and
 *      is then immutable (enforced by the anchor-guard trigger).
 *   3. enforce_specialist_anchor_guard — BEFORE UPDATE trigger, defense-in-depth for
 *      anchors (id, email, handle, created_at) and verification attestations.
 *   4. enforce_assignment_integrity — BEFORE INSERT OR UPDATE trigger:
 *      provider_id immutable for non-superuser roles; staff_id/location_id must
 *      belong to the assignment's provider (context-independent enforcement).
 *   5. specialist_has_assignments_outside_org(uuid, uuid) — SECURITY DEFINER
 *      cross-tenant dependency check for the tenant DELETE policy (ordinary
 *      subqueries are masked by specialist_assignments RLS).
 *   6. specialists RLS rewrite:
 *        - drops provider_id-keyed specialist_tenant_isolation (F5 family),
 *        - drops specialist_guest_insert if present (rejected broad policy),
 *        - tenant visibility via eligible SpecialistAssignment (assignment-select),
 *        - tenant INSERT (org context + provider_id NULL-or-in-org),
 *        - tenant UPDATE/DELETE unclaimed-only + eligibility,
 *        - self SELECT/UPDATE policies keyed on app.current_specialist_id
 *          (inert until SetSpecialistDbContext ships in Phase 2),
 *        - public discovery derived from eligible assignments to active providers
 *          (replaces specialists.provider_id discovery).
 *   7. specialist_assignments RLS rekey: location_id → provider_id (fixes
 *      provider-wide location_id IS NULL rows), public discovery gains eligibility.
 *   8. staff RLS (previously none — F4): tenant-only, provider-keyed.
 *   9. Rating maintenance (D11): reviews AFTER trigger owned by
 *      tybuel_dependency_definer recomputes specialists.rating/review_count;
 *      tybuel_app loses UPDATE on those two columns.
 *
 * Eligibility predicate (single definition, used everywhere):
 *   upper(status) = 'ACTIVE'
 *     AND (starts_at IS NULL OR starts_at <= CURRENT_DATE)
 *     AND (ends_at   IS NULL OR ends_at   >= CURRENT_DATE)
 *   starts_at/ends_at are DATE columns — CURRENT_DATE is the correct bound and
 *   same-day assignments (created today) remain eligible (F16 handled via upper()).
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * Connection requirements: run with the ADMIN connection (postgres superuser):
 *   php artisan migrate --database=pgsql_tybuel_admin
 * Column grants, role creation and function ownership transfer require superuser.
 * After this migration the application still connects as tybuel_app only.
 * ─────────────────────────────────────────────────────────────────────────────
 */
return new class extends Migration
{
    /**
     * Admin (superuser) connection for DDL. Never run this as tybuel_app.
     */
    protected $connection = 'pgsql_tybuel_admin';

    /**
     * Outside tests this privileged DDL must run as the superuser admin
     * connection against the live database. The test suite provisions its own
     * database and already connects to it as an RLS-bypassing superuser, so the
     * identity schema must be created in the test database instead — otherwise
     * the regression suite exercises the live database while the application
     * tests run against a test database that never received these objects.
     */
    public function __construct()
    {
        if (app()->environment('testing')) {
            $this->connection = DB::getDefaultConnection();
        }
    }

    private const APP_ROLE = 'tybuel_app';
    private const REGISTER_ROLE = 'tybuel_register_definer';
    private const DEPENDENCY_ROLE = 'tybuel_dependency_definer';

    /**
     * Columns that must never be updatable by the application role.
     *
     * - id / email / created_at : immutable identity anchors (D13: email immutable
     *   until a separately authorized verified-change procedure exists).
     * - rating / review_count   : derived aggregates, writable only by
     *   tybuel_dependency_definer through the reviews trigger (D11).
     * - is_verified / verified_at : platform attestations; no application writer
     *   exists, so they are locked rather than trusted to fillable hygiene.
     *
     * handle is NOT listed: the first (NULL → value) assignment must remain
     * possible; the anchor-guard trigger makes every later change impossible.
     */
    private const ANCHOR_DENYLIST = [
        'id',
        'email',
        'created_at',
        'rating',
        'review_count',
        'is_verified',
        'verified_at',
    ];

    public function up(): void
    {
        $orgId = "NULLIF(current_setting('app.current_organization_id', true), '')::uuid";
        $selfId = "NULLIF(current_setting('app.current_specialist_id', true), '')::uuid";

        // 1. Isolated definer roles + their table privileges
        $this->createDefinerRoles();
        $this->grantDefinerTablePrivileges();

        // 2. Identity-anchor column privileges
        $this->protectSpecialistAnchorColumns();

        // 3–4. Triggers (defense-in-depth + assignment integrity)
        $this->createSpecialistAnchorGuard();
        $this->createAssignmentIntegrityGuard();

        // 5. Cross-tenant dependency check (must exist before the DELETE policy)
        $this->createCrossTenantDependencyFunction();

        // 6–7. RLS corrections
        $this->rewriteSpecialistPolicies($orgId, $selfId);
        $this->rekeyAssignmentPolicies($orgId);
        $this->enableStaffRls($orgId);

        // 9. Rating maintenance through the dependency definer (D11)
        $this->installRatingMaintenanceTrigger();
    }

    public function down(): void
    {
        $orgId = "NULLIF(current_setting('app.current_organization_id', true), '')::uuid";

        // Drop triggers first, then their functions, then role-owned functions.
        DB::connection($this->connection)->statement(
            'DROP TRIGGER IF EXISTS refresh_specialist_rating_trigger ON reviews'
        );
        DB::connection($this->connection)->statement(
            'DROP TRIGGER IF EXISTS enforce_specialist_anchor_guard ON specialists'
        );
        DB::connection($this->connection)->statement(
            'DROP TRIGGER IF EXISTS enforce_assignment_integrity ON specialist_assignments'
        );

        foreach ([
            'refresh_specialist_rating()',
            'enforce_specialist_anchor_guard()',
            'enforce_assignment_integrity()',
            'specialist_has_assignments_outside_org(uuid, uuid)',
        ] as $fn) {
            DB::connection($this->connection)->statement(
                "DROP FUNCTION IF EXISTS public.{$fn}"
            );
        }

        // Drop Phase 1 policies.
        foreach ([
            'specialists' => [
                'specialist_assignment_select',
                'specialist_tenant_insert',
                'specialist_tenant_update_unclaimed',
                'specialist_tenant_delete_unclaimed',
                'specialist_self_select',
                'specialist_self_update',
            ],
            'specialist_assignments' => [
                'specialist_assignment_tenant_isolation',
                'specialist_assignment_public_discovery',
            ],
            'staff' => ['staff_tenant_isolation'],
        ] as $table => $policies) {
            foreach ($policies as $policy) {
                DB::connection($this->connection)->statement(
                    "DROP POLICY IF EXISTS {$policy} ON {$table}"
                );
            }
        }

        DB::connection($this->connection)->statement(
            'ALTER TABLE staff NO FORCE ROW LEVEL SECURITY'
        );
        DB::connection($this->connection)->statement(
            'ALTER TABLE staff DISABLE ROW LEVEL SECURITY'
        );

        // Restore pre-Phase-1 specialists policies.
        // NOTE: specialist_guest_insert is intentionally NOT restored — it was
        // rejected as too broad and never existed in the database.
        DB::connection($this->connection)->statement("
            CREATE POLICY specialist_tenant_isolation ON specialists
            AS PERMISSIVE FOR ALL
            TO PUBLIC
            USING (
                provider_id IN (
                    SELECT id FROM providers
                    WHERE organization_id = {$orgId}
                )
            )
            WITH CHECK (
                provider_id IN (
                    SELECT id FROM providers
                    WHERE organization_id = {$orgId}
                )
            )
        ");

        DB::connection($this->connection)->statement("
            CREATE POLICY specialist_public_discovery ON specialists
            AS PERMISSIVE FOR SELECT
            TO PUBLIC
            USING (
                {$orgId} IS NULL
                AND provider_id IN (SELECT id FROM providers WHERE active = true)
            )
        ");

        // Restore pre-Phase-1 assignment policies (location-keyed).
        DB::connection($this->connection)->statement("
            CREATE POLICY specialist_assignment_tenant_isolation ON specialist_assignments
            AS PERMISSIVE FOR ALL
            TO PUBLIC
            USING (
                location_id IN (
                    SELECT l.id FROM locations l
                    JOIN providers p ON p.id = l.provider_id
                    WHERE p.organization_id = {$orgId}
                )
            )
            WITH CHECK (
                location_id IN (
                    SELECT l.id FROM locations l
                    JOIN providers p ON p.id = l.provider_id
                    WHERE p.organization_id = {$orgId}
                )
            )
        ");

        DB::connection($this->connection)->statement("
            CREATE POLICY specialist_assignment_public_discovery ON specialist_assignments
            AS PERMISSIVE FOR SELECT
            TO PUBLIC
            USING (
                {$orgId} IS NULL
                AND location_id IN (
                    SELECT l.id FROM locations l
                    JOIN providers p ON p.id = l.provider_id
                    WHERE p.active = true
                )
            )
        ");

        // Restore table-level UPDATE on specialists for the application role.
        $granted = $this->updatableColumns();
        if ($granted !== []) {
            DB::connection($this->connection)->statement(
                'REVOKE UPDATE (' . implode(', ', $granted) . ") ON specialists FROM " . self::APP_ROLE
            );
        }
        DB::connection($this->connection)->statement(
            'REVOKE UPDATE ON specialists FROM ' . self::REGISTER_ROLE . ', ' . self::DEPENDENCY_ROLE
        );
        DB::connection($this->connection)->statement(
            'GRANT UPDATE ON specialists TO ' . self::APP_ROLE
        );

        // Revoke definer table privileges, then drop the roles.
        DB::connection($this->connection)->statement(
            'REVOKE INSERT, SELECT ON specialists FROM ' . self::REGISTER_ROLE
        );
        DB::connection($this->connection)->statement(
            'REVOKE INSERT, SELECT ON specialist_accounts FROM ' . self::REGISTER_ROLE
        );
        DB::connection($this->connection)->statement(
            'REVOKE SELECT ON users, portal_accounts FROM ' . self::REGISTER_ROLE
        );
        DB::connection($this->connection)->statement(
            'REVOKE SELECT ON specialist_assignments, providers, reviews, specialists FROM ' . self::DEPENDENCY_ROLE
        );
        DB::connection($this->connection)->statement(
            'REVOKE UPDATE (rating, review_count) ON specialists FROM ' . self::DEPENDENCY_ROLE
        );

        DB::connection($this->connection)->statement('DROP ROLE IF EXISTS ' . self::REGISTER_ROLE);
        DB::connection($this->connection)->statement('DROP ROLE IF EXISTS ' . self::DEPENDENCY_ROLE);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 1. Definer roles
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Create the two isolated NOLOGIN definer roles (idempotent).
     *
     * BYPASSRLS is required because:
     *  - register/claim functions must write identity rows with no org context
     *    (forging a context would pollute tenant attribution), and
     *  - the dependency functions must read all tenants' assignments and write
     *    derived rating aggregates regardless of the caller's context.
     *
     * Both roles are NOLOGIN, not superuser, and members of nothing — no session
     * can ever become them, and tybuel_app can never acquire them (asserted in
     * SpecialistIdentitySecurityTest).
     */
    private function createDefinerRoles(): void
    {
        DB::connection($this->connection)->statement("
            DO \$\$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '" . self::REGISTER_ROLE . "') THEN
                    CREATE ROLE " . self::REGISTER_ROLE . "
                        NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION
                        BYPASSRLS;
                END IF;

                IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '" . self::DEPENDENCY_ROLE . "') THEN
                    CREATE ROLE " . self::DEPENDENCY_ROLE . "
                        NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION
                        BYPASSRLS;
                END IF;
            END
            \$\$
        ");
    }

    /**
     * Least-privilege table grants for each definer role.
     *
     * Role A (register): INSERT+SELECT on identity tables only. No UPDATE, no
     * DELETE, no sequence USAGE (all PKs are UUIDs generated inside the
     * functions themselves), no schema CREATE.
     *
     * Role B (dependency): cross-tenant SELECT for the delete check + rating
     * maintenance, and column-level UPDATE (rating, review_count) only.
     * SELECT on specialists is required because the rating UPDATE references
     * id in its WHERE clause (PostgreSQL requires SELECT on referenced columns).
     */
    private function grantDefinerTablePrivileges(): void
    {
        $conn = DB::connection($this->connection);

        // Role A — registration / claim
        $conn->statement('GRANT INSERT, SELECT ON specialists TO ' . self::REGISTER_ROLE);
        $conn->statement('GRANT INSERT, SELECT ON specialist_accounts TO ' . self::REGISTER_ROLE);
        $conn->statement('GRANT SELECT ON users, portal_accounts TO ' . self::REGISTER_ROLE);

        // Role B — cross-tenant dependency + rating aggregates
        $conn->statement('GRANT SELECT ON specialist_assignments, providers TO ' . self::DEPENDENCY_ROLE);
        $conn->statement('GRANT SELECT ON reviews, specialists TO ' . self::DEPENDENCY_ROLE);
        $conn->statement('GRANT UPDATE (rating, review_count) ON specialists TO ' . self::DEPENDENCY_ROLE);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 2. Identity-anchor column privileges
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Derive the updatable column list from the live schema minus the denylist,
     * then swap the table-level UPDATE grant for per-column grants.
     *
     * Result: UPDATE specialists SET email = … fails with
     * "permission denied for column email" unconditionally — before RLS, before
     * application code, on every connection that runs as tybuel_app.
     */
    private function protectSpecialistAnchorColumns(): void
    {
        $conn = DB::connection($this->connection);

        $conn->statement(
            'REVOKE UPDATE ON specialists FROM ' . self::APP_ROLE . ', PUBLIC'
        );

        $allowed = $this->updatableColumns();
        if ($allowed === []) {
            throw new \RuntimeException('No updatable columns derived for specialists — refusing to continue.');
        }

        $conn->statement(
            'GRANT UPDATE (' . implode(', ', $allowed) . ') ON specialists TO ' . self::APP_ROLE
        );
    }

    /**
     * Live specialists columns minus the anchor denylist.
     */
    private function updatableColumns(): array
    {
        $columns = DB::connection($this->connection)
            ->select(
                "SELECT column_name
                   FROM information_schema.columns
                  WHERE table_schema = 'public'
                    AND table_name = 'specialists'
                  ORDER BY ordinal_position"
            );

        return array_values(array_filter(
            array_map(fn ($row) => $row->column_name, $columns),
            fn ($column) => !in_array($column, self::ANCHOR_DENYLIST, true)
        ));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 3. Specialist anchor guard trigger
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Defense-in-depth for identity anchors, in case column grants ever drift.
     *
     * SECURITY INVOKER: executes with the privileges and RLS view of the writing
     * role. Fires for every UPDATE — including the dependency-definer rating
     * updates, which pass because they touch none of the guarded columns.
     */
    private function createSpecialistAnchorGuard(): void
    {
        $conn = DB::connection($this->connection);

        $conn->statement("
            CREATE OR REPLACE FUNCTION public.enforce_specialist_anchor_guard()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY INVOKER
            SET search_path = public, pg_temp
            AS \$\$
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF NEW.id IS DISTINCT FROM OLD.id THEN
                        RAISE EXCEPTION 'specialist id is immutable'
                            USING ERRCODE = '23505';
                    END IF;

                    IF NEW.email IS DISTINCT FROM OLD.email THEN
                        RAISE EXCEPTION 'specialist email is immutable'
                            USING ERRCODE = '23504';
                    END IF;

                    IF NEW.created_at IS DISTINCT FROM OLD.created_at THEN
                        RAISE EXCEPTION 'specialist created_at is immutable'
                            USING ERRCODE = '23505';
                    END IF;

                    -- handle: settable exactly once from NULL, then frozen.
                    IF OLD.handle IS NOT NULL AND NEW.handle IS DISTINCT FROM OLD.handle THEN
                        RAISE EXCEPTION 'specialist handle is immutable once set'
                            USING ERRCODE = '23505';
                    END IF;

                    -- Platform verification attestations: no application writer exists.
                    IF NEW.is_verified IS DISTINCT FROM OLD.is_verified
                       OR NEW.verified_at IS DISTINCT FROM OLD.verified_at THEN
                        RAISE EXCEPTION 'specialist verification attestation is immutable'
                            USING ERRCODE = '42501';
                    END IF;
                END IF;

                RETURN NEW;
            END
            \$\$
        ");

        // Idempotent: the test harness re-runs pending migrations against tybuel.
        $conn->statement('DROP TRIGGER IF EXISTS enforce_specialist_anchor_guard ON specialists');
        $conn->statement("
            CREATE TRIGGER enforce_specialist_anchor_guard
            BEFORE UPDATE ON specialists
            FOR EACH ROW
            EXECUTE FUNCTION public.enforce_specialist_anchor_guard()
        ");

        $conn->statement(
            'GRANT EXECUTE ON FUNCTION public.enforce_specialist_anchor_guard() TO '
            . self::APP_ROLE . ', ' . self::REGISTER_ROLE . ', ' . self::DEPENDENCY_ROLE
        );
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 4. Assignment integrity trigger (user-approved, D3)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Context-independent enforcement for specialist_assignments:
     *
     *  1. provider_id is immutable for every non-superuser role — blocks both
     *     same-org and cross-org reassignment via arbitrary UPDATE (RLS WITH CHECK
     *     cannot compare OLD vs NEW, so this is the only layer that can).
     *     The superuser exemption exists solely for admin/backfill maintenance on
     *     the admin connection; tybuel_app can never reach it (no membership, no
     *     SET ROLE path, no session-settable GUC hatch).
     *  2. staff_id must belong to the assignment's provider (INSERT and UPDATE).
     *  3. location_id must belong to the assignment's provider (INSERT and UPDATE).
     *
     * SECURITY INVOKER is deliberate: the staff/location subqueries must be
     * evaluated with the writer's RLS view. Under org context a writer sees only
     * own-org rows (correct); with no context it sees nothing (fail-closed,
     * correct); postgres as superuser sees everything (intended exemption).
     */
    private function createAssignmentIntegrityGuard(): void
    {
        $conn = DB::connection($this->connection);

        $conn->statement("
            CREATE OR REPLACE FUNCTION public.enforce_assignment_integrity()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY INVOKER
            SET search_path = public, pg_temp
            AS \$\$
            BEGIN
                IF TG_OP = 'UPDATE'
                   AND NEW.provider_id IS DISTINCT FROM OLD.provider_id
                   AND NOT EXISTS (
                       SELECT 1 FROM pg_roles
                        WHERE rolname = current_user AND rolsuper
                   ) THEN
                    RAISE EXCEPTION 'specialist_assignments.provider_id is immutable'
                        USING ERRCODE = '23505';
                END IF;

                IF NEW.staff_id IS NOT NULL AND NOT EXISTS (
                       SELECT 1 FROM staff s
                        WHERE s.id = NEW.staff_id
                          AND s.provider_id = NEW.provider_id
                   ) THEN
                    RAISE EXCEPTION 'staff_id does not belong to provider_id'
                        USING ERRCODE = '23503';
                END IF;

                IF NEW.location_id IS NOT NULL AND NOT EXISTS (
                       SELECT 1 FROM locations l
                        WHERE l.id = NEW.location_id
                          AND l.provider_id = NEW.provider_id
                   ) THEN
                    RAISE EXCEPTION 'location_id does not belong to provider_id'
                        USING ERRCODE = '23503';
                END IF;

                RETURN NEW;
            END
            \$\$
        ");

        $conn->statement('DROP TRIGGER IF EXISTS enforce_assignment_integrity ON specialist_assignments');
        $conn->statement("
            CREATE TRIGGER enforce_assignment_integrity
            BEFORE INSERT OR UPDATE ON specialist_assignments
            FOR EACH ROW
            EXECUTE FUNCTION public.enforce_assignment_integrity()
        ");

        $conn->statement(
            'GRANT EXECUTE ON FUNCTION public.enforce_assignment_integrity() TO '
            . self::APP_ROLE
        );
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 5. Cross-tenant dependency check (definer)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Returns TRUE when the specialist is referenced by ANY assignment row
     * (eligible or not) belonging to a provider outside p_org_id.
     *
     * ALL rows count: even a terminated assignment still references the identity,
     * so deleting the specialist would either violate the FK or destroy another
     * tenant's membership history.
     *
     * SECURITY DEFINER owned by tybuel_dependency_definer (BYPASSRLS): an ordinary
     * subquery inside the DELETE policy would be evaluated through
     * specialist_assignments RLS and could not see other tenants' rows.
     */
    private function createCrossTenantDependencyFunction(): void
    {
        $conn = DB::connection($this->connection);

        $conn->statement("
            CREATE OR REPLACE FUNCTION public.specialist_has_assignments_outside_org(
                p_specialist_id uuid,
                p_org_id uuid
            )
            RETURNS boolean
            LANGUAGE sql
            STABLE
            SECURITY DEFINER
            SET search_path = public, pg_temp
            AS \$\$
                SELECT EXISTS (
                    SELECT 1
                      FROM specialist_assignments sa
                      JOIN providers p ON p.id = sa.provider_id
                     WHERE sa.specialist_id = p_specialist_id
                       AND p.organization_id IS DISTINCT FROM p_org_id
                );
            \$\$
        ");

        $conn->statement(
            'ALTER FUNCTION public.specialist_has_assignments_outside_org(uuid, uuid) OWNER TO '
            . self::DEPENDENCY_ROLE
        );
        $conn->statement(
            'REVOKE ALL ON FUNCTION public.specialist_has_assignments_outside_org(uuid, uuid) FROM PUBLIC'
        );
        $conn->statement(
            'GRANT EXECUTE ON FUNCTION public.specialist_has_assignments_outside_org(uuid, uuid) TO '
            . self::APP_ROLE
        );
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 6. specialists RLS rewrite
    // ─────────────────────────────────────────────────────────────────────────

    private function rewriteSpecialistPolicies(string $orgId, string $selfId): void
    {
        $conn = DB::connection($this->connection);

        // Remove superseded / rejected policies.
        $conn->statement('DROP POLICY IF EXISTS specialist_tenant_isolation ON specialists');
        $conn->statement('DROP POLICY IF EXISTS specialist_guest_insert ON specialists');
        $conn->statement('DROP POLICY IF EXISTS specialist_public_discovery ON specialists');

        // Eligible-assignment EXISTS (tenant visibility).
        // The nested specialist_assignments read is itself RLS-filtered to the
        // caller's org, which intersects to exactly the same predicate — no
        // recursion (no specialists policy is referenced from assignments).
        $eligibleExists = "
            EXISTS (
                SELECT 1
                  FROM specialist_assignments sa
                 WHERE sa.specialist_id = specialists.id
                   AND sa.provider_id IN (
                       SELECT id FROM providers WHERE organization_id = {$orgId}
                   )
                   AND upper(sa.status) = 'ACTIVE'
                   AND (sa.starts_at IS NULL OR sa.starts_at <= CURRENT_DATE)
                   AND (sa.ends_at IS NULL OR sa.ends_at >= CURRENT_DATE)
            )
        ";

        // (a) Tenant visibility: at least one eligible assignment into this org.
        $conn->statement('DROP POLICY IF EXISTS specialist_assignment_select ON specialists');
        $conn->statement("
            CREATE POLICY specialist_assignment_select ON specialists
            AS PERMISSIVE FOR SELECT
            TO PUBLIC
            USING ({$eligibleExists})
        ");

        // (b) Tenant creation: requires org context; provider_id may be NULL
        // (identity created before its workspace exists) or point into the
        // current org. Never requires an assignment — the assignment row cannot
        // exist before the specialist row (transactional creation inserts
        // specialist → staff → assignment in that order).
        $conn->statement('DROP POLICY IF EXISTS specialist_tenant_insert ON specialists');
        $conn->statement("
            CREATE POLICY specialist_tenant_insert ON specialists
            AS PERMISSIVE FOR INSERT
            TO PUBLIC
            WITH CHECK (
                {$orgId} IS NOT NULL
                AND (
                    provider_id IS NULL
                    OR provider_id IN (
                        SELECT id FROM providers WHERE organization_id = {$orgId}
                    )
                )
            )
        ");

        // (c) Tenant profile editing: eligible assignment AND unclaimed.
        // WITH CHECK additionally pins provider_id into the current org so a
        // tenant cannot repoint the legacy column cross-org while editing.
        $conn->statement('DROP POLICY IF EXISTS specialist_tenant_update_unclaimed ON specialists');
        $conn->statement("
            CREATE POLICY specialist_tenant_update_unclaimed ON specialists
            AS PERMISSIVE FOR UPDATE
            TO PUBLIC
            USING (
                {$eligibleExists}
                AND NOT EXISTS (
                    SELECT 1 FROM specialist_accounts sa
                     WHERE sa.specialist_id = specialists.id
                )
            )
            WITH CHECK (
                {$eligibleExists}
                AND NOT EXISTS (
                    SELECT 1 FROM specialist_accounts sa
                     WHERE sa.specialist_id = specialists.id
                )
                AND (
                    provider_id IS NULL
                    OR provider_id IN (
                        SELECT id FROM providers WHERE organization_id = {$orgId}
                    )
                )
            )
        ");

        // (d) Tenant DELETE: eligible + unclaimed + no dependencies in any other
        // organization (definer check — RLS-masked subqueries cannot see them).
        $conn->statement('DROP POLICY IF EXISTS specialist_tenant_delete_unclaimed ON specialists');
        $conn->statement("
            CREATE POLICY specialist_tenant_delete_unclaimed ON specialists
            AS PERMISSIVE FOR DELETE
            TO PUBLIC
            USING (
                {$eligibleExists}
                AND NOT EXISTS (
                    SELECT 1 FROM specialist_accounts sa
                     WHERE sa.specialist_id = specialists.id
                )
                AND NOT specialist_has_assignments_outside_org(
                    specialists.id, {$orgId}
                )
            )
        ");

        // (e) Self policies — inert until SetSpecialistDbContext ships (Phase 2).
        // No provider_id condition and no assignment requirement: control over a
        // human identity never depends on workspace state (correction 2).
        $conn->statement('DROP POLICY IF EXISTS specialist_self_select ON specialists');
        $conn->statement("
            CREATE POLICY specialist_self_select ON specialists
            AS PERMISSIVE FOR SELECT
            TO PUBLIC
            USING ({$selfId} = specialists.id)
        ");

        $conn->statement('DROP POLICY IF EXISTS specialist_self_update ON specialists');
        $conn->statement("
            CREATE POLICY specialist_self_update ON specialists
            AS PERMISSIVE FOR UPDATE
            TO PUBLIC
            USING ({$selfId} = specialists.id)
            WITH CHECK ({$selfId} = specialists.id)
        ");

        // (f) Public discovery — assignment-derived (correction 5).
        // specialists.provider_id is not consulted at all: a NULL or stale
        // legacy value cannot hide a valid professional, and a lapsed
        // assignment, inactive provider or deactivated specialist removes them.
        // The nested assignment read is RLS-filtered by the public assignment
        // policy, which applies the same eligibility + active-provider terms.
        $conn->statement("
            CREATE POLICY specialist_public_discovery ON specialists
            AS PERMISSIVE FOR SELECT
            TO PUBLIC
            USING (
                {$orgId} IS NULL
                AND specialists.active = true
                AND EXISTS (
                    SELECT 1
                      FROM specialist_assignments sa
                      JOIN providers p ON p.id = sa.provider_id
                     WHERE sa.specialist_id = specialists.id
                       AND upper(sa.status) = 'ACTIVE'
                       AND (sa.starts_at IS NULL OR sa.starts_at <= CURRENT_DATE)
                       AND (sa.ends_at IS NULL OR sa.ends_at >= CURRENT_DATE)
                       AND p.active = true
                )
            )
        ");
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 7. specialist_assignments RLS rekey (F5)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Rekey tenant assignment policies from nullable location_id to canonical
     * provider_id so provider-wide assignments (location_id IS NULL) are fully
     * manageable under org context. Public discovery gains the eligibility
     * predicate so terminated/lapsed assignments are not exposed.
     *
     * No eligibility term on the tenant policy: the membership lifecycle itself
     * (create/modify/terminate) must operate regardless of status.
     */
    private function rekeyAssignmentPolicies(string $orgId): void
    {
        $conn = DB::connection($this->connection);

        $conn->statement(
            'DROP POLICY IF EXISTS specialist_assignment_tenant_isolation ON specialist_assignments'
        );
        $conn->statement("
            CREATE POLICY specialist_assignment_tenant_isolation ON specialist_assignments
            AS PERMISSIVE FOR ALL
            TO PUBLIC
            USING (
                provider_id IN (
                    SELECT id FROM providers WHERE organization_id = {$orgId}
                )
            )
            WITH CHECK (
                provider_id IN (
                    SELECT id FROM providers WHERE organization_id = {$orgId}
                )
            )
        ");

        $conn->statement(
            'DROP POLICY IF EXISTS specialist_assignment_public_discovery ON specialist_assignments'
        );
        $conn->statement("
            CREATE POLICY specialist_assignment_public_discovery ON specialist_assignments
            AS PERMISSIVE FOR SELECT
            TO PUBLIC
            USING (
                {$orgId} IS NULL
                AND upper(status) = 'ACTIVE'
                AND (starts_at IS NULL OR starts_at <= CURRENT_DATE)
                AND (ends_at IS NULL OR ends_at >= CURRENT_DATE)
                AND provider_id IN (SELECT id FROM providers WHERE active = true)
            )
        ");
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 8. staff RLS (F4 — previously none)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Staff is a provider-local operational row: tenant-only, provider-keyed.
     * No public policy — staff never appear in unauthenticated discovery
     * (provider_users already follows the same internal-only precedent).
     */
    private function enableStaffRls(string $orgId): void
    {
        $conn = DB::connection($this->connection);

        $conn->statement('ALTER TABLE staff ENABLE ROW LEVEL SECURITY');
        $conn->statement('ALTER TABLE staff FORCE ROW LEVEL SECURITY');
        $conn->statement('DROP POLICY IF EXISTS staff_tenant_isolation ON staff');
        $conn->statement("
            CREATE POLICY staff_tenant_isolation ON staff
            AS PERMISSIVE FOR ALL
            TO PUBLIC
            USING (
                provider_id IN (
                    SELECT id FROM providers WHERE organization_id = {$orgId}
                )
            )
            WITH CHECK (
                provider_id IN (
                    SELECT id FROM providers WHERE organization_id = {$orgId}
                )
            )
        ");
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 9. Rating maintenance via dependency definer (D11)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Recomputes specialists.rating / review_count after every review change.
     *
     * The previous application-side update (PortalAccountController) ran with no
     * org context and was a silent no-op under RLS (F18) while also being the
     * only remaining app writer of the two now-locked columns. Semantics are
     * preserved exactly: average and count over ALL rows for the specialist,
     * 0 when none (matching the removed PHP: avg ?? 0, count).
     *
     * SECURITY DEFINER owned by tybuel_dependency_definer (BYPASSRLS): review
     * submissions arrive from portal sessions with no org context, and no tenant
     * may hold row-UPDATE on a claimed identity — derived fields bypass tenant
     * row policy without opening any profile column to anyone.
     */
    private function installRatingMaintenanceTrigger(): void
    {
        $conn = DB::connection($this->connection);

        $conn->statement("
            CREATE OR REPLACE FUNCTION public.refresh_specialist_rating()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = public, pg_temp
            AS \$\$
            DECLARE
                v_specialist uuid;
            BEGIN
                FOR v_specialist IN
                    SELECT DISTINCT sid
                      FROM (
                          SELECT CASE
                                     WHEN TG_OP IN ('INSERT', 'UPDATE') THEN NEW.specialist_id
                                 END AS sid
                          UNION ALL
                          SELECT CASE
                                     WHEN TG_OP IN ('UPDATE', 'DELETE') THEN OLD.specialist_id
                                 END
                      ) candidates
                     WHERE sid IS NOT NULL
                LOOP
                    UPDATE specialists
                       SET rating = COALESCE(
                               (SELECT round(avg(r.rating)::numeric, 2)
                                  FROM reviews r
                                 WHERE r.specialist_id = v_specialist),
                               0
                           ),
                           review_count = (
                               SELECT count(*)
                                 FROM reviews r
                                WHERE r.specialist_id = v_specialist
                           )
                     WHERE id = v_specialist;
                END LOOP;

                RETURN NULL;
            END
            \$\$
        ");

        $conn->statement(
            'ALTER FUNCTION public.refresh_specialist_rating() OWNER TO ' . self::DEPENDENCY_ROLE
        );
        $conn->statement(
            'REVOKE ALL ON FUNCTION public.refresh_specialist_rating() FROM PUBLIC'
        );
        $conn->statement(
            'GRANT EXECUTE ON FUNCTION public.refresh_specialist_rating() TO ' . self::APP_ROLE
        );

        $conn->statement('DROP TRIGGER IF EXISTS refresh_specialist_rating_trigger ON reviews');
        $conn->statement("
            CREATE TRIGGER refresh_specialist_rating_trigger
            AFTER INSERT OR UPDATE OR DELETE ON reviews
            FOR EACH ROW
            EXECUTE FUNCTION public.refresh_specialist_rating()
        ");
    }
};
