<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\MembershipController;
use App\Models\Organization;
use App\Models\OrganizationTrial;
use App\Models\Plan;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Organization-facing membership API.
 *
 * Verifies that:
 *  - an Organization without a subscription gets a consistent 200 empty state
 *    (plus trial eligibility) instead of a 404;
 *  - trial activation is explicit and idempotent, is Organization-owned, and
 *    can never be reused.
 *
 * The controller is invoked directly with the resolved `provider_id` request
 * attribute (as the auth/context middleware would provide it), so these tests
 * exercise the real services and database without the HTTP/middleware stack.
 */
class MembershipJourneyApiTest extends TestCase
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
            'name'          => 'Membership Journey Plan',
            'slug'          => 'membership-journey-' . uniqid(),
            'monthly_price' => 50000,
            'yearly_price'  => 500000,
            'is_active'     => true,
        ]);
    }

    private function organization(): Organization
    {
        return Organization::factory()->create();
    }

    private function request(string $providerId, string $method = 'GET', array $payload = []): Request
    {
        $request = Request::create('/api/v1/membership', $method, $payload);
        $request->attributes->set('provider_id', $providerId);

        return $request;
    }

    private function controller(): MembershipController
    {
        return app(MembershipController::class);
    }

    /**
     * index() and invoices() receive the checkout service as a second
     * argument. Under HTTP the container injects it; this test invokes the
     * controllers directly, so it must be supplied here.
     */
    private function orgCheckout(): \App\Services\OrganizationBillingCheckoutService
    {
        return app(\App\Services\OrganizationBillingCheckoutService::class);
    }

    // ── Consistent empty state ────────────────────────────────────────────────

    public function test_index_returns_empty_state_with_trial_eligibility_when_no_subscription(): void
    {
        $provider = Provider::factory()->forOrganization($this->organization())->create();

        $response = $this->controller()->index($this->request($provider->id), $this->orgCheckout());

        $this->assertSame(200, $response->getStatusCode());

        $data = $response->getData(true);
        $this->assertFalse($data['has_subscription']);
        $this->assertNull($data['subscription']);
        $this->assertSame('none', $data['status']['status']);
        $this->assertSame(30, $data['status']['trial_days']);
        $this->assertFalse($data['status']['trial_consumed']);
        $this->assertTrue($data['status']['can_start_trial']);
    }

    public function test_read_endpoints_return_empty_state_when_no_subscription(): void
    {
        $provider = Provider::factory()->forOrganization($this->organization())->create();

        $usage = $this->controller()->usage($this->request($provider->id));
        $this->assertSame(200, $usage->getStatusCode());
        $this->assertFalse($usage->getData(true)['has_subscription']);
        $this->assertNull($usage->getData(true)['usage']);

        $invoices = $this->controller()->invoices($this->request($provider->id), $this->orgCheckout());
        $this->assertSame(200, $invoices->getStatusCode());
        $this->assertSame([], $invoices->getData(true)['invoices']);

        $timeline = $this->controller()->timeline($this->request($provider->id));
        $this->assertSame(200, $timeline->getStatusCode());
        $this->assertSame([], $timeline->getData(true)['timeline']);
    }

    public function test_action_endpoints_conflict_when_no_subscription(): void
    {
        $provider = Provider::factory()->forOrganization($this->organization())->create();
        $plan = $this->plan();

        $changePlan = $this->controller()->changePlan(
            $this->request($provider->id, 'POST', ['plan_id' => $plan->id])
        );
        $this->assertSame(409, $changePlan->getStatusCode());
        $this->assertFalse($changePlan->getData(true)['has_subscription']);

        $cancel = $this->controller()->cancel($this->request($provider->id, 'POST'));
        $this->assertSame(409, $cancel->getStatusCode());
        $this->assertFalse($cancel->getData(true)['has_subscription']);

        $resume = $this->controller()->resume($this->request($provider->id, 'POST'));
        $this->assertSame(409, $resume->getStatusCode());
        $this->assertFalse($resume->getData(true)['has_subscription']);
    }

    // ── Explicit, idempotent, Organization-owned trial activation ─────────────

    public function test_trial_activation_requires_a_plan_id(): void
    {
        $provider = Provider::factory()->forOrganization($this->organization())->create();

        $this->expectException(ValidationException::class);

        $this->controller()->startTrial($this->request($provider->id, 'POST'));
    }

    public function test_explicit_trial_activation_creates_a_thirty_day_trialing_subscription(): void
    {
        $org = $this->organization();
        $provider = Provider::factory()->forOrganization($org)->create();
        $plan = $this->plan();

        $response = $this->controller()->startTrial(
            $this->request($provider->id, 'POST', ['plan_id' => $plan->id])
        );

        $this->assertSame(201, $response->getStatusCode());

        $data = $response->getData(true);
        $this->assertTrue($data['has_subscription']);
        $this->assertFalse($data['already_started']);
        $this->assertSame('trialing', $data['subscription']['status']);

        $subscription = Subscription::where('organization_id', $org->id)->sole();
        $this->assertSame($org->id, $subscription->organization_id);
        $this->assertSame($plan->id, $subscription->plan_id);
        $this->assertNotNull($subscription->starts_at);
        $this->assertTrue($subscription->trial_ends_at->greaterThan(now()->addDays(29)));
        $this->assertTrue($subscription->trial_ends_at->lessThan(now()->addDays(31)));

        // Durable, Organization-owned consumption marker.
        $this->assertTrue(
            OrganizationTrial::where('organization_id', $org->id)->exists()
        );
    }

    public function test_trial_activation_is_idempotent_and_returns_the_same_subscription(): void
    {
        $org = $this->organization();
        $provider = Provider::factory()->forOrganization($org)->create();
        $plan = $this->plan();

        $first = $this->controller()->startTrial(
            $this->request($provider->id, 'POST', ['plan_id' => $plan->id])
        );
        $this->assertSame(201, $first->getStatusCode());
        $firstId = $first->getData(true)['subscription']['id'];

        $second = $this->controller()->startTrial(
            $this->request($provider->id, 'POST', ['plan_id' => $plan->id])
        );

        $this->assertSame(200, $second->getStatusCode());
        $this->assertTrue($second->getData(true)['already_started']);
        $this->assertSame($firstId, $second->getData(true)['subscription']['id']);

        // No second subscription and no second trial consumption record.
        $this->assertSame(1, Subscription::where('organization_id', $org->id)->count());
        $this->assertSame(1, OrganizationTrial::where('organization_id', $org->id)->count());
    }

    public function test_trial_belongs_to_the_organization_so_any_provider_sees_it(): void
    {
        $org = $this->organization();
        $providerA = Provider::factory()->forOrganization($org)->create();
        $providerB = Provider::factory()->forOrganization($org)->create();
        $plan = $this->plan();

        $this->controller()->startTrial(
            $this->request($providerA->id, 'POST', ['plan_id' => $plan->id])
        );

        // A different Provider beneath the same Organization shares authority.
        $response = $this->controller()->index($this->request($providerB->id), $this->orgCheckout());

        $this->assertTrue($response->getData(true)['has_subscription']);
        $this->assertSame('trialing', $response->getData(true)['subscription']['status']);
    }

    public function test_second_provider_cannot_start_a_second_trial_while_the_first_runs(): void
    {
        $org = $this->organization();
        $providerA = Provider::factory()->forOrganization($org)->create();
        $providerB = Provider::factory()->forOrganization($org)->create();
        $plan = $this->plan();

        $this->controller()->startTrial(
            $this->request($providerA->id, 'POST', ['plan_id' => $plan->id])
        );

        $response = $this->controller()->startTrial(
            $this->request($providerB->id, 'POST', ['plan_id' => $plan->id])
        );

        // Idempotent: the single existing trial is returned, never a second one.
        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->getData(true)['already_started']);
        $this->assertSame(1, Subscription::where('organization_id', $org->id)->count());
        $this->assertSame(1, OrganizationTrial::where('organization_id', $org->id)->count());
    }

    public function test_trial_cannot_be_reused_after_the_subscription_expires(): void
    {
        $org = $this->organization();
        $providerA = Provider::factory()->forOrganization($org)->create();
        $providerB = Provider::factory()->forOrganization($org)->create();
        $plan = $this->plan();

        $this->controller()->startTrial(
            $this->request($providerA->id, 'POST', ['plan_id' => $plan->id])
        );

        // The trial window closes and the subscription is expired server-side.
        Subscription::where('organization_id', $org->id)->update(['status' => 'expired']);

        $response = $this->controller()->startTrial(
            $this->request($providerB->id, 'POST', ['plan_id' => $plan->id])
        );

        $this->assertSame(409, $response->getStatusCode());
        $this->assertFalse($response->getData(true)['has_subscription']);
        $this->assertSame(1, Subscription::where('organization_id', $org->id)->count());

        // The durable marker survives even when the subscription row itself is
        // removed, so the API still reports the Organization as ineligible.
        Subscription::where('organization_id', $org->id)->delete();

        $status = $this->controller()->index($this->request($providerB->id), $this->orgCheckout())->getData(true);
        $this->assertFalse($status['has_subscription']);
        $this->assertTrue($status['status']['trial_consumed']);
        $this->assertFalse($status['status']['can_start_trial']);
    }
}
