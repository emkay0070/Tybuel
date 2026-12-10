<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\MembershipController;
use App\Http\Controllers\Api\V1\WebhookController;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationTrial;
use App\Models\Plan;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Payments\Contracts\PaymentProviderInterface;
use App\Services\Payments\PlatformPaymentService;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Mockery;
use Mockery\MockInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tests\TestCase;

/**
 * M7 — paid subscription checkout, verified activation and expired-trial
 * recovery.
 *
 * The payment gateway (PaymentProviderInterface) is mocked so the tests never
 * touch a real money rail, but every assertion runs against the real
 * PlatformPaymentService / InvoiceService / SubscriptionService and the real
 * database. The gateway mock only replays what a genuine provider response
 * would contain; a subscription can therefore only be activated through the
 * server-side verification path.
 */
class PlatformSubscriptionCheckoutTest extends TestCase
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

    private function membership(Organization $organization, string $role): OrganizationMembership
    {
        return OrganizationMembership::factory()
            ->forUser(User::factory()->create())
            ->create([
                'organization_id' => $organization->id,
                'role'            => $role,
                'status'          => OrganizationMembership::STATUS_ACTIVE,
            ]);
    }

    private function expectInitialize(): void
    {
        $this->providerMock
            ->shouldReceive('initializePayment')
            ->andReturnUsing(fn (array $data) => [
                'success'            => true,
                'reference'          => $data['reference'],
                'provider_reference' => 'FLW-CHG-0001',
                'payment_link'       => 'https://pay.example.test/checkout',
            ]);
    }

    /**
     * A gateway verification response for an invoice. Amount and currency are
     * configurable so mismatch paths can be exercised.
     */
    private function expectVerify(float $amount, string $currency = 'UGX', string $status = 'successful'): void
    {
        $this->providerMock
            ->shouldReceive('verifyPayment')
            ->andReturn([
                'success'            => true,
                'status'             => $status,
                'provider_reference' => 'FLW-CHG-0001',
                'amount'             => $amount,
                'currency'           => $currency,
                'payment_method'     => 'mobile_money',
                'data'               => [],
            ]);
    }

    private function checkoutViaController(Organization $organization, OrganizationMembership $membership, array $payload): \Illuminate\Http\JsonResponse
    {
        $response = $this->checkoutRequest($organization, $membership, $payload);

        // The controller returns a raw JsonResponse (not a TestResponse), so the
        // status is asserted here rather than with TestResponse::assertStatus().
        $this->assertSame(201, $response->getStatusCode(), 'Checkout should have started successfully.');

        return $response;
    }

    /**
     * Invoke the checkout controller without asserting the outcome, for the
     * tests that assert a refusal (403 / 409).
     */
    private function checkoutRequest(Organization $organization, OrganizationMembership $membership, array $payload): \Illuminate\Http\JsonResponse
    {
        $request = Request::create('/api/v1/membership/checkout', 'POST', $payload);
        $request->attributes->set('organization', $organization);
        $request->attributes->set('organization_membership', $membership);

        return app(MembershipController::class)->checkout($request);
    }

    private function service(): PlatformPaymentService
    {
        return app(PlatformPaymentService::class);
    }

    private function pendingInvoiceReference(Organization $organization): string
    {
        $invoice = Invoice::where('metadata->organization_id', $organization->id)
            ->where('metadata->kind', 'subscription_checkout')
            ->latest('created_at')
            ->firstOrFail();

        return $invoice->metadata['payment_reference'];
    }

    // ── A. Checkout ───────────────────────────────────────────────────────────

    public function test_owner_can_start_checkout_and_a_pending_invoice_is_created_for_the_organization(): void
    {
        $organization = $this->organization();
        $provider = $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization, OrganizationMembership::ROLE_OWNER);
        $this->expectInitialize();

        $response = $this->checkoutViaController($organization, $membership, [
            'plan_id'       => $plan->id,
            'billing_cycle' => 'monthly',
            'email'         => 'owner@example.test',
            'customer_name' => 'Owner',
        ]);

        $this->assertSame(201, $response->getStatusCode());

        $invoice = Invoice::where('metadata->organization_id', $organization->id)->sole();
        $this->assertSame('pending', $invoice->status);
        $this->assertSame('50000.00', $invoice->total);
        $this->assertSame('UGX', $invoice->currency);
        $this->assertSame('subscription_checkout', $invoice->metadata['kind']);
        $this->assertSame($plan->id, $invoice->metadata['plan_id']);
        $this->assertSame($provider->id, $invoice->provider_id);

        // The checkout creates an Organization-owned subscription that is
        // AWAITING PAYMENT (pending_payment) and grants NO access. It is
        // activated only after the gateway verifies the payment server-side.
        $subscription = Subscription::where('organization_id', $organization->id)->sole();
        $this->assertSame('pending_payment', $subscription->status);
        $this->assertFalse($subscription->isActive());
        $this->assertSame($plan->id, $subscription->plan_id);
        $this->assertSame('monthly', $subscription->billing_cycle);
        $this->assertNull($subscription->provider_id);
    }

    public function test_organization_admin_can_start_checkout(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization, OrganizationMembership::ROLE_ADMIN);
        $this->expectInitialize();

        $response = $this->checkoutViaController($organization, $membership, [
            'plan_id'       => $plan->id,
            'billing_cycle' => 'yearly',
            'email'         => 'admin@example.test',
        ]);

        $this->assertSame(201, $response->getStatusCode());

        $invoice = Invoice::where('metadata->organization_id', $organization->id)->sole();
        $this->assertSame('500000.00', $invoice->total);
    }

    public function test_plain_member_cannot_start_checkout(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization, OrganizationMembership::ROLE_MEMBER);

        $response = $this->checkoutRequest($organization, $membership, [
            'plan_id'       => $plan->id,
            'billing_cycle' => 'monthly',
            'email'         => 'member@example.test',
        ]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(0, Invoice::count());
    }

    public function test_checkout_without_organization_context_is_rejected(): void
    {
        $plan = $this->plan();

        $request = Request::create('/api/v1/membership/checkout', 'POST', [
            'plan_id'       => $plan->id,
            'billing_cycle' => 'monthly',
            'email'         => 'nobody@example.test',
        ]);

        $response = app(MembershipController::class)->checkout($request);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(0, Invoice::count());
    }

    public function test_client_cannot_substitute_organization_provider_or_amount(): void
    {
        $organization = $this->organization();
        $provider = $this->providerFor($organization);
        $organizationB = $this->organization();
        $this->providerFor($organizationB);
        $plan = $this->plan();
        $membership = $this->membership($organization, OrganizationMembership::ROLE_OWNER);
        $this->expectInitialize();

        // The client attempts to hijack payment ownership and underpay.
        $response = $this->checkoutViaController($organization, $membership, [
            'plan_id'         => $plan->id,
            'billing_cycle'   => 'monthly',
            'email'           => 'owner@example.test',
            'organization_id' => $organizationB->id,
            'provider_id'     => 'attacker-supplied',
            'amount'          => 1,
        ]);

        $this->assertSame(201, $response->getStatusCode());

        $invoice = Invoice::sole();
        // Ownership and price come from the server-resolved context, never the client.
        $this->assertSame($organization->id, $invoice->metadata['organization_id']);
        $this->assertSame('50000.00', $invoice->total);
        $this->assertSame($provider->id, $invoice->provider_id);
        $this->assertSame(0, Invoice::where('metadata->organization_id', $organizationB->id)->count());
    }

    public function test_checkout_is_refused_when_the_organization_already_has_a_live_subscription(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization, OrganizationMembership::ROLE_OWNER);

        Subscription::create([
            'organization_id' => $organization->id,
            'plan_id'         => $plan->id,
            'status'          => 'active',
            'billing_cycle'   => 'monthly',
            'starts_at'       => now(),
        ]);

        $response = $this->checkoutRequest($organization, $membership, [
            'plan_id'       => $plan->id,
            'billing_cycle' => 'monthly',
            'email'         => 'owner@example.test',
        ]);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(0, Invoice::count());
    }

    // ── B. Payment verification ───────────────────────────────────────────────

    public function test_verified_payment_activates_the_organization_owned_subscription(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization, OrganizationMembership::ROLE_OWNER);
        $this->expectInitialize();

        $this->checkoutViaController($organization, $membership, [
            'plan_id'       => $plan->id,
            'billing_cycle' => 'monthly',
            'email'         => 'owner@example.test',
        ]);

        $reference = $this->pendingInvoiceReference($organization);
        $this->expectVerify(50000.0);

        $result = $this->service()->verifySubscriptionPayment($reference, $organization->id);

        $this->assertTrue($result['success']);
        $this->assertSame('completed', $result['status']);

        $subscription = Subscription::where('organization_id', $organization->id)->sole();
        $this->assertSame('active', $subscription->status);
        $this->assertSame($plan->id, $subscription->plan_id);
        $this->assertNull($subscription->trial_ends_at);
        $this->assertNotNull($subscription->renews_at);

        // Organization ownership — never Provider ownership.
        $this->assertSame($organization->id, $subscription->organization_id);
        $this->assertNull($subscription->provider_id);

        $invoice = Invoice::where('metadata->payment_reference', $reference)->sole();
        $this->assertSame('paid', $invoice->status);
        $this->assertNotNull($invoice->paid_at);
        $this->assertSame($subscription->id, $invoice->subscription_id);
    }

    public function test_payment_with_wrong_amount_does_not_activate(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization, OrganizationMembership::ROLE_OWNER);
        $this->expectInitialize();

        $this->checkoutViaController($organization, $membership, [
            'plan_id'       => $plan->id,
            'billing_cycle' => 'monthly',
            'email'         => 'owner@example.test',
        ]);

        $reference = $this->pendingInvoiceReference($organization);
        $this->expectVerify(100.0);

        try {
            $this->service()->verifySubscriptionPayment($reference, $organization->id);
            $this->fail('A payment with a mismatched amount must not activate a subscription.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('amount', strtolower($e->getMessage()));
        }

        // The awaiting-payment subscription is NOT activated and grants no access.
        $subscription = Subscription::where('organization_id', $organization->id)->sole();
        $this->assertSame('pending_payment', $subscription->status);
        $this->assertFalse($subscription->isActive());
        $this->assertSame('pending', Invoice::where('metadata->payment_reference', $reference)->sole()->status);
    }

    public function test_payment_with_wrong_currency_does_not_activate(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization, OrganizationMembership::ROLE_OWNER);
        $this->expectInitialize();

        $this->checkoutViaController($organization, $membership, [
            'plan_id'       => $plan->id,
            'billing_cycle' => 'monthly',
            'email'         => 'owner@example.test',
        ]);

        $reference = $this->pendingInvoiceReference($organization);
        $this->expectVerify(50000.0, 'USD');

        try {
            $this->service()->verifySubscriptionPayment($reference, $organization->id);
            $this->fail('A payment in the wrong currency must not activate a subscription.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('currency', strtolower($e->getMessage()));
        }

        // The awaiting-payment subscription is NOT activated and grants no access.
        $subscription = Subscription::where('organization_id', $organization->id)->sole();
        $this->assertSame('pending_payment', $subscription->status);
        $this->assertFalse($subscription->isActive());
    }

    public function test_unknown_payment_reference_is_rejected(): void
    {
        $this->expectVerify(50000.0);

        $this->expectException(\Exception::class);
        $this->service()->verifySubscriptionPayment('SUB-DOES-NOT-EXIST');
    }

    public function test_non_successful_payment_status_does_not_activate(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization, OrganizationMembership::ROLE_OWNER);
        $this->expectInitialize();

        $this->checkoutViaController($organization, $membership, [
            'plan_id'       => $plan->id,
            'billing_cycle' => 'monthly',
            'email'         => 'owner@example.test',
        ]);

        $reference = $this->pendingInvoiceReference($organization);

        $this->providerMock->shouldReceive('verifyPayment')->andReturn([
            'success' => false,
            'status'  => 'failed',
        ]);

        $result = $this->service()->verifySubscriptionPayment($reference, $organization->id);

        $this->assertFalse($result['success']);
        $this->assertSame('failed', $result['status']);
        // The awaiting-payment subscription is NOT activated and grants no access.
        $subscription = Subscription::where('organization_id', $organization->id)->sole();
        $this->assertSame('pending_payment', $subscription->status);
        $this->assertFalse($subscription->isActive());
        $this->assertSame('pending', Invoice::where('metadata->payment_reference', $reference)->sole()->status);
    }

    public function test_duplicate_verification_activates_exactly_once(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization, OrganizationMembership::ROLE_OWNER);
        $this->expectInitialize();

        $this->checkoutViaController($organization, $membership, [
            'plan_id'       => $plan->id,
            'billing_cycle' => 'monthly',
            'email'         => 'owner@example.test',
        ]);

        $reference = $this->pendingInvoiceReference($organization);
        $this->expectVerify(50000.0);

        $first = $this->service()->verifySubscriptionPayment($reference, $organization->id);
        $second = $this->service()->verifySubscriptionPayment($reference, $organization->id);

        $this->assertSame('completed', $first['status']);
        $this->assertSame('already_paid', $second['status']);

        $invoice = Invoice::where('metadata->payment_reference', $reference)->sole();
        $this->assertSame(1, Subscription::where('organization_id', $organization->id)->count());
        $this->assertSame(1, InvoicePayment::where('invoice_id', $invoice->id)->count());
    }

    // ── B. Webhook signature security (Flutterwave v4: raw-body Base64 HMAC) ──

    /**
     * Build a Flutterwave v4 webhook request carrying the raw JSON body and the
     * `flutterwave-signature` header (Base64 HMAC-SHA256 over the raw body).
     */
    private function v4WebhookRequest(string $uri, array $payload, string $secret, ?string $signature = null): Request
    {
        $body = json_encode($payload);
        $signature ??= base64_encode(hash_hmac('sha256', $body, $secret, true));

        $request = Request::create(
            $uri,
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            $body
        );
        $request->headers->set('flutterwave-signature', $signature);

        return $request;
    }

    public function test_webhook_with_forged_signature_is_rejected(): void
    {
        config(['services.flutterwave.webhook_secret' => 'test-webhook-secret']);

        $payload = [
            'event' => 'charge.completed',
            'data'  => ['id' => 'SUB-FORGED', 'status' => 'successful'],
        ];

        $request = $this->v4WebhookRequest('/api/v1/webhooks/platform', $payload, 'test-webhook-secret', 'not-a-valid-signature');

        $response = app(WebhookController::class)->handlePlatformWebhook($request);

        $this->assertSame(401, $response->getStatusCode());
    }

    public function test_webhook_with_missing_signature_is_rejected(): void
    {
        config(['services.flutterwave.webhook_secret' => 'test-webhook-secret']);

        $payload = [
            'event' => 'charge.completed',
            'data'  => ['id' => 'SUB-NOSIG', 'status' => 'successful'],
        ];

        $request = Request::create(
            '/api/v1/webhooks/platform',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($payload)
        );

        $response = app(WebhookController::class)->handlePlatformWebhook($request);

        $this->assertSame(401, $response->getStatusCode());
    }

    public function test_webhook_with_altered_body_is_rejected(): void
    {
        config(['services.flutterwave.webhook_secret' => 'test-webhook-secret']);

        $signed = [
            'event' => 'charge.completed',
            'data'  => ['id' => 'SUB-ALTERED', 'status' => 'successful'],
        ];
        $signature = base64_encode(hash_hmac('sha256', json_encode($signed), 'test-webhook-secret', true));

        $tampered = [
            'event' => 'charge.completed',
            'data'  => ['id' => 'SUB-ALTERED', 'status' => 'successful', 'amount' => 999999],
        ];

        $request = $this->v4WebhookRequest('/api/v1/webhooks/platform', $tampered, 'test-webhook-secret', $signature);

        $response = app(WebhookController::class)->handlePlatformWebhook($request);

        $this->assertSame(401, $response->getStatusCode());
    }

    public function test_all_three_flutterwave_webhook_entry_points_reject_a_forged_signature(): void
    {
        config(['services.flutterwave.webhook_secret' => 'test-webhook-secret']);

        $payload = [
            'event' => 'charge.completed',
            'data'  => [
                'id'       => 'SUB-FORGED-ALL',
                'status'   => 'successful',
                'metadata' => ['type' => 'subscription_payment'],
            ],
        ];

        $controller = app(WebhookController::class);

        $generic = $this->v4WebhookRequest('/api/v1/webhooks/flutterwave', $payload, 'test-webhook-secret', 'forged-signature');
        $this->assertSame(401, $controller->handleFlutterwave($generic)->getStatusCode());

        $platform = $this->v4WebhookRequest('/api/v1/webhooks/platform', $payload, 'test-webhook-secret', 'forged-signature');
        $this->assertSame(401, $controller->handlePlatformWebhook($platform)->getStatusCode());

        $salon = $this->v4WebhookRequest('/api/v1/webhooks/salon', $payload, 'test-webhook-secret', 'forged-signature');
        $this->assertSame(401, $controller->handleBookingWebhook($salon)->getStatusCode());
    }

    public function test_webhook_with_valid_signature_activates_the_subscription(): void
    {
        config(['services.flutterwave.webhook_secret' => 'test-webhook-secret']);

        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $this->expectInitialize();

        $this->service()->startSubscriptionCheckout($organization, $plan->id, 'monthly', 'owner@example.test');

        $reference = $this->pendingInvoiceReference($organization);

        $this->providerMock
            ->shouldReceive('handleWebhook')
            ->andReturnUsing(fn (array $payload, string $signature) => [
                'event'     => 'charge.completed',
                'reference' => $reference,
                'status'    => 'successful',
                'data'      => [],
            ]);
        $this->expectVerify(50000.0);

        $payload = [
            'event' => 'charge.completed',
            'data'  => [
                'id'       => $reference,
                'status'   => 'successful',
                'metadata' => ['type' => 'subscription_payment'],
            ],
        ];

        $request = $this->v4WebhookRequest('/api/v1/webhooks/platform', $payload, 'test-webhook-secret');

        $response = app(WebhookController::class)->handlePlatformWebhook($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('active', Subscription::where('organization_id', $organization->id)->sole()->status);
    }

    // ── C. Organization isolation ─────────────────────────────────────────────

    public function test_organization_cannot_verify_another_organizations_payment(): void
    {
        $organizationA = $this->organization();
        $this->providerFor($organizationA);
        $organizationB = $this->organization();
        $this->providerFor($organizationB);
        $plan = $this->plan();
        $membershipA = $this->membership($organizationA, OrganizationMembership::ROLE_OWNER);
        $this->expectInitialize();

        $this->checkoutViaController($organizationA, $membershipA, [
            'plan_id'       => $plan->id,
            'billing_cycle' => 'monthly',
            'email'         => 'owner@example.test',
        ]);

        $reference = $this->pendingInvoiceReference($organizationA);
        $this->expectVerify(50000.0);

        try {
            $this->service()->verifySubscriptionPayment($reference, $organizationB->id);
            $this->fail('Organization B must not be able to verify Organization A\'s payment.');
        } catch (AccessDeniedHttpException $e) {
            // expected
        }

        // Only Organization A's awaiting-payment subscription exists, and it
        // grants no access — Organization B could not activate it either.
        $subscription = Subscription::where('organization_id', $organizationA->id)->sole();
        $this->assertSame('pending_payment', $subscription->status);
        $this->assertFalse($subscription->isActive());
        $this->assertSame('pending', Invoice::where('metadata->payment_reference', $reference)->sole()->status);
    }

    // ── D. Expired-trial recovery ─────────────────────────────────────────────

    public function test_expired_trial_is_recovered_by_a_verified_payment_and_history_is_preserved(): void
    {
        $organization = $this->organization();
        $provider = $this->providerFor($organization);
        $plan = $this->plan();

        // The Organization consumed its one-time trial and it has since expired.
        app(SubscriptionService::class)->startTrial($organization->id, $plan->id);
        Subscription::where('organization_id', $organization->id)
            ->update(['status' => 'expired', 'trial_ends_at' => now()->subDay()]);

        $membership = $this->membership($organization, OrganizationMembership::ROLE_OWNER);
        $this->expectInitialize();

        // An expired Organization can still purchase: the checkout is allowed.
        $this->checkoutViaController($organization, $membership, [
            'plan_id'       => $plan->id,
            'billing_cycle' => 'monthly',
            'email'         => 'owner@example.test',
        ]);

        $reference = $this->pendingInvoiceReference($organization);

        // Until the payment is verified, access is NOT restored.
        $this->assertSame(0, Subscription::where('organization_id', $organization->id)->where('status', 'active')->count());

        $this->expectVerify(50000.0);
        $result = $this->service()->verifySubscriptionPayment($reference, $organization->id);

        $this->assertTrue($result['success']);

        // A fresh live subscription now exists; the expired one is retained as history.
        $this->assertSame(2, Subscription::where('organization_id', $organization->id)->count());
        $this->assertSame(1, Subscription::where('organization_id', $organization->id)->where('status', 'expired')->count());
        $this->assertSame(1, Subscription::where('organization_id', $organization->id)->where('status', 'active')->count());

        $active = Subscription::where('organization_id', $organization->id)->where('status', 'active')->sole();
        $this->assertSame($organization->id, $active->organization_id);
        $this->assertSame($plan->id, $active->plan_id);

        // Trial consumption and business data are preserved.
        $this->assertTrue(OrganizationTrial::where('organization_id', $organization->id)->exists());
        $this->assertNotNull(Provider::find($provider->id));
    }

    public function test_pending_payment_does_not_restore_access_for_an_expired_organization(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();

        app(SubscriptionService::class)->startTrial($organization->id, $plan->id);
        Subscription::where('organization_id', $organization->id)
            ->update(['status' => 'expired', 'trial_ends_at' => now()->subDay()]);

        $membership = $this->membership($organization, OrganizationMembership::ROLE_OWNER);
        $this->expectInitialize();

        $this->checkoutViaController($organization, $membership, [
            'plan_id'       => $plan->id,
            'billing_cycle' => 'monthly',
            'email'         => 'owner@example.test',
        ]);

        // The checkout created only an AWAITING-PAYMENT (pending_payment)
        // subscription for the Organization: it grants no access, and the expired
        // trial subscription is untouched, so access is NOT restored by a pending payment.
        $pending = Subscription::where('organization_id', $organization->id)
            ->where('status', 'pending_payment')
            ->sole();
        $this->assertFalse($pending->isActive());
        $this->assertSame(0, Subscription::where('organization_id', $organization->id)->where('status', 'active')->count());
    }

    public function test_expired_trial_cannot_be_restarted(): void
    {
        $organization = $this->organization();
        $provider = $this->providerFor($organization);
        $plan = $this->plan();

        app(SubscriptionService::class)->startTrial($organization->id, $plan->id);
        Subscription::where('organization_id', $organization->id)
            ->update(['status' => 'expired', 'trial_ends_at' => now()->subDay()]);

        $request = Request::create('/api/v1/membership/start-trial', 'POST', ['plan_id' => $plan->id]);
        $request->attributes->set('provider_id', $provider->id);

        $response = app(MembershipController::class)->startTrial($request);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(1, Subscription::where('organization_id', $organization->id)->count());
    }

    // ── C. Abandoned-checkout recovery (Option C: pending_payment) ─────────────
    //
    // These are the Phase 0 red tests for the Option C design: "awaiting payment"
    // must NOT be modelled as a live subscription. They fail against a
    // past_due-at-checkout implementation and pass once checkout writes a
    // non-live `pending_payment` status.

    public function test_an_unpaid_checkout_is_not_a_live_subscription(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization, OrganizationMembership::ROLE_OWNER);
        $this->expectInitialize();

        $this->checkoutViaController($organization, $membership, [
            'plan_id'       => $plan->id,
            'billing_cycle' => 'monthly',
            'email'         => 'owner@example.test',
        ]);

        // ROOT CAUSE: an unpaid checkout must not occupy the one-live slot.
        $this->assertFalse(
            app(SubscriptionService::class)->hasLiveSubscription($organization->id),
            'An unpaid checkout must not register as a live subscription.'
        );
    }

    public function test_abandoned_checkout_can_be_retried_without_permanently_locking_the_organization(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization, OrganizationMembership::ROLE_OWNER);
        $this->expectInitialize();

        // First checkout is started but abandoned (never paid).
        $this->checkoutViaController($organization, $membership, [
            'plan_id'       => $plan->id,
            'billing_cycle' => 'monthly',
            'email'         => 'owner@example.test',
        ]);

        // The Organization must be able to try again after abandoning.
        $this->checkoutViaController($organization, $membership, [
            'plan_id'       => $plan->id,
            'billing_cycle' => 'monthly',
            'email'         => 'owner@example.test',
        ]);

        // Abandoned attempts never stack a live subscription.
        $this->assertSame(
            0,
            Subscription::where('organization_id', $organization->id)->whereIn('status', Subscription::LIVE_STATUSES)->count(),
            'Abandoned checkouts must not leave a live subscription behind.'
        );
    }

    public function test_abandoned_checkout_does_not_block_the_one_time_free_trial(): void
    {
        $organization = $this->organization();
        $provider = $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization, OrganizationMembership::ROLE_OWNER);
        $this->expectInitialize();

        $this->checkoutViaController($organization, $membership, [
            'plan_id'       => $plan->id,
            'billing_cycle' => 'monthly',
            'email'         => 'owner@example.test',
        ]);

        // The Organization never paid and never consumed its trial, so the
        // one-time free trial must still be startable.
        $request = Request::create('/api/v1/membership/start-trial', 'POST', ['plan_id' => $plan->id]);
        $request->attributes->set('provider_id', $provider->id);
        $response = app(MembershipController::class)->startTrial($request);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(
            1,
            Subscription::where('organization_id', $organization->id)->where('status', 'trialing')->count()
        );
    }

    // ── E. Flutterwave v4 `succeeded` status regression ───────────────────────

    /**
     * Regression: Flutterwave v4 reports terminal success as `succeeded`, not
     * `successful`. The Organization verification gate must accept it and run
     * the full authoritative settlement chain (amount, currency, identity,
     * ownership, idempotency).
     */
    public function test_v4_succeeded_status_activates_the_organization_owned_subscription(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization, OrganizationMembership::ROLE_OWNER);
        $this->expectInitialize();

        $this->checkoutViaController($organization, $membership, [
            'plan_id'       => $plan->id,
            'billing_cycle' => 'monthly',
            'email'         => 'owner@example.test',
        ]);

        $reference = $this->pendingInvoiceReference($organization);
        $this->expectVerify(50000.0, 'UGX', \App\Services\Payments\FlutterwaveProvider::STATUS_SUCCEEDED);

        $result = $this->service()->verifySubscriptionPayment($reference, $organization->id);

        $this->assertTrue($result['success']);
        $this->assertSame('completed', $result['status']);

        $subscription = Subscription::where('organization_id', $organization->id)->sole();
        $this->assertSame('active', $subscription->status);
        $this->assertSame($plan->id, $subscription->plan_id);
        $this->assertSame($organization->id, $subscription->organization_id);

        $invoice = Invoice::where('metadata->payment_reference', $reference)->sole();
        $this->assertSame('paid', $invoice->status);
        $this->assertNotNull($invoice->paid_at);
    }

    /**
     * A bare v4 `succeeded` status must never authorise activation on its own:
     * the exact amount assertion still decides.
     */
    public function test_v4_succeeded_status_alone_cannot_bypass_amount_verification(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization, OrganizationMembership::ROLE_OWNER);
        $this->expectInitialize();

        $this->checkoutViaController($organization, $membership, [
            'plan_id'       => $plan->id,
            'billing_cycle' => 'monthly',
            'email'         => 'owner@example.test',
        ]);

        $reference = $this->pendingInvoiceReference($organization);
        $this->expectVerify(99999.0, 'UGX', \App\Services\Payments\FlutterwaveProvider::STATUS_SUCCEEDED);

        try {
            $this->service()->verifySubscriptionPayment($reference, $organization->id);
            $this->fail('A v4 `succeeded` payment with a mismatched amount must not activate a subscription.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('amount', strtolower($e->getMessage()));
        }

        $subscription = Subscription::where('organization_id', $organization->id)->sole();
        $this->assertSame('pending_payment', $subscription->status);
        $this->assertFalse($subscription->isActive());
        $this->assertSame('pending', Invoice::where('metadata->payment_reference', $reference)->sole()->status);
    }
}
