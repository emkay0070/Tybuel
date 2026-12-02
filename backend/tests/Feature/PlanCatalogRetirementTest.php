<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\PlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Change 3 — retire the permanent `free` plan and the legacy trial pseudo-plans
 * from new business onboarding and subscription selection.
 *
 * Retirement is soft: plan rows are preserved so historical subscriptions keep
 * resolving, and PlanService excludes the retired slugs defensively at query
 * time (belt-and-braces alongside the is_active data migration).
 */
class PlanCatalogRetirementTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The default `free-trial` plan is seeded by an earlier migration; the
     * retirement migration must have deactivated it.
     */
    public function test_retirement_migration_deactivates_the_legacy_trial_plan(): void
    {
        $freeTrial = Plan::where('slug', 'free-trial')->first();

        $this->assertNotNull($freeTrial);
        $this->assertFalse((bool) $freeTrial->is_active);
    }

    public function test_retired_slugs_are_excluded_from_business_listings_even_when_active(): void
    {
        // Re-activate the retired slugs to prove the query-time filter, not
        // merely the data migration, is doing the work.
        Plan::create([
            'provider_type' => 'salon',
            'name'          => 'Free',
            'slug'          => 'free',
            'monthly_price' => 0,
            'is_active'     => true,
        ]);

        Plan::where('slug', 'free-trial')
            ->update(['provider_type' => 'salon', 'is_active' => true]);

        Plan::create([
            'provider_type' => 'salon',
            'name'          => 'Salon Growth',
            'slug'          => 'salon-growth-test',
            'monthly_price' => 50000,
            'is_active'     => true,
        ]);

        $slugs = app(PlanService::class)
            ->getActivePlansByProvider('salon')
            ->pluck('slug')
            ->all();

        $this->assertContains('salon-growth-test', $slugs);
        $this->assertNotContains('free', $slugs);
        $this->assertNotContains('free-trial', $slugs);
    }

    public function test_all_active_plans_excludes_every_retired_slug(): void
    {
        Plan::create([
            'provider_type' => 'salon',
            'name'          => 'Free',
            'slug'          => 'free',
            'monthly_price' => 0,
            'is_active'     => true,
        ]);

        Plan::create([
            'provider_type' => 'spa',
            'name'          => 'Free Trial',
            'slug'          => 'spa-free-trial',
            'monthly_price' => 0,
            'is_active'     => true,
        ]);

        Plan::where('slug', 'free-trial')->update(['is_active' => true]);

        $slugs = app(PlanService::class)->getAllActivePlans()->pluck('slug')->all();

        $this->assertNotContains('free', $slugs);
        $this->assertNotContains('free-trial', $slugs);
        $this->assertNotContains('spa-free-trial', $slugs);
    }

    public function test_historical_subscription_referencing_a_retired_plan_still_resolves(): void
    {
        $org = Organization::factory()->create();

        $free = Plan::create([
            'provider_type' => 'salon',
            'name'          => 'Free',
            'slug'          => 'free',
            'monthly_price' => 0,
            'is_active'     => false,
        ]);

        $subscription = Subscription::create([
            'organization_id' => $org->id,
            'plan_id'         => $free->id,
            'status'          => 'active',
            'starts_at'       => now(),
        ]);

        // The plan row is preserved (never deleted), so history keeps resolving.
        $this->assertSame('free', $subscription->fresh()->plan->slug);
    }
}
