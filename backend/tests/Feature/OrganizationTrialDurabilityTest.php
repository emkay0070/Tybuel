<?php

namespace Tests\Feature;

use App\Exceptions\TrialAlreadyConsumedException;
use App\Models\Organization;
use App\Models\OrganizationTrial;
use App\Models\Plan;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Services\SubscriptionService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * One durable 30-day trial per Organization.
 *
 * Trial consumption is recorded in `organization_trials`, independently of the
 * Subscription row. Deleting or expiring the subscription must never restore
 * eligibility, and the trial belongs to the Organization, never a Provider.
 */
class OrganizationTrialDurabilityTest extends TestCase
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
            'name'          => 'Trial Test Plan',
            'slug'          => 'trial-test-' . uniqid(),
            'monthly_price' => 50000,
            'is_active'     => true,
        ]);
    }

    public function test_a_started_trial_defaults_to_the_approved_thirty_day_window(): void
    {
        // The approved commercial trial length is 30 days.
        $this->assertSame(30, SubscriptionService::TRIAL_DAYS);

        $org = Organization::factory()->create();
        $plan = $this->plan();

        $service = app(SubscriptionService::class);
        $subscription = $service->startTrialForOrganization($org, $plan->id);

        $this->assertSame('trialing', $subscription->status);
        $this->assertSame($org->id, $subscription->organization_id);

        // ~30-day window, no payment details required.
        $this->assertNotNull($subscription->trial_ends_at);
        $this->assertTrue($subscription->trial_ends_at->greaterThan(now()->addDays(29)));
        $this->assertTrue($subscription->trial_ends_at->lessThan(now()->addDays(31)));

        // Durable, subscription-independent consumption marker.
        $trial = OrganizationTrial::where('organization_id', $org->id)->first();
        $this->assertNotNull($trial);
        $this->assertSame($org->id, $trial->organization_id);
        $this->assertSame($subscription->id, $trial->subscription_id);
        $this->assertTrue($trial->trial_ends_at->greaterThan(now()->addDays(29)));

        $this->assertTrue($service->hasConsumedTrial($org->id));
    }

    public function test_a_second_trial_is_rejected_after_the_subscription_is_deleted(): void
    {
        $org = Organization::factory()->create();
        $plan = $this->plan();

        $service = app(SubscriptionService::class);
        $subscription = $service->startTrialForOrganization($org, $plan->id);

        // Hard-delete the subscription: it must not resurrect eligibility.
        $subscription->delete();

        $this->assertNull($service->getSubscriptionByOrganization($org->id));
        $this->assertFalse($service->hasLiveSubscription($org->id));

        // The consumption record survives; its subscription_id is nulled.
        $trial = OrganizationTrial::where('organization_id', $org->id)->first();
        $this->assertNotNull($trial);
        $this->assertNull($trial->subscription_id);
        $this->assertTrue($service->hasConsumedTrial($org->id));

        $this->expectException(TrialAlreadyConsumedException::class);

        $service->startTrialForOrganization($org, $plan->id);
    }

    public function test_a_second_trial_is_rejected_after_the_subscription_expires(): void
    {
        $org = Organization::factory()->create();
        $plan = $this->plan();

        $service = app(SubscriptionService::class);
        $subscription = $service->startTrialForOrganization($org, $plan->id);

        $subscription->update(['status' => 'expired']);

        $this->expectException(TrialAlreadyConsumedException::class);

        $service->startTrialForOrganization($org, $plan->id);
    }

    public function test_trial_belongs_to_the_organization_not_the_provider(): void
    {
        $org = Organization::factory()->create();
        $plan = $this->plan();

        $providerA = Provider::factory()->forOrganization($org)->create();
        $providerB = Provider::factory()->forOrganization($org)->create();

        $service = app(SubscriptionService::class);

        // Started via a Provider id, but owned by the Organization.
        $subscription = $service->startTrial($providerA->id, $plan->id);

        $this->assertSame($org->id, $subscription->organization_id);
        $this->assertTrue($service->hasConsumedTrial($org->id));

        // Expiring the subscription leaves the Organization ineligible.
        $subscription->update(['status' => 'cancelled', 'cancelled_at' => now()]);

        $this->expectException(TrialAlreadyConsumedException::class);

        // A *different* provider in the same Organization cannot claim a trial.
        $service->startTrial($providerB->id, $plan->id);
    }

    public function test_organization_trials_is_unique_per_organization_at_the_database_level(): void
    {
        $org = Organization::factory()->create();
        $plan = $this->plan();

        OrganizationTrial::create([
            'organization_id' => $org->id,
            'plan_id'         => $plan->id,
            'started_at'      => now(),
            'trial_ends_at'   => now()->addDays(SubscriptionService::TRIAL_DAYS),
        ]);

        $this->expectException(QueryException::class);

        OrganizationTrial::create([
            'organization_id' => $org->id,
            'plan_id'         => $plan->id,
            'started_at'      => now(),
            'trial_ends_at'   => now()->addDays(SubscriptionService::TRIAL_DAYS),
        ]);
    }
}
