<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Plan;
use App\Models\PlanEntitlement;
use App\Models\Provider;
use App\Models\ProviderUser;
use App\Models\Service;
use App\Models\Location;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CE-2 — Business backend entitlement enforcement.
 *
 * Organization-level capabilities are enforced through
 * OrganizationCapabilityMiddleware (alias `org.capability`) and the
 * BRANDING_CUSTOM payload check in WebsiteConfigurationController:
 *
 *  - Starter        : denied analytics, intelligence, service/location
 *                     booking-rule writes and custom branding; booking-config
 *                     reads and standard theme edits stay open.
 *  - Professional+  : allowed advanced analytics + service/location rules.
 *  - Premium+       : + Intelligence Center + custom branding.
 *  - Enterprise     : inherits Premium.
 *  - Free trial     : full experience.
 *
 * Denials are 403 with {message, capability, required_plan, upgrade_info}.
 */
class BusinessEntitlementEnforcementTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure the plan row and the given feature entitlements exist.
     * Idempotent against migration-seeded rows.
     */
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

    /**
     * Create an organization, a salon provider linked to it, an owner user
     * and an active subscription to the given plan. Returns [token, provider].
     */
    private function actorForPlan(string $planSlug, array $codes): array
    {
        $plan = $this->ensurePlan($planSlug, $codes);

        $org = Organization::factory()->create();
        $provider = Provider::factory()->forOrganization($org)->create([
            'type'   => 'salon',
            'active' => true,
        ]);

        $user = User::factory()->create(['status' => 'active']);
        ProviderUser::factory()->owner()->create([
            'user_id'    => $user->id,
            'provider_id'=> $provider->id,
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

    private const PRO_CODES = ['ANALYTICS_ADVANCED', 'BOOKING_SERVICE_RULES', 'BOOKING_LOCATION_RULES'];
    private const PREMIUM_CODES = ['ANALYTICS_ADVANCED', 'BOOKING_SERVICE_RULES', 'BOOKING_LOCATION_RULES', 'INTELLIGENCE_AI', 'BRANDING_CUSTOM'];

    // --- Advanced analytics (Professional+) ----------------------------

    public function test_starter_is_denied_advanced_analytics_with_consistent_shape(): void
    {
        [$token] = $this->actorForPlan('starter', []);

        $response = $this->withToken($token)->getJson('/api/v1/analytics');

        $response->assertStatus(403)
            ->assertJsonStructure(['message', 'capability', 'required_plan', 'upgrade_info'])
            ->assertJson([
                'capability'    => 'ANALYTICS_ADVANCED',
                'required_plan' => 'Professional',
            ]);
    }

    public function test_professional_can_read_advanced_analytics(): void
    {
        [$token] = $this->actorForPlan('professional', self::PRO_CODES);

        $this->withToken($token)->getJson('/api/v1/analytics')->assertStatus(200);
    }

    public function test_provider_without_subscription_is_denied_advanced_analytics(): void
    {
        $org = Organization::factory()->create();
        $provider = Provider::factory()->forOrganization($org)->create(['type' => 'salon', 'active' => true]);
        $user = User::factory()->create(['status' => 'active']);
        ProviderUser::factory()->owner()->create(['user_id' => $user->id, 'provider_id' => $provider->id]);
        $token = $user->createToken('test-token')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/analytics')->assertStatus(403);
    }

    // --- Intelligence Center (Premium+) --------------------------------

    public function test_starter_is_denied_intelligence_center(): void
    {
        [$token] = $this->actorForPlan('starter', []);

        $this->withToken($token)->getJson('/api/v1/analytics/intelligence')
            ->assertStatus(403)
            ->assertJson([
                'capability'    => 'INTELLIGENCE_AI',
                'required_plan' => 'Premium',
            ]);
    }

    public function test_professional_is_denied_intelligence_center(): void
    {
        [$token] = $this->actorForPlan('professional', self::PRO_CODES);

        $this->withToken($token)->getJson('/api/v1/analytics/intelligence')
            ->assertStatus(403)
            ->assertJson(['capability' => 'INTELLIGENCE_AI']);
    }

    public function test_premium_can_read_intelligence_center(): void
    {
        [$token] = $this->actorForPlan('premium', self::PREMIUM_CODES);

        $this->withToken($token)->getJson('/api/v1/analytics/intelligence')->assertStatus(200);
    }

    // --- Service-specific booking rules (Professional+) ----------------

    public function test_starter_is_denied_service_booking_rule_writes(): void
    {
        [$token, $provider] = $this->actorForPlan('starter', []);
        $service = Service::factory()->create(['provider_id' => $provider->id]);

        $this->withToken($token)
            ->putJson("/api/v1/services/{$service->id}/booking-config", [])
            ->assertStatus(403)
            ->assertJson([
                'capability'    => 'BOOKING_SERVICE_RULES',
                'required_plan' => 'Professional',
            ]);

        $this->withToken($token)
            ->postJson("/api/v1/services/{$service->id}/booking-config/reset")
            ->assertStatus(403);
    }

    public function test_professional_can_write_service_booking_rules(): void
    {
        [$token, $provider] = $this->actorForPlan('professional', self::PRO_CODES);
        $service = Service::factory()->create(['provider_id' => $provider->id]);

        $this->withToken($token)
            ->putJson("/api/v1/services/{$service->id}/booking-config", [])
            ->assertStatus(200);
    }

    // --- Location-specific booking rules (Professional+) ---------------

    public function test_starter_is_denied_location_booking_rule_writes(): void
    {
        [$token, $provider] = $this->actorForPlan('starter', []);
        $location = Location::factory()->create(['provider_id' => $provider->id]);

        $this->withToken($token)
            ->putJson("/api/v1/locations/{$location->id}/booking-config", [])
            ->assertStatus(403)
            ->assertJson([
                'capability'    => 'BOOKING_LOCATION_RULES',
                'required_plan' => 'Professional',
            ]);

        $this->withToken($token)
            ->postJson("/api/v1/locations/{$location->id}/booking-config/reset")
            ->assertStatus(403);
    }

    public function test_professional_can_write_location_booking_rules(): void
    {
        [$token, $provider] = $this->actorForPlan('professional', self::PRO_CODES);
        $location = Location::factory()->create(['provider_id' => $provider->id]);

        $this->withToken($token)
            ->putJson("/api/v1/locations/{$location->id}/booking-config", [])
            ->assertStatus(200);
    }

    // --- Custom branding (Premium+) ------------------------------------

    public function test_starter_is_denied_custom_branding_writes(): void
    {
        [$token, $provider] = $this->actorForPlan('starter', []);

        $this->withToken($token)
            ->putJson("/api/v1/website-config/salon/{$provider->id}", [
                'custom_colors' => ['primary' => '#112233'],
            ])
            ->assertStatus(403)
            ->assertJson([
                'capability'    => 'BRANDING_CUSTOM',
                'required_plan' => 'Premium',
            ]);
    }

    public function test_professional_is_denied_custom_branding_writes(): void
    {
        [$token, $provider] = $this->actorForPlan('professional', self::PRO_CODES);

        $this->withToken($token)
            ->putJson("/api/v1/website-config/salon/{$provider->id}", [
                'custom_fonts' => ['heading' => 'Inter'],
            ])
            ->assertStatus(403);
    }

    public function test_premium_can_write_custom_branding(): void
    {
        [$token, $provider] = $this->actorForPlan('premium', self::PREMIUM_CODES);

        $this->withToken($token)
            ->putJson("/api/v1/website-config/salon/{$provider->id}", [
                'custom_colors' => ['primary' => '#112233'],
            ])
            ->assertStatus(200);
    }

    public function test_starter_can_still_write_standard_website_theme(): void
    {
        [$token, $provider] = $this->actorForPlan('starter', []);

        $this->withToken($token)
            ->putJson("/api/v1/website-config/salon/{$provider->id}", [
                'theme' => 'minimal_studio',
            ])
            ->assertStatus(200);
    }

    // --- Grandfathered reads stay open ---------------------------------

    public function test_starter_can_still_read_service_booking_config(): void
    {
        [$token, $provider] = $this->actorForPlan('starter', []);
        $service = Service::factory()->create(['provider_id' => $provider->id]);

        $this->withToken($token)
            ->getJson("/api/v1/services/{$service->id}/booking-config")
            ->assertStatus(200);
    }

    public function test_starter_can_still_read_location_booking_config(): void
    {
        [$token, $provider] = $this->actorForPlan('starter', []);
        $location = Location::factory()->create(['provider_id' => $provider->id]);

        $this->withToken($token)
            ->getJson("/api/v1/locations/{$location->id}/booking-config")
            ->assertStatus(200);
    }

    public function test_starter_is_denied_location_reminder_configuration(): void
    {
        // CE-3 item 4: location-specific reminders ride inside the location
        // booking-config policy — the write path must stay denied for Starter.
        [$token, $provider] = $this->actorForPlan('starter', []);
        $location = Location::factory()->create(['provider_id' => $provider->id]);

        $this->withToken($token)
            ->putJson("/api/v1/locations/{$location->id}/booking-config", [
                'booking_policy_override' => [
                    'reminders' => [
                        ['id' => 'r1', 'minutes' => 60, 'enabled' => true, 'label' => '1 hour before'],
                    ],
                ],
            ])
            ->assertStatus(403)
            ->assertJson([
                'capability'    => 'BOOKING_LOCATION_RULES',
                'required_plan' => 'Professional',
            ]);
    }

    // --- Trial and Enterprise ------------------------------------------

    public function test_free_trial_receives_full_access(): void
    {
        [$token] = $this->actorForPlan('free-trial', self::PREMIUM_CODES);

        $this->withToken($token)->getJson('/api/v1/analytics')->assertStatus(200);
        $this->withToken($token)->getJson('/api/v1/analytics/intelligence')->assertStatus(200);
    }

    public function test_enterprise_inherits_premium_access(): void
    {
        [$token] = $this->actorForPlan('enterprise', self::PREMIUM_CODES);

        $this->withToken($token)->getJson('/api/v1/analytics')->assertStatus(200);
        $this->withToken($token)->getJson('/api/v1/analytics/intelligence')->assertStatus(200);
    }
}
