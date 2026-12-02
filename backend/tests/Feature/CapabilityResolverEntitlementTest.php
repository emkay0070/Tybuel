<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Plan;
use App\Models\PlanEntitlement;
use App\Models\Provider;
use App\Models\Subscription;
use App\Services\CapabilityResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CapabilityResolver must only honour a plan's paid entitlements while the
 * Organization's subscription is genuinely entitled — the mere existence of a
 * subscription row is not enough.
 *
 *  - active    → entitled;
 *  - trialing  → entitled only while the trial window is open;
 *  - past_due  → entitled only within the paid-through period;
 *  - cancelled → entitled only within the paid-through period;
 *  - expired / none → not entitled.
 */
class CapabilityResolverEntitlementTest extends TestCase
{
    use RefreshDatabase;

    private Plan $plan;
    private CapabilityResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->plan = Plan::create([
            'name'          => 'Entitlement Test Plan',
            'slug'          => 'entitlement-test-' . uniqid(),
            'monthly_price' => 50000,
            'is_active'     => true,
        ]);

        foreach ([
            ['CALENDAR_WEEK', 1, 'never'],
            ['STAFF_SEAT', 3, 'never'],
            ['SMS', 25, 'monthly'],
        ] as [$code, $limit, $reset]) {
            PlanEntitlement::create([
                'plan_id'       => $this->plan->id,
                'resource_code' => $code,
                'limit'         => $limit,
                'reset_period'  => $reset,
                'is_active'     => true,
            ]);
        }

        $this->resolver = app(CapabilityResolver::class);
    }

    private function providerWithSubscription(array $attributes): Provider
    {
        $org = Organization::factory()->create();
        $provider = Provider::factory()->forOrganization($org)->create();

        Subscription::create(array_merge([
            'organization_id' => $org->id,
            'provider_id'     => $provider->id,
            'plan_id'         => $this->plan->id,
            'billing_cycle'   => 'monthly',
            'starts_at'       => now(),
        ], $attributes));

        return $provider;
    }

    public function test_active_subscription_receives_paid_entitlements(): void
    {
        $provider = $this->providerWithSubscription(['status' => 'active']);

        $this->assertTrue($this->resolver->allows($provider->id, 'CALENDAR_WEEK'));
        $this->assertSame(3, $this->resolver->limit($provider->id, 'STAFF_SEAT'));
        $this->assertSame(25, $this->resolver->credits($provider->id, 'SMS'));
    }

    public function test_trialing_subscription_receives_entitlements_while_window_is_open(): void
    {
        $provider = $this->providerWithSubscription([
            'status'        => 'trialing',
            'trial_ends_at' => now()->addDays(30),
        ]);

        $this->assertTrue($this->resolver->allows($provider->id, 'CALENDAR_WEEK'));
        $this->assertSame(3, $this->resolver->limit($provider->id, 'STAFF_SEAT'));
    }

    public function test_expired_trial_loses_paid_entitlements(): void
    {
        $provider = $this->providerWithSubscription([
            'status'        => 'trialing',
            'trial_ends_at' => now()->subMinute(),
        ]);

        $this->assertFalse($this->resolver->allows($provider->id, 'CALENDAR_WEEK'));
        $this->assertSame(0, $this->resolver->limit($provider->id, 'STAFF_SEAT'));
        $this->assertSame(0, $this->resolver->credits($provider->id, 'SMS'));
    }

    public function test_expired_status_loses_paid_entitlements(): void
    {
        $provider = $this->providerWithSubscription([
            'status'        => 'expired',
            'trial_ends_at' => now()->subDay(),
        ]);

        $this->assertFalse($this->resolver->allows($provider->id, 'CALENDAR_WEEK'));
        $this->assertSame(0, $this->resolver->limit($provider->id, 'STAFF_SEAT'));
    }

    public function test_cancelled_subscription_keeps_access_only_within_paid_through_period(): void
    {
        $withinPeriod = $this->providerWithSubscription([
            'status'       => 'cancelled',
            'cancelled_at' => now(),
            'ends_at'      => now()->addDays(10),
        ]);
        $this->assertTrue($this->resolver->allows($withinPeriod->id, 'CALENDAR_WEEK'));

        $pastPeriod = $this->providerWithSubscription([
            'status'       => 'cancelled',
            'cancelled_at' => now(),
            'ends_at'      => now()->subDay(),
        ]);
        $this->assertFalse($this->resolver->allows($pastPeriod->id, 'CALENDAR_WEEK'));
    }

    public function test_past_due_subscription_grants_access_only_within_paid_through_period(): void
    {
        $withinPeriod = $this->providerWithSubscription([
            'status'  => 'past_due',
            'ends_at' => now()->addDays(3),
        ]);
        $this->assertTrue($this->resolver->allows($withinPeriod->id, 'CALENDAR_WEEK'));

        $pastPeriod = $this->providerWithSubscription([
            'status'  => 'past_due',
            'ends_at' => now()->subDay(),
        ]);
        $this->assertFalse($this->resolver->allows($pastPeriod->id, 'CALENDAR_WEEK'));
    }

    public function test_cached_entitlement_does_not_outlive_a_status_change(): void
    {
        $provider = $this->providerWithSubscription([
            'status'        => 'trialing',
            'trial_ends_at' => now()->addDays(30),
        ]);

        // Prime the cache while the trial is live.
        $this->assertTrue($this->resolver->allows($provider->id, 'CALENDAR_WEEK'));

        // The trial expires: eligibility must drop immediately, without any
        // explicit cache flush.
        Subscription::where('provider_id', $provider->id)->update(['status' => 'expired']);

        $this->assertFalse($this->resolver->allows($provider->id, 'CALENDAR_WEEK'));
        $this->assertSame(0, $this->resolver->limit($provider->id, 'STAFF_SEAT'));
    }

    public function test_no_subscription_grants_nothing(): void
    {
        $provider = Provider::factory()->create();

        $this->assertFalse($this->resolver->allows($provider->id, 'CALENDAR_WEEK'));
        $this->assertSame(0, $this->resolver->limit($provider->id, 'STAFF_SEAT'));
    }
}
