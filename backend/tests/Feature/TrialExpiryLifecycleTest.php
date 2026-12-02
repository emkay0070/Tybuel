<?php

namespace Tests\Feature;

use App\Models\BillingEvent;
use App\Models\Organization;
use App\Models\OrganizationTrial;
use App\Models\Plan;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\Subscription;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Server-side trial lifecycle.
 *
 * `subscriptions:expire-trials` transitions trialing subscriptions whose window
 * has closed to `expired`. It must be idempotent, must never delete business
 * data, and must never restore trial eligibility.
 */
class TrialExpiryLifecycleTest extends TestCase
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

    private function plan(): Plan
    {
        return Plan::create([
            'name'          => 'Lifecycle Test Plan',
            'slug'          => 'lifecycle-test-' . uniqid(),
            'monthly_price' => 50000,
            'is_active'     => true,
        ]);
    }

    private function subscription(Plan $plan, array $overrides = []): Subscription
    {
        $org = Organization::factory()->create();
        $provider = Provider::factory()->forOrganization($org)->create();

        return Subscription::create(array_merge([
            'organization_id' => $org->id,
            'provider_id'     => $provider->id,
            'plan_id'         => $plan->id,
            'status'          => 'trialing',
            'billing_cycle'   => 'monthly',
            'starts_at'       => now()->subDays(30),
            'trial_ends_at'   => now()->subDay(),
            'ends_at'         => now()->subDay(),
        ], $overrides));
    }

    public function test_command_transitions_due_trials_to_expired_and_preserves_business_data(): void
    {
        $subscription = $this->subscription($this->plan());

        $this->artisan('subscriptions:expire-trials')->assertExitCode(0);

        $this->assertSame('expired', $subscription->fresh()->status);

        // Business data and subscription history are preserved — nothing deleted.
        $this->assertDatabaseHas('subscriptions', ['id' => $subscription->id]);
        $this->assertDatabaseHas('providers', ['id' => $subscription->provider_id]);
        $this->assertDatabaseHas('organizations', ['id' => $subscription->organization_id]);
    }

    public function test_sweep_transitions_due_trials_across_organizations(): void
    {
        // The sweep is a cross-tenant operation: it must discover due trials for
        // every Organization, not just one. In production `subscriptions` is RLS
        // protected, so discovery runs on the privileged connection while each
        // transition runs inside the owning Organization's RLS context.
        $plan = $this->plan();
        $first = $this->subscription($plan);
        $second = $this->subscription($plan);

        $this->assertNotSame($first->organization_id, $second->organization_id);

        $expired = app(SubscriptionService::class)->expireDueTrials();

        $this->assertSame(2, $expired);
        $this->assertSame('expired', $first->fresh()->status);
        $this->assertSame('expired', $second->fresh()->status);
    }

    public function test_future_trials_are_left_untouched(): void
    {
        $subscription = $this->subscription($this->plan(), [
            'trial_ends_at' => now()->addDays(5),
            'ends_at'       => now()->addDays(5),
        ]);

        $this->artisan('subscriptions:expire-trials')->assertExitCode(0);

        $this->assertSame('trialing', $subscription->fresh()->status);
    }

    public function test_active_subscriptions_are_left_untouched(): void
    {
        $subscription = $this->subscription($this->plan(), [
            'status'        => 'active',
            'trial_ends_at' => null,
        ]);

        $this->artisan('subscriptions:expire-trials')->assertExitCode(0);

        $this->assertSame('active', $subscription->fresh()->status);
    }

    public function test_expiry_is_idempotent(): void
    {
        $this->subscription($this->plan());

        $service = app(SubscriptionService::class);

        $this->assertSame(1, $service->expireDueTrials());
        // A second run finds nothing to transition.
        $this->assertSame(0, $service->expireDueTrials());
    }

    public function test_expiry_records_a_billing_event(): void
    {
        $subscription = $this->subscription($this->plan());

        app(SubscriptionService::class)->expireDueTrials();

        $this->assertTrue(
            BillingEvent::where('subscription_id', $subscription->id)
                ->where('type', 'trial_ended')
                ->exists()
        );
    }

    public function test_expiry_does_not_restore_trial_eligibility(): void
    {
        $plan = $this->plan();
        $subscription = $this->subscription($plan);

        // Durable consumption marker, as written by startTrialForOrganization.
        OrganizationTrial::create([
            'organization_id' => $subscription->organization_id,
            'plan_id'         => $plan->id,
            'subscription_id' => $subscription->id,
            'started_at'      => now()->subDays(30),
            'trial_ends_at'   => now()->subDay(),
        ]);

        $service = app(SubscriptionService::class);
        $service->expireDueTrials();

        $this->assertSame('expired', $subscription->fresh()->status);
        $this->assertTrue($service->hasConsumedTrial($subscription->organization_id));
    }
}
