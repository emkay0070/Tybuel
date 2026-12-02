<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * TrialExpiryRlsSweepTest
 *
 * Reproduces the Milestone 4 `SubscriptionService::expireDueTrials()` flow
 * against the real restricted runtime role (`tybuel_app`, NOBYPASSRLS) on the
 * live `tybuel` database — not the superuser test connection.
 *
 * Intended flow under verification:
 *   1. Cross-Organization discovery on the sanctioned admin connection
 *      (`pgsql_tybuel_admin`, BYPASSRLS) — the ONLY step allowed to bypass RLS.
 *   2. Per-Organization lifecycle transition inside a real RLS context
 *      (`app.current_organization_id`, transaction-local) on the restricted
 *      runtime connection (`pgsql_tybuel`, tybuel_app).
 *
 * It proves: cross-tenant discovery works, each transition runs under exactly
 * one Organization's context, another tenant's rows are invisible/unwritable,
 * missing or foreign context fails closed, and repeated sweeps are idempotent.
 *
 * Fixtures are managed on the admin connection and cleaned up afterwards. The
 * test is skipped when the tybuel connections are unavailable.
 */
class TrialExpiryRlsSweepTest extends TestCase
{
    /** Restricted runtime connection under test (tybuel_app, NOBYPASSRLS). */
    protected string $runtimeConnection = 'pgsql_tybuel';

    /** Privileged discovery / fixture connection (tybuel_admin, BYPASSRLS). */
    protected string $adminConnection = 'pgsql_tybuel_admin';

    protected string $orgAId;
    protected string $orgBId;
    protected string $subAId;
    protected string $subBId;
    protected string $planId;
    protected int $ownerAId;
    protected int $ownerBId;

    protected function setUp(): void
    {
        parent::setUp();

        try {
            DB::connection($this->runtimeConnection)->getPdo();
            DB::connection($this->adminConnection)->getPdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped('tybuel PostgreSQL connections unavailable. Error: ' . $e->getMessage());
        }

        $admin = DB::connection($this->adminConnection);
        $admin->statement('SET row_security = off');

        $this->planId = (string) $admin->table('plans')->value('id');

        if ($this->planId === '') {
            $this->markTestSkipped('No plans available in the tybuel database.');
        }

        $this->cleanupFixtures();

        $this->ownerAId = $admin->table('users')->insertGetId([
            'name' => 'Sweep Owner Alpha',
            'email' => 'sweep-a-' . Str::random(8) . '@test.tybuel',
            'password' => bcrypt('secret'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->ownerBId = $admin->table('users')->insertGetId([
            'name' => 'Sweep Owner Beta',
            'email' => 'sweep-b-' . Str::random(8) . '@test.tybuel',
            'password' => bcrypt('secret'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->orgAId = Str::uuid()->toString();
        $admin->table('organizations')->insert([
            'id' => $this->orgAId,
            'name' => 'Sweep Org Alpha',
            'slug' => 'sweep-alpha-' . Str::random(8),
            'type' => 'business',
            'status' => 'active',
            'owner_user_id' => $this->ownerAId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->orgBId = Str::uuid()->toString();
        $admin->table('organizations')->insert([
            'id' => $this->orgBId,
            'name' => 'Sweep Org Beta',
            'slug' => 'sweep-beta-' . Str::random(8),
            'type' => 'business',
            'status' => 'active',
            'owner_user_id' => $this->ownerBId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // One due trialing subscription per Organization.
        $this->subAId = Str::uuid()->toString();
        $admin->table('subscriptions')->insert([
            'id' => $this->subAId,
            'organization_id' => $this->orgAId,
            'plan_id' => $this->planId,
            'status' => 'trialing',
            'billing_cycle' => 'monthly',
            'starts_at' => now()->subDays(31),
            'trial_ends_at' => now()->subDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->subBId = Str::uuid()->toString();
        $admin->table('subscriptions')->insert([
            'id' => $this->subBId,
            'organization_id' => $this->orgBId,
            'plan_id' => $this->planId,
            'status' => 'trialing',
            'billing_cycle' => 'monthly',
            'starts_at' => now()->subDays(31),
            'trial_ends_at' => now()->subDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        try {
            $this->clearRlsContext();
        } catch (\Throwable $e) {
            // ignore
        }

        $this->cleanupFixtures();

        parent::tearDown();
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    private function setRlsContext(string $orgId): void
    {
        $conn = DB::connection($this->runtimeConnection);
        if ($conn->transactionLevel() === 0) {
            $conn->beginTransaction();
        }
        $conn->statement("SELECT set_config('app.current_organization_id', ?, true)", [$orgId]);
    }

    private function clearRlsContext(): void
    {
        $conn = DB::connection($this->runtimeConnection);
        if ($conn->transactionLevel() > 0) {
            $conn->statement("SELECT set_config('app.current_organization_id', '', true)");
            $conn->commit();
        }
    }

    /**
     * Cross-Organization discovery — the sanctioned privileged path.
     *
     * @return array<int, string> Organization ids with a due trialing subscription.
     */
    private function discoverDueOrganizationIds(array $orgIds): array
    {
        return DB::connection($this->adminConnection)
            ->table('subscriptions')
            ->whereIn('organization_id', $orgIds)
            ->where('status', 'trialing')
            ->whereNotNull('trial_ends_at')
            ->where('trial_ends_at', '<=', now())
            ->pluck('organization_id')
            ->all();
    }

    /**
     * Perform the expiry transition for one Organization inside its RLS context
     * on the restricted runtime connection (mirrors expireDueTrials()).
     */
    private function expireWithinContext(string $orgId, string $subscriptionId): bool
    {
        $this->setRlsContext($orgId);

        $conn = DB::connection($this->runtimeConnection);

        $subscription = $conn->table('subscriptions')
            ->where('id', $subscriptionId)
            ->where('status', 'trialing')
            ->lockForUpdate()
            ->first();

        if ($subscription === null) {
            $this->clearRlsContext();
            return false;
        }

        $conn->table('subscriptions')
            ->where('id', $subscriptionId)
            ->update(['status' => 'expired', 'updated_at' => now()]);

        $conn->table('billing_events')->insert([
            'id' => Str::uuid()->toString(),
            'subscription_id' => $subscriptionId,
            'type' => 'trial_ended',
            'description' => 'Trial ended',
            'payload' => json_encode(['trial_ends_at' => (string) $subscription->trial_ends_at]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->clearRlsContext();

        return true;
    }

    private function cleanupFixtures(): void
    {
        try {
            $admin = DB::connection($this->adminConnection);
            $admin->statement('SET row_security = off');

            $admin->statement("
                DELETE FROM billing_events WHERE subscription_id IN (
                    SELECT id FROM subscriptions WHERE organization_id IN (
                        SELECT id FROM organizations WHERE owner_user_id IN (
                            SELECT id FROM users WHERE email LIKE 'sweep-%@test.tybuel'
                        )
                    )
                )
            ");

            $admin->statement("
                DELETE FROM subscriptions WHERE organization_id IN (
                    SELECT id FROM organizations WHERE owner_user_id IN (
                        SELECT id FROM users WHERE email LIKE 'sweep-%@test.tybuel'
                    )
                )
            ");

            $admin->statement("
                DELETE FROM organizations WHERE owner_user_id IN (
                    SELECT id FROM users WHERE email LIKE 'sweep-%@test.tybuel'
                )
            ");

            $admin->statement("DELETE FROM users WHERE email LIKE 'sweep-%@test.tybuel'");
        } catch (\Throwable $e) {
            // ignore
        }
    }

    // =========================================================================
    // 1. PRIVILEGED CROSS-ORGANIZATION DISCOVERY
    // =========================================================================

    #[Test]
    public function admin_connection_discovers_due_trials_across_organizations(): void
    {
        $due = $this->discoverDueOrganizationIds([$this->orgAId, $this->orgBId]);

        sort($due);
        $expected = [$this->orgAId, $this->orgBId];
        sort($expected);

        $this->assertSame($expected, $due, 'The privileged connection must discover every due Organization.');
    }

    #[Test]
    public function restricted_runtime_role_cannot_perform_cross_tenant_discovery_without_context(): void
    {
        // With no Organization context the runtime role sees no subscriptions at all.
        $this->setRlsContext('');

        $visible = DB::connection($this->runtimeConnection)
            ->table('subscriptions')
            ->whereIn('organization_id', [$this->orgAId, $this->orgBId])
            ->pluck('organization_id')
            ->all();

        $this->assertCount(0, $visible, 'Without context the runtime role must not see any Organization subscription.');
    }

    // =========================================================================
    // 2. PER-ORGANIZATION RLS ISOLATION DURING TRANSITION
    // =========================================================================

    #[Test]
    public function org_a_context_cannot_see_org_b_subscription(): void
    {
        $this->setRlsContext($this->orgAId);

        $visible = DB::connection($this->runtimeConnection)
            ->table('subscriptions')
            ->whereIn('id', [$this->subAId, $this->subBId])
            ->pluck('id')
            ->all();

        $this->assertContains($this->subAId, $visible, 'Org A must see its own subscription.');
        $this->assertNotContains($this->subBId, $visible, 'Org A must NOT see Org B subscription.');
    }

    #[Test]
    public function org_a_context_cannot_update_org_b_subscription(): void
    {
        $this->setRlsContext($this->orgAId);

        $affected = DB::connection($this->runtimeConnection)
            ->table('subscriptions')
            ->where('id', $this->subBId)
            ->update(['status' => 'expired']);

        $this->assertEquals(0, $affected, 'RLS must block a cross-tenant subscription update.');

        $this->clearRlsContext();

        // Org B's subscription is untouched.
        $statusB = DB::connection($this->adminConnection)
            ->table('subscriptions')->where('id', $this->subBId)->value('status');
        $this->assertSame('trialing', $statusB);
    }

    // =========================================================================
    // 3. FAIL-CLOSED CONTEXT
    // =========================================================================

    #[Test]
    public function missing_context_fails_closed(): void
    {
        $this->setRlsContext('');

        $this->assertNull(
            DB::connection($this->runtimeConnection)->table('subscriptions')->where('id', $this->subAId)->first(),
            'Missing Organization context must expose no subscription.'
        );
    }

    #[Test]
    public function foreign_organization_context_fails_closed(): void
    {
        // A syntactically valid but non-existent Organization id.
        $this->setRlsContext(Str::uuid()->toString());

        $count = DB::connection($this->runtimeConnection)
            ->table('subscriptions')
            ->whereIn('id', [$this->subAId, $this->subBId])
            ->count();

        $this->assertEquals(0, $count, 'A foreign Organization context must expose no subscription.');
    }

    // =========================================================================
    // 4. TRANSITION UNDER CORRECT CONTEXT
    // =========================================================================

    #[Test]
    public function each_expiry_transition_executes_under_its_own_organization_context(): void
    {
        $due = $this->discoverDueOrganizationIds([$this->orgAId, $this->orgBId]);
        $this->assertCount(2, $due);

        $this->assertTrue($this->expireWithinContext($this->orgAId, $this->subAId));
        $this->assertTrue($this->expireWithinContext($this->orgBId, $this->subBId));

        $admin = DB::connection($this->adminConnection);
        $this->assertSame('expired', $admin->table('subscriptions')->where('id', $this->subAId)->value('status'));
        $this->assertSame('expired', $admin->table('subscriptions')->where('id', $this->subBId)->value('status'));

        // Exactly one billing event per transition.
        $events = $admin->table('billing_events')
            ->whereIn('subscription_id', [$this->subAId, $this->subBId])
            ->where('type', 'trial_ended')
            ->count();
        $this->assertSame(2, $events);
    }

    #[Test]
    public function transition_is_scoped_so_org_a_context_cannot_transition_org_b(): void
    {
        // Attempt Org B's transition while in Org A's context — must be a no-op.
        $transitioned = $this->expireWithinContext($this->orgAId, $this->subBId);

        $this->assertFalse($transitioned, 'A cross-tenant transition must not be possible.');
        $this->assertSame(
            'trialing',
            DB::connection($this->adminConnection)->table('subscriptions')->where('id', $this->subBId)->value('status')
        );
    }

    // =========================================================================
    // 5. IDEMPOTENCY
    // =========================================================================

    #[Test]
    public function repeated_sweep_is_idempotent(): void
    {
        $this->expireWithinContext($this->orgAId, $this->subAId);
        $this->expireWithinContext($this->orgBId, $this->subBId);

        // First sweep already ran; a second discovery finds nothing due.
        $this->assertCount(0, $this->discoverDueOrganizationIds([$this->orgAId, $this->orgBId]));

        // Re-running the transition is a no-op and does not duplicate billing events.
        $this->assertFalse($this->expireWithinContext($this->orgAId, $this->subAId));

        $events = DB::connection($this->adminConnection)
            ->table('billing_events')
            ->where('subscription_id', $this->subAId)
            ->where('type', 'trial_ended')
            ->count();

        $this->assertSame(1, $events);
    }
}
