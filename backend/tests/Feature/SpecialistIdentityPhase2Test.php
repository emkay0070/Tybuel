<?php

namespace Tests\Feature;

use App\Domain\Specialist\Services\IndependentWorkspaceProvisioner;
use App\Http\Middleware\SetSpecialistDbContext;
use App\Models\Media;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\Specialist;
use App\Models\SpecialistAccount;
use App\Models\SpecialistAssignment;
use App\Policies\MediaPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Phase 2 — Identity context and authorization.
 *
 * Covers:
 *   1. SetSpecialistDbContext sets the transaction-local specialist context.
 *   2. Middleware fails closed without a resolvable principal.
 *   3. Specialist self-update policy is operational with NULL/populated provider_id.
 *   4. No specialist context leaks across requests / transaction boundaries.
 *   5. Invitation acceptance establishes the inviting organization context.
 *   6. Submitted organization/provider ids are never trusted (cross-org).
 *   7. Provisioner repairs schedule_mode under the owning org context (RLS).
 *   8. Provisioner writes assignment under the owning org context.
 *   9. Eligibility is case-insensitive over status.
 *  10. Future and expired assignments are ineligible.
 *  11. Terminated assignments lose authorization everywhere.
 *  12. Media / breaks / scheduling authorization is assignment-based.
 *  13. Critical writes are verified by affected rows + resulting state.
 *
 * Phase-1 style fixtures live in the real `tybuel` database (role tybuel_app,
 * NOBYPASSRLS) and are cleaned up by prefix. Invitation HTTP tests use the
 * RefreshDatabase test database (RLS bypassed, as designed for tests).
 */
class SpecialistIdentityPhase2Test extends TestCase
{
    use RefreshDatabase;

    protected string $rlsConnection = 'pgsql_tybuel';
    protected string $adminConnection = 'pgsql_tybuel_admin';

    private string $orgAId;
    private string $orgBId;
    private string $providerAId;
    private string $providerBId;
    private string $locationAId;
    private array $specialistIds = [];
    private array $assignmentIds = [];
    private array $mediaIds = [];
    private string $rand;

    protected function setUp(): void
    {
        parent::setUp();

        try {
            DB::connection($this->rlsConnection)->getPdo();
            DB::connection($this->adminConnection)->getPdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped('tybuel PostgreSQL connections unavailable: ' . $e->getMessage());
        }

        $this->admin()->statement('SET row_security = off');

        // Lowercase so fixture e-mail addresses match the normalized form the
        // identity layer persists (lower(btrim(email))).
        $this->rand = Str::lower(Str::random(8));
        $this->cleanupTybuelfixtures();
        $this->seedTybuelfixtures();
    }

    protected function tearDown(): void
    {
        try {
            $conn = DB::connection($this->rlsConnection);
            while ($conn->transactionLevel() > 0) {
                $conn->rollBack();
            }
        } catch (\Throwable $e) {
            // ignore
        }

        DB::setDefaultConnection('pgsql');

        try {
            $this->cleanupTybuelfixtures();
        } catch (\Throwable $e) {
            // best effort
        }

        parent::tearDown();
    }

    // ─────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────

    private function rls(): \Illuminate\Database\Connection
    {
        return DB::connection($this->rlsConnection);
    }

    private function admin(): \Illuminate\Database\Connection
    {
        return DB::connection($this->adminConnection);
    }

    private function cleanupTybuelfixtures(): void
    {
        $admin = $this->admin();
        $admin->statement('SET row_security = off');

        $admin->statement("DELETE FROM media WHERE provider_id IN (SELECT id FROM providers WHERE display_name LIKE 'P2 %')");
        $admin->statement("DELETE FROM specialist_assignments WHERE specialist_id IN (SELECT id FROM specialists WHERE name LIKE 'P2 %')");
        $admin->statement("DELETE FROM subscriptions WHERE organization_id IN (SELECT id FROM organizations WHERE name LIKE 'P2 %')");
        $admin->statement("DELETE FROM organization_memberships WHERE organization_id IN (SELECT id FROM organizations WHERE name LIKE 'P2 %')");
        $admin->statement("DELETE FROM provider_users WHERE provider_id IN (SELECT id FROM providers WHERE display_name LIKE 'P2 %')");
        $admin->statement("DELETE FROM staff WHERE provider_id IN (SELECT id FROM providers WHERE display_name LIKE 'P2 %')");
        $admin->statement("DELETE FROM locations WHERE provider_id IN (SELECT id FROM providers WHERE display_name LIKE 'P2 %')");
        $admin->statement("DELETE FROM providers WHERE display_name LIKE 'P2 %'");
        $admin->statement("DELETE FROM organizations WHERE name LIKE 'P2 %'");
        $admin->statement("DELETE FROM specialist_accounts WHERE specialist_id IN (SELECT id FROM specialists WHERE name LIKE 'P2 %') OR email LIKE '%@phase2.tybuel'");
        $admin->statement("DELETE FROM specialists WHERE name LIKE 'P2 %'");
        $admin->statement("DELETE FROM users WHERE email LIKE '%@phase2.tybuel'");
    }

    private function seedTybuelfixtures(): void
    {
        $admin = $this->admin();
        $typeId = (string) $admin->table('provider_types')->value('id');
        if ($typeId === '') {
            $this->markTestSkipped('No provider_types available in tybuel database.');
        }
        $independentTypeId = (string) $admin->table('provider_types')->where('key', Provider::TYPE_SPECIALIST)->value('id');
        if ($independentTypeId === '') {
            $independentTypeId = $typeId;
        }

        $ownerId = $admin->table('users')->insertGetId([
            'name' => 'P2 Owner',
            'email' => "p2-owner-{$this->rand}@phase2.tybuel",
            'password' => bcrypt('secret'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach (['A', 'B'] as $label) {
            $orgId = (string) Str::uuid();
            $admin->table('organizations')->insert([
                'id' => $orgId,
                'name' => "P2 Org {$label}",
                'slug' => "p2-org-{$label}-{$this->rand}",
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

            if ($label === 'A') {
                $this->orgAId = $orgId;
            } else {
                $this->orgBId = $orgId;
            }
        }

        $this->providerAId = (string) Str::uuid();
        $admin->table('providers')->insert([
            'id' => $this->providerAId,
            'organization_id' => $this->orgAId,
            'provider_type_id' => $independentTypeId,
            'display_name' => 'P2 Provider A',
            'slug' => "p2-provider-a-{$this->rand}",
            'status' => 'active',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->providerBId = (string) Str::uuid();
        $admin->table('providers')->insert([
            'id' => $this->providerBId,
            'organization_id' => $this->orgBId,
            'provider_type_id' => $typeId,
            'display_name' => 'P2 Provider B',
            'slug' => "p2-provider-b-{$this->rand}",
            'status' => 'active',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->locationAId = (string) Str::uuid();
        $admin->table('locations')->insert([
            'id' => $this->locationAId,
            'provider_id' => $this->providerAId,
            'name' => 'P2 Location A',
            'slug' => "p2-location-a-{$this->rand}",
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedSpecialist(string $name, ?string $providerId = null, ?string $email = null): string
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

    private function seedAccount(string $specialistId, ?string $email = null): string
    {
        $email = $email ?? "p2-specialist-{$this->rand}-" . Str::lower(Str::random(6)) . '@phase2.tybuel';
        $id = (string) Str::uuid();
        $this->admin()->table('specialist_accounts')->insert([
            'id' => $id,
            'specialist_id' => $specialistId,
            'email' => $email,
            'password' => bcrypt('secret123'),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function seedAssignment(
        string $specialistId,
        string $providerId,
        ?string $locationId,
        string $status,
        ?string $startsAt = null,
        ?string $endsAt = null,
        bool $isPrimary = false,
        string $scheduleMode = 'CUSTOM'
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
            'is_primary' => $isPrimary,
            'schedule_mode' => $scheduleMode,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->assignmentIds[] = $id;

        return $id;
    }

    private function specialistContext(string $specialistId): void
    {
        DB::setDefaultConnection($this->rlsConnection);
        $conn = $this->rls();
        if ($conn->transactionLevel() === 0) {
            $conn->beginTransaction();
        }
        $conn->statement("SELECT set_config('app.current_specialist_id', ?, true)", [$specialistId]);
    }

    private function readContext(string $name): ?string
    {
        $row = $this->rls()->selectOne("SELECT current_setting('{$name}', true) AS value");

        return $row ? (string) $row->value : null;
    }

    private function makeRequest(?SpecialistAccount $account): Request
    {
        $request = Request::create('/api/v1/specialist-portal/profile', 'GET');
        $request->setUserResolver(fn ($guard) => $guard === 'specialist' ? $account : null);

        return $request;
    }

    // ═════════════════════════════════════════════════════════════════════
    // 1 & 4 — CONTEXT SET + NO LEAK
    // ═════════════════════════════════════════════════════════════════════

    #[Test]
    public function middleware_sets_specialist_context_inside_request_and_restores_default(): void
    {
        DB::setDefaultConnection($this->rlsConnection);
        $defaultBefore = DB::getDefaultConnection();

        $specialistId = $this->seedSpecialist('P2 Context Specialist');
        $account = new SpecialistAccount();
        $account->specialist_id = $specialistId;

        $observed = null;
        $response = (new SetSpecialistDbContext())->handle(
            $this->makeRequest($account),
            function () use (&$observed) {
                $observed = $this->readContext('app.current_specialist_id');

                return response()->json(['ok' => true]);
            }
        );

        $this->assertSame($specialistId, $observed, 'Specialist context must be set for the request');
        $this->assertEquals(0, $this->rls()->transactionLevel(), 'Middleware-owned transaction must be committed');
        $this->assertSame('', $this->readContext('app.current_specialist_id'), 'Context must be cleared after commit');
        $this->assertSame($defaultBefore, DB::getDefaultConnection(), 'Default connection must be restored');
        $this->assertNotNull($response);
    }

    #[Test]
    public function middleware_fails_closed_without_a_specialist_principal(): void
    {
        DB::setDefaultConnection($this->rlsConnection);
        $levelBefore = $this->rls()->transactionLevel();

        $caught = null;
        try {
            (new SetSpecialistDbContext())->handle(
                $this->makeRequest(null),
                fn () => response()->json(['should' => 'not run'])
            );
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $caught = $e;
        }

        $this->assertNotNull($caught, 'A missing principal must abort the request');
        $this->assertSame(500, $caught->getStatusCode());
        $this->assertEquals($levelBefore, $this->rls()->transactionLevel(), 'No transaction may be left open');
    }

    #[Test]
    public function middleware_fails_closed_when_principal_has_no_specialist_id(): void
    {
        DB::setDefaultConnection($this->rlsConnection);

        $account = new SpecialistAccount();
        $account->specialist_id = '';

        $caught = null;
        try {
            (new SetSpecialistDbContext())->handle(
                $this->makeRequest($account),
                fn () => response()->json(['should' => 'not run'])
            );
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $caught = $e;
        }

        $this->assertNotNull($caught);
        $this->assertSame(500, $caught->getStatusCode());
    }

    #[Test]
    public function specialist_context_does_not_leak_between_requests(): void
    {
        DB::setDefaultConnection($this->rlsConnection);

        $firstId = $this->seedSpecialist('P2 Leak First');
        $secondId = $this->seedSpecialist('P2 Leak Second');

        foreach ([$firstId, $secondId] as $expected) {
            $account = new SpecialistAccount();
            $account->specialist_id = $expected;

            $observed = null;
            (new SetSpecialistDbContext())->handle(
                $this->makeRequest($account),
                function () use (&$observed) {
                    $observed = $this->readContext('app.current_specialist_id');

                    return response()->json(['ok' => true]);
                }
            );

            $this->assertSame($expected, $observed, 'Each request must see only its own specialist id');
            $this->assertSame('', $this->readContext('app.current_specialist_id'), 'Context must not survive a committed request');
        }
    }

    #[Test]
    public function middleware_does_not_commit_or_roll_back_a_transaction_it_does_not_own(): void
    {
        DB::setDefaultConnection($this->rlsConnection);
        $conn = $this->rls();
        $conn->beginTransaction();

        $specialistId = $this->seedSpecialist('P2 Nested Transaction');
        $account = new SpecialistAccount();
        $account->specialist_id = $specialistId;

        try {
            (new SetSpecialistDbContext())->handle(
                $this->makeRequest($account),
                function () {
                    throw new \RuntimeException('downstream failure');
                }
            );
            $this->fail('Downstream exception must propagate');
        } catch (\RuntimeException $e) {
            // expected
        }

        $this->assertEquals(1, $conn->transactionLevel(), 'Middleware must not roll back a foreign transaction');
        $conn->rollBack();
    }

    // ═════════════════════════════════════════════════════════════════════
    // 3 — SELF-UPDATE POLICY OPERATIONAL (NULL / POPULATED provider_id)
    // ═════════════════════════════════════════════════════════════════════

    #[Test]
    public function self_context_allows_updating_own_row_with_null_and_populated_provider_id(): void
    {
        $selfId = $this->seedSpecialist('P2 Self Update', null);
        $otherId = $this->seedSpecialist('P2 Other Specialist', null);

        $this->specialistContext($selfId);
        $conn = $this->rls();

        // provider_id NULL → populated: self policy authorizes exactly this row.
        $affected = $conn->table('specialists')->where('id', $selfId)->update(['provider_id' => $this->providerAId]);
        $this->assertSame(1, $affected, 'Self-update (provider_id NULL → set) must affect exactly one row');
        $this->assertSame(
            $this->providerAId,
            $conn->table('specialists')->where('id', $selfId)->value('provider_id'),
            'provider_id state must persist'
        );

        // provider_id populated → still updatable by the owner (self policy, not provider_id dependent).
        $affected = $conn->table('specialists')->where('id', $selfId)->update(['bio' => 'P2 self bio']);
        $this->assertSame(1, $affected, 'Self-update with populated provider_id must affect exactly one row');
        $this->assertSame('P2 self bio', $conn->table('specialists')->where('id', $selfId)->value('bio'));

        // Another specialist's row is not authorized.
        $affected = $conn->table('specialists')->where('id', $otherId)->update(['bio' => 'hijack']);
        $this->assertSame(0, $affected, 'Self context must not authorize another specialist row');
        $this->assertNull($conn->table('specialists')->where('id', $otherId)->value('bio'));

        // Anchor column (email) remains denied regardless of policy.
        try {
            $conn->table('specialists')->where('id', $selfId)->update(['email' => "p2-hijack-{$this->rand}@phase2.tybuel"]);
            $this->fail('Updating the email anchor column must be denied');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertStringContainsString('permission denied for table specialists', $e->getMessage());
        }
    }

    // ═════════════════════════════════════════════════════════════════════
    // 9, 10, 11 — CENTRAL ELIGIBILITY PREDICATE
    // ═════════════════════════════════════════════════════════════════════

    #[Test]
    public function eligibility_is_case_insensitive_and_respects_start_and_end_dates(): void
    {
        $providerType = ProviderType::firstOrCreate(
            ['key' => 'salon'],
            ['name' => 'Salon', 'is_active' => true, 'is_independent' => false, 'is_owner_managed' => false]
        );
        $provider = Provider::factory()->create(['provider_type_id' => $providerType->id, 'display_name' => 'P2 Eligibility Provider']);
        $specialist = Specialist::factory()->create();

        $eligibleLower = SpecialistAssignment::create([
            'specialist_id' => $specialist->id,
            'provider_id' => $provider->id,
            'status' => 'active',
            'starts_at' => null,
            'ends_at' => null,
        ]);
        $eligibleUpper = SpecialistAssignment::create([
            'specialist_id' => $specialist->id,
            'provider_id' => $provider->id,
            'status' => 'ACTIVE',
            'starts_at' => now()->subDays(2)->toDateString(),
            'ends_at' => now()->addDays(2)->toDateString(),
        ]);
        $future = SpecialistAssignment::create([
            'specialist_id' => $specialist->id,
            'provider_id' => $provider->id,
            'status' => 'ACTIVE',
            'starts_at' => now()->addDays(3)->toDateString(),
            'ends_at' => null,
        ]);
        $expired = SpecialistAssignment::create([
            'specialist_id' => $specialist->id,
            'provider_id' => $provider->id,
            'status' => 'ACTIVE',
            'starts_at' => now()->subDays(30)->toDateString(),
            'ends_at' => now()->subDays(3)->toDateString(),
        ]);
        $terminated = SpecialistAssignment::create([
            'specialist_id' => $specialist->id,
            'provider_id' => $provider->id,
            'status' => 'TERMINATED',
            'starts_at' => null,
            'ends_at' => null,
        ]);

        $eligibleIds = SpecialistAssignment::where('specialist_id', $specialist->id)
            ->eligible()
            ->pluck('id')
            ->all();

        $this->assertContains($eligibleLower->id, $eligibleIds, 'Lowercase active must be eligible');
        $this->assertContains($eligibleUpper->id, $eligibleIds, 'Uppercase ACTIVE within dates must be eligible');
        $this->assertNotContains($future->id, $eligibleIds, 'Future assignment must be ineligible');
        $this->assertNotContains($expired->id, $eligibleIds, 'Expired assignment must be ineligible');
        $this->assertNotContains($terminated->id, $eligibleIds, 'Terminated assignment must be ineligible');

        // Instance-level helper evaluates the same predicate server-side.
        $this->assertTrue(SpecialistAssignment::find($eligibleLower->id)->isEligible());
        $this->assertFalse(SpecialistAssignment::find($terminated->id)->isEligible());
    }

    // ═════════════════════════════════════════════════════════════════════
    // 12 — MEDIA / BREAKS / SCHEDULING AUTHORIZATION IS ASSIGNMENT-BASED
    // ═════════════════════════════════════════════════════════════════════

    #[Test]
    public function media_and_break_and_scheduling_authorization_follow_eligible_assignments(): void
    {
        $providerType = ProviderType::firstOrCreate(
            ['key' => 'salon'],
            ['name' => 'Salon', 'is_active' => true, 'is_independent' => false, 'is_owner_managed' => false]
        );

        $providerA = Provider::factory()->create(['provider_type_id' => $providerType->id, 'display_name' => 'P2 Auth Provider A']);
        $providerB = Provider::factory()->create(['provider_type_id' => $providerType->id, 'display_name' => 'P2 Auth Provider B']);

        $specialist = Specialist::factory()->create(['provider_id' => $providerA->id]);
        $account = SpecialistAccount::create([
            'id' => (string) Str::uuid(),
            'specialist_id' => $specialist->id,
            'email' => "p2-auth-{$this->rand}@phase2.tybuel",
            'password' => bcrypt('secret123'),
            'is_active' => true,
        ]);

        $assignment = SpecialistAssignment::create([
            'specialist_id' => $specialist->id,
            'provider_id' => $providerA->id,
            'role' => 'SPECIALIST',
            'employment_type' => 'EMPLOYEE',
            'status' => 'ACTIVE',
            'is_primary' => true,
            'schedule_mode' => 'CUSTOM',
        ]);

        $mediaA = (string) Str::uuid();
        $mediaB = (string) Str::uuid();
        foreach ([$mediaA => $providerA->id, $mediaB => $providerB->id] as $mediaId => $providerId) {
            DB::table('media')->insert([
                'id' => $mediaId,
                'provider_id' => $providerId,
                'disk' => 'public',
                'path' => "p2/{$mediaId}.jpg",
                'filename' => "{$mediaId}.jpg",
                'mime_type' => 'image/jpeg',
                'size' => 1024,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // MEDIA — scoped to providers with an eligible assignment.
        $policy = app(MediaPolicy::class);
        $scoped = $policy->scopeForProvider($account, Media::query())->pluck('id')->all();
        $this->assertContains($mediaA, $scoped, 'Media of the eligible provider must be visible');
        $this->assertNotContains($mediaB, $scoped, 'Media of a provider without assignment must not be visible');

        // BREAK — membership is assignment-based (provider_id is not a substitute).
        $breakService = app(\App\Services\SpecialistBreakService::class);
        $membership = new \ReflectionMethod($breakService, 'specialistBelongsToProvider');
        $membership->setAccessible(true);
        $this->assertTrue($membership->invoke($breakService, $specialist, $providerA->id), 'Eligible assignment grants break membership');
        $this->assertFalse($membership->invoke($breakService, $specialist, $providerB->id), 'No assignment at provider B grants nothing');

        // SCHEDULING — workspace resolution requires an eligible assignment.
        $controller = (new \ReflectionClass(\App\Http\Controllers\SpecialistPortalController::class))->newInstanceWithoutConstructor();
        $resolve = new \ReflectionMethod($controller, 'resolveAssignment');
        $resolve->setAccessible(true);
        $resolved = $resolve->invoke($controller, $specialist, $providerA->slug);
        $this->assertNotNull($resolved, 'Eligible assignment must resolve the workspace');
        $this->assertSame($assignment->id, $resolved->id);

        // TERMINATED — authorization is lost by media, breaks and scheduling.
        $this->assertSame(1, SpecialistAssignment::whereKey($assignment->id)->update(['status' => 'TERMINATED']));
        $this->assertSame('TERMINATED', SpecialistAssignment::find($assignment->id)->status);

        $scoped = $policy->scopeForProvider($account, Media::query())->pluck('id')->all();
        $this->assertNotContains($mediaA, $scoped, 'Terminated assignment must lose media scope');

        $this->assertFalse(
            $membership->invoke($breakService, $specialist, $providerA->id),
            'Terminated assignment must lose break membership'
        );

        $this->expectException(\Illuminate\Http\Exceptions\HttpResponseException::class);
        $resolve->invoke($controller, $specialist, $providerA->slug);
    }

    #[Test]
    public function provider_id_shortcut_is_not_an_authorization_substitute(): void
    {
        $providerType = ProviderType::firstOrCreate(
            ['key' => 'salon'],
            ['name' => 'Salon', 'is_active' => true, 'is_independent' => false, 'is_owner_managed' => false]
        );
        $provider = Provider::factory()->create(['provider_type_id' => $providerType->id, 'display_name' => 'P2 Shortcut Provider']);

        // Specialist row claims provider via legacy provider_id, but holds no assignment.
        $specialist = Specialist::factory()->create(['provider_id' => $provider->id]);

        $breakService = app(\App\Services\SpecialistBreakService::class);
        $membership = new \ReflectionMethod($breakService, 'specialistBelongsToProvider');
        $membership->setAccessible(true);

        $this->assertFalse(
            $membership->invoke($breakService, $specialist, $provider->id),
            'specialists.provider_id alone must not grant provider membership'
        );
    }

    // ═════════════════════════════════════════════════════════════════════
    // 7 & 8 — PROVISIONER: ORG CONTEXT + VERIFIED WRITES
    // ═════════════════════════════════════════════════════════════════════

    #[Test]
    public function provisioner_repairs_schedule_mode_under_the_owning_org_context(): void
    {
        // Faithful RLS path: runtime role tybuel_app, no organization context.
        $specialistId = $this->seedSpecialist('P2 Repair Specialist', $this->providerAId);
        $this->seedAccount($specialistId);
        $assignmentId = $this->seedAssignment(
            $specialistId,
            $this->providerAId,
            $this->locationAId,
            'ACTIVE',
            now()->subDays(5)->toDateString(),
            null,
            true,
            'MANUAL'
        );

        DB::setDefaultConnection($this->rlsConnection);

        $specialist = Specialist::on($this->rlsConnection)->find($specialistId);
        $this->assertNotNull($specialist, 'Specialist must be discoverable via the public discovery policy');

        app(IndependentWorkspaceProvisioner::class)->ensureIndependentWorkspace($specialist);

        // Verified write: schedule_mode persisted, and it is the same row.
        $fresh = SpecialistAssignment::on($this->adminConnection)->find($assignmentId);
        $this->assertSame('CUSTOM', $fresh->schedule_mode, 'schedule_mode repair must persist under the owning org context');
        $this->assertSame(1, SpecialistAssignment::on($this->adminConnection)
            ->where('specialist_id', $specialistId)
            ->where('provider_id', $this->providerAId)
            ->count(), 'Repair must not create a duplicate assignment');

        DB::setDefaultConnection('pgsql');
    }

    #[Test]
    public function provisioner_writes_assignment_under_the_owning_org_and_creates_no_credentials(): void
    {
        $specialistId = $this->seedSpecialist('P2 Provision Specialist', null, "p2-provision-{$this->rand}@phase2.tybuel");
        $accountId = $this->seedAccount($specialistId, "p2-provision-{$this->rand}@phase2.tybuel");
        $accountCountBefore = $this->admin()->table('specialist_accounts')->count();

        DB::setDefaultConnection($this->adminConnection);

        $capturedOrgIds = [];
        DB::connection($this->adminConnection)->listen(function ($query) use (&$capturedOrgIds) {
            if (stripos($query->sql, 'specialist_assignments') !== false && stripos($query->sql, 'insert') !== false) {
                $row = DB::connection($this->adminConnection)
                    ->selectOne("SELECT current_setting('app.current_organization_id', true) AS value");
                $capturedOrgIds[] = $row ? (string) $row->value : null;
            }
        });

        $specialist = Specialist::on($this->adminConnection)->find($specialistId);
        app(IndependentWorkspaceProvisioner::class)->ensureIndependentWorkspace($specialist);

        $specialist = Specialist::on($this->adminConnection)->find($specialistId);

        $provider = Provider::on($this->adminConnection)->where('email', "p2-provision-{$this->rand}@phase2.tybuel")->first();
        $this->assertNotNull($provider, 'Provisioner must create the personal provider');
        $this->assertNotNull($provider->organization_id, 'Provider must be linked to the personal organization');

        $assignment = SpecialistAssignment::on($this->adminConnection)
            ->where('specialist_id', $specialistId)
            ->where('provider_id', $provider->id)
            ->first();
        $this->assertNotNull($assignment, 'Primary assignment must be created');
        $this->assertTrue((bool) $assignment->is_primary);
        $this->assertSame('CUSTOM', $assignment->schedule_mode);
        $this->assertSame($provider->id, $specialist->provider_id, 'Specialist provider link must persist');

        // Assignment writes observed the owning organization context.
        $this->assertNotEmpty($capturedOrgIds, 'Assignment insert must run inside a transaction with org context');
        foreach ($capturedOrgIds as $orgId) {
            $this->assertSame((string) $provider->organization_id, $orgId, 'Assignment write must observe the owning organization context');
        }

        // Credential discipline: the provisioner never creates accounts.
        $this->assertSame(
            $accountCountBefore,
            $this->admin()->table('specialist_accounts')->count(),
            'Provisioner must not create or duplicate specialist credentials'
        );
        $this->assertSame(
            $accountId,
            $this->admin()->table('specialist_accounts')->where('specialist_id', $specialistId)->value('id'),
            'Existing principal account must be reused untouched'
        );

        // Social state: full cleanup is handled by tearDown; reset the default.
        DB::setDefaultConnection('pgsql');
    }

    #[Test]
    public function provisioner_fails_closed_and_rolls_back_when_no_principal_exists(): void
    {
        $specialistId = $this->seedSpecialist('P2 No Principal', null, "p2-noprincipal-{$this->rand}@phase2.tybuel");

        DB::setDefaultConnection($this->adminConnection);

        $orgsBefore = $this->admin()->table('organizations')
            ->where('name', 'like', '%P2 No Principal%')
            ->count();
        $providersBefore = $this->admin()->table('providers')->count();

        $specialist = Specialist::on($this->adminConnection)->find($specialistId);

        $caught = null;
        try {
            app(IndependentWorkspaceProvisioner::class)->ensureIndependentWorkspace($specialist);
        } catch (\RuntimeException $e) {
            $caught = $e;
        }

        $this->assertNotNull($caught, 'A missing principal must fail closed');
        $this->assertStringContainsString('never creates credentials', $caught->getMessage());

        // Rollback: no organizations or providers were left behind.
        $this->assertSame($providersBefore, $this->admin()->table('providers')->count(), 'Failed provisioning must not leave providers');
        $this->assertSame(
            $orgsBefore,
            $this->admin()->table('organizations')->where('name', 'like', '%P2 No Principal%')->count(),
            'Failed provisioning must not leave organizations'
        );

        DB::setDefaultConnection('pgsql');
    }

    // ═════════════════════════════════════════════════════════════════════
    // 5 & 6 — INVITATION ACCEPTANCE: ORG CONTEXT + CROSS-ORG
    // ═════════════════════════════════════════════════════════════════════

    #[Test]
    public function specialist_invitation_acceptance_establishes_org_context_and_ignores_submitted_ids(): void
    {
        $providerType = ProviderType::firstOrCreate(
            ['key' => 'salon'],
            ['name' => 'Salon', 'is_active' => true, 'is_independent' => false, 'is_owner_managed' => false]
        );

        $owner = \App\Models\User::factory()->create();
        $orgA = \App\Models\Organization::create([
            'name' => 'P2 HTTP Org A',
            'slug' => 'p2-http-org-a-' . $this->rand,
            'type' => 'business',
            'status' => 'active',
            'owner_user_id' => $owner->id,
        ]);
        $orgB = \App\Models\Organization::create([
            'name' => 'P2 HTTP Org B',
            'slug' => 'p2-http-org-b-' . $this->rand,
            'type' => 'business',
            'status' => 'active',
            'owner_user_id' => $owner->id,
        ]);

        $providerA = Provider::factory()->create([
            'organization_id' => $orgA->id,
            'provider_type_id' => $providerType->id,
            'display_name' => 'P2 HTTP Provider A',
        ]);
        $providerB = Provider::factory()->create([
            'organization_id' => $orgB->id,
            'provider_type_id' => $providerType->id,
            'display_name' => 'P2 HTTP Provider B',
        ]);

        $rawToken = Str::random(48);
        \App\Models\Invitation::create([
            'provider_id' => $providerA->id,
            'email' => "p2-invite-{$this->rand}@example.com",
            'role' => 'specialist',
            'token' => hash('sha256', $rawToken),
            'status' => 'pending',
            'expires_at' => now()->addDay(),
            'created_by' => $owner->id,
        ]);

        $capturedOrgContexts = [];
        DB::listen(function ($query) use (&$capturedOrgContexts) {
            if (stripos($query->sql, 'specialist_assignments') !== false && stripos($query->sql, 'insert') !== false) {
                $row = DB::connection()->selectOne("SELECT current_setting('app.current_organization_id', true) AS value");
                $capturedOrgContexts[] = $row ? (string) $row->value : null;
            }
        });

        $response = $this->postJson("/api/v1/invitations/{$rawToken}/accept", [
            'name' => 'P2 Invited Specialist',
            'email' => "p2-invite-{$this->rand}@example.com",
            'password' => 'password123',
            // Spoofed cross-org identifiers — must never be trusted.
            'provider_id' => $providerB->id,
            'organization_id' => $orgB->id,
        ]);

        $response->assertStatus(200);

        $specialist = Specialist::where('email', "p2-invite-{$this->rand}@example.com")->firstOrFail();
        $assignment = SpecialistAssignment::where('specialist_id', $specialist->id)->firstOrFail();

        $this->assertSame($providerA->id, $assignment->provider_id, 'Assignment must target the invitation provider, never the submitted one');
        $this->assertSame('ACTIVE', $assignment->status);
        $this->assertSame(0, SpecialistAssignment::where('specialist_id', $specialist->id)->where('provider_id', $providerB->id)->count(), 'No write may target the spoofed provider');
        $this->assertSame('accepted', \App\Models\Invitation::where('token', hash('sha256', $rawToken))->value('status'));

        $this->assertNotEmpty($capturedOrgContexts, 'Acceptance must establish an organization context before assignment writes');
        foreach ($capturedOrgContexts as $ctx) {
            $this->assertSame($orgA->id, $ctx, 'Assignment write must observe the inviting organization context');
        }
    }

    #[Test]
    public function expired_invitation_is_rejected_fail_closed_without_writes(): void
    {
        $providerType = ProviderType::firstOrCreate(
            ['key' => 'salon'],
            ['name' => 'Salon', 'is_active' => true, 'is_independent' => false, 'is_owner_managed' => false]
        );
        $owner = \App\Models\User::factory()->create();
        $org = \App\Models\Organization::create([
            'name' => 'P2 Expired Org',
            'slug' => 'p2-expired-org-' . $this->rand,
            'type' => 'business',
            'status' => 'active',
            'owner_user_id' => $owner->id,
        ]);
        $provider = Provider::factory()->create([
            'organization_id' => $org->id,
            'provider_type_id' => $providerType->id,
            'display_name' => 'P2 Expired Provider',
        ]);

        $rawToken = Str::random(48);
        \App\Models\Invitation::create([
            'provider_id' => $provider->id,
            'email' => "p2-invite-missing-{$this->rand}@example.com",
            'role' => 'specialist',
            'token' => hash('sha256', $rawToken),
            'status' => 'pending',
            'expires_at' => now()->subDay(), // expired
        ]);

        $email = "p2-invite-missing-{$this->rand}@example.com";
        $before = Specialist::where('email', $email)->count();

        $this->postJson("/api/v1/invitations/{$rawToken}/accept", [
            'name' => 'P2 Missing Provider',
            'email' => $email,
            'password' => 'password123',
        ])->assertStatus(400);

        $this->assertSame($before, Specialist::where('email', $email)->count(), 'Failed acceptance must not create a specialist');
        $this->assertSame(0, SpecialistAssignment::where('specialist_id', Specialist::where('email', $email)->value('id'))->count());
        $this->assertSame('pending', \App\Models\Invitation::where('token', hash('sha256', $rawToken))->value('status'));
    }

    #[Test]
    public function specialist_invitation_acceptance_rolls_back_all_writes_on_wrong_password(): void
    {
        $providerType = ProviderType::firstOrCreate(
            ['key' => 'salon'],
            ['name' => 'Salon', 'is_active' => true, 'is_independent' => false, 'is_owner_managed' => false]
        );

        $owner = \App\Models\User::factory()->create();
        $org = \App\Models\Organization::create([
            'name' => 'P2 HTTP Org C',
            'slug' => 'p2-http-org-c-' . $this->rand,
            'type' => 'business',
            'status' => 'active',
            'owner_user_id' => $owner->id,
        ]);
        $provider = Provider::factory()->create([
            'organization_id' => $org->id,
            'provider_type_id' => $providerType->id,
            'display_name' => 'P2 HTTP Provider C',
        ]);

        $email = "p2-invite-pw-{$this->rand}@example.com";
        $existing = Specialist::create(['name' => 'P2 Existing', 'email' => $email, 'active' => true]);
        SpecialistAccount::create([
            'id' => (string) Str::uuid(),
            'specialist_id' => $existing->id,
            'email' => $email,
            'password' => bcrypt('the-real-password'),
            'is_active' => true,
        ]);

        $rawToken = Str::random(48);
        \App\Models\Invitation::create([
            'provider_id' => $provider->id,
            'email' => $email,
            'role' => 'specialist',
            'token' => hash('sha256', $rawToken),
            'status' => 'pending',
            'expires_at' => now()->addDay(),
        ]);

        $this->postJson("/api/v1/invitations/{$rawToken}/accept", [
            'name' => 'P2 Existing',
            'email' => $email,
            'password' => 'wrong-password',
        ])->assertStatus(422);

        $this->assertSame(0, SpecialistAssignment::where('specialist_id', $existing->id)->count(), 'Wrong password must leave zero assignment writes');
        $this->assertSame('pending', \App\Models\Invitation::where('token', hash('sha256', $rawToken))->value('status'));
    }
}
