<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\MembershipController;
use App\Http\Controllers\Api\V1\PlatformPaymentController;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Plan;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Payments\Contracts\PaymentProviderInterface;
use App\Services\Payments\PlatformPaymentService;
use App\Services\SubscriptionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Phase 5 — backend-backed checkout recovery.
 *
 * GET /membership/checkout/pending makes the backend the source of truth for an
 * unfinished paid-plan checkout, so an interrupted payment is recoverable after
 * a refresh, a closed tab, cleared browser data or a different device — without
 * relying on client storage and without creating a duplicate checkout.
 *
 * Resuming re-initialises a fresh gateway link for the SAME existing invoice
 * through the canonical invoice-based path, so no new subscription or invoice is
 * ever created.
 */
class PendingCheckoutRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private MockInterface $providerMock;

    protected function setUp(): void
    {
        parent::setUp();

        ProviderType::firstOrCreate(
            ['key' => 'salon'],
            ['name' => 'Salon', 'is_active' => true, 'is_independent' => false, 'is_owner_managed' => false]
        );

        $this->providerMock = Mockery::mock(PaymentProviderInterface::class);
        $this->providerMock->shouldReceive('getProviderName')->andReturn('flutterwave');

        $this->app->instance(PaymentProviderInterface::class, $this->providerMock);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function plan(array $overrides = []): Plan
    {
        return Plan::create(array_merge([
            'provider_type' => 'salon',
            'name'          => 'Salon Growth',
            'slug'          => 'salon-growth-' . uniqid(),
            'monthly_price' => 50000,
            'yearly_price'  => 500000,
            'is_active'     => true,
        ], $overrides));
    }

    private function organization(): Organization
    {
        return Organization::factory()->create();
    }

    private function providerFor(Organization $organization): Provider
    {
        return Provider::factory()->forOrganization($organization)->create();
    }

    private function membership(Organization $organization, string $role = OrganizationMembership::ROLE_OWNER): OrganizationMembership
    {
        return OrganizationMembership::factory()
            ->forUser(User::factory()->create())
            ->create([
                'organization_id' => $organization->id,
                'role'            => $role,
                'status'          => OrganizationMembership::STATUS_ACTIVE,
            ]);
    }

    /**
     * Record every gateway initialisation payload and return a usable link.
     *
     * @param array<int, array> $captured
     */
    private function expectInitialize(array &$captured): void
    {
        $this->providerMock
            ->shouldReceive('initializePayment')
            ->andReturnUsing(function (array $data) use (&$captured) {
                $captured[] = $data;

                return [
                    'success'            => true,
                    'reference'          => $data['reference'],
                    'provider_reference' => 'FLW-CHG-0001',
                    'payment_link'       => 'https://pay.example.test/checkout',
                ];
            });
    }

    private function expectVerify(float $amount, string $currency = 'UGX'): void
    {
        $this->providerMock
            ->shouldReceive('verifyPayment')
            ->andReturn([
                'success'            => true,
                'status'             => 'successful',
                'provider_reference' => 'FLW-CHG-0001',
                'amount'             => $amount,
                'currency'           => $currency,
                'payment_method'     => 'mobile_money',
                'data'               => [],
            ]);
    }

    /** Start a real checkout through the plan-based entry point. */
    private function checkout(Organization $organization, OrganizationMembership $membership, Plan $plan): JsonResponse
    {
        $request = Request::create('/api/v1/membership/checkout', 'POST', [
            'plan_id'       => $plan->id,
            'billing_cycle' => 'monthly',
            'email'         => 'owner@example.test',
            'customer_name' => 'Owner',
        ]);
        $request->attributes->set('organization', $organization);
        $request->attributes->set('organization_membership', $membership);

        return app(MembershipController::class)->checkout($request);
    }

    /** GET /membership/checkout/pending (direct controller call). */
    private function pending(Organization $organization, ?OrganizationMembership $membership): JsonResponse
    {
        $request = Request::create('/api/v1/membership/checkout/pending', 'GET');
        $request->attributes->set('organization', $organization);
        $request->attributes->set('organization_membership', $membership);

        return app(MembershipController::class)->pendingCheckout($request);
    }

    /** POST /payments/platform/initialize (invoice-based resume). */
    private function resume(Organization $organization, string $invoiceId): JsonResponse
    {
        $request = Request::create('/api/v1/payments/platform/initialize', 'POST', [
            'invoice_id'    => $invoiceId,
            'email'         => 'owner@example.test',
            'customer_name' => 'Owner',
        ]);
        $request->attributes->set('organization_id', $organization->id);

        return app(PlatformPaymentController::class)->initializeSubscriptionPayment($request);
    }

    private function service(): PlatformPaymentService
    {
        return app(PlatformPaymentService::class);
    }

    // ── Detection ──────────────────────────────────────────────────────────────

    public function test_no_pending_checkout_is_reported_before_any_checkout(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $membership = $this->membership($organization);

        $response = $this->pending($organization, $membership);

        $this->assertSame(200, $response->getStatusCode());
        $body = $response->getData(true);
        $this->assertFalse($body['has_pending_checkout']);
        $this->assertNull($body['checkout']);
    }

    public function test_an_unpaid_checkout_is_recoverable_from_the_backend(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization);

        $captured = [];
        $this->expectInitialize($captured);

        $this->checkout($organization, $membership, $plan);
        $invoice = Invoice::where('metadata->organization_id', $organization->id)->sole();

        // A return in a brand-new browser session carries no client storage —
        // only the server-side checkout exists.
        $response = $this->pending($organization, $membership);
        $this->assertSame(200, $response->getStatusCode());

        $body = $response->getData(true);
        $this->assertTrue($body['has_pending_checkout']);

        $checkout = $body['checkout'];
        $this->assertSame($plan->id, $checkout['plan']['id']);
        $this->assertSame('Salon Growth', $checkout['plan']['name']);
        $this->assertSame('monthly', $checkout['billing_cycle']);
        $this->assertEquals(50000.0, $checkout['amount']);
        $this->assertSame('UGX', $checkout['currency']);
        $this->assertSame($invoice->id, $checkout['invoice_id']);
        $this->assertSame($invoice->invoice_number, $checkout['invoice_number']);
        $this->assertSame($invoice->subscription_id, $checkout['subscription_id']);
        $this->assertSame($captured[0]['reference'], $checkout['reference']);
    }

    public function test_the_recovery_lookup_is_pure_and_never_creates_a_duplicate_checkout(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization);

        $captured = [];
        $this->expectInitialize($captured);

        $this->checkout($organization, $membership, $plan);
        $invoice = Invoice::where('metadata->organization_id', $organization->id)->sole();
        $reference = $invoice->metadata['payment_reference'];

        // Poll the recovery endpoint repeatedly (as a returning client would).
        $this->pending($organization, $membership);
        $this->pending($organization, $membership);

        // No second subscription, no second invoice, and the recorded reference
        // is untouched — the lookup has no side effects on the money rail.
        $this->assertSame(1, Subscription::where('organization_id', $organization->id)->count());
        $this->assertSame(1, Invoice::where('metadata->organization_id', $organization->id)->count());
        $this->assertSame($reference, $invoice->fresh()->metadata['payment_reference']);
        $this->assertCount(1, $captured, 'Only the original checkout may reach the gateway.');
    }

    public function test_the_pending_checkout_disappears_once_the_payment_is_verified(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization);

        $captured = [];
        $this->expectInitialize($captured);

        $this->checkout($organization, $membership, $plan);
        $invoice = Invoice::where('metadata->organization_id', $organization->id)->sole();

        $this->expectVerify(50000.0);
        $this->service()->verifySubscriptionPayment($invoice->metadata['payment_reference'], $organization->id);

        $response = $this->pending($organization, $membership);
        $body = $response->getData(true);
        $this->assertFalse($body['has_pending_checkout']);
        $this->assertNull($body['checkout']);
    }

    public function test_a_checkout_swept_as_abandoned_is_no_longer_offered(): void
    {
        Carbon::setTestNow('2026-12-03 12:00:00');

        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization);

        $captured = [];
        $this->expectInitialize($captured);

        $this->checkout($organization, $membership, $plan);
        $subscription = Subscription::where('organization_id', $organization->id)->sole();

        // Force the checkout past the grace window and sweep it.
        DB::table('subscriptions')->where('id', $subscription->id)->update([
            'created_at' => now()->subHours(48),
            'updated_at' => now()->subHours(48),
        ]);
        $this->assertSame(1, app(SubscriptionService::class)->expireAbandonedCheckouts());

        $response = $this->pending($organization, $membership);
        $this->assertFalse($response->getData(true)['has_pending_checkout']);
    }

    // ── Resume ─────────────────────────────────────────────────────────────────

    public function test_resuming_reinitialises_a_fresh_link_for_the_same_invoice_without_new_records(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization);

        $captured = [];
        $this->expectInitialize($captured);

        $this->checkout($organization, $membership, $plan);
        $invoice = Invoice::where('metadata->organization_id', $organization->id)->sole();

        $descriptor = $this->pending($organization, $membership)->getData(true)['checkout'];

        $subscriptionsBefore = Subscription::where('organization_id', $organization->id)->count();
        $invoicesBefore = Invoice::where('metadata->organization_id', $organization->id)->count();

        // Continue payment → a fresh gateway link for the SAME invoice.
        $resume = $this->resume($organization, $descriptor['invoice_id']);
        $this->assertSame(201, $resume->getStatusCode());
        $resumed = $resume->getData(true);
        $this->assertTrue($resumed['success']);
        $this->assertSame('https://pay.example.test/checkout', $resumed['payment_link']);

        // Same invoice, freshly re-initialised (new reference), nothing new created.
        $this->assertNotSame($descriptor['reference'], $resumed['reference']);
        $this->assertSame($resumed['reference'], $invoice->fresh()->metadata['payment_reference']);
        $this->assertSame($subscriptionsBefore, Subscription::where('organization_id', $organization->id)->count());
        $this->assertSame($invoicesBefore, Invoice::where('metadata->organization_id', $organization->id)->count());
        $this->assertSame(0, Subscription::where('organization_id', $organization->id)->whereIn('status', Subscription::LIVE_STATUSES)->count());
    }

    // ── Authorization ──────────────────────────────────────────────────────────

    public function test_a_non_admin_member_cannot_view_the_pending_checkout(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $staff = $this->membership($organization, OrganizationMembership::ROLE_MEMBER);

        $response = $this->pending($organization, $staff);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertFalse($response->getData(true)['success']);
    }

    public function test_no_organization_is_a_conflict(): void
    {
        $request = Request::create('/api/v1/membership/checkout/pending', 'GET');

        $response = app(MembershipController::class)->pendingCheckout($request);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertFalse($response->getData(true)['success']);
    }
}
