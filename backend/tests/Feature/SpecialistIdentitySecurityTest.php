<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * SpecialistIdentitySecurityTest — Phase 1 acceptance coverage.
 *
 * Verifies the database-security foundation of the Specialist Global Identity
 * architecture directly against the `tybuel` database:
 *
 *   - identity-anchor column privileges + anchor-guard trigger (D13, corrections §1)
 *   - assignment provider immutability + staff/location consistency (D3, §6)
 *   - staff RLS (F4), provider-keyed assignment RLS (F5)
 *   - assignment-derived tenant visibility and public discovery (§3, §5)
 *   - tenant UPDATE/DELETE gating with row-freshness assertions (F18 discipline)
 *   - isolated NOLOGIN definer roles and least-privilege grants (§4)
 *   - rating maintenance through the dependency definer (D11)
 *   - both runtime connections preserving RLS/privilege behaviour
 *
 * Fixture lifecycle: seeded and cleaned on the `pgsql_tybuel_admin` maintenance
 * connection (role `tybuel_admin`, BYPASSRLS — not a superuser); assertions
 * execute on the `pgsql_tybuel` runtime connection as role `tybuel_app`
 * (NOBYPASSRLS) inside transaction-local org context.
 * All fixture rows are identifiable by the 'P1 ' name prefix or the
 * '@phase1.tybuel' email suffix.
 */
class SpecialistIdentitySecurityTest extends TestCase
{
    /** Runtime connection under test (role tybuel_app, NOBYPASSRLS). */
    protected string $rlsConnection = 'pgsql_tybuel';

    /** Admin connection for fixture setup/teardown (role tybuel_admin, BYPASSRLS — not a superuser). */
    protected string $adminConnection = 'pgsql_tybuel_admin';

    private string $orgAId;
    private string $orgBId;
    private string $providerAId;
    private string $providerA2Id;
    private string $providerBId;
    private string $locationAId;
    private string $locationBId;
    private string $staffA1Id;
    private string $staffA2Id;
    private string $staffB1Id;
    private string $serviceAId;
    private string $bookingAId;
    private string $customerId;

    // Specialists
    private string $sEligibleId;
    private string $sProviderWideId;
    private string $sTerminatedId;
    private string $sFutureId;
    private string $sExpiredId;
    private string $sNoAssignmentId;
    private string $sOtherOrgId;
    private string $sCrossOrgId;
    private string $sClaimedId;
    private string $sProbeId;

    // Assignments
    private string $aEligibleId;
    private string $aCrossOrgAId;

    /** @var string[] every specialist row created by this test */
    private array $specialistIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        try {
            DB::connection($this->rlsConnection)->getPdo();
            DB::connection($this->adminConnection)->getPdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped('tybuel PostgreSQL connections unavailable: ' . $e->getMessage());
        }

        $admin = DB::connection($this->adminConnection);
        $admin->statement('SET row_security = off');

        $typeId = $admin->table('provider_types')->value('id');
        if (!$typeId) {
            $this->markTestSkipped('No provider_types available in tybuel database.');
        }

        $this->cleanupFixtures();
        $this->seedFixtures((string) $typeId);
    }

    protected function tearDown(): void
    {
        try {
            $this->clearContext();
        } catch (\Throwable $e) {
            // connection may already be closed
        }

        $this->cleanupFixtures();

        parent::tearDown();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Context helpers (mirrors OrganizationRlsIsolationTest)
    // ─────────────────────────────────────────────────────────────────────────

    private function setOrgContext(string $orgId): void
    {
        DB::setDefaultConnection($this->rlsConnection);
        $conn = DB::connection($this->rlsConnection);

        if ($conn->transactionLevel() === 0) {
            $conn->beginTransaction();
        }

        $conn->statement(
            "SELECT set_config('app.current_organization_id', ?, true)",
            [$orgId]
        );
    }

    private function clearContext(): void
    {
        $conn = DB::connection($this->rlsConnection);
        if ($conn->transactionLevel() > 0) {
            $conn->statement("SELECT set_config('app.current_organization_id', '', true)");
            $conn->commit();
        }
    }

    /**
     * Run an operation expected to fail with a SQL error containing $needle.
     *
     * Wrapped in a (savepoint) transaction so the connection stays usable
     * afterwards — PostgreSQL aborts the transaction on error, and several
     * tests need to keep asserting on the same connection (F18 discipline:
     * "no exception" and "row updated" are different claims).
     */
    private function expectQueryError(string $needle, callable $operation, ?string $connection = null): void
    {
        $conn = DB::connection($connection ?? $this->rlsConnection);

        try {
            $conn->transaction($operation);
            $this->fail("Expected query error containing '{$needle}', but the operation succeeded.");
        } catch (QueryException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    private function rls(): \Illuminate\Database\Connection
    {
        return DB::connection($this->rlsConnection);
    }

    private function admin(): \Illuminate\Database\Connection
    {
        return DB::connection($this->adminConnection);
    }

    private function visibleSpecialistIds(): array
    {
        return $this->rls()->table('specialists')->pluck('id')->all();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Fixtures
    // ─────────────────────────────────────────────────────────────────────────

    private function seedFixtures(string $providerTypeId): void
    {
        $admin = $this->admin();
        $rand = Str::random(8);

        // Users + Organizations + Memberships
        $this->ownerAId = $admin->table('users')->insertGetId([
            'name' => 'P1 Owner A',
            'email' => "p1-owner-a-{$rand}@phase1.tybuel",
            'password' => bcrypt('secret'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->ownerBId = $admin->table('users')->insertGetId([
            'name' => 'P1 Owner B',
            'email' => "p1-owner-b-{$rand}@phase1.tybuel",
            'password' => bcrypt('secret'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->orgAId = (string) Str::uuid();
        $this->orgBId = (string) Str::uuid();

        foreach ([
            [$this->orgAId, 'P1 Org Alpha', $this->ownerAId],
            [$this->orgBId, 'P1 Org Beta', $this->ownerBId],
        ] as [$orgId, $orgName, $ownerId]) {
            $admin->table('organizations')->insert([
                'id' => $orgId,
                'name' => $orgName,
                'slug' => strtolower($orgName) . '-' . $rand,
                'type' => 'business',
                'status' => 'active',
                'owner_user_id' => $ownerId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $admin->table('organization_memberships')->insert([
                'id' => (string) Str::uuid(),
                'organization_id' => $orgId,
                'user_id' => $ownerId,
                'role' => 'org_owner',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Providers: A and A2 in Org A, B in Org B (all active)
        $this->providerAId = $this->seedProvider($this->orgAId, 'P1 Provider A', $providerTypeId, $rand);
        $this->providerA2Id = $this->seedProvider($this->orgAId, 'P1 Provider A2', $providerTypeId, $rand);
        $this->providerBId = $this->seedProvider($this->orgBId, 'P1 Provider B', $providerTypeId, $rand);

        // Locations
        $this->locationAId = $this->seedLocation($this->providerAId, 'P1 Loc A', $rand . '-a');
        $this->locationBId = $this->seedLocation($this->providerBId, 'P1 Loc B', $rand . '-b');

        // Staff: A1 → provider A, A2 → provider A2 (same org), B1 → provider B
        $this->staffA1Id = $this->seedStaff($this->providerAId, 'P1 Staff A1');
        $this->staffA2Id = $this->seedStaff($this->providerA2Id, 'P1 Staff A2');
        $this->staffB1Id = $this->seedStaff($this->providerBId, 'P1 Staff B1');

        // Service + booking + customer (rating-trigger fixtures)
        $this->serviceAId = (string) Str::uuid();
        $admin->table('services')->insert([
            'id' => $this->serviceAId,
            'provider_id' => $this->providerAId,
            'name' => 'P1 Service',
            'price' => 100,
            'duration' => 30,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->customerId = (string) Str::uuid();
        $admin->table('customers')->insert([
            'id' => $this->customerId,
            'name' => 'P1 Customer',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->bookingAId = (string) Str::uuid();
        $admin->table('bookings')->insert([
            'id' => $this->bookingAId,
            'provider_id' => $this->providerAId,
            'service_id' => $this->serviceAId,
            'date' => now()->toDateString(),
            'time' => '10:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Specialists (names carry the 'P1 ' prefix used by cleanup)
        $past = now()->subDays(10)->toDateString();
        $future = now()->addDay()->toDateString();
        $expired = now()->subDay()->toDateString();

        // Eligible, legacy provider_id populated (mirrors testspecialist 01)
        $this->sEligibleId = $this->seedSpecialist('P1 Eligible', $this->providerAId);
        $this->aEligibleId = $this->seedAssignment(
            $this->sEligibleId, $this->providerAId, $this->locationAId, 'ACTIVE', $past
        );

        // Provider-wide assignment (location_id NULL) with lowercase status (F16)
        $this->sProviderWideId = $this->seedSpecialist('P1 ProviderWide', null);
        $this->seedAssignment(
            $this->sProviderWideId, $this->providerAId, null, 'active', $past
        );

        // Lapsed membership states
        $this->sTerminatedId = $this->seedSpecialist('P1 Terminated', $this->providerAId);
        $this->seedAssignment(
            $this->sTerminatedId, $this->providerAId, $this->locationAId, 'TERMINATED', $past
        );

        $this->sFutureId = $this->seedSpecialist('P1 Future', $this->providerAId);
        $this->seedAssignment(
            $this->sFutureId, $this->providerAId, $this->locationAId, 'ACTIVE', $future
        );

        $this->sExpiredId = $this->seedSpecialist('P1 Expired', $this->providerAId);
        $this->seedAssignment(
            $this->sExpiredId, $this->providerAId, $this->locationAId, 'ACTIVE', $past, $expired
        );

        // No assignment at all
        $this->sNoAssignmentId = $this->seedSpecialist('P1 NoAssignment', $this->providerAId);

        // Assignment only in Org B
        $this->sOtherOrgId = $this->seedSpecialist('P1 OtherOrg', $this->providerBId);
        $this->seedAssignment(
            $this->sOtherOrgId, $this->providerBId, $this->locationBId, 'ACTIVE', $past
        );

        // Eligible assignments in BOTH Org A and Org B (cross-tenant delete guard)
        $this->sCrossOrgId = $this->seedSpecialist('P1 CrossOrg', null);
        $this->aCrossOrgAId = $this->seedAssignment(
            $this->sCrossOrgId, $this->providerAId, $this->locationAId, 'ACTIVE', $past
        );
        $this->seedAssignment(
            $this->sCrossOrgId, $this->providerBId, $this->locationBId, 'ACTIVE', $past
        );

        // Claimed specialist (SpecialistAccount exists → tenant edit/delete denied)
        $this->sClaimedId = $this->seedSpecialist('P1 Claimed', $this->providerAId);
        $this->seedAssignment(
            $this->sClaimedId, $this->providerAId, $this->locationAId, 'ACTIVE', $past
        );
        $admin->table('specialist_accounts')->insert([
            'id' => (string) Str::uuid(),
            'specialist_id' => $this->sClaimedId,
            'email' => "p1-claimed-{$rand}@phase1.tybuel",
            'password' => bcrypt('secret'),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Bare specialist for INSERT probes (no assignment)
        $this->sProbeId = $this->seedSpecialist('P1 Probe', null);
    }

    private function seedProvider(string $orgId, string $name, string $typeId, string $rand): string
    {
        $id = (string) Str::uuid();
        $this->admin()->table('providers')->insert([
            'id' => $id,
            'organization_id' => $orgId,
            'provider_type_id' => $typeId,
            'display_name' => $name,
            'slug' => strtolower(str_replace(' ', '-', $name)) . '-' . $rand,
            'status' => 'active',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function seedLocation(string $providerId, string $name, string $slug): string
    {
        $id = (string) Str::uuid();
        $this->admin()->table('locations')->insert([
            'id' => $id,
            'provider_id' => $providerId,
            'name' => $name,
            'slug' => 'p1-' . $slug,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function seedStaff(string $providerId, string $name): string
    {
        $id = (string) Str::uuid();
        $this->admin()->table('staff')->insert([
            'id' => $id,
            'provider_id' => $providerId,
            'name' => $name,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function seedSpecialist(string $name, ?string $providerId, ?string $email = null): string
    {
        $id = (string) Str::uuid();
        $this->admin()->table('specialists')->insert([
            'id' => $id,
            'name' => $name,
            'provider_id' => $providerId,
            'email' => $email,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->specialistIds[] = $id;

        return $id;
    }

    private function seedAssignment(
        string $specialistId,
        string $providerId,
        ?string $locationId,
        string $status,
        string $startsAt,
        ?string $endsAt = null
    ): string {
        $id = (string) Str::uuid();
        $this->admin()->table('specialist_assignments')->insert([
            'id' => $id,
            'specialist_id' => $specialistId,
            'provider_id' => $providerId,
            'location_id' => $locationId,
            'role' => 'SPECIALIST',
            'employment_type' => 'EMPLOYEE',
            'status' => $status,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'is_primary' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function cleanupFixtures(): void
    {
        try {
            $admin = $this->admin();
            $admin->statement('SET row_security = off');

            $orgFilter = "
                organization_id IN (
                    SELECT id FROM organizations WHERE owner_user_id IN (
                        SELECT id FROM users WHERE email LIKE '%@phase1.tybuel'
                    )
                )
            ";

            $admin->statement("DELETE FROM reviews WHERE specialist_id IN (SELECT id FROM specialists WHERE name LIKE 'P1 %')");
            $admin->statement("DELETE FROM specialist_assignments WHERE specialist_id IN (SELECT id FROM specialists WHERE name LIKE 'P1 %')");
            $admin->statement("DELETE FROM specialist_accounts WHERE specialist_id IN (SELECT id FROM specialists WHERE name LIKE 'P1 %')");
            $admin->statement("DELETE FROM specialists WHERE name LIKE 'P1 %'");
            $admin->statement("DELETE FROM staff WHERE provider_id IN (SELECT id FROM providers WHERE {$orgFilter})");
            $admin->statement("DELETE FROM bookings WHERE provider_id IN (SELECT id FROM providers WHERE {$orgFilter})");
            $admin->statement("DELETE FROM services WHERE provider_id IN (SELECT id FROM providers WHERE {$orgFilter})");
            $admin->statement("DELETE FROM locations WHERE provider_id IN (SELECT id FROM providers WHERE {$orgFilter})");
            $admin->statement("DELETE FROM customer_providers WHERE provider_id IN (SELECT id FROM providers WHERE {$orgFilter})");
            $admin->statement("DELETE FROM providers WHERE {$orgFilter}");
            $admin->statement("
                DELETE FROM organization_memberships
                 WHERE {$orgFilter}
                    OR user_id IN (SELECT id FROM users WHERE email LIKE '%@phase1.tybuel')
            ");
            $admin->statement("DELETE FROM organizations WHERE owner_user_id IN (SELECT id FROM users WHERE email LIKE '%@phase1.tybuel')");
            $admin->statement("DELETE FROM users WHERE email LIKE '%@phase1.tybuel'");
            $admin->statement("DELETE FROM customers WHERE name = 'P1 Customer'");
        } catch (\Throwable $e) {
            // best-effort cleanup; stale rows are re-seeded deterministically by name
        }
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 1. IDENTITY-ANCHOR COLUMN PRIVILEGES
    // ═══════════════════════════════════════════════════════════════════════

    #[Test]
    public function anchor_columns_are_not_updatable_by_the_application_role(): void
    {
        $locked = ['id', 'email', 'created_at', 'rating', 'review_count', 'is_verified', 'verified_at'];
        $allowed = ['name', 'bio', 'handle', 'provider_id', 'verification_status', 'work_preference', 'phone'];

        foreach ($locked as $column) {
            $this->assertFalse(
                $this->columnUpdatable('tybuel_app', $column),
                "tybuel_app must not hold UPDATE on specialists.{$column}"
            );
        }

        foreach ($allowed as $column) {
            $this->assertTrue(
                $this->columnUpdatable('tybuel_app', $column),
                "tybuel_app must retain UPDATE on profile column specialists.{$column}"
            );
        }

        // Functional proof: the write fails on the column privilege, before RLS,
        // without context. PostgreSQL reports column-level UPDATE denials as
        // "permission denied for table <table>" (the column name is not in the
        // primary message) — the per-column state is proven above.
        $this->expectQueryError('permission denied for table specialists', fn () => $this->rls()->statement(
            "UPDATE specialists SET email = 'anchor-probe@invalid.test' WHERE id = ?",
            [$this->sEligibleId]
        ));
        $this->expectQueryError('permission denied for table specialists', fn () => $this->rls()->statement(
            'UPDATE specialists SET rating = 5 WHERE id = ?',
            [$this->sEligibleId]
        ));
        $this->expectQueryError('permission denied for table specialists', fn () => $this->rls()->statement(
            'UPDATE specialists SET is_verified = true WHERE id = ?',
            [$this->sEligibleId]
        ));

        // The connection remains usable and the row is untouched (F18 discipline).
        $row = $this->admin()->table('specialists')->where('id', $this->sEligibleId)->first();
        $this->assertNull($row->email, 'email must be unchanged after denied attempts');
        $this->assertEquals(0, (float) $row->rating);
    }

    #[Test]
    public function anchor_guard_trigger_blocks_changes_even_for_superusers(): void
    {
        // The trigger is SECURITY INVOKER but fires for every role — including
        // the superuser connection — so a future grant drift cannot reopen it.
        $this->expectQueryError(
            'specialist email is immutable',
            fn () => $this->admin()->statement(
                "UPDATE specialists SET email = 'probe@invalid.test' WHERE id = ?",
                [$this->sEligibleId]
            ),
            $this->adminConnection
        );

        // handle: settable exactly once from NULL, then frozen.
        $probeId = $this->seedSpecialist('P1 HandleProbe', null);
        $this->admin()->statement(
            'UPDATE specialists SET handle = ? WHERE id = ?',
            ['p1-handle-once', $probeId]
        );
        $this->expectQueryError(
            'handle is immutable once set',
            fn () => $this->admin()->statement(
                'UPDATE specialists SET handle = ? WHERE id = ?',
                ['p1-handle-changed', $probeId]
            ),
            $this->adminConnection
        );

        // Platform attestations are frozen too.
        $this->expectQueryError(
            'verification attestation is immutable',
            fn () => $this->admin()->statement(
                'UPDATE specialists SET is_verified = true WHERE id = ?',
                [$this->sEligibleId]
            ),
            $this->adminConnection
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 2. ASSIGNMENT INTEGRITY TRIGGER (D3 / correction §6)
    // ═══════════════════════════════════════════════════════════════════════

    #[Test]
    public function assignment_provider_id_is_immutable_for_application_role(): void
    {
        $this->setOrgContext($this->orgAId);

        // Same-org repoint is blocked for tybuel_app — the trigger is the only
        // layer that can compare OLD vs NEW.
        $this->expectQueryError('provider_id is immutable', fn () => $this->rls()->statement(
            'UPDATE specialist_assignments SET provider_id = ? WHERE id = ?',
            [$this->providerA2Id, $this->aEligibleId]
        ));

        // Cross-org repoint is blocked the same way.
        $this->expectQueryError('provider_id is immutable', fn () => $this->rls()->statement(
            'UPDATE specialist_assignments SET provider_id = ? WHERE id = ?',
            [$this->providerBId, $this->aEligibleId]
        ));

        // Row untouched (freshness).
        $providerId = $this->admin()
            ->table('specialist_assignments')
            ->where('id', $this->aEligibleId)
            ->value('provider_id');
        $this->assertSame($this->providerAId, $providerId, 'assignment provider_id must be unchanged');

        // The administrative application connection (tybuel_admin) is BYPASSRLS
        // but NOT a superuser, so it is bound by the same immutability guard as
        // tybuel_app — the maintenance repoint exemption is reserved for the
        // `postgres` superuser only.
        $probeAssignmentId = $this->seedAssignment(
            $this->sProbeId, $this->providerAId, null, 'ACTIVE', now()->toDateString()
        );
        $this->expectQueryError(
            'provider_id is immutable',
            fn () => $this->admin()->statement(
                'UPDATE specialist_assignments SET provider_id = ? WHERE id = ?',
                [$this->providerA2Id, $probeAssignmentId]
            ),
            $this->adminConnection
        );
        $this->assertSame(
            $this->providerAId,
            (string) $this->admin()->table('specialist_assignments')->where('id', $probeAssignmentId)->value('provider_id'),
            'tybuel_admin must not be able to repoint assignment provider_id'
        );

        // The exemption remains keyed on rolsuper, and `postgres` remains the
        // superuser that retains the exceptional maintenance repoint capability.
        $exemption = $this->admin()->selectOne(
            "SELECT pg_get_functiondef(p.oid) AS def
               FROM pg_proc p
               JOIN pg_namespace n ON n.oid = p.pronamespace
              WHERE n.nspname = 'public' AND p.proname = 'enforce_assignment_integrity'"
        );
        $this->assertNotNull($exemption, 'enforce_assignment_integrity() must exist');
        $this->assertStringContainsString('rolsuper', $exemption->def, 'the repoint exemption must stay keyed on rolsuper');
        $this->assertEquals(
            1,
            (int) $this->admin()->selectOne("SELECT rolsuper FROM pg_roles WHERE rolname = 'postgres'")->rolsuper,
            'postgres must remain the superuser holding the maintenance repoint capability'
        );
    }

    #[Test]
    public function assignment_staff_and_location_must_belong_to_the_provider(): void
    {
        $this->setOrgContext($this->orgAId);

        // Location from another provider (same org) — context-independent check.
        $this->expectQueryError('location_id does not belong to provider_id', fn () => $this->rls()->statement(
            'INSERT INTO specialist_assignments
                (id, specialist_id, provider_id, location_id, role, employment_type, status, starts_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, \'SPECIALIST\', \'EMPLOYEE\', \'ACTIVE\', ?, now(), now())',
            [(string) Str::uuid(), $this->sProbeId, $this->providerAId, $this->locationBId, now()->toDateString()]
        ));

        // Staff from another provider of the SAME org — proves provider-level
        // consistency independent of tenant isolation (staffA2 is visible to org A).
        $this->expectQueryError('staff_id does not belong to provider_id', fn () => $this->rls()->statement(
            'INSERT INTO specialist_assignments
                (id, specialist_id, provider_id, location_id, staff_id, role, employment_type, status, starts_at, created_at, updated_at)
             VALUES (?, ?, ?, NULL, ?, \'SPECIALIST\', \'EMPLOYEE\', \'ACTIVE\', ?, now(), now())',
            [(string) Str::uuid(), $this->sProbeId, $this->providerAId, $this->staffA2Id, now()->toDateString()]
        ));

        // Positive control: consistent row is accepted and persists (freshness).
        $validId = (string) Str::uuid();
        $this->rls()->statement(
            'INSERT INTO specialist_assignments
                (id, specialist_id, provider_id, location_id, staff_id, role, employment_type, status, starts_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, \'SPECIALIST\', \'EMPLOYEE\', \'ACTIVE\', ?, now(), now())',
            [$validId, $this->sProbeId, $this->providerAId, $this->locationAId, $this->staffA1Id, now()->toDateString()]
        );

        // Read back on the SAME RLS connection: the insert is inside the open
        // org-context transaction and is invisible to the admin connection
        // until commit (cross-connection reads only observe committed data).
        $stored = $this->rls()->table('specialist_assignments')->where('id', $validId)->first();
        $this->assertNotNull($stored, 'consistent assignment must be persisted');
        $this->assertSame($this->staffA1Id, (string) $stored->staff_id);
        $this->assertSame($this->locationAId, (string) $stored->location_id);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 3. STAFF RLS (F4 — previously none)
    // ═══════════════════════════════════════════════════════════════════════

    #[Test]
    public function staff_table_is_rls_enabled_and_tenant_isolated(): void
    {
        $info = $this->admin()->selectOne(
            "SELECT c.relrowsecurity AS rls, c.relforcerowsecurity AS force
               FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
              WHERE n.nspname = 'public' AND c.relname = 'staff'"
        );
        $this->assertEquals(1, (int) $info->rls, 'staff must have RLS enabled');
        $this->assertEquals(1, (int) $info->force, 'staff must have FORCE RLS');

        $this->setOrgContext($this->orgAId);
        $staffIds = $this->rls()->table('staff')->pluck('id')->all();
        $this->assertContains($this->staffA1Id, $staffIds, 'org A sees its own staff');
        $this->assertContains($this->staffA2Id, $staffIds, 'org A sees staff of its second provider');
        $this->assertNotContains($this->staffB1Id, $staffIds, 'org A must not see org B staff');

        // Cross-org staff insert is rejected by WITH CHECK.
        $this->expectQueryError('row-level security policy for table "staff"', fn () => $this->rls()->statement(
            'INSERT INTO staff (id, provider_id, name, active, created_at, updated_at)
             VALUES (?, ?, \'P1 Intruder\', true, now(), now())',
            [(string) Str::uuid(), $this->providerBId]
        ));

        // No org context → no visibility (no public policy on staff).
        $this->clearContext();
        $this->assertSame(
            0,
            (int) $this->rls()->table('staff')->count(),
            'staff must be invisible without org context'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 4. PROVIDER-KEYED ASSIGNMENT RLS (F5 — provider-wide rows)
    // ═══════════════════════════════════════════════════════════════════════

    #[Test]
    public function provider_wide_assignments_are_manageable_under_org_context(): void
    {
        $this->setOrgContext($this->orgAId);

        // INSERT with location_id NULL — rejected by the old location-keyed
        // policy (NULL IN (…) never evaluates TRUE), accepted now.
        $id = (string) Str::uuid();
        $this->rls()->statement(
            'INSERT INTO specialist_assignments
                (id, specialist_id, provider_id, location_id, role, employment_type, status, starts_at, created_at, updated_at)
             VALUES (?, ?, ?, NULL, \'SPECIALIST\', \'EMPLOYEE\', \'ACTIVE\', ?, now(), now())',
            [$id, $this->sProbeId, $this->providerAId, now()->toDateString()]
        );

        // Same-connection read-back: the insert is uncommitted inside the open
        // org-context transaction and not yet visible to the admin connection.
        $stored = $this->rls()->table('specialist_assignments')->where('id', $id)->first();
        $this->assertNotNull($stored, 'provider-wide assignment must be persisted');
        $this->assertNull($stored->location_id);

        // UPDATE of the provider-wide row also works and actually changes it.
        $affected = $this->rls()->affectingStatement(
            "UPDATE specialist_assignments SET role = 'LEAD' WHERE id = ?",
            [$id]
        );
        $this->assertSame(1, $affected, 'provider-wide assignment must be updatable');
        $this->assertSame(
            'LEAD',
            (string) $this->rls()->table('specialist_assignments')->where('id', $id)->value('role'),
            'role must be changed after the UPDATE (F18 freshness)'
        );

        // The seeded provider-wide assignment (sProviderWide) is likewise editable.
        $affected = $this->rls()->affectingStatement(
            "UPDATE specialist_assignments SET notes = 'p1-note' WHERE specialist_id = ?",
            [$this->sProviderWideId]
        );
        $this->assertSame(1, $affected);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 5. ASSIGNMENT-DERIVED TENANT VISIBILITY (§3)
    // ═══════════════════════════════════════════════════════════════════════

    #[Test]
    public function tenant_specialist_visibility_requires_an_eligible_assignment(): void
    {
        $this->setOrgContext($this->orgAId);
        $visible = $this->visibleSpecialistIds();

        // Visible: eligible membership into org A — regardless of legacy provider_id
        $this->assertContains($this->sEligibleId, $visible, 'eligible assignment → visible');
        $this->assertContains($this->sProviderWideId, $visible, 'provider_id NULL + eligible assignment → visible (F5/F-adjacent)');
        $this->assertContains($this->sCrossOrgId, $visible, 'assignment into org A → visible');
        $this->assertContains($this->sClaimedId, $visible, 'claimed specialists stay visible to their tenant');

        // Not visible: membership lifecycle or wrong tenant
        $this->assertNotContains($this->sTerminatedId, $visible, 'TERMINATED → hidden');
        $this->assertNotContains($this->sFutureId, $visible, 'starts_at in the future → hidden');
        $this->assertNotContains($this->sExpiredId, $visible, 'ends_at in the past → hidden');
        $this->assertNotContains($this->sNoAssignmentId, $visible, 'no assignment → hidden');
        $this->assertNotContains($this->sProbeId, $visible, 'no assignment → hidden');
        $this->assertNotContains($this->sOtherOrgId, $visible, 'assignment only in org B → hidden from org A');
    }

    #[Test]
    public function assignment_revocation_removes_visibility_on_the_next_statement(): void
    {
        $this->setOrgContext($this->orgAId);
        $this->assertContains($this->sEligibleId, $this->visibleSpecialistIds(), 'precondition: visible');

        // Revoke membership (admin, separate connection).
        $this->admin()->statement(
            "UPDATE specialist_assignments SET status = 'TERMINATED' WHERE id = ?",
            [$this->aEligibleId]
        );

        // READ COMMITTED: the next statement takes a fresh snapshot.
        $this->assertNotContains(
            $this->sEligibleId,
            $this->visibleSpecialistIds(),
            'terminated assignment must remove tenant visibility immediately'
        );

        // Reactivate, then move the start date into the future.
        $this->admin()->statement(
            "UPDATE specialist_assignments SET status = 'ACTIVE', starts_at = ? WHERE id = ?",
            [now()->addDays(3)->toDateString(), $this->aEligibleId]
        );
        $this->assertNotContains(
            $this->sEligibleId,
            $this->visibleSpecialistIds(),
            'future-dated assignment must be hidden'
        );

        // Restore the window → visible again (proves the date term, not caching).
        $this->admin()->statement(
            "UPDATE specialist_assignments SET starts_at = ? WHERE id = ?",
            [now()->subDays(10)->toDateString(), $this->aEligibleId]
        );
        $this->assertContains(
            $this->sEligibleId,
            $this->visibleSpecialistIds(),
            'restored eligibility must restore visibility'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 6. TENANT UPDATE — eligibility, claim state, freshness (F18)
    // ═══════════════════════════════════════════════════════════════════════

    #[Test]
    public function tenant_update_requires_eligible_assignment_and_unclaimed_state(): void
    {
        $this->setOrgContext($this->orgAId);

        // Positive: unclaimed + eligible → row actually changes.
        $affected = $this->rls()->affectingStatement(
            "UPDATE specialists SET bio = 'p1-tenant-edit' WHERE id = ?",
            [$this->sEligibleId]
        );
        $this->assertSame(1, $affected, 'eligible unclaimed specialist must be editable');
        $this->assertSame(
            'p1-tenant-edit',
            (string) $this->rls()->table('specialists')->where('id', $this->sEligibleId)->value('bio'),
            'bio must be persisted after the UPDATE (F18 freshness)'
        );

        // Claimed → 0 rows (silent by design; asserted explicitly per F18).
        $affected = $this->rls()->affectingStatement(
            "UPDATE specialists SET bio = 'should-not-apply' WHERE id = ?",
            [$this->sClaimedId]
        );
        $this->assertSame(0, $affected, 'claimed specialists are not tenant-editable');
        $this->assertNotSame(
            'should-not-apply',
            (string) $this->admin()->table('specialists')->where('id', $this->sClaimedId)->value('bio'),
            'claimed specialist bio must be unchanged'
        );

        // No eligible assignment → 0 rows.
        $affected = $this->rls()->affectingStatement(
            "UPDATE specialists SET bio = 'should-not-apply' WHERE id = ?",
            [$this->sNoAssignmentId]
        );
        $this->assertSame(0, $affected, 'specialist without eligible assignment is not tenant-editable');

        // Terminated membership → 0 rows.
        $affected = $this->rls()->affectingStatement(
            "UPDATE specialists SET bio = 'should-not-apply' WHERE id = ?",
            [$this->sTerminatedId]
        );
        $this->assertSame(0, $affected, 'terminated membership grants no edit rights');

        // WITH CHECK: a tenant cannot repoint provider_id cross-org while editing.
        $this->expectQueryError('row-level security policy for table "specialists"', fn () => $this->rls()->statement(
            'UPDATE specialists SET provider_id = ? WHERE id = ?',
            [$this->providerBId, $this->sEligibleId]
        ));
        $this->assertSame(
            $this->providerAId,
            (string) $this->admin()->table('specialists')->where('id', $this->sEligibleId)->value('provider_id'),
            'provider_id must be unchanged after denied repoint'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 7. TENANT DELETE — claim state + cross-tenant dependency guard (§4)
    // ═══════════════════════════════════════════════════════════════════════

    #[Test]
    public function tenant_delete_is_limited_to_unclaimed_specialists_without_cross_tenant_dependencies(): void
    {
        $this->setOrgContext($this->orgAId);

        // Claimed → 0 rows.
        $affected = $this->rls()->affectingStatement(
            'DELETE FROM specialists WHERE id = ?',
            [$this->sClaimedId]
        );
        $this->assertSame(0, $affected, 'claimed specialists must not be tenant-deleted');
        $this->assertNotNull($this->admin()->table('specialists')->find($this->sClaimedId));

        // Assignment only in org B → invisible to org A's USING → 0 rows.
        $affected = $this->rls()->affectingStatement(
            'DELETE FROM specialists WHERE id = ?',
            [$this->sOtherOrgId]
        );
        $this->assertSame(0, $affected, 'org A must not delete an org B identity');
        $this->assertNotNull($this->admin()->table('specialists')->find($this->sOtherOrgId));

        // Eligible in org A BUT also referenced by org B → definer check blocks
        // (an ordinary subquery would be masked by assignment RLS and miss org B).
        $affected = $this->rls()->affectingStatement(
            'DELETE FROM specialists WHERE id = ?',
            [$this->sCrossOrgId]
        );
        $this->assertSame(0, $affected, 'cross-tenant dependencies must block deletion');
        $this->assertNotNull($this->admin()->table('specialists')->find($this->sCrossOrgId));
        $orgBAssignmentExists = $this->admin()->table('specialist_assignments')
            ->where('specialist_id', $this->sCrossOrgId)
            ->where('provider_id', $this->providerBId)
            ->exists();
        $this->assertTrue($orgBAssignmentExists, 'org B assignment row must survive');

        // Unclaimed + eligible + org-A-only → deleted, assignments cascade.
        $affected = $this->rls()->affectingStatement(
            'DELETE FROM specialists WHERE id = ?',
            [$this->sEligibleId]
        );
        $this->assertSame(1, $affected, 'tenant must be able to delete its own unclaimed identity');
        // Same-connection read-back: the delete is uncommitted inside the open
        // org-context transaction, so only this connection observes it.
        $this->assertNull($this->rls()->table('specialists')->find($this->sEligibleId), 'row must be gone (freshness)');
        $this->assertSame(
            0,
            (int) $this->rls()->table('specialist_assignments')
                ->where('specialist_id', $this->sEligibleId)
                ->count(),
            'own assignments must cascade with the identity'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 8. PUBLIC DISCOVERY — assignment-derived (correction §5)
    // ═══════════════════════════════════════════════════════════════════════

    #[Test]
    public function public_discovery_is_derived_from_eligible_assignments_not_provider_id(): void
    {
        // No org context → public policies apply.
        $visible = $this->visibleSpecialistIds();

        $this->assertContains($this->sEligibleId, $visible, 'eligible + active provider → public');
        $this->assertContains($this->sProviderWideId, $visible, 'provider_id NULL does not hide (goal)');
        $this->assertContains($this->sOtherOrgId, $visible, 'public discovery is global across tenants');

        $this->assertNotContains($this->sTerminatedId, $visible, 'TERMINATED → not public');
        $this->assertNotContains($this->sFutureId, $visible, 'future-dated → not public');
        $this->assertNotContains($this->sExpiredId, $visible, 'expired → not public');
        $this->assertNotContains($this->sNoAssignmentId, $visible, 'assignment-less → not public');
        $this->assertNotContains($this->sProbeId, $visible, 'assignment-less → not public');

        // Deactivating the provider removes its professionals.
        $this->admin()->table('providers')->where('id', $this->providerAId)->update(['active' => false]);
        $visible = $this->visibleSpecialistIds();
        $this->assertNotContains($this->sEligibleId, $visible, 'inactive provider → not public');
        $this->assertNotContains($this->sProviderWideId, $visible, 'inactive provider → not public');
        $this->assertContains($this->sOtherOrgId, $visible, 'other tenant unaffected');

        // Restore provider, deactivate the specialist instead.
        $this->admin()->table('providers')->where('id', $this->providerAId)->update(['active' => true]);
        $this->admin()->table('specialists')->where('id', $this->sEligibleId)->update(['active' => false]);
        $this->assertNotContains(
            $this->sEligibleId,
            $this->visibleSpecialistIds(),
            'specialist.active = false → not public'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 9. SPECIALIST INSERT GATING (F14 closure — no guest insert)
    // ═══════════════════════════════════════════════════════════════════════

    #[Test]
    public function specialist_insert_requires_tenant_context_and_stays_in_org(): void
    {
        $this->setOrgContext($this->orgAId);

        // Tenant creation with provider_id NULL is allowed (identity precedes workspace).
        $id = (string) Str::uuid();
        $this->rls()->statement(
            'INSERT INTO specialists (id, name, provider_id, active, created_at, updated_at)
             VALUES (?, \'P1 TenantCreated\', NULL, true, now(), now())',
            [$id]
        );
        // This row has no assignment, so the tenant SELECT policy cannot see it
        // from inside the open transaction either — commit so the admin
        // connection can verify persistence, then re-establish org context for
        // the remaining checks.
        $this->rls()->commit();
        $this->assertNotNull(
            $this->admin()->table('specialists')->find($id),
            'tenant insert with NULL provider_id must persist'
        );
        $this->setOrgContext($this->orgAId);

        // Tenant cannot plant a cross-org provider_id.
        $this->expectQueryError('row-level security policy for table "specialists"', fn () => $this->rls()->statement(
            'INSERT INTO specialists (id, name, provider_id, active, created_at, updated_at)
             VALUES (?, \'P1 CrossOrgPlant\', ?, true, now(), now())',
            [(string) Str::uuid(), $this->providerBId]
        ));

        // No org context → no INSERT policy matches (the rejected guest-insert
        // policy is gone; unauthenticated creation must go through the
        // SECURITY DEFINER registration function in Phase 3).
        $this->clearContext();
        $this->expectQueryError('row-level security policy for table "specialists"', fn () => $this->rls()->statement(
            'INSERT INTO specialists (id, name, active, created_at, updated_at)
             VALUES (?, \'P1 Contextless\', true, now(), now())',
            [(string) Str::uuid()]
        ));
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 10. DEFINER ROLE ISOLATION + LEAST PRIVILEGE (§4)
    // ═══════════════════════════════════════════════════════════════════════

    #[Test]
    public function definer_roles_cannot_be_acquired_by_the_application_role(): void
    {
        $admin = $this->admin();

        // Role attributes
        foreach (['tybuel_register_definer', 'tybuel_dependency_definer'] as $role) {
            $row = $admin->selectOne(
                'SELECT rolcanlogin, rolbypassrls, rolsuper, rolcreatedb, rolcreaterole
                   FROM pg_roles WHERE rolname = ?',
                [$role]
            );
            $this->assertNotNull($row, "{$role} must exist");
            $this->assertEquals(0, (int) $row->rolcanlogin, "{$role} must be NOLOGIN");
            $this->assertEquals(1, (int) $row->rolbypassrls, "{$role} needs BYPASSRLS for definer duties");
            $this->assertEquals(0, (int) $row->rolsuper, "{$role} must not be superuser");
            $this->assertEquals(0, (int) $row->rolcreatedb);
            $this->assertEquals(0, (int) $row->rolcreaterole);

            $this->assertEquals(
                0,
                (int) $admin->selectOne(
                    "SELECT has_schema_privilege(?, 'public', 'CREATE') AS ok",
                    [$role]
                )->ok,
                "{$role} must not hold CREATE on schema public"
            );
        }

        // No membership in either direction — tybuel_app can never SET ROLE into
        // a definer role, and definer roles inherit nothing from the app role.
        $memberships = $admin->select(
            "SELECT pg_get_userbyid(m.member) AS member, pg_get_userbyid(m.roleid) AS role
               FROM pg_auth_members m
              WHERE pg_get_userbyid(m.member) IN ('tybuel_app', 'tybuel_register_definer', 'tybuel_dependency_definer')
                 OR pg_get_userbyid(m.roleid) IN ('tybuel_app', 'tybuel_register_definer', 'tybuel_dependency_definer')"
        );
        $this->assertSame([], $memberships, 'no role membership may exist among identity roles');

        // Neither definer role may use any sequence (PKs are UUIDs written by
        // the functions themselves; a sequence grant would enable identity
        // manipulation through future serial columns).
        $sequenceGrants = (int) $admin->selectOne(
            "SELECT count(*) AS c
               FROM pg_class c
               JOIN pg_namespace n ON n.oid = c.relnamespace
              WHERE c.relkind = 'S'
                AND n.nspname NOT LIKE 'pg_%'
                AND (
                    has_sequence_privilege('tybuel_register_definer', c.oid, 'USAGE')
                    OR has_sequence_privilege('tybuel_dependency_definer', c.oid, 'USAGE')
                )"
        )->c;
        $this->assertSame(0, $sequenceGrants, 'definer roles must hold no sequence USAGE');

        // The application role keeps NOBYPASSRLS.
        $app = $admin->selectOne(
            'SELECT rolbypassrls, rolsuper FROM pg_roles WHERE rolname = \'tybuel_app\''
        );
        $this->assertEquals(0, (int) $app->rolbypassrls, 'tybuel_app must remain NOBYPASSRLS');
        $this->assertEquals(0, (int) $app->rolsuper);
    }

    #[Test]
    public function definer_role_table_privileges_are_least_privilege(): void
    {
        $admin = $this->admin();

        // Role A — registration/claim: identity INSERT+SELECT only.
        $roleA = [
            ['specialists', 'INSERT', true],
            ['specialists', 'SELECT', true],
            ['specialists', 'UPDATE', false],
            ['specialists', 'DELETE', false],
            ['specialist_accounts', 'INSERT', true],
            ['specialist_accounts', 'SELECT', true],
            ['specialist_accounts', 'UPDATE', false],
            ['specialist_accounts', 'DELETE', false],
            ['users', 'SELECT', true],
            ['users', 'INSERT', false],
            ['users', 'UPDATE', false],
            ['users', 'DELETE', false],
            ['portal_accounts', 'SELECT', true],
            ['portal_accounts', 'UPDATE', false],
        ];
        foreach ($roleA as [$table, $privilege, $expected]) {
            $actual = (bool) $admin->selectOne(
                "SELECT has_table_privilege('tybuel_register_definer', ?, ?) AS ok",
                [$table, $privilege]
            )->ok;
            $this->assertSame(
                $expected,
                $actual,
                "tybuel_register_definer {$privilege} on {$table} expected " . var_export($expected, true)
            );
        }

        // Role B — cross-tenant read + rating aggregates only.
        $this->assertTrue((bool) $admin->selectOne(
            "SELECT has_table_privilege('tybuel_dependency_definer', 'specialist_assignments', 'SELECT') AS ok"
        )->ok);
        $this->assertTrue((bool) $admin->selectOne(
            "SELECT has_table_privilege('tybuel_dependency_definer', 'providers', 'SELECT') AS ok"
        )->ok);
        $this->assertTrue((bool) $admin->selectOne(
            "SELECT has_table_privilege('tybuel_dependency_definer', 'reviews', 'SELECT') AS ok"
        )->ok);
        $this->assertTrue((bool) $admin->selectOne(
            "SELECT has_column_privilege('tybuel_dependency_definer', 'public.specialists', 'rating', 'UPDATE') AS ok"
        )->ok);
        $this->assertTrue((bool) $admin->selectOne(
            "SELECT has_column_privilege('tybuel_dependency_definer', 'public.specialists', 'review_count', 'UPDATE') AS ok"
        )->ok);
        $this->assertFalse((bool) $admin->selectOne(
            "SELECT has_column_privilege('tybuel_dependency_definer', 'public.specialists', 'email', 'UPDATE') AS ok"
        )->ok, 'Role B must not touch identity anchors');
        $this->assertFalse((bool) $admin->selectOne(
            "SELECT has_column_privilege('tybuel_dependency_definer', 'public.specialists', 'bio', 'UPDATE') AS ok"
        )->ok, 'Role B must not touch profile columns');
        $this->assertFalse((bool) $admin->selectOne(
            "SELECT has_table_privilege('tybuel_dependency_definer', 'specialist_assignments', 'DELETE') AS ok"
        )->ok, 'Role B must not delete memberships');
        $this->assertFalse((bool) $admin->selectOne(
            "SELECT has_table_privilege('tybuel_dependency_definer', 'specialists', 'DELETE') AS ok"
        )->ok, 'Role B must not delete identities');

        // Function ownership, definer flags and EXECUTE surface.
        $expectedFunctions = [
            'enforce_specialist_anchor_guard' => ['postgres', false],
            'enforce_assignment_integrity' => ['postgres', false],
            'refresh_specialist_rating' => ['tybuel_dependency_definer', true],
            'specialist_has_assignments_outside_org' => ['tybuel_dependency_definer', true],
        ];
        foreach ($expectedFunctions as $function => [$owner, $secdef]) {
            // Resolve by OID: name-based signatures ('public.func()') fail for
            // functions that take arguments.
            $row = $admin->selectOne(
                "SELECT p.oid, pg_get_userbyid(p.proowner) AS owner, p.prosecdef AS secdef
                   FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
                  WHERE n.nspname = 'public' AND p.proname = ?",
                [$function]
            );
            $this->assertNotNull($row, "function {$function} must exist");
            $this->assertSame($owner, $row->owner, "function {$function} owner");
            $this->assertSame($secdef, (bool) $row->secdef, "function {$function} SECURITY DEFINER flag");

            $execute = $admin->selectOne(
                "SELECT has_function_privilege('tybuel_app', ?::oid, 'EXECUTE') AS ok",
                [$row->oid]
            );
            $this->assertTrue(
                (bool) ($execute->ok ?? false),
                "tybuel_app needs EXECUTE on {$function}"
            );
        }
    }

    #[Test]
    public function specialist_policy_inventory_matches_phase1_design(): void
    {
        $admin = $this->admin();

        $specialistPolicies = $admin->table('pg_policies')
            ->where('schemaname', 'public')
            ->where('tablename', 'specialists')
            ->pluck('policyname')
            ->sort()
            ->values()
            ->all();

        $this->assertSame(
            [
                'specialist_assignment_select',
                'specialist_public_discovery',
                'specialist_self_select',
                'specialist_self_update',
                'specialist_tenant_delete_unclaimed',
                'specialist_tenant_insert',
                'specialist_tenant_update_unclaimed',
            ],
            $specialistPolicies,
            'specialists policy set must match the Phase 1 design exactly'
        );

        // The rejected broad guest-insert policy must not exist anywhere.
        $this->assertSame(
            0,
            (int) $admin->table('pg_policies')->where('policyname', 'specialist_guest_insert')->count(),
            'specialist_guest_insert must never exist'
        );

        // Self policies exist but stay inert until SetSpecialistDbContext (Phase 2):
        // with no app.current_specialist_id set they match nothing.
        $this->setOrgContext($this->orgAId);
        $this->assertNotContains(
            $this->sOtherOrgId,
            $this->visibleSpecialistIds(),
            'org context alone must not activate self policies'
        );

        $assignmentPolicies = $admin->table('pg_policies')
            ->where('schemaname', 'public')
            ->where('tablename', 'specialist_assignments')
            ->pluck('policyname')
            ->sort()
            ->values()
            ->all();
        $this->assertSame(
            ['specialist_assignment_public_discovery', 'specialist_assignment_tenant_isolation'],
            $assignmentPolicies
        );

        $staffPolicies = $admin->table('pg_policies')
            ->where('schemaname', 'public')
            ->where('tablename', 'staff')
            ->pluck('policyname')
            ->all();
        $this->assertSame(['staff_tenant_isolation'], $staffPolicies);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 11. RATING MAINTENANCE THROUGH THE DEPENDENCY DEFINER (D11)
    // ═══════════════════════════════════════════════════════════════════════

    #[Test]
    public function rating_aggregates_are_maintained_by_the_definer_without_org_context(): void
    {
        // Portal scenario: review submitted with NO org context as tybuel_app.
        // The application role itself cannot touch rating/review_count (covered
        // in anchor test) — the SECURITY DEFINER trigger performs the write.
        $this->rls()->statement(
            'INSERT INTO reviews (id, booking_id, customer_id, specialist_id, rating, comment, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, 5, \'p1-review-a\', \'pending\', now(), now())',
            [(string) Str::uuid(), $this->bookingAId, $this->customerId, $this->sEligibleId]
        );

        $row = $this->admin()->table('specialists')->where('id', $this->sEligibleId)->first();
        $this->assertEquals(5.00, (float) $row->rating, 'rating after first review');
        $this->assertEquals(1, (int) $row->review_count, 'review_count after first review');

        $this->rls()->statement(
            'INSERT INTO reviews (id, booking_id, customer_id, specialist_id, rating, comment, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, 3, \'p1-review-b\', \'pending\', now(), now())',
            [(string) Str::uuid(), $this->bookingAId, $this->customerId, $this->sEligibleId]
        );

        $row = $this->admin()->table('specialists')->where('id', $this->sEligibleId)->first();
        $this->assertEquals(4.00, (float) $row->rating, 'average of 5 and 3');
        $this->assertEquals(2, (int) $row->review_count);

        // Review edit recomputes.
        $this->rls()->statement(
            "UPDATE reviews SET rating = 1 WHERE comment = 'p1-review-a'"
        );
        $row = $this->admin()->table('specialists')->where('id', $this->sEligibleId)->first();
        $this->assertEquals(2.00, (float) $row->rating, 'average of 1 and 3');
        $this->assertEquals(2, (int) $row->review_count);

        // Review removal recomputes back to zero (matches removed PHP semantics).
        $this->rls()->statement("DELETE FROM reviews WHERE comment LIKE 'p1-review-%'");
        $row = $this->admin()->table('specialists')->where('id', $this->sEligibleId)->first();
        $this->assertEquals(0.00, (float) $row->rating, 'no reviews → 0');
        $this->assertEquals(0, (int) $row->review_count, 'no reviews → 0');
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 12. BOTH RUNTIME CONNECTIONS PRESERVE THE PROTECTION (acceptance)
    // ═══════════════════════════════════════════════════════════════════════

    #[Test]
    public function both_runtime_connections_preserve_rls_and_privilege_behaviour(): void
    {
        // (a) pgsql_tybuel — config is not overridden by phpunit.xml.
        $config = config('database.connections.pgsql_tybuel');
        $this->assertSame('tybuel_app', $config['username'], 'pgsql_tybuel must run as tybuel_app');
        $this->assertSame('tybuel', $config['database'], 'pgsql_tybuel must target the tybuel database');

        $conn = DB::connection($config['name'] ?? 'pgsql_tybuel');
        $this->assertFalse(
            (bool) $conn->selectOne(
                "SELECT has_column_privilege('tybuel_app', 'public.specialists', 'email', 'UPDATE') AS ok"
            )->ok,
            'anchor column lock must hold on pgsql_tybuel'
        );
        $this->assertSame(
            0,
            (int) $conn->selectOne('SELECT count(*) AS c FROM staff')->c,
            'staff must be invisible without org context on pgsql_tybuel'
        );

        // (b) default runtime connection — phpunit.xml overrides DB_* for tests,
        // so read the authoritative values from .env and connect directly.
        $envPath = base_path('.env');
        if (!is_file($envPath)) {
            $this->markTestSkipped('.env not available for runtime connection check.');
        }

        $env = file_get_contents($envPath);
        $pick = function (string $key) use ($env): ?string {
            return preg_match('/^' . preg_quote($key, '/') . '=(.*)$/m', $env, $m)
                ? trim(trim($m[1]), " \t\"'")
                : null;
        };

        $this->assertSame('tybuel', $pick('DB_DATABASE'), 'default connection must target tybuel (F1)');
        $this->assertSame('tybuel_app', $pick('DB_USERNAME'), 'default connection must run as tybuel_app (F1)');

        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            $pick('DB_HOST') ?? '127.0.0.1',
            $pick('DB_PORT') ?? '5433',
            $pick('DB_DATABASE')
        );

        try {
            $pdo = new \PDO($dsn, $pick('DB_USERNAME'), $pick('DB_PASSWORD'), [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_TIMEOUT => 5,
            ]);
        } catch (\Throwable $e) {
            $this->markTestSkipped('Default runtime connection unavailable: ' . $e->getMessage());
        }

        $this->assertFalse(
            (bool) $pdo->query(
                "SELECT has_column_privilege('tybuel_app', 'public.specialists', 'email', 'UPDATE')"
            )->fetchColumn(),
            'anchor column lock must hold on the default runtime connection'
        );
        $this->assertSame(
            0,
            (int) $pdo->query('SELECT count(*) FROM staff')->fetchColumn(),
            'staff must be invisible without org context on the default runtime connection'
        );
        $this->assertSame(
            0,
            (int) $pdo->query(
                "SELECT count(*) FROM pg_policies WHERE policyname = 'specialist_guest_insert'"
            )->fetchColumn(),
            'rejected guest-insert policy must be absent on the default runtime connection'
        );

        $pdo = null;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Shared probes
    // ─────────────────────────────────────────────────────────────────────────

    private function columnUpdatable(string $role, string $column): bool
    {
        return (bool) $this->admin()->selectOne(
            "SELECT has_column_privilege(?, 'public.specialists', ?, 'UPDATE') AS ok",
            [$role, $column]
        )->ok;
    }
}
