<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Plan;
use App\Models\PlanEntitlement;
use App\Models\Provider;
use App\Models\ProviderUser;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CE-3 — Capability discovery endpoint (single source of truth for the
 * frontend capability hook).
 *
 *  - Attached owner reads the CapabilityResolver summary for their provider.
 *  - Features reflect the Organization's entitlements (Professional+ /
 *    Premium+ codes appear only when granted).
 *  - Providers the user is not attached to are refused (tenant isolation).
 */
class BusinessCapabilityDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private function actorForPlan(string $planSlug, array $codes): array
    {
        $plan = Plan::where('slug', $planSlug)->first() ?? Plan::create([
            'name'          => ucfirst($planSlug),
            'slug'          => $planSlug,
            'monthly_price' => 50000,
            'is_active'     => true,
        ]);

        foreach ($codes as $code) {
            PlanEntitlement::firstOrCreate(
                ['plan_id' => $plan->id, 'resource_code' => $code],
                ['limit' => 1, 'reset_period' => 'never', 'is_active' => true]
            );
        }

        $org = Organization::factory()->create();
        $provider = Provider::factory()->forOrganization($org)->create([
            'type'   => 'salon',
            'active' => true,
        ]);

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

        return [$token, $provider];
    }

    public function test_attached_owner_reads_capability_summary(): void
    {
        [$token, $provider] = $this->actorForPlan('professional', [
            'ANALYTICS_ADVANCED',
            'BOOKING_SERVICE_RULES',
            'BOOKING_LOCATION_RULES',
        ]);

        $this->withToken($token)
            ->getJson("/api/v1/providers/{$provider->id}/capabilities")
            ->assertStatus(200)
            ->assertJsonStructure(['has_subscription', 'plan', 'features', 'resources', 'credits'])
            ->assertJsonPath('has_subscription', true)
            ->assertJsonPath('plan.slug', 'professional');
    }

    public function test_starter_summary_contains_no_advanced_features(): void
    {
        [$token, $provider] = $this->actorForPlan('starter', []);

        $response = $this->withToken($token)
            ->getJson("/api/v1/providers/{$provider->id}/capabilities");

        $response->assertStatus(200)->assertJsonPath('has_subscription', true);
        $features = $response->json('features') ?? [];
        $this->assertArrayNotHasKey('ANALYTICS_ADVANCED', $features);
        $this->assertArrayNotHasKey('INTELLIGENCE_AI', $features);
        $this->assertArrayNotHasKey('BOOKING_SERVICE_RULES', $features);
        $this->assertArrayNotHasKey('BRANDING_CUSTOM', $features);
    }

    public function test_foreign_provider_capability_read_is_forbidden(): void
    {
        [$token] = $this->actorForPlan('professional', ['ANALYTICS_ADVANCED']);

        $foreignOrg = Organization::factory()->create();
        $foreignProvider = Provider::factory()->forOrganization($foreignOrg)->create(['type' => 'salon']);

        $this->withToken($token)
            ->getJson("/api/v1/providers/{$foreignProvider->id}/capabilities")
            ->assertStatus(403);
    }

    public function test_feature_check_reports_granted_capability(): void
    {
        [$token, $provider] = $this->actorForPlan('premium', [
            'ANALYTICS_ADVANCED',
            'INTELLIGENCE_AI',
            'BRANDING_CUSTOM',
            'BOOKING_SERVICE_RULES',
            'BOOKING_LOCATION_RULES',
        ]);

        $this->withToken($token)
            ->getJson("/api/v1/providers/{$provider->id}/capabilities/feature/INTELLIGENCE_AI")
            ->assertStatus(200)
            ->assertJson(['allowed' => true, 'feature' => 'INTELLIGENCE_AI']);
    }

    public function test_feature_check_reports_denied_capability(): void
    {
        [$token, $provider] = $this->actorForPlan('starter', []);

        $this->withToken($token)
            ->getJson("/api/v1/providers/{$provider->id}/capabilities/feature/ANALYTICS_ADVANCED")
            ->assertStatus(200)
            ->assertJson(['allowed' => false, 'feature' => 'ANALYTICS_ADVANCED']);
    }
}
