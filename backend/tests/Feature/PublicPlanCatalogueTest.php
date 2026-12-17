<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\ProviderType;
use App\Services\PlanService;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 3 — public catalogue consumption.
 *
 * The pricing page must be fed by the same authoritative PlanService data
 * checkout uses: active packages only, retired Free plans excluded, prices
 * read from the catalogue rows (never hardcoded), and every business category
 * resolving to a real package list so onboarding can never strand a owner on
 * an empty plan selection.
 */
class PublicPlanCatalogueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            ['key' => 'salon', 'name' => 'Salon'],
            ['key' => 'spa', 'name' => 'Spa'],
            ['key' => 'mobile_team', 'name' => 'Mobile Team'],
            ['key' => 'independent_specialist', 'name' => 'Independent Specialist'],
        ] as $type) {
            ProviderType::firstOrCreate(
                ['key' => $type['key']],
                [
                    'name'             => $type['name'],
                    'is_active'        => true,
                    'is_independent'   => false,
                    'is_owner_managed' => true,
                ]
            );
        }
    }

    public function test_public_pricing_endpoint_serves_the_authoritative_catalogue_without_authentication(): void
    {
        $this->seed(PlanSeeder::class);

        $plans = $this->getJson('/api/v1/public/plans?provider_type=salon')
            ->assertStatus(200)
            ->json('plans');

        $slugs = collect($plans)->pluck('slug')->all();

        foreach (['starter', 'professional', 'premium', 'enterprise'] as $offered) {
            $this->assertContains($offered, $slugs, "Package {$offered} must be offered publicly.");
        }

        foreach (['free', 'free-trial', 'spa-free-trial', 'specialist-free'] as $retired) {
            $this->assertNotContains($retired, $slugs, "Retired plan {$retired} must not be offered publicly.");
        }

        foreach (['specialist-starter', 'specialist-pro'] as $specialist) {
            $this->assertNotContains($specialist, $slugs, "Specialist package {$specialist} must not be sold to businesses.");
        }

        // Prices and copy come from the catalogue rows, not from the endpoint.
        $starter = collect($plans)->firstWhere('slug', 'starter');
        $this->assertEquals(50000, (float) $starter['monthly_price']);
        $this->assertEquals(500000, (float) $starter['yearly_price']);
        $this->assertSame('UGX', $starter['currency']);
        $this->assertSame('email', $starter['support_level']);
        $this->assertNotEmpty($starter['features']);
        $this->assertNotEmpty($starter['description']);
    }

    public function test_public_pricing_endpoint_rejects_unknown_provider_types(): void
    {
        $this->getJson('/api/v1/public/plans?provider_type=spaceship')
            ->assertStatus(422)
            ->assertJsonValidationErrors('provider_type');
    }

    public function test_every_business_category_resolves_to_the_single_business_catalogue(): void
    {
        $this->seed(PlanSeeder::class);

        $planService = app(PlanService::class);
        $salon = $planService->getActivePlansByProvider('salon')->pluck('slug')->all();

        $this->assertNotEmpty($salon);

        // Spa, Wellness Center and Mobile Beauty categories resolve to their
        // own provider types but share the one business catalogue — an empty
        // listing here would block onboarding plan selection and checkout.
        foreach (['spa', 'mobile_team', 'beauty_school'] as $providerType) {
            $this->assertSame(
                $salon,
                $planService->getActivePlansByProvider($providerType)->pluck('slug')->all(),
                "Business category {$providerType} must see the same packages as the salon catalogue."
            );
        }
    }

    public function test_specialist_catalogues_never_fall_back_to_business_packages(): void
    {
        $this->seed(PlanSeeder::class);

        $planService = app(PlanService::class);

        $legacy = $planService->getActivePlansByProvider('specialist')->pluck('slug')->all();
        $this->assertContains('specialist-starter', $legacy);
        $this->assertContains('specialist-pro', $legacy);
        $this->assertNotContains('starter', $legacy);

        // The canonical specialist key has no rows of its own today; it must
        // stay empty rather than selling business packages to specialists.
        $this->assertSame(
            [],
            $planService->getActivePlansByProvider('independent_specialist')->pluck('slug')->all()
        );

        // Deactivating every specialist package must not expose business ones.
        Plan::whereIn('slug', ['specialist-starter', 'specialist-pro'])->update(['is_active' => false]);

        $this->assertSame([], $planService->getActivePlansByProvider('specialist')->pluck('slug')->all());
        $this->assertGreaterThan(0, $planService->getActivePlansByProvider('salon')->count());
    }
}
