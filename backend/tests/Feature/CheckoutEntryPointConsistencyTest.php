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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Phase 4 — the two public checkout entry points are consolidated onto one
 * canonical gateway implementation (PlatformPaymentService::initializeInvoicePayment()).
 *
 *  • POST /membership/checkout           → MembershipController::checkout
 *        → PlatformPaymentService::startSubscriptionCheckout()
 *  • POST /payments/platform/initialize  → PlatformPaymentController::initializeSubscriptionPayment
 *        → PlatformPaymentService::initializeSubscriptionPayment()
 *
 * Both still own their distinct request validation, authorization and response
 * contracts, but the money rail (reference format, gateway payload, redirect,
 * provider call and reference recording on the invoice) is a single shared
 * implementation. These tests prove the two entry points cannot diverge and
 * cannot leave two conflicting LIVE subscriptions behind.
 *
 * The gateway is mocked so no real money rail is touched; everything else runs
 * against the real service and database.
 */
class CheckoutEntryPointConsistencyTest extends TestCase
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
     * Record every gateway initialisation payload, so the two entry points can
     * be compared against the exact same rail.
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

    /** POST /membership/checkout (plan-based entry point). */
    private function checkoutViaMembership(Organization $organization, OrganizationMembership $membership, array $payload): JsonResponse
    {
        $request = Request::create('/api/v1/membership/checkout', 'POST', $payload);
        $request->attributes->set('organization', $organization);
        $request->attributes->set('organization_membership', $membership);

        return app(MembershipController::class)->checkout($request);
    }

    /** POST /payments/platform/initialize (invoice-based entry point). */
    private function initializeViaPlatform(Organization $organization, string $invoiceId, array $overrides = []): JsonResponse
    {
        $request = Request::create('/api/v1/payments/platform/initialize', 'POST', array_merge([
            'invoice_id'    => $invoiceId,
            'email'         => 'owner@example.test',
            'customer_name' => 'Owner',
        ], $overrides));
        $request->attributes->set('organization_id', $organization->id);

        return app(PlatformPaymentController::class)->initializeSubscriptionPayment($request);
    }

    private function service(): PlatformPaymentService
    {
        return app(PlatformPaymentService::class);
    }

    private function checkoutPayload(Organization $organization, Plan $plan): array
    {
        return [
            'plan_id'       => $plan->id,
            'billing_cycle' => 'monthly',
            'email'         => 'owner@example.test',
            'customer_name' => 'Owner',
        ];
    }

    // ── One canonical gateway implementation ───────────────────────────────────

    public function test_both_entry_points_initialize_the_gateway_through_an_identical_payload_shape(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization);

        $captured = [];
        $this->expectInitialize($captured);

        // Entry point A: plan-based checkout creates the subscription + invoice
        // and hands off to the gateway.
        $checkout = $this->checkoutViaMembership($organization, $membership, $this->checkoutPayload($organization, $plan));
        $this->assertSame(201, $checkout->getStatusCode());

        $invoice = Invoice::where('metadata->organization_id', $organization->id)->sole();

        // Entry point B: invoice-based (re)initialisation of the SAME invoice.
        $platform = $this->initializeViaPlatform($organization, $invoice->id);
        $this->assertSame(201, $platform->getStatusCode());

        $this->assertCount(2, $captured, 'Both entry points must reach the gateway.');

        [$fromCheckout, $fromPlatform] = $captured;

        // Same rail: identical key set and identical payment instructions.
        $this->assertSame(
            array_keys($fromCheckout),
            array_keys($fromPlatform),
            'Both entry points must send the gateway the same payload shape.'
        );
        $this->assertSame($fromCheckout['title'], $fromPlatform['title']);
        $this->assertSame('Tybuel Subscription Payment', $fromPlatform['title']);
        $this->assertSame($fromCheckout['description'], $fromPlatform['description']);
        $this->assertSame("Payment for invoice {$invoice->invoice_number}", $fromPlatform['description']);
        $this->assertSame($fromCheckout['amount'], $fromPlatform['amount']);
        $this->assertSame(50000.0, $fromPlatform['amount']);
        $this->assertSame('UGX', $fromPlatform['currency']);
        $this->assertSame($fromCheckout['email'], $fromPlatform['email']);
        $this->assertSame($fromCheckout['customer_name'], $fromPlatform['customer_name']);

        // The shared rail records the same invoice linkage in both cases.
        foreach ([$fromCheckout, $fromPlatform] as $payload) {
            $this->assertSame($invoice->id, $payload['metadata']['invoice_id']);
            $this->assertSame($invoice->invoice_number, $payload['metadata']['invoice_number']);
            $this->assertSame($invoice->subscription_id, $payload['metadata']['subscription_id']);
            $this->assertSame('subscription_payment', $payload['metadata']['type']);
            $this->assertMatchesRegularExpression('/^SUB-[A-Z0-9]{12}$/', $payload['reference']);
        }

        // The checkout-specific extras are merged by the shared implementation,
        // not duplicated per entry point.
        $this->assertSame($organization->id, $fromCheckout['metadata']['organization_id']);
        $this->assertSame($plan->id, $fromCheckout['metadata']['plan_id']);
    }

    public function test_both_entry_points_record_the_payment_reference_on_the_invoice_the_same_way(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization);

        $captured = [];
        $this->expectInitialize($captured);

        $this->checkoutViaMembership($organization, $membership, $this->checkoutPayload($organization, $plan));
        $invoice = Invoice::where('metadata->organization_id', $organization->id)->sole();

        // The checkout entry point recorded the reference via the shared rail.
        $checkoutReference = $invoice->metadata['payment_reference'];
        $this->assertSame($captured[0]['reference'], $checkoutReference);
        $this->assertSame('FLW-CHG-0001', $invoice->metadata['provider_reference']);
        $this->assertSame('flutterwave', $invoice->metadata['payment_provider']);

        // Re-initialising through the other entry point overwrites the SAME keys
        // (proving both write the invoice through one implementation).
        $this->initializeViaPlatform($organization, $invoice->id);

        $invoice = $invoice->fresh();
        $this->assertSame($captured[1]['reference'], $invoice->metadata['payment_reference']);
        $this->assertNotSame($checkoutReference, $invoice->metadata['payment_reference']);
        $this->assertSame('FLW-CHG-0001', $invoice->metadata['provider_reference']);
        $this->assertSame('flutterwave', $invoice->metadata['payment_provider']);

        $this->assertArrayHasKey('payment_reference', $invoice->metadata);
        $this->assertArrayHasKey('provider_reference', $invoice->metadata);
        $this->assertArrayHasKey('payment_provider', $invoice->metadata);
    }

    public function test_both_entry_points_expose_their_distinct_contracts_but_both_surface_the_gateway_link(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization);

        $captured = [];
        $this->expectInitialize($captured);

        $checkout = $this->checkoutViaMembership($organization, $membership, $this->checkoutPayload($organization, $plan));
        $invoice = Invoice::where('metadata->organization_id', $organization->id)->sole();
        $platform = $this->initializeViaPlatform($organization, $invoice->id);

        // Entry point A keeps its full checkout contract.
        $this->assertSame(201, $checkout->getStatusCode());
        $this->assertSame([
            'success',
            'plan',
            'billing_cycle',
            'amount',
            'currency',
            'subscription_id',
            'invoice_id',
            'invoice_number',
            // The canonical rail also surfaces the InvoicePayment row it just
            // created so clients can resume/verify that exact attempt.
            'payment_id',
            'payment_link',
            'reference',
            'provider_reference',
        ], array_keys($checkout->getData(true)));

        // Entry point B keeps its initialization contract.
        $this->assertSame(201, $platform->getStatusCode());
        $this->assertSame([
            'success',
            // Both entry points surface the InvoicePayment row they touched so
            // the client can resume/verify that exact attempt.
            'payment_id',
            'payment_link',
            'reference',
            'provider_reference',
            'access_code',
        ], array_keys($platform->getData(true)));

        // Both surface the same gateway output; only the wrapper differs.
        foreach ([$checkout, $platform] as $response) {
            $body = $response->getData(true);
            $this->assertTrue($body['success']);
            $this->assertSame('https://pay.example.test/checkout', $body['payment_link']);
            $this->assertSame('FLW-CHG-0001', $body['provider_reference']);
            $this->assertMatchesRegularExpression('/^SUB-[A-Z0-9]{12}$/', $body['reference']);
        }

        $this->assertSame($captured[0]['reference'], $checkout->getData(true)['reference']);
        $this->assertSame($captured[1]['reference'], $platform->getData(true)['reference']);
    }

    // ── No conflicting subscriptions ───────────────────────────────────────────

    public function test_a_live_subscription_blocks_a_duplicate_checkout_from_either_entry_point(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization);

        $captured = [];
        $this->expectInitialize($captured);

        $this->checkoutViaMembership($organization, $membership, $this->checkoutPayload($organization, $plan));
        $invoice = Invoice::where('metadata->organization_id', $organization->id)->sole();
        $checkoutReference = $invoice->metadata['payment_reference'];

        // Verified payment promotes the awaiting-payment subscription to LIVE.
        $this->expectVerify(50000.0);
        $this->service()->verifySubscriptionPayment($checkoutReference, $organization->id);
        $this->assertSame(1, Subscription::where('organization_id', $organization->id)->whereIn('status', Subscription::LIVE_STATUSES)->count());

        // Entry point A refuses to start a second checkout while a live
        // subscription exists.
        $secondCheckout = $this->checkoutViaMembership($organization, $membership, $this->checkoutPayload($organization, $plan));
        $this->assertSame(409, $secondCheckout->getStatusCode());
        $this->assertSame(1, Subscription::where('organization_id', $organization->id)->count());
        $this->assertSame(1, Invoice::where('metadata->organization_id', $organization->id)->count());

        // Entry point B cannot mint a subscription either — a paid invoice is
        // not re-initialised, and no conflicting subscription appears.
        $platform = $this->initializeViaPlatform($organization, $invoice->id);
        // Re-initialising a paid invoice is a deliberate conflict, not a server
        // error: the canonical rail raises ConflictHttpException, which the
        // controller maps to 409 — the same status entry point A returns.
        $this->assertSame(409, $platform->getStatusCode());
        $this->assertStringContainsString('already paid', strtolower($platform->getData(true)['message']));

        $this->assertSame(1, Subscription::where('organization_id', $organization->id)->count());
        $this->assertSame(1, Subscription::where('organization_id', $organization->id)->whereIn('status', Subscription::LIVE_STATUSES)->count());
    }

    public function test_the_invoice_based_entry_point_reuses_the_invoice_and_never_creates_a_subscription(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization);

        $captured = [];
        $this->expectInitialize($captured);

        $this->checkoutViaMembership($organization, $membership, $this->checkoutPayload($organization, $plan));
        $invoice = Invoice::where('metadata->organization_id', $organization->id)->sole();

        $subscriptionsAfterCheckout = Subscription::where('organization_id', $organization->id)->count();
        $invoicesAfterCheckout = Invoice::where('metadata->organization_id', $organization->id)->count();
        $this->assertSame(1, $subscriptionsAfterCheckout);

        // Re-initialising twice through the invoice-based entry point must not
        // create anything new — it only reuses the given invoice.
        $this->initializeViaPlatform($organization, $invoice->id);
        $this->initializeViaPlatform($organization, $invoice->id);

        $this->assertSame($subscriptionsAfterCheckout, Subscription::where('organization_id', $organization->id)->count());
        $this->assertSame($invoicesAfterCheckout, Invoice::where('metadata->organization_id', $organization->id)->count());
        $this->assertSame(0, Subscription::where('organization_id', $organization->id)->whereIn('status', Subscription::LIVE_STATUSES)->count());
    }
}
