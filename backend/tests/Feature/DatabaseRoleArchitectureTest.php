<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * DatabaseRoleArchitectureTest
 *
 * Guards that the restricted application runtime role used by the `pgsql_tybuel`
 * connection is `tybuel_app` with NOBYPASSRLS / NOSUPERUSER and owns none of the
 * RLS-protected application tables.
 *
 * These assertions run against the live `tybuel` database through the exact role
 * the application uses, so a regression that points normal application traffic at
 * a superuser identity fails the build.
 *
 * The test is skipped (not failed) when the tybuel connection is unavailable,
 * mirroring OrganizationRlsIsolationTest.
 */
class DatabaseRoleArchitectureTest extends TestCase
{
    /** Restricted application runtime connection. */
    protected string $runtimeConnection = 'pgsql_tybuel';

    /** Tables protected by FORCE ROW LEVEL SECURITY. */
    private const PROTECTED_TABLES = [
        'organizations',
        'organization_memberships',
        'organization_trials',
        'providers',
        'provider_users',
        'locations',
        'bookings',
        'services',
        'customer_providers',
        'specialists',
        'specialist_assignments',
        'subscriptions',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        try {
            DB::connection($this->runtimeConnection)->getPdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped(
                'tybuel PostgreSQL connection unavailable. Error: ' . $e->getMessage()
            );
        }
    }

    /**
     * Read the role attributes of the runtime connection's current user.
     */
    private function runtimeRole(): object
    {
        return DB::connection($this->runtimeConnection)->selectOne(
            'SELECT r.rolname, r.rolsuper, r.rolbypassrls
             FROM pg_roles r
             WHERE r.rolname = current_user'
        );
    }

    #[Test]
    public function runtime_connection_authenticates_as_the_restricted_tybuel_app_role(): void
    {
        $role = $this->runtimeRole();

        $this->assertNotNull($role, 'The runtime connection must resolve to an existing role.');
        $this->assertSame('tybuel_app', $role->rolname, 'Ordinary application traffic must run as tybuel_app.');
        $this->assertFalse((bool) $role->rolsuper, 'tybuel_app must be NOSUPERUSER.');
        $this->assertFalse((bool) $role->rolbypassrls, 'tybuel_app must be NOBYPASSRLS so RLS is always enforced.');
    }

    #[Test]
    public function runtime_role_is_not_the_postgres_superuser(): void
    {
        $role = $this->runtimeRole();

        $this->assertNotSame('postgres', $role->rolname, 'The runtime connection must not be the postgres superuser.');
        $this->assertFalse((bool) $role->rolsuper, 'The runtime connection must not bypass RLS via superuser.');
    }

    #[Test]
    public function runtime_role_owns_no_protected_application_table(): void
    {
        $owned = DB::connection($this->runtimeConnection)->scalar(
            "SELECT count(*) FROM pg_tables WHERE schemaname = 'public' AND tableowner = current_user"
        );

        $this->assertEquals(0, (int) $owned, 'tybuel_app must not own any application table.');
    }

    #[Test]
    public function runtime_role_owns_none_of_the_rls_protected_tables(): void
    {
        $placeholders = implode(',', array_fill(0, count(self::PROTECTED_TABLES), '?'));

        $owned = DB::connection($this->runtimeConnection)->select(
            "SELECT tablename, tableowner FROM pg_tables
             WHERE schemaname = 'public' AND tablename IN ({$placeholders}) AND tableowner = current_user",
            self::PROTECTED_TABLES
        );

        $this->assertCount(0, $owned, 'tybuel_app must own no FORCE RLS protected table.');
    }
}
