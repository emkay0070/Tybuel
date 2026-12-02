<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Plan;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\Subscription;
use App\Services\CapabilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Milestone 4 — status/trial-date/entitlement consistency.
 *
 * - Subscription::isActive() must respect the trial window so status reporting
 *   cannot contradict the time-aware entitlement gate.
 * - Subscription-tier resolution must use the canonical (live) subscription and
 *   never a retained historical row.
 */
class SubscriptionStatusConsistencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        ProviderType::firstOrCreate(
            ['key' => 'salon'],
            ['name' => 'Salon', 'is_active' => true, 'is_independent' => false, 'is_owner_managed' => false]
        );
    }

    private function plan(string $name): Plan
    {
        return Plan::create([
            'name'          => $name,
            'slug'          => strtolower($name) . '-' . uniqid(),
            'monthly_price' => 50000,
            'is_active'     => true,
        ]);
    }

    public function test_is_active_requires_an_open_trial_window(): void
    {
        $lapsed = new Subscription(['status' => 'trialing', 'trial_ends_at' => now()->subDay()]);
        $open   = new Subscription(['status' => 'trialing', 'trial_ends_at' => now()->addDay()]);
        $active = new Subscription(['status' => 'active', 'trial_ends_at' => null]);

        $this->assertFalse($lapsed->isActive(), 'A lapsed trial must not report as active.');
        $this->assertFalse($lapsed->isTrialing());
        $this->assertTrue($open->isActive());
        $this->assertTrue($active->isActive());
    }

    public function test_subscription_tier_uses_the_canonical_live_subscription(): void
    {
        $org = Organization::factory()->create();
        $provider = Provider::factory()->forOrganization($org)->create();

        // Historical row inserted first — an unordered ->first() would return it.
        Subscription::create([
            'organization_id' => $org->id,
            'provider_id'     => $provider->id,
            'plan_id'         => $this->plan('Premium')->id,
            'status'          => 'expired',
            'billing_cycle'   => 'monthly',
            'starts_at'       => now()->subMonths(2),
            'ends_at'         => now()->subMonth(),
        ]);

        // Live row — the canonical subscription (Starter tier).
        Subscription::create([
            'organization_id' => $org->id,
            'provider_id'     => $provider->id,
            'plan_id'         => $this->plan('Starter')->id,
            'status'          => 'active',
            'billing_cycle'   => 'monthly',
            'starts_at'       => now()->subDays(3),
            'renews_at'       => now()->addMonth(),
            'ends_at'         => now()->addMonth(),
        ]);

        // Canonical resolution yields the live Starter tier, satisfying ">= Starter".
        $this->assertTrue(
            app(CapabilityService::class)->evaluatePolicy($provider, [
                'policy_type' => 'subscription',
                'rule_value'  => ['>=', 'Starter'],
            ])
        );
    }
}
