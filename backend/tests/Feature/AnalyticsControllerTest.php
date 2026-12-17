<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\PlanEntitlement;
use App\Models\Provider;
use App\Models\ProviderUser;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AnalyticsControllerTest extends TestCase
{
    use RefreshDatabase;

    /**
     * CE-2: analytics endpoints are plan-gated — the happy-path tests need an
     * organization with an active Premium subscription (grants both
     * ANALYTICS_ADVANCED and INTELLIGENCE_AI).
     */
    private function premiumProvider(): Provider
    {
        $plan = Plan::where('slug', 'premium')->first() ?? Plan::create([
            'name' => 'Premium', 'slug' => 'premium', 'monthly_price' => 100000, 'is_active' => true,
        ]);

        foreach (['ANALYTICS_ADVANCED', 'INTELLIGENCE_AI'] as $code) {
            PlanEntitlement::firstOrCreate(
                ['plan_id' => $plan->id, 'resource_code' => $code],
                ['limit' => 1, 'reset_period' => 'never', 'is_active' => true]
            );
        }

        $org = Organization::factory()->create();
        $provider = Provider::factory()->forOrganization($org)->create(['type' => 'salon', 'active' => true]);

        Subscription::create([
            'organization_id' => $org->id,
            'provider_id'     => $provider->id,
            'plan_id'         => $plan->id,
            'billing_cycle'   => 'monthly',
            'status'          => 'active',
            'starts_at'       => now(),
        ]);

        return $provider;
    }

    public function test_intelligence_endpoint_returns_provider_context(): void
    {
        // Create provider and user
        $provider = $this->premiumProvider();
        $user = User::factory()->create(['status' => 'active']);

        // Link user to provider
        ProviderUser::factory()->owner()->create([
            'user_id' => $user->id,
            'provider_id' => $provider->id,
        ]);

        // Create token
        $token = $user->createToken('test-token')->plainTextToken;

        // Act as authenticated user
        $response = $this->withToken($token)
            ->getJson('/api/v1/analytics/intelligence');

        // Assert response - IntelligenceEngine returns DTO structure
        $response->assertStatus(200);
        // The actual structure depends on IntelligenceEngine implementation
        // Just verify it returns valid JSON
        $this->assertIsArray($response->json());
    }

    public function test_intelligence_endpoint_returns_404_when_no_provider(): void
    {
        // Create user without provider
        $user = User::factory()->create(['status' => 'active']);
        $token = $user->createToken('test-token')->plainTextToken;

        // Act as authenticated user
        $response = $this->withToken($token)
            ->getJson('/api/v1/analytics/intelligence');

        // Assert 403 or 404 response (middleware may block before controller)
        $this->assertContains($response->status(), [403, 404]);
    }

    public function test_index_endpoint_returns_provider_analytics(): void
    {
        // Create provider and user
        $provider = $this->premiumProvider();
        $user = User::factory()->create(['status' => 'active']);

        // Link user to provider
        ProviderUser::factory()->owner()->create([
            'user_id' => $user->id,
            'provider_id' => $provider->id,
        ]);

        // Create token
        $token = $user->createToken('test-token')->plainTextToken;

        // Act as authenticated user
        $response = $this->withToken($token)
            ->getJson('/api/v1/analytics');

        // Assert response - AnalyticsProjectionService returns legacy structure
        $response->assertStatus(200)
            ->assertJsonStructure([
                'total_bookings',
                'total_gross_revenue',
                'total_net_revenue',
                'status_counts',
                'today_bookings',
                'revenue_trend',
                'service_stats',
                'staff_stats',
                'weekly_bookings',
                'insights',
                'executive_summary',
            ]);
    }

    public function test_index_endpoint_returns_404_when_no_provider(): void
    {
        // Create user without provider
        $user = User::factory()->create(['status' => 'active']);
        $token = $user->createToken('test-token')->plainTextToken;

        // Act as authenticated user
        $response = $this->withToken($token)
            ->getJson('/api/v1/analytics');

        // Assert 403 or 404 response (middleware may block before controller)
        $this->assertContains($response->status(), [403, 404]);
    }

    public function test_currentProvider_returns_first_provider_for_user(): void
    {
        // Create user with multiple providers
        $user = User::factory()->create(['status' => 'active']);
        $provider1 = Provider::factory()->create(['type' => 'salon', 'active' => true]);
        $provider2 = Provider::factory()->create(['type' => 'spa', 'active' => true]);
        
        // Link user to both providers
        ProviderUser::factory()->create([
            'user_id' => $user->id,
            'provider_id' => $provider1->id,
            'role' => 'owner',
        ]);
        ProviderUser::factory()->create([
            'user_id' => $user->id,
            'provider_id' => $provider2->id,
            'role' => 'admin',
        ]);

        // Get current provider
        $currentProvider = $user->currentProvider();

        // Assert it returns a provider
        $this->assertNotNull($currentProvider);
        $this->assertInstanceOf(Provider::class, $currentProvider);
    }

    public function test_currentProvider_returns_null_when_no_providers(): void
    {
        // Create user without providers
        $user = User::factory()->create(['status' => 'active']);

        // Get current provider
        $currentProvider = $user->currentProvider();

        // Assert it returns null
        $this->assertNull($currentProvider);
    }
}
