<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * REG-01 Part B — realign public specialist discovery with the canonical
 * Specialist Assignment architecture.
 *
 * Symptom: the public booking experience (`/book`) showed an empty
 * "Choose Specialist" list because the unauthenticated providers endpoints
 * (`GET /api/v1/providers/{provider}/assignable-specialists` and the provider
 * `show` roster) returned nothing.
 *
 * Cause: under the Specialist Global Identity architecture a specialist is a
 * global identity — `specialists.provider_id` is legacy and stays NULL;
 * membership is expressed ONLY through `specialist_assignments`. The public
 * discovery policies, however, were still the LEGACY provider_id / location_id
 * keyed ones from 2026_11_21_200000:
 *
 *   specialists            → org IS NULL AND provider_id IN (active providers)
 *   specialist_assignments → org IS NULL AND location_id IN (active locations)
 *
 * so a canonical specialist (provider_id NULL) could never be discovered, and
 * provider-wide assignments (location_id NULL) could never be seen.
 *
 * Correction (idempotent): (re)create both public SELECT policies from the ONE
 * canonical predicate — an ACTIVE, currently-effective assignment to an ACTIVE
 * provider. `specialists.provider_id` is not consulted and is NOT backfilled;
 * provider/location filtering continues to be applied by the application query
 * (which still filters `specialist_assignments.provider_id = :provider` and, when
 * supplied, the location), so only authorised professional profile columns are
 * exposed through the existing API resources. No RLS is bypassed: these are
 * ordinary PERMISSIVE SELECT policies evaluated on the runtime NOBYPASSRLS
 * connection exactly like every other tenant policy.
 *
 * Connection requirements: policy DDL requires the table owner/superuser, so run
 * with the ADMIN connection:
 *   php artisan migrate --database=pgsql_tybuel_admin
 */
return new class extends Migration
{
    /**
     * Admin (superuser) connection for DDL. Never run this as tybuel_app.
     */
    protected $connection = 'pgsql_tybuel_admin';

    /**
     * The test suite provisions its own database and already connects as an
     * RLS-bypassing superuser, so the policy DDL must run against the test
     * database instead of the live one (mirrors the identity-foundation migration).
     */
    public function __construct()
    {
        if (app()->environment('testing')) {
            $this->connection = DB::getDefaultConnection();
        }
    }

    public function up(): void
    {
        $orgId = "NULLIF(current_setting('app.current_organization_id', true), '')::uuid";
        $conn = DB::connection($this->connection);

        // ── specialists: public discovery derived from eligible assignments ──
        // specialists.provider_id is deliberately NOT referenced: a NULL or
        // stale legacy value can never hide a valid professional, and a lapsed
        // assignment, inactive provider or deactivated specialist removes them.
        $conn->statement('DROP POLICY IF EXISTS specialist_public_discovery ON specialists');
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

        // ── specialist_assignments: public discovery keyed on provider_id ──
        // Rekeyed from location_id to provider_id so provider-wide assignments
        // (location_id IS NULL) are discoverable. The nested read performed by
        // the specialists policy above is itself filtered by this policy, so
        // both halves must agree on the same eligibility + active-provider terms.
        $conn->statement('DROP POLICY IF EXISTS specialist_assignment_public_discovery ON specialist_assignments');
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

    /**
     * Deliberately non-destructive: reverting to the legacy provider_id/location_id
     * discovery policies would re-break public booking, so the canonical policy
     * is left in place. Schema history is not rewritten by this migration.
     */
    public function down(): void
    {
        // No-op — see class docblock. The canonical public discovery policies remain.
    }
};
