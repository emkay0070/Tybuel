<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\PlanEntitlement;
use App\Models\Provider;
use App\Models\ProviderBookingConfig;
use App\Models\ProviderUser;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * CE-4 (4C) — OrganizationCapabilityMiddleware context integrity.
 *
 * Missing or invalid provider context can never bypass enforcement:
 *  - a user without provider context is failed CLOSED on gated routes
 *    (standard denial shape, no pass-through);
 *  - a multi-workspace user is checked against the provider that OWNS the
 *    targeted resource — another workspace's entitlements never stand in;
 *  - users not attached to the owning provider fall through to the
 *    controller's tenant-isolation denials, which always deny.
 */
class BusinessCapabilityContextTest extends TestCase
{
    use RefreshDatabase;

    private const PRO_CODES = ['ANALYTICS_ADVANCED', 'BOOKING_SERVICE_RULES', 'BOOKING_LOCATION_RULES'];
    private const PREMIUM_CODES = ['ANALYTICS_ADVANCED', 'BOOKING_SERVICE_RULES', 'BOOKING_LOCATION_RULES', 'INTELLIGENCE_AI', 'BRANDING_CUSTOM'];

    private function ensurePlan(string $slug, array $codes): Plan
    {
        $plan = Plan::where('slug', $slug)->first() ?? Plan::create([
            'name'          => ucfirst($slug),
            'slug'          => $slug,
            'monthly_price' => 50000,
            'is_active'     => true,
        ]);

        foreach ($codes as $code) {
            PlanEntitlement::firstOrCreate(
                ['plan_id' => $plan->id, 'resource_code' => $code],
                ['limit' => 1, 'reset_period' => 'never', 'is_active' => true]
            );
        }

        return $plan;
    }

    /** Organization + salon provider + owner + active subscription. Returns [token, provider]. */
    private function actorForPlan(string $planSlug, array $codes): array
    {
        $plan = $this->ensurePlan($planSlug, $codes);

        $org = Organization::factory()->create();
        $provider = Provider::factory()->forOrganization($org)->create(['type' => 'salon', 'active' => true]);

        $user = User::factory()->create(['status' => 'active']);
        ProviderUser::factory()->owner()->create([
            'user_id'     => $user->id,
            'provider_id' => $provider->id,
        ]);

        Subscription::create([
            'organization_id' => $org->id,
            'provider_id'     => $provider->id,
            'plan_id'         => $plan->id,
            'billing_cycle'   => 'monthly',
            'status'          => 'active',
            'starts_at'       => now(),
        ]);

        $token = $user->createToken('test-token')->plainTextToken;

        return [$token, $provider, $user];
    }

    private function attachUserTo(User $user, Provider $provider, \DateTimeInterface $createdAt): void
    {
        DB::table('provider_users')->insert([
            'id'              => (string) Str::uuid(),
            'provider_id'     => $provider->id,
            'user_id'         => $user->id,
            'role'            => 'owner',
            'authority_scope' => 'provider_wide',
            'created_at'      => $createdAt,
            'updated_at'      => $createdAt,
        ]);
    }

    public function test_gated_route_without_provider_context_fails_closed_upstream(): void
    {
        // An active account with no workspace is failed CLOSED by
        // ResolveProviderContext (PROVIDER_CONTEXT_MISSING) before the
        // request can reach any controller (route chain:
        // organization.context → organization.db_context → provider.context →
        // location.context → org.capability). Never a pass-through, never 200.
        $user = User::factory()->create(['status' => 'active']);
        $token = $user->createToken('test-token')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/analytics')
            ->assertStatus(403)
            ->assertJson(['code' => 'PROVIDER_CONTEXT_MISSING']);
    }

    public function test_capability_middleware_fails_closed_when_provider_context_is_absent(): void
    {
        // A principal that slips past provider-context resolution (a
        // non-active status skips its provider check) while holding no
        // provider at all must still be failed CLOSED by
        // OrganizationCapabilityMiddleware itself, with the standard denial
        // shape — never a pass-through to the controller, never 200.
        //
        // Separate method: Sanctum's RequestGuard caches the first resolved
        // identity for the application lifetime, so one test method may use
        // exactly one authenticated identity.
        $unattached = User::factory()->create(['status' => 'suspended']);
        $token = $unattached->createToken('test-token')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/analytics')
            ->assertStatus(403)
            ->assertJsonStructure(['message', 'capability', 'required_plan', 'upgrade_info'])
            ->assertJson(['capability' => 'ANALYTICS_ADVANCED']);
    }

    public function test_gated_resource_write_checks_the_target_workspace_not_the_current_one(): void
    {
        // One user, two workspaces:
        //   orgA = Premium (most recently attached → becomes currentProvider)
        //   orgB = Starter (owns the targeted location)
        $premiumPlan = $this->ensurePlan('premium', self::PREMIUM_CODES);
        $starterPlan = $this->ensurePlan('starter', []);

        $user = User::factory()->create(['status' => 'active']);

        // orgA — Premium, attached LAST so currentProvider() resolves to it.
        $orgA = Organization::factory()->create();
        $providerA = Provider::factory()->forOrganization($orgA)->create(['type' => 'salon', 'active' => true]);
        Subscription::create([
            'organization_id' => $orgA->id,
            'provider_id'     => $providerA->id,
            'plan_id'         => $premiumPlan->id,
            'billing_cycle'   => 'monthly',
            'status'          => 'active',
            'starts_at'       => now(),
        ]);
        $this->attachUserTo($user, $providerA, now());

        // orgB — Starter, attached earlier; owns the targeted location.
        $orgB = Organization::factory()->create();
        $providerB = Provider::factory()->forOrganization($orgB)->create(['type' => 'salon', 'active' => true]);
        Subscription::create([
            'organization_id' => $orgB->id,
            'provider_id'     => $providerB->id,
            'plan_id'         => $starterPlan->id,
            'billing_cycle'   => 'monthly',
            'status'          => 'active',
            'starts_at'       => now(),
        ]);
        $this->attachUserTo($user, $providerB, now()->subDay());

        $locationOnB = Location::factory()->create(['provider_id' => $providerB->id]);
        $token = $user->createToken('test-token')->plainTextToken;

        // The Starter workspace's own entitlements must govern the write —
        // the Premium workspace standing in as currentProvider is the bypass
        // this test locks against.
        $this->withToken($token)
            ->putJson("/api/v1/locations/{$locationOnB->id}/booking-config", [
                'booking_policy_override' => ['reminders' => []],
            ])
            ->assertStatus(403)
            ->assertJson([
                'capability'    => 'BOOKING_LOCATION_RULES',
                'required_plan' => 'Professional',
            ]);

        // Nothing was written through the bypass attempt.
        $this->assertNull(
            ProviderBookingConfig::where('provider_id', $providerB->id)->first(),
            'A denied capability check must never persist configuration'
        );

        // Sanity: the same user still passes when targeting their own
        // entitled workspace — enforcement is targeted, not blanket.
        $locationOnA = Location::factory()->create(['provider_id' => $providerA->id]);
        $this->withToken($token)
            ->putJson("/api/v1/locations/{$locationOnA->id}/booking-config", [])
            ->assertStatus(200);
    }

    public function test_unattached_user_is_denied_by_tenant_isolation_on_gated_writes(): void
    {
        [$token] = $this->actorForPlan('premium', self::PREMIUM_CODES);

        // A foreign workspace (user has no attachment to it).
        $foreignOrg = Organization::factory()->create();
        $foreignProvider = Provider::factory()->forOrganization($foreignOrg)->create(['type' => 'salon', 'active' => true]);
        $foreignLocation = Location::factory()->create(['provider_id' => $foreignProvider->id]);

        $response = $this->withToken($token)
            ->putJson("/api/v1/locations/{$foreignLocation->id}/booking-config", [
                'booking_policy_override' => ['reminders' => []],
            ]);

        // The controller's ownership check (CE-4, Option B) owns this case:
        // no provider_users membership on the owning provider → 403, and
        // nothing is ever persisted through the cross-tenant attempt.
        $response->assertStatus(403)
            ->assertJson(['message' => 'You do not have access to this provider']);
        $this->assertNull(ProviderBookingConfig::where('provider_id', $foreignProvider->id)->first());
    }
}
