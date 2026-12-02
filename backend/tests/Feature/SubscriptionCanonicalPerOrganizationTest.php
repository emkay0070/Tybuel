<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\SubscriptionService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Change 1 — one canonical subscription per Organization.
 *
 * A blanket UNIQUE(organization_id) would forbid the historical subscription
 * rows billing history depends on. The invariant is instead enforced by a
 * PARTIAL unique index over live statuses only (trialing, active, past_due),
 * so terminal rows (cancelled, expired) accumulate freely.
 */
class SubscriptionCanonicalPerOrganizationTest extends TestCase
{
    use RefreshDatabase;

    private function plan(): Plan
    {
        return Plan::create([
            'name'          => 'Canonical Test Plan',
            'slug'          => 'canonical-test-' . uniqid(),
            'monthly_price' => 50000,
            'is_active'     => true,
        ]);
    }

    private function subscriptionFor(Organization $org, Plan $plan, string $status): Subscription
    {
        return Subscription::create([
            'organization_id' => $org->id,
            'plan_id'         => $plan->id,
            'status'          => $status,
            'starts_at'       => now(),
        ]);
    }

    public function test_second_live_subscription_for_the_same_organization_is_rejected(): void
    {
        $org = Organization::factory()->create();
        $plan = $this->plan();

        $this->subscriptionFor($org, $plan, 'active');

        $this->expectException(QueryException::class);

        // A second live row (trialing) violates the partial unique index.
        $this->subscriptionFor($org, $plan, 'trialing');
    }

    public function test_past_due_counts_as_live_and_is_also_unique(): void
    {
        $org = Organization::factory()->create();
        $plan = $this->plan();

        $this->subscriptionFor($org, $plan, 'past_due');

        $this->expectException(QueryException::class);

        $this->subscriptionFor($org, $plan, 'active');
    }

    public function test_historical_subscriptions_accumulate_without_blocking_a_new_live_one(): void
    {
        $org = Organization::factory()->create();
        $plan = $this->plan();

        // Terminal rows may pile up indefinitely for history/audit.
        $this->subscriptionFor($org, $plan, 'cancelled');
        $this->subscriptionFor($org, $plan, 'expired');
        $this->subscriptionFor($org, $plan, 'cancelled');

        $this->assertSame(3, Subscription::where('organization_id', $org->id)->count());

        // Exactly one live subscription is still permitted.
        $live = $this->subscriptionFor($org, $plan, 'active');

        $this->assertSame(4, Subscription::where('organization_id', $org->id)->count());

        $service = app(SubscriptionService::class);
        $canonical = $service->getSubscriptionByOrganization($org->id);

        $this->assertNotNull($canonical);
        $this->assertSame($live->id, $canonical->id);
    }

    public function test_canonical_lookup_prefers_the_live_row_regardless_of_creation_order(): void
    {
        $org = Organization::factory()->create();
        $plan = $this->plan();

        $live = $this->subscriptionFor($org, $plan, 'active');
        // A newer, terminal row must never shadow the live subscription.
        $this->subscriptionFor($org, $plan, 'expired');

        $canonical = app(SubscriptionService::class)->getSubscriptionByOrganization($org->id);

        $this->assertNotNull($canonical);
        $this->assertSame($live->id, $canonical->id);
    }

    public function test_has_live_subscription_ignores_historical_rows(): void
    {
        $org = Organization::factory()->create();
        $plan = $this->plan();

        $this->subscriptionFor($org, $plan, 'cancelled');

        $service = app(SubscriptionService::class);

        $this->assertFalse($service->hasLiveSubscription($org->id));

        $this->subscriptionFor($org, $plan, 'active');

        $this->assertTrue($service->hasLiveSubscription($org->id));
    }
}
