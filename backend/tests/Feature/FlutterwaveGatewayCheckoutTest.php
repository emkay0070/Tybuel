<?php

namespace Tests\Feature;

use App\Domain\Platform\PlatformRole;
use App\Http\Controllers\Api\V1\MembershipController;
use App\Http\Controllers\Api\V1\WebhookController;
use App\Models\BillingEvent;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Plan;
use App\Models\PlanEntitlement;
use App\Models\PlatformPaymentAuditLog;
use App\Models\PlatformPaymentReference;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\Subscription;
use App\Models\User;
use App\Services\CapabilityResolver;
use App\Services\ManualDepositReferenceService;
use App\Services\OrganizationBillingCheckoutService;
use App\Services\Payments\Contracts\PaymentProviderInterface;
use App\Services\Payments\FlutterwaveProvider;
use App\Services\Payments\PlatformPaymentService;
use App\Services\PlatformPaymentVerificationService;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Mockery;
use Mockery\MockInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

/**
 * FW-1 — Flutterwave v4 Organization subscription gateway checkout.
 *
 * §14 dedicated scenario suite (23 scenarios). The gateway is always mocked or
 * faked at the HTTP boundary — no real Sandbox or live charges are ever made.
 * Every assertion runs against the real PlatformPaymentService,
 * OrganizationBillingCheckoutService, SubscriptionService, CapabilityResolver
 * and the real PostgreSQL database.
 */
class FlutterwaveGatewayCheckoutTest extends TestCase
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

    /**
     * Bind a REAL FlutterwaveProvider with explicit sandbox test configuration
     * (never reads live credentials from the environment).
     */
    private function useRealFlutterwaveProvider(array $overrides = []): void
    {
        config(['services.flutterwave' => array_merge([
            'client_id'     => 'fw-client-id-test',
            'client_secret' => 'fw-client-secret-test',
            'webhook_secret'=> 'fw-webhook-secret-test',
            'public_key'    => 'FLWSECK-TEST',
            'encryption_key'=> 'fw-encryption-test',
            'base_url'      => 'https://developersandbox-api.flutterwave.test',
            'redirect_url'  => null,
            'scenario_key'  => null,
        ], $overrides)]);

        $this->app->instance(PaymentProviderInterface::class, new FlutterwaveProvider());
    }

    private function plan(array $overrides = []): Plan
    {
        return Plan::create(array_merge([
            'provider_type' => 'salon',
            'name'          => 'Gateway Test Plan',
            'slug'          => 'gateway-test-' . uniqid(),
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

    private function expectInitialize(?array &$captured = null): void
    {
        $this->providerMock
            ->shouldReceive('initializePayment')
            ->andReturnUsing(function (array $data) use (&$captured) {
                $captured = $data;

                return [
                    'success'            => true,
                    'reference'          => $data['reference'],
                    'provider_reference' => 'FLW-CHG-0001',
                    'payment_link'       => 'https://pay.example.test/checkout',
                ];
            });
    }

    private function expectVerify(
        float $amount,
        string $currency = 'UGX',
        string $status = 'successful',
        bool $success = true,
        array $overrides = []
    ): void {
        $this->providerMock
            ->shouldReceive('verifyPayment')
            ->andReturn(array_merge([
                'success'            => $success,
                'status'             => $status,
                'provider_reference' => 'FLW-CHG-0001',
                'amount'             => $amount,
                'currency'           => $currency,
                'payment_method'     => 'mobile_money',
                'environment'        => 'sandbox',
                'data'               => [],
            ], $overrides));
    }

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

    private function pendingInvoice(Organization $organization): Invoice
    {
        return Invoice::where('metadata->organization_id', $organization->id)
            ->latest('created_at')
            ->firstOrFail();
    }

    private function referenceOf(Invoice $invoice): string
    {
        return $invoice->fresh()->metadata['payment_reference'];
    }

    private function startCheckout(Organization $organization, Plan $plan, array $overrides = []): array
    {
        $this->expectInitialize();

        return $this->service()->startSubscriptionCheckout(
            $organization,
            $plan->id,
            $overrides['billing_cycle'] ?? 'monthly',
            $overrides['email'] ?? 'owner@example.test',
            null,
            null,
            $overrides['intent'] ?? null,
            $overrides['gateway_channel'] ?? null
        );
    }

    /**
     * A live, paid, active Organization subscription on $planId.
     */
    private function activeSubscription(
        Organization $organization,
        Provider $provider,
        Plan $plan,
        array $metadata = [],
        int $endsInDays = 15
    ): Subscription {
        return Subscription::create([
            'organization_id' => $organization->id,
            'provider_id'     => $provider->id,
            'plan_id'         => $plan->id,
            'billing_cycle'   => 'monthly',
            'status'          => 'active',
            'starts_at'       => now()->subDays(30 - $endsInDays),
            'ends_at'         => now()->addDays($endsInDays),
            'metadata'        => $metadata,
        ]);
    }

    // ── §14.1–14.5 — Channel availability (getGatewayChannels / isFlutterwaveAvailable / getSupportedChannels) ──

    public function test_1_unconfigured_flutterwave_reports_no_channels_and_blocks_checkout(): void
    {
        $this->useRealFlutterwaveProvider(['client_id' => null, 'client_secret' => null]);

        $service = $this->service();
        $this->assertFalse($service->isFlutterwaveAvailable());
        $this->assertSame([], $service->getGatewayChannels('UGX'));

        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();

        try {
            $this->service()->startSubscriptionCheckout($organization, $plan->id, 'monthly', 'owner@example.test');
            $this->fail('Checkout must be refused when Flutterwave is not configured.');
        } catch (ValidationException $e) {
            $this->assertSame(
                'Flutterwave online checkout is not configured yet. Please complete payment using Manual Deposit.',
                $e->errors()['payment_method'][0]
            );
        }
    }

    public function test_2_configured_flutterwave_exposes_exactly_the_two_ugx_channels(): void
    {
        $this->useRealFlutterwaveProvider();

        $channels = $this->service()->getGatewayChannels('UGX');

        $this->assertCount(2, $channels);
        $this->assertSame(['mtn_momo', 'airtel_money'], array_column($channels, 'channel'));
        $this->assertSame(['flutterwave_mtn_momo', 'flutterwave_airtel_money'], array_column($channels, 'id'));
        $this->assertSame(['MTN', 'AIRTEL'], array_column($channels, 'network'));
        $this->assertSame([true, true], array_column($channels, 'requires_phone'));
        $this->assertSame(['UGX', 'UGX'], array_column($channels, 'currency'));
        $this->assertSame(['sandbox', 'sandbox'], array_column($channels, 'environment'));

        $provider = new FlutterwaveProvider();
        $this->assertTrue($provider->isConfigured());
        $this->assertSame($channels, $provider->getSupportedChannels('UGX'));
    }

    public function test_3_gateway_channels_are_not_advertised_for_non_ugx_currencies(): void
    {
        $this->useRealFlutterwaveProvider();

        $provider = new FlutterwaveProvider();
        $this->assertSame([], $provider->getSupportedChannels('NGN'));
        $this->assertSame([], $provider->getSupportedChannels('KES'));
        $this->assertSame([], $this->service()->getGatewayChannels('NGN'));
    }

    public function test_4_membership_payload_carries_backend_authoritative_gateway_availability(): void
    {
        $this->useRealFlutterwaveProvider();

        $organization = $this->organization();
        $provider = $this->providerFor($organization);
        $membership = $this->membership($organization);

        $request = Request::create('/api/v1/membership', 'GET');
        $request->attributes->set('organization', $organization);
        $request->attributes->set('organization_membership', $membership);
        $request->attributes->set('organization_id', $organization->id);
        $request->attributes->set('provider_id', $provider->id);

        $response = app(MembershipController::class)->index($request, app(OrganizationBillingCheckoutService::class));
        $data = json_decode($response->getContent(), true);

        $this->assertTrue($data['gateway_available']);
        $this->assertCount(2, $data['gateway_channels']);
        $this->assertSame('mtn_momo', $data['gateway_channels'][0]['channel']);
        $this->assertSame('flutterwave', $data['gateway_channels'][0]['gateway']);
        $this->assertArrayHasKey('payment_available', $data);
        $this->assertArrayHasKey('open_invoice', $data);
    }

    public function test_5_membership_payload_hides_gateway_channels_when_unconfigured(): void
    {
        $this->useRealFlutterwaveProvider(['client_id' => null]);

        $organization = $this->organization();
        $provider = $this->providerFor($organization);
        $membership = $this->membership($organization);

        $request = Request::create('/api/v1/membership', 'GET');
        $request->attributes->set('organization', $organization);
        $request->attributes->set('organization_membership', $membership);
        $request->attributes->set('organization_id', $organization->id);
        $request->attributes->set('provider_id', $provider->id);

        $response = app(MembershipController::class)->index($request, app(OrganizationBillingCheckoutService::class));
        $data = json_decode($response->getContent(), true);

        $this->assertFalse($data['gateway_available']);
        $this->assertSame([], $data['gateway_channels']);
    }

    // ── §14.6–14.9 — Checkout start & channel selection ───────────────────────

    public function test_6_checkout_initializes_the_selected_mobile_money_network(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization);

        $captured = null;
        $this->expectInitialize($captured);

        $response = $this->checkoutRequest($organization, $membership, [
            'plan_id'         => $plan->id,
            'billing_cycle'   => 'monthly',
            'email'           => 'owner@example.test',
            'gateway_channel' => 'mtn_momo',
        ]);

        $this->assertSame(201, $response->getStatusCode());
        $body = json_decode($response->getContent(), true);
        $this->assertNotEmpty($body['payment_link']);
        $this->assertNotEmpty($body['reference']);

        // Provider received the MTN network override for the chosen channel.
        $this->assertSame('MTN', $captured['network']);
        $this->assertSame('mtn_momo', $captured['metadata']['gateway_channel']);
        $this->assertSame($organization->id, $captured['metadata']['organization_id']);

        $invoice = $this->pendingInvoice($organization);
        $this->assertSame('mtn_momo', $invoice->payment_method);

        $payment = InvoicePayment::where('invoice_id', $invoice->id)->sole();
        $this->assertSame('flutterwave', $payment->payment_gateway);
        $this->assertSame('mtn_momo', $payment->method_category_snapshot);
        $this->assertSame('Flutterwave (MTN MoMo)', $payment->payment_method_name_snapshot);
        $this->assertSame('pending', $payment->status);
    }

    public function test_7_checkout_rejects_an_unsupported_gateway_channel(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization);

        try {
            $this->checkoutRequest($organization, $membership, [
                'plan_id'         => $plan->id,
                'billing_cycle'   => 'monthly',
                'email'           => 'owner@example.test',
                'gateway_channel' => 'bitcoin',
            ]);
            $this->fail('An unsupported gateway channel must be rejected by validation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('gateway_channel', $e->errors());
        }

        $this->assertSame(0, Invoice::where('metadata->organization_id', $organization->id)->count());
    }

    public function test_8_checkout_is_refused_when_flutterwave_is_not_configured(): void
    {
        $this->useRealFlutterwaveProvider(['client_id' => null]);

        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $membership = $this->membership($organization);

        try {
            $this->checkoutRequest($organization, $membership, [
                'plan_id'       => $plan->id,
                'billing_cycle' => 'monthly',
                'email'         => 'owner@example.test',
            ]);
            $this->fail('Checkout must be refused when Flutterwave is not configured.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString(
                'not configured yet',
                $e->errors()['payment_method'][0]
            );
        }
    }

    public function test_9_gateway_initialization_refuses_an_invoice_with_a_pending_manual_deposit(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();

        $result = $this->startCheckout($organization, $plan);
        $invoiceId = $result['invoice_id'];

        // A manual deposit submission lands on the same invoice.
        InvoicePayment::create([
            'invoice_id'         => $invoiceId,
            'status'             => InvoicePayment::STATUS_PENDING_VERIFICATION,
            'currency'           => 'UGX',
            'amount'             => 50000,
            'payment_method'     => 'bank_transfer',
            'payment_gateway'    => null,
            'payer_name'         => 'Owner',
            'payer_contact'      => 'owner@example.test',
            'transaction_id'     => 'MANUAL-REF-1',
            'external_reference' => 'MANUAL-REF-1',
            'submitted_at'       => now(),
            'metadata'           => [],
        ]);

        try {
            $this->service()->initializeSubscriptionPayment($invoiceId, 'owner@example.test', 'Owner');
            $this->fail('Gateway initialization must refuse an invoice with a pending manual deposit.');
        } catch (ConflictHttpException $e) {
            $this->assertStringContainsString('already awaiting administrator verification', $e->getMessage());
        }
    }

    // ── §14.10–14.16 — Server-authoritative verification & settlement integrity ──

    public function test_10_verified_gateway_payment_activates_access_and_claims_settlement_once(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();

        $result = $this->startCheckout($organization, $plan);
        $invoiceId = $result['invoice_id'];
        $reference = $result['reference'];

        $this->expectVerify(50000.0);
        $verification = $this->service()->verifySubscriptionPayment($reference);

        $this->assertTrue($verification['success']);
        $this->assertSame('completed', $verification['status']);
        $this->assertFalse($verification['requires_manual_resolution']);

        $invoice = Invoice::findOrFail($invoiceId);
        $this->assertSame(Invoice::STATUS_PAID, $invoice->status);

        $subscription = Subscription::where('organization_id', $organization->id)->sole();
        $this->assertSame('active', $subscription->status);
        $this->assertSame($plan->id, $subscription->plan_id);

        $payment = InvoicePayment::where('invoice_id', $invoiceId)->sole();
        $this->assertSame('completed', $payment->status);
        $this->assertTrue((bool) ($payment->metadata['gateway_verified'] ?? false));

        // Settlement claimed exactly once in the shared cross-domain registry.
        $claims = PlatformPaymentReference::where('invoice_id', $invoiceId)->get();
        $this->assertCount(1, $claims);
        $this->assertSame(PlatformPaymentReference::STATE_SETTLED, $claims->first()->claim_state);
        $this->assertSame('FLUTTERWAVE:FLW-CHG-0001', $claims->first()->normalized_reference);
        $this->assertSame('organization', $claims->first()->billing_domain);

        $this->assertTrue(PlatformPaymentAuditLog::on(\App\Support\TenantBootstrap::connectionName())
            ->where('action', PlatformPaymentAuditLog::ACTION_GATEWAY_VERIFIED)
            ->where('invoice_id', $invoiceId)
            ->exists());
    }

    public function test_11_verification_is_rejected_outside_the_sandbox_environment(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();

        $result = $this->startCheckout($organization, $plan);
        $invoiceId = $result['invoice_id'];

        $this->expectVerify(50000.0, 'UGX', 'successful', true, ['environment' => 'live']);

        try {
            $this->service()->verifySubscriptionPayment($result['reference']);
            $this->fail('Live-environment verification must be rejected in this phase.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('Only Flutterwave Sandbox verification is permitted', $e->getMessage());
        }

        $this->assertSame(Invoice::STATUS_PENDING, Invoice::findOrFail($invoiceId)->status);
        $this->assertSame('pending_payment', Subscription::where('organization_id', $organization->id)->sole()->status);
        $this->assertSame(0, PlatformPaymentReference::where('invoice_id', $invoiceId)->count());
    }

    public function test_12_pending_gateway_status_never_activates_access(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();

        $result = $this->startCheckout($organization, $plan);

        $this->expectVerify(50000.0, 'UGX', 'pending', false);
        $verification = $this->service()->verifySubscriptionPayment($result['reference']);

        $this->assertFalse($verification['success']);
        $this->assertSame('pending', $verification['status']);

        $invoice = Invoice::findOrFail($result['invoice_id']);
        $this->assertNotSame(Invoice::STATUS_PAID, $invoice->status);

        $subscription = Subscription::where('organization_id', $organization->id)->sole();
        $this->assertNotSame('active', $subscription->status);

        $this->assertSame(0, PlatformPaymentReference::where('invoice_id', $result['invoice_id'])->count());
    }

    public function test_13_failed_gateway_status_records_failure_without_activation(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();

        $result = $this->startCheckout($organization, $plan);
        $invoiceId = $result['invoice_id'];

        $this->expectVerify(50000.0, 'UGX', 'failed', false);
        $verification = $this->service()->verifySubscriptionPayment($result['reference']);

        $this->assertFalse($verification['success']);
        $this->assertSame('failed', $verification['status']);

        $this->assertNotSame(Invoice::STATUS_PAID, Invoice::findOrFail($invoiceId)->status);
        $this->assertNotSame('active', Subscription::where('organization_id', $organization->id)->sole()->status);

        $payment = InvoicePayment::where('invoice_id', $invoiceId)->sole();
        $this->assertSame('failed', $payment->status);

        $subscription = Subscription::where('organization_id', $organization->id)->sole();
        $this->assertTrue(BillingEvent::where('subscription_id', $subscription->id)
            ->where('type', 'gateway_payment_failed')
            ->exists());

        $this->assertTrue(PlatformPaymentAuditLog::on(\App\Support\TenantBootstrap::connectionName())
            ->where('action', PlatformPaymentAuditLog::ACTION_GATEWAY_FAILED)
            ->where('invoice_id', $invoiceId)
            ->exists());
    }

    public function test_14_repeated_verification_of_the_same_payment_is_idempotent(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();

        $result = $this->startCheckout($organization, $plan);
        $invoiceId = $result['invoice_id'];

        $this->expectVerify(50000.0);

        $first = $this->service()->verifySubscriptionPayment($result['reference']);
        $second = $this->service()->verifySubscriptionPayment($result['reference']);

        $this->assertSame('completed', $first['status']);
        $this->assertTrue($second['success']);
        $this->assertSame('already_paid', $second['status']);

        // Exactly one settlement claim, one completed attempt and one activation audit.
        $this->assertSame(1, PlatformPaymentReference::where('invoice_id', $invoiceId)->count());
        $this->assertSame(1, InvoicePayment::where('invoice_id', $invoiceId)->where('status', 'completed')->count());
        $this->assertSame('active', Subscription::where('organization_id', $organization->id)->sole()->status);
        $this->assertSame(
            1,
            PlatformPaymentAuditLog::on(\App\Support\TenantBootstrap::connectionName())
                ->where('action', PlatformPaymentAuditLog::ACTION_SUBSCRIPTION_ACTIVATED)
                ->where('invoice_id', $invoiceId)
                ->count()
        );
    }

    public function test_15_a_gateway_transaction_can_settle_only_one_invoice(): void
    {
        $organizationA = $this->organization();
        $this->providerFor($organizationA);
        $organizationB = $this->organization();
        $this->providerFor($organizationB);
        $plan = $this->plan();

        $this->expectInitialize();
        $resultA = $this->service()->startSubscriptionCheckout($organizationA, $plan->id, 'monthly', 'a@example.test');
        $resultB = $this->service()->startSubscriptionCheckout($organizationB, $plan->id, 'monthly', 'b@example.test');

        $paymentA = InvoicePayment::where('invoice_id', $resultA['invoice_id'])->sole();
        $paymentB = InvoicePayment::where('invoice_id', $resultB['invoice_id'])->sole();

        $service = app(ManualDepositReferenceService::class);
        $service->markGatewaySettled('flutterwave', 'organization', $resultA['invoice_id'], $paymentA->id, 'CHG-SHARED-1');
        $this->assertSame(1, PlatformPaymentReference::where('claim_state', PlatformPaymentReference::STATE_SETTLED)->count());

        // An empty gateway transaction identifier can never claim settlement.
        try {
            $service->markGatewaySettled('flutterwave', 'organization', $resultA['invoice_id'], $paymentA->id, '   ');
            $this->fail('An empty gateway transaction id must be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('transaction_id', $e->errors());
        }

        // The same raw transaction cannot claim a second invoice.
        // (Runs last: the unique-violation aborts the wrapping test transaction.)
        try {
            $service->markGatewaySettled('flutterwave', 'organization', $resultB['invoice_id'], $paymentB->id, 'CHG-SHARED-1');
            $this->fail('The same gateway transaction must not settle a second invoice.');
        } catch (ConflictHttpException $e) {
            $this->assertStringContainsString('already been used to settle another invoice', $e->getMessage());
        }
    }

    public function test_16_stale_renewal_settlement_requires_manual_resolution_and_freezes_state(): void
    {
        $organization = $this->organization();
        $provider = $this->providerFor($organization);
        $plan = $this->plan();
        $subscription = $this->activeSubscription($organization, $provider, $plan);
        $originalEndsAt = $subscription->ends_at->toIso8601String();

        $result = $this->startCheckout($organization, $plan, ['intent' => 'renewal']);
        $invoiceId = $result['invoice_id'];

        // The subscription dies before the gateway payment is verified.
        $subscription->update(['status' => 'cancelled']);

        $this->expectVerify(50000.0);
        $verification = $this->service()->verifySubscriptionPayment($result['reference']);

        $this->assertTrue($verification['success']);
        $this->assertSame('requires_manual_resolution', $verification['status']);
        $this->assertTrue($verification['requires_manual_resolution']);
        $this->assertNotEmpty($verification['resolution_reason']);

        // Funds are recorded, but nothing is activated or renewed.
        $invoice = Invoice::findOrFail($invoiceId);
        $this->assertSame(Invoice::STATUS_PAID, $invoice->status);
        $this->assertSame('requires_manual_resolution', $invoice->metadata['resolution_status']);

        $payment = InvoicePayment::where('invoice_id', $invoiceId)->sole();
        $this->assertSame('completed', $payment->status);
        $this->assertSame('requires_manual_resolution', $payment->resolution_status);

        $subscription->refresh();
        $this->assertSame('cancelled', $subscription->status);
        $this->assertSame($originalEndsAt, $subscription->ends_at->toIso8601String());

        $this->assertTrue(PlatformPaymentAuditLog::on(\App\Support\TenantBootstrap::connectionName())
            ->where('action', PlatformPaymentAuditLog::ACTION_PAYMENT_RESOLUTION_REQ)
            ->where('invoice_id', $invoiceId)
            ->exists());
    }

    // ── §14.17–14.19 — Webhook security ───────────────────────────────────────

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

    public function test_17_valid_v4_signed_webhook_settles_the_payment(): void
    {
        config(['services.flutterwave.webhook_secret' => 'fw-webhook-secret-test']);

        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();

        $result = $this->startCheckout($organization, $plan);
        $invoiceId = $result['invoice_id'];
        $reference = $result['reference'];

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
            'data'  => ['id' => $reference, 'status' => 'successful'],
        ];
        $request = $this->v4WebhookRequest('/api/v1/webhooks/platform', $payload, 'fw-webhook-secret-test');

        $response = app(WebhookController::class)->handlePlatformWebhook($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(Invoice::STATUS_PAID, Invoice::findOrFail($invoiceId)->status);
        $this->assertSame('active', Subscription::where('organization_id', $organization->id)->sole()->status);
        $this->assertSame(1, PlatformPaymentReference::where('invoice_id', $invoiceId)->count());
    }

    public function test_18_forged_webhook_signature_is_rejected_before_any_processing(): void
    {
        config(['services.flutterwave.webhook_secret' => 'fw-webhook-secret-test']);
        $this->providerMock->shouldNotReceive('verifyPayment');

        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();

        $result = $this->startCheckout($organization, $plan);

        $payload = [
            'event' => 'charge.completed',
            'data'  => ['id' => $result['reference'], 'status' => 'successful'],
        ];
        $request = $this->v4WebhookRequest('/api/v1/webhooks/platform', $payload, 'fw-webhook-secret-test', 'forged-signature');

        $response = app(WebhookController::class)->handlePlatformWebhook($request);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertNotSame(Invoice::STATUS_PAID, Invoice::findOrFail($result['invoice_id'])->status);
        $this->assertNotSame('active', Subscription::where('organization_id', $organization->id)->sole()->status);
    }

    public function test_19_failed_webhook_event_marks_the_attempt_failed_without_activation(): void
    {
        config(['services.flutterwave.webhook_secret' => 'fw-webhook-secret-test']);

        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();

        $result = $this->startCheckout($organization, $plan);
        $invoiceId = $result['invoice_id'];
        $reference = $result['reference'];

        $this->providerMock
            ->shouldReceive('handleWebhook')
            ->andReturnUsing(fn (array $payload, string $signature) => [
                'event'     => 'charge.failed',
                'reference' => $reference,
                'status'    => 'failed',
                'data'      => [],
            ]);
        $this->providerMock->shouldNotReceive('verifyPayment');

        $payload = [
            'event' => 'charge.failed',
            'data'  => ['id' => $reference, 'status' => 'failed'],
        ];
        $request = $this->v4WebhookRequest('/api/v1/webhooks/platform', $payload, 'fw-webhook-secret-test');

        $response = app(WebhookController::class)->handlePlatformWebhook($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('failed', InvoicePayment::where('invoice_id', $invoiceId)->sole()->status);
        $this->assertNotSame(Invoice::STATUS_PAID, Invoice::findOrFail($invoiceId)->status);
        $this->assertNotSame('active', Subscription::where('organization_id', $organization->id)->sole()->status);
    }

    // ── §14.20 — resolveOrCreateGatewayInvoice single-flight ──────────────────

    public function test_20_gateway_invoice_resolution_is_single_flight_per_open_checkout(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();
        $otherPlan = $this->plan(['name' => 'Other Plan']);

        $checkout = app(OrganizationBillingCheckoutService::class);

        [$first, , $existingFirst] = $checkout->resolveOrCreateGatewayInvoice($organization, $plan->id, 'monthly');
        [$second, , $existingSecond] = $checkout->resolveOrCreateGatewayInvoice($organization, $plan->id, 'monthly');

        $this->assertFalse($existingFirst);
        $this->assertTrue($existingSecond);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Invoice::where('metadata->organization_id', $organization->id)->count());

        // A different target on the same open checkout is a conflict, not a duplicate.
        try {
            $checkout->resolveOrCreateGatewayInvoice($organization, $otherPlan->id, 'monthly');
            $this->fail('A second open invoice for the organisation must be a conflict.');
        } catch (ConflictHttpException $e) {
            $this->assertStringContainsString('An open invoice', $e->getMessage());
        }

        $this->assertSame(1, Invoice::where('metadata->organization_id', $organization->id)->count());
    }

    // ── §14.21–14.22 — Billing integrity: early-paid scheduled downgrade ──────

    private function entitlementPlanPair(): array
    {
        $high = $this->plan(['name' => 'High Tier', 'monthly_price' => 100000]);
        $low = $this->plan(['name' => 'Low Tier', 'monthly_price' => 50000]);

        PlanEntitlement::create(['plan_id' => $high->id, 'resource_code' => 'CALENDAR_WEEK', 'limit' => 1, 'reset_period' => 'never', 'is_active' => true]);
        PlanEntitlement::create(['plan_id' => $high->id, 'resource_code' => 'STAFF_SEAT', 'limit' => 10, 'reset_period' => 'never', 'is_active' => true]);
        PlanEntitlement::create(['plan_id' => $low->id, 'resource_code' => 'STAFF_SEAT', 'limit' => 2, 'reset_period' => 'never', 'is_active' => true]);

        return [$high, $low];
    }

    public function test_21_early_paid_scheduled_downgrade_renewal_keeps_higher_tier_entitlements(): void
    {
        [$high, $low] = $this->entitlementPlanPair();

        $organization = $this->organization();
        $provider = $this->providerFor($organization);
        $subscription = $this->activeSubscription($organization, $provider, $high, [
            'scheduled_plan_id'       => $low->id,
            'scheduled_billing_cycle' => 'monthly',
        ], 15);

        $originalEndsAt = $subscription->ends_at->copy();
        $resolver = app(CapabilityResolver::class);

        // Baseline: higher-tier capabilities are live.
        $this->assertTrue($resolver->allows($provider->id, 'CALENDAR_WEEK'));
        $this->assertSame(10, $resolver->limit($provider->id, 'STAFF_SEAT'));

        // Pay the scheduled downgrade renewal early through the gateway.
        $result = $this->startCheckout($organization, $low, ['intent' => 'renewal']);
        $invoice = Invoice::findOrFail($result['invoice_id']);
        $this->assertSame('renewal', $invoice->billing_purpose);
        $this->assertTrue((bool) ($invoice->metadata['scheduled_downgrade_applied'] ?? false));
        $this->assertSame(50000.0, (float) $invoice->total);

        $this->expectVerify(50000.0);
        $verification = $this->service()->verifySubscriptionPayment($result['reference']);
        $this->assertTrue($verification['success']);
        $this->assertSame('completed', $verification['status']);
        // The paid period extends; the higher plan stays authoritative.
        $subscription->refresh();
        $this->assertSame('active', $subscription->status);
        $this->assertSame($high->id, $subscription->plan_id);
        $this->assertSame(
            $originalEndsAt->copy()->addMonth()->toIso8601String(),
            $subscription->ends_at->toIso8601String()
        );

        $pending = $subscription->metadata['paid_pending_downgrade'] ?? null;
        $this->assertNotNull($pending);
        $this->assertSame($low->id, $pending['plan_id']);
        $this->assertSame($originalEndsAt->toIso8601String(), CarbonIso($pending['effective_at']));

        // Actual backend capabilities — not labels — retain the higher tier.
        $this->assertTrue($resolver->allows($provider->id, 'CALENDAR_WEEK'));
        $this->assertSame(10, $resolver->limit($provider->id, 'STAFF_SEAT'));
    }

    public function test_22_scheduled_downgrade_applies_only_after_the_paid_period_ends(): void
    {
        [$high, $low] = $this->entitlementPlanPair();

        $organization = $this->organization();
        $provider = $this->providerFor($organization);
        $resolver = app(CapabilityResolver::class);

        $subscription = $this->activeSubscription($organization, $provider, $high, [
            'paid_pending_downgrade' => [
                'plan_id'       => $low->id,
                'billing_cycle' => 'monthly',
                'effective_at'  => now()->addDays(10)->toIso8601String(),
            ],
        ], 10);

        $sweeper = app(SubscriptionService::class);

        // Paid period still running → nothing is downgraded.
        $this->assertSame(0, $sweeper->applyDuePaidDowngrades());
        $subscription->refresh();
        $this->assertSame($high->id, $subscription->plan_id);
        $this->assertNotNull($subscription->metadata['paid_pending_downgrade'] ?? null);
        $this->assertTrue($resolver->allows($provider->id, 'CALENDAR_WEEK'));
        $this->assertSame(10, $resolver->limit($provider->id, 'STAFF_SEAT'));

        // Period ends → the scheduled downgrade is applied exactly once.
        $subscription->update([
            'metadata' => array_merge($subscription->metadata, [
                'paid_pending_downgrade' => array_merge($subscription->metadata['paid_pending_downgrade'], [
                    'effective_at' => now()->subDay()->toIso8601String(),
                ]),
            ]),
        ]);

        $this->assertSame(1, $sweeper->applyDuePaidDowngrades());
        $subscription->refresh();
        $this->assertSame($low->id, $subscription->plan_id);
        $this->assertArrayNotHasKey('paid_pending_downgrade', $subscription->metadata ?? []);

        // Capabilities now follow the lower tier.
        $this->assertFalse($resolver->allows($provider->id, 'CALENDAR_WEEK'));
        $this->assertSame(2, $resolver->limit($provider->id, 'STAFF_SEAT'));

        // Idempotent: a second sweep finds nothing to apply.
        $this->assertSame(0, $sweeper->applyDuePaidDowngrades());
    }

    // ── §14.23 — Admin queue statuses & gateway guard rails ───────────────────

    public function test_23_admin_queue_derives_gateway_statuses_and_manual_controls_cannot_override_them(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();

        $result = $this->startCheckout($organization, $plan);
        $invoiceId = $result['invoice_id'];
        $payment = InvoicePayment::where('invoice_id', $invoiceId)->sole();

        $admin = User::factory()->create(['status' => 'active']);
        $admin->platform_role = PlatformRole::PLATFORM_OWNER;

        $verification = app(PlatformPaymentVerificationService::class);

        // 1. Pending gateway attempt is queued as `pending_gateway`.
        $queue = $verification->getReviewQueue(['status' => 'pending_gateway', 'domain' => 'organization']);
        $item = collect($queue['items'])->firstWhere('id', $payment->id);
        $this->assertNotNull($item, 'Pending gateway payment must appear in the pending_gateway queue.');
        $this->assertSame('pending_gateway', $item['verification_status']);
        $this->assertSame('gateway', $item['payment_channel_kind']);
        $this->assertSame('flutterwave', $item['payment_gateway']);

        // 2. Ordinary manual approve/reject can never override a gateway payment.
        try {
            $verification->approvePayment('organization', $payment->id, $admin, [
                'confirmed_funds_received' => true,
                'verified_amount'          => 50000,
            ]);
            $this->fail('Manual approval of a gateway payment must be refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString(
                'must be verified via authoritative gateway verification',
                $e->errors()['payment'][0]
            );
        }

        try {
            $verification->rejectPayment('organization', $payment->id, $admin, [
                'rejection_reason' => 'attempted override',
            ]);
            $this->fail('Manual rejection of a gateway payment must be refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString(
                'cannot be manually rejected',
                $e->errors()['payment'][0]
            );
        }

        // Nothing changed: the attempt is still awaiting authoritative verification.
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertNotSame(Invoice::STATUS_PAID, Invoice::findOrFail($invoiceId)->status);

        // 3. Gateway-verified attempt surfaces as `gateway_verified` (also in `verified`).
        $payment->update(['status' => 'completed', 'verified_at' => now(), 'verified_amount' => 50000]);
        $queue = $verification->getReviewQueue(['status' => 'gateway_verified', 'domain' => 'organization']);
        $this->assertNotNull(collect($queue['items'])->firstWhere('id', $payment->id));

        $queue = $verification->getReviewQueue(['status' => 'verified', 'domain' => 'organization']);
        $this->assertNotNull(collect($queue['items'])->firstWhere('id', $payment->id));

        // 4. Failed gateway attempt surfaces as `gateway_failed`.
        $failedPayment = InvoicePayment::create([
            'invoice_id'         => $invoiceId,
            'status'             => 'failed',
            'currency'           => 'UGX',
            'amount'             => 50000,
            'payment_method'     => 'mtn_momo',
            'payment_gateway'    => 'flutterwave',
            'payer_name'         => 'Owner',
            'payer_contact'      => 'owner@example.test',
            'transaction_id'     => 'SUB-FAILEDTRY',
            'external_reference' => 'FLW-CHG-FAIL',
            'submitted_at'       => now(),
            'metadata'           => [],
        ]);
        $queue = $verification->getReviewQueue(['status' => 'gateway_failed', 'domain' => 'organization']);
        $this->assertNotNull(collect($queue['items'])->firstWhere('id', $failedPayment->id));

        // 5. Stale-purchase settlement surfaces as `requires_manual_resolution`.
        $payment->update(['resolution_status' => 'requires_manual_resolution', 'resolution_reason' => 'stale test state']);
        $queue = $verification->getReviewQueue(['status' => 'requires_resolution', 'domain' => 'organization']);
        $this->assertNotNull(collect($queue['items'])->firstWhere('id', $payment->id));
    }

    // ── §14.24–14.25 — Outstanding earlier attempts (requirement #6) ──────────

    /**
     * Requirement #6: an earlier outstanding attempt that ACTUALLY receives funds
     * must still settle against its original invoice even when the invoice-level
     * metadata pointer was superseded by a later re-initialisation. The stored
     * transaction reference and charge id must both belong to the SAME
     * authoritative attempt (never mixed with the superseded one).
     */
    public function test_24_an_earlier_successful_attempt_still_settles_against_its_original_invoice(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();

        // Two attempts on the SAME invoice; the second supersedes the first in the
        // invoice-level metadata pointer (real v4 `chg_...` charge ids).
        $chargeIds = ['chg_resumeA', 'chg_resumeB'];
        $i = 0;
        $this->providerMock
            ->shouldReceive('initializePayment')
            ->andReturnUsing(function (array $data) use (&$i, $chargeIds) {
                $chargeId = $chargeIds[min($i, count($chargeIds) - 1)];
                $i++;

                return [
                    'success'            => true,
                    'reference'          => $data['reference'],
                    'provider_reference' => $chargeId,
                    'payment_link'       => 'https://pay.example.test/checkout',
                ];
            });

        $result = $this->service()->startSubscriptionCheckout($organization, $plan->id, 'monthly', 'owner@example.test');
        $invoiceId = $result['invoice_id'];
        $this->service()->initializeSubscriptionPayment($invoiceId, 'owner@example.test', 'Owner');

        // Invoice metadata now records the LATER attempt…
        $meta = Invoice::findOrFail($invoiceId)->fresh()->metadata;
        $this->assertSame('chg_resumeB', $meta['provider_reference']);

        // …but the gateway settled the EARLIER one.
        $this->providerMock->shouldReceive('verifyPayment')->andReturn([
            'success'            => true,
            'status'             => FlutterwaveProvider::STATUS_SUCCEEDED,
            'reference'          => 'chg_resumeA',
            'provider_reference' => 'chg_resumeA',
            'amount'             => 50000.0,
            'currency'           => 'UGX',
            'payment_method'     => 'mobile_money',
            'environment'        => 'sandbox',
            'meta'               => ['invoice_id' => $invoiceId],
            'data'               => [],
        ]);

        $verification = $this->service()->verifySubscriptionPayment('chg_resumeA', $organization->id);

        $this->assertSame('completed', $verification['status']);

        $this->assertSame(Invoice::STATUS_PAID, Invoice::findOrFail($invoiceId)->status);
        $this->assertSame('active', Subscription::where('organization_id', $organization->id)->sole()->status);

        // Transaction reference and charge id both belong to the SAME authoritative
        // attempt (chg_resumeA), never the superseded chg_resumeB.
        $settledPayment = InvoicePayment::where('invoice_id', $invoiceId)->where('status', 'completed')->sole();
        $this->assertSame('chg_resumeA', $settledPayment->transaction_id);
        $this->assertSame('chg_resumeA', $settledPayment->external_reference);

        // Exactly one settlement claim; the superseded attempt stays unclaimed.
        $this->assertSame(1, PlatformPaymentReference::where('invoice_id', $invoiceId)
            ->where('claim_state', PlatformPaymentReference::STATE_SETTLED)->count());
        $this->assertSame(1, Subscription::where('organization_id', $organization->id)->count());
    }

    /**
     * Requirement #6: a second, DIFFERENT gateway transaction cannot settle an
     * invoice that is already settled — no duplicate activation. The original
     * authoritative settlement record is preserved intact for reconciliation.
     */
    public function test_25_a_second_different_gateway_transaction_cannot_settle_an_already_settled_invoice(): void
    {
        $organization = $this->organization();
        $this->providerFor($organization);
        $plan = $this->plan();

        $result = $this->startCheckout($organization, $plan);
        $invoiceId = $result['invoice_id'];

        $this->providerMock->shouldReceive('verifyPayment')->andReturnUsing(function (string $ref) use ($result, $invoiceId) {
            $isFirst = ($ref === $result['reference']);

            return [
                'success'            => true,
                'status'             => FlutterwaveProvider::STATUS_SUCCEEDED,
                'reference'          => $ref,
                'provider_reference' => $isFirst ? 'FLW-CHG-0001' : 'chg_second0001',
                'amount'             => 50000.0,
                'currency'           => 'UGX',
                'payment_method'     => 'mobile_money',
                'environment'        => 'sandbox',
                'meta'               => ['invoice_id' => $invoiceId],
                'data'               => [],
            ];
        });

        $first = $this->service()->verifySubscriptionPayment($result['reference'], $organization->id);
        $this->assertSame('completed', $first['status']);

        // A DIFFERENT gateway transaction now claims the same (already settled) invoice.
        $meta = Invoice::findOrFail($invoiceId)->metadata;
        $meta['payment_reference'] = 'SUB-SECOND000001';
        $meta['provider_reference'] = 'chg_second0001';
        Invoice::findOrFail($invoiceId)->update(['metadata' => $meta]);

        try {
            $this->service()->verifySubscriptionPayment('chg_second0001', $organization->id);
            $this->fail('A second gateway transaction must not settle an already-settled invoice.');
        } catch (ConflictHttpException $e) {
            $this->assertStringContainsString('already been settled', $e->getMessage());
        }

        // No duplicate activation, no second settlement claim, no second payment row.
        $this->assertSame(Invoice::STATUS_PAID, Invoice::findOrFail($invoiceId)->status);
        $this->assertSame(1, Subscription::where('organization_id', $organization->id)
            ->where('status', 'active')->count());
        $this->assertSame(1, PlatformPaymentReference::where('invoice_id', $invoiceId)
            ->where('claim_state', PlatformPaymentReference::STATE_SETTLED)->count());
        $this->assertSame(1, InvoicePayment::where('invoice_id', $invoiceId)->count());

        // The original authoritative settlement record is preserved intact.
        $completed = InvoicePayment::where('invoice_id', $invoiceId)->where('status', 'completed')->sole();
        $this->assertSame('FLW-CHG-0001', $completed->transaction_id);
    }
}

/**
 * Normalise an ISO timestamp for comparison against another ISO timestamp.
 */
function CarbonIso(string $value): string
{
    return \Carbon\Carbon::parse($value)->toIso8601String();
}
