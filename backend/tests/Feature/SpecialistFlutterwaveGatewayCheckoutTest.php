<?php

namespace Tests\Feature;

use App\Domain\Platform\PlatformRole;
use App\Http\Controllers\Api\V1\WebhookController;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\PlatformPaymentAuditLog;
use App\Models\PlatformPaymentMethod;
use App\Models\PlatformPaymentReference;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\Specialist;
use App\Models\SpecialistAccount;
use App\Models\SpecialistInvoice;
use App\Models\SpecialistInvoicePayment;
use App\Models\SpecialistSubscription;
use App\Models\User;
use App\Services\Payments\Contracts\PaymentProviderInterface;
use App\Services\Payments\FlutterwaveProvider;
use App\Services\Payments\PlatformPaymentService;
use App\Services\PlatformPaymentVerificationService;
use App\Services\SpecialistCapabilityResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use Mockery\MockInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

/**
 * FW-2 — Specialist Flutterwave v4 gateway checkout.
 *
 * §14 dedicated scenario suite (30 scenarios). The gateway is always mocked at
 * the PaymentProviderInterface boundary — no real Sandbox or live charges are
 * ever made. Every assertion runs against the real
 * SpecialistGatewayCheckoutService, SpecialistBillingService,
 * SpecialistSubscriptionService, ManualDepositReferenceService (shared
 * settlement registry), PlatformPaymentVerificationService, WebhookController
 * and the real PostgreSQL database.
 */
class SpecialistFlutterwaveGatewayCheckoutTest extends TestCase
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

        $this->createManualMethod();
    }

    // ── Fixtures & helpers ───────────────────────────────────────────────────

    private function createManualMethod(): PlatformPaymentMethod
    {
        return PlatformPaymentMethod::create([
            'name'              => 'MTN Mobile Money',
            'type'              => 'mtn_momo_' . Str::random(6),
            'method_category'   => PlatformPaymentMethod::CATEGORY_MTN_MOMO,
            'verification_mode' => 'manual',
            'currency'          => 'UGX',
            'recipient_name'    => 'TYBUEL LTD',
            'destination'       => 'DEST-' . strtoupper(Str::random(6)),
            'instructions'      => 'Transfer exact UGX amount and submit transaction ID.',
            'is_active'         => true,
            'sort_order'        => 1,
        ]);
    }

    /**
     * Bind a mock of the CONCRETE FlutterwaveProvider so `isConfigured()` and
     * `getSupportedChannels()` are discoverable — this is what the backend uses
     * to advertise gateway availability authoritatively.
     */
    private function useGatewayDiscoveryProvider(): void
    {
        $gateway = Mockery::mock(FlutterwaveProvider::class);
        $gateway->shouldReceive('getProviderName')->andReturn('flutterwave');
        $gateway->shouldReceive('isConfigured')->andReturn(true);
        $gateway->shouldReceive('getSupportedChannels')->andReturn([
            [
                'id'              => 'flutterwave_mtn_momo',
                'gateway'         => 'flutterwave',
                'channel'         => 'mtn_momo',
                'name'            => 'MTN Mobile Money (Flutterwave)',
                'method_category' => 'mtn_momo',
                'currency'        => 'UGX',
                'network'         => 'MTN',
                'requires_phone'  => true,
                'environment'     => 'sandbox',
            ],
            [
                'id'              => 'flutterwave_airtel_money',
                'gateway'         => 'flutterwave',
                'channel'         => 'airtel_money',
                'name'            => 'Airtel Money (Flutterwave)',
                'method_category' => 'airtel_money',
                'currency'        => 'UGX',
                'network'         => 'AIRTEL',
                'requires_phone'  => true,
                'environment'     => 'sandbox',
            ],
        ]);

        $this->app->instance(PaymentProviderInterface::class, $gateway);
        $this->providerMock = $gateway;
    }

    private function specialist(string $subStatus = 'none', string $planSlug = 'specialist-starter'): array
    {
        $email = 'spec-fw2-' . Str::random(6) . '@example.com';
        $specialist = Specialist::factory()->create([
            'email' => $email,
            'phone' => '0772000111',
        ]);

        $account = SpecialistAccount::create([
            'id'            => (string) Str::uuid(),
            'specialist_id' => $specialist->id,
            'email'         => $email,
            'password'      => Hash::make('Secret123!'),
            'is_active'     => true,
        ]);

        $subscription = null;
        if ($subStatus !== 'none') {
            $plan = Plan::where('slug', $planSlug)->firstOrFail();
            $subscription = SpecialistSubscription::factory()->create([
                'specialist_id' => $specialist->id,
                'plan_id'       => $plan->id,
                'status'        => $subStatus,
                'billing_cycle' => 'monthly',
                'starts_at'     => now()->subDays(15),
                'trial_ends_at' => $subStatus === 'trialing' ? now()->addDays(15) : null,
                'renews_at'     => $subStatus === 'active' ? now()->addDays(15) : null,
                'ends_at'       => $subStatus === 'active' ? now()->addDays(15) : ($subStatus === 'expired' ? now()->subDay() : null),
            ]);
        }

        return [$account, $specialist, $subscription];
    }

    private function checkout(SpecialistAccount $account, string $planSlug = 'specialist-starter', string $cycle = 'monthly'): array
    {
        $plan = Plan::where('slug', $planSlug)->firstOrFail();

        $response = $this->actingAs($account, 'specialist')->postJson('/api/v1/specialist-portal/checkout', [
            'plan_id'       => $plan->id,
            'billing_cycle' => $cycle,
        ]);

        $response->assertStatus(201);

        return $response->json('invoice');
    }

    private function initGateway(
        SpecialistAccount $account,
        string $invoiceId,
        string $channel = 'mtn_momo',
        ?string $phone = '0772000111'
    ): TestResponse {
        return $this->actingAs($account, 'specialist')->postJson(
            "/api/v1/specialist-portal/invoices/{$invoiceId}/gateway-checkout",
            [
                'gateway_channel' => $channel,
                'customer_phone'  => $phone,
            ]
        );
    }

    private function verifyGateway(SpecialistAccount $account, ?string $reference = null): TestResponse
    {
        return $this->actingAs($account, 'specialist')->postJson(
            '/api/v1/specialist-portal/checkout/verify',
            $reference === null ? [] : ['reference' => $reference]
        );
    }

    private function expectInitialize(?array &$captured = null, string $chargeId = 'FLW-CHG-0001'): void
    {
        $this->providerMock
            ->shouldReceive('initializePayment')
            ->andReturnUsing(function (array $data) use (&$captured, $chargeId) {
                $captured = $data;

                return [
                    'success'            => true,
                    'reference'          => $data['reference'],
                    'provider_reference' => $chargeId,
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

    /** Different authoritative gateway answers for successive verify calls. */
    private function expectVerifySequence(array $results): void
    {
        $index = 0;
        $this->providerMock
            ->shouldReceive('verifyPayment')
            ->andReturnUsing(function () use (&$index, $results) {
                $result = $results[min($index, count($results) - 1)];
                $index++;

                return $result;
            });
    }

    private function expectWebhook(array $result): void
    {
        $this->providerMock->shouldReceive('handleWebhook')->andReturn($result);
    }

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

    private function useSignedWebhooks(string $secret = 'fw-webhook-secret-test'): string
    {
        config(['services.flutterwave.webhook_secret' => $secret]);

        return $secret;
    }

    private function paymentFor(string $invoiceId): SpecialistInvoicePayment
    {
        return SpecialistInvoicePayment::where('specialist_invoice_id', $invoiceId)
            ->orderByDesc('created_at')
            ->firstOrFail();
    }

    private function auditExists(string $action, string $invoiceId): bool
    {
        return PlatformPaymentAuditLog::where('action', $action)
            ->where('invoice_id', $invoiceId)
            ->exists();
    }

    // ── 1–4. Backend-authoritative gateway discovery ─────────────────────────

    public function test_01_plans_endpoint_exposes_backend_authoritative_gateway_discovery(): void
    {
        $this->useGatewayDiscoveryProvider();
        [$account] = $this->specialist();

        $response = $this->actingAs($account, 'specialist')
            ->getJson('/api/v1/specialist-portal/plans')
            ->assertStatus(200);

        $this->assertTrue($response->json('gateway_available'));
        $channels = $response->json('gateway_channels');
        $this->assertCount(2, $channels);
        $this->assertSame('mtn_momo', $channels[0]['channel']);
        $this->assertSame('airtel_money', $channels[1]['channel']);
        $this->assertTrue($response->json('payment_available'));
    }

    public function test_02_plans_endpoint_never_advertises_a_gateway_the_backend_cannot_use(): void
    {
        // Default PaymentProviderInterface mock exposes no channel contract, so
        // the backend must advertise nothing rather than guessing.
        [$account] = $this->specialist();

        $response = $this->actingAs($account, 'specialist')
            ->getJson('/api/v1/specialist-portal/plans')
            ->assertStatus(200);

        $this->assertFalse($response->json('gateway_available'));
        $this->assertSame([], $response->json('gateway_channels'));
    }

    public function test_03_payment_methods_endpoint_surfaces_gateway_channels_alongside_manual_methods(): void
    {
        $this->useGatewayDiscoveryProvider();
        [$account] = $this->specialist();

        $response = $this->actingAs($account, 'specialist')
            ->getJson('/api/v1/specialist-portal/payment-methods')
            ->assertStatus(200);

        $this->assertTrue($response->json('payment_available'));
        $this->assertTrue($response->json('gateway_available'));
        $this->assertCount(2, $response->json('gateway_channels'));
        $this->assertCount(1, $response->json('payment_methods'));
        $this->assertArrayNotHasKey('credentials', $response->json('payment_methods.0'));
    }

    public function test_04_checkout_still_works_when_only_the_gateway_is_configured(): void
    {
        $this->useGatewayDiscoveryProvider();
        PlatformPaymentMethod::query()->delete();

        [$account] = $this->specialist();
        $plan = Plan::where('slug', 'specialist-starter')->firstOrFail();

        $response = $this->actingAs($account, 'specialist')->postJson('/api/v1/specialist-portal/checkout', [
            'plan_id'       => $plan->id,
            'billing_cycle' => 'monthly',
        ]);

        $response->assertStatus(201);
        $this->assertFalse($response->json('payment_available'));
        $this->assertTrue($response->json('gateway_available'));
        $this->assertCount(2, $response->json('gateway_channels'));
        $this->assertNotNull($response->json('invoice.id'));
    }

    // ── 5–12. Initialization (never activates, never duplicates) ─────────────

    public function test_05_initialization_persists_the_authoritative_attempt_without_activating(): void
    {
        [$account, $specialist] = $this->specialist();
        $invoice = $this->checkout($account);

        $this->expectInitialize();
        $response = $this->initGateway($account, $invoice['id']);

        $response->assertStatus(201);
        $reference = $response->json('reference');
        $this->assertMatchesRegularExpression('/^SUB-[A-Z0-9]{12}$/', $reference);
        $this->assertSame(15000.0, (float) $response->json('amount'));
        $this->assertSame('UGX', $response->json('currency'));
        $this->assertSame('https://pay.example.test/checkout', $response->json('payment_link'));

        $payment = $this->paymentFor($invoice['id']);
        $this->assertSame(SpecialistInvoicePayment::STATUS_AWAITING_PAYMENT, $payment->status);
        $this->assertSame('flutterwave', $payment->payment_gateway);
        $this->assertSame($reference, $payment->transaction_id);
        $this->assertSame('mtn_momo', $payment->payment_method);
        $this->assertNull($payment->platform_payment_method_id);
        $this->assertSame(15000.0, (float) $payment->expected_amount);
        $this->assertSame('UGX', $payment->currency);

        $freshInvoice = SpecialistInvoice::findOrFail($invoice['id']);
        $this->assertSame(SpecialistInvoice::STATUS_AWAITING_PAYMENT, $freshInvoice->status);
        $this->assertSame($reference, $freshInvoice->metadata['payment_reference']);
        $this->assertSame('flutterwave', $freshInvoice->metadata['payment_provider']);

        // Initialization must NEVER activate paid access.
        $this->assertSame(0, SpecialistSubscription::where('specialist_id', $specialist->id)->count());
        $this->assertSame(0, PlatformPaymentReference::count());

        $this->assertTrue($this->auditExists(PlatformPaymentAuditLog::ACTION_GATEWAY_INITIALIZED, $invoice['id']));
    }

    public function test_06_initialization_rejects_an_unsupported_gateway_channel(): void
    {
        [$account] = $this->specialist();
        $invoice = $this->checkout($account);

        $this->providerMock->shouldNotReceive('initializePayment');

        $this->actingAs($account, 'specialist')
            ->postJson("/api/v1/specialist-portal/invoices/{$invoice['id']}/gateway-checkout", [
                'gateway_channel' => 'card',
                'customer_phone'  => '0772000111',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('gateway_channel');

        $this->assertSame(0, SpecialistInvoicePayment::where('specialist_invoice_id', $invoice['id'])->count());
    }

    public function test_07_initialization_is_denied_for_another_specialists_invoice(): void
    {
        [$accountA] = $this->specialist();
        [$accountB] = $this->specialist();

        $invoiceA = $this->checkout($accountA);
        $this->providerMock->shouldNotReceive('initializePayment');

        $this->actingAs($accountB, 'specialist')
            ->postJson("/api/v1/specialist-portal/invoices/{$invoiceA['id']}/gateway-checkout", [
                'gateway_channel' => 'mtn_momo',
                'customer_phone'  => '0772000111',
            ])
            ->assertStatus(403);

        $this->assertSame(0, SpecialistInvoicePayment::where('specialist_invoice_id', $invoiceA['id'])->count());
        $this->assertSame(SpecialistInvoice::STATUS_AWAITING_PAYMENT, SpecialistInvoice::findOrFail($invoiceA['id'])->status);
    }

    public function test_08_initialization_refuses_an_already_paid_invoice(): void
    {
        [$account] = $this->specialist();
        $invoice = $this->checkout($account);
        SpecialistInvoice::where('id', $invoice['id'])->update(['status' => SpecialistInvoice::STATUS_PAID]);

        $this->providerMock->shouldNotReceive('initializePayment');

        $this->initGateway($account, $invoice['id'])->assertStatus(409);
        $this->assertSame(0, SpecialistInvoicePayment::where('specialist_invoice_id', $invoice['id'])->count());
    }

    public function test_09_initialization_refuses_cancelled_and_expired_invoices(): void
    {
        [$account] = $this->specialist();

        $cancelled = $this->checkout($account);
        SpecialistInvoice::where('id', $cancelled['id'])->update(['status' => SpecialistInvoice::STATUS_CANCELLED]);
        $this->initGateway($account, $cancelled['id'])->assertStatus(422);

        $expired = $this->checkout($account);
        SpecialistInvoice::where('id', $expired['id'])->update(['status' => SpecialistInvoice::STATUS_EXPIRED]);
        $this->initGateway($account, $expired['id'])->assertStatus(422);

        $this->providerMock->shouldNotReceive('initializePayment');
        $this->assertSame(0, SpecialistInvoicePayment::count());
    }

    public function test_10_initialization_refuses_an_invoice_with_a_pending_manual_deposit(): void
    {
        [$account, $specialist] = $this->specialist();
        $invoice = $this->checkout($account);

        SpecialistInvoicePayment::create([
            'specialist_invoice_id' => $invoice['id'],
            'specialist_id'         => $specialist->id,
            'status'                => SpecialistInvoicePayment::STATUS_PENDING_VERIFICATION,
            'expected_amount'       => 15000,
            'currency'              => 'UGX',
            'external_reference'    => 'MANUAL-REF-1',
            'submitted_at'          => now(),
        ]);

        $this->providerMock->shouldNotReceive('initializePayment');

        $this->initGateway($account, $invoice['id'])->assertStatus(409);
        $this->assertSame(1, SpecialistInvoicePayment::where('specialist_invoice_id', $invoice['id'])->count());
    }

    public function test_11_switching_channel_reuses_the_same_open_invoice(): void
    {
        [$account, $specialist] = $this->specialist();
        $invoice = $this->checkout($account);

        $this->expectInitialize();
        $first = $this->initGateway($account, $invoice['id'], 'mtn_momo');
        $second = $this->initGateway($account, $invoice['id'], 'airtel_money');

        $first->assertStatus(201);
        $second->assertStatus(201);
        $this->assertSame($invoice['id'], $second->json('invoice_id'));

        // Exactly one open invoice exists for this Specialist.
        $this->assertSame(1, SpecialistInvoice::where('specialist_id', $specialist->id)->count());
        $this->assertSame(
            1,
            SpecialistInvoice::whereIn('status', [
                SpecialistInvoice::STATUS_AWAITING_PAYMENT,
                SpecialistInvoice::STATUS_PENDING_VERIFICATION,
            ])->where('specialist_id', $specialist->id)->count()
        );

        $attempts = SpecialistInvoicePayment::where('specialist_invoice_id', $invoice['id'])->get();
        $this->assertSame(2, $attempts->count());
        // Both channel attempts are preserved as unresolved (never discarded).
        $this->assertSame(
            ['airtel_money', 'mtn_momo'],
            $attempts->pluck('payment_method')->sort()->values()->all()
        );
        $this->assertSame(
            2,
            $attempts->where('status', SpecialistInvoicePayment::STATUS_AWAITING_PAYMENT)->count()
        );
        $this->assertSame(SpecialistInvoice::STATUS_AWAITING_PAYMENT, SpecialistInvoice::findOrFail($invoice['id'])->status);
        $this->assertSame(0, SpecialistSubscription::where('specialist_id', $specialist->id)->count());
    }

    public function test_12_unresolved_gateway_attempts_are_never_discarded(): void
    {
        [$account] = $this->specialist();
        $invoice = $this->checkout($account);

        $this->expectInitialize();
        $first = $this->initGateway($account, $invoice['id'], 'mtn_momo');
        $firstReference = $first->json('reference');

        $this->initGateway($account, $invoice['id'], 'airtel_money');

        $payments = SpecialistInvoicePayment::where('specialist_invoice_id', $invoice['id'])->get();
        $this->assertCount(2, $payments);
        $this->assertTrue(
            $payments->contains(fn (SpecialistInvoicePayment $p) => $p->transaction_id === $firstReference)
        );
        $this->assertSame(
            2,
            $payments->whereIn('status', [SpecialistInvoicePayment::STATUS_AWAITING_PAYMENT])->count()
        );
        $this->assertSame(
            0,
            $payments->whereIn('status', [
                SpecialistInvoicePayment::STATUS_FAILED,
                SpecialistInvoicePayment::STATUS_CANCELLED,
                SpecialistInvoicePayment::STATUS_EXPIRED,
            ])->count()
        );
    }

    // ── 13–23. Authoritative verification ────────────────────────────────────

    public function test_13_pending_gateway_status_never_activates(): void
    {
        [$account, $specialist] = $this->specialist();
        $invoice = $this->checkout($account);

        $this->expectInitialize();
        $init = $this->initGateway($account, $invoice['id']);

        $this->expectVerify(15000.0, 'UGX', 'pending', false);
        $response = $this->verifyGateway($account, $init->json('reference'));

        $response->assertStatus(200)->assertJsonPath('status', 'pending');
        $this->assertSame(SpecialistInvoice::STATUS_AWAITING_PAYMENT, SpecialistInvoice::findOrFail($invoice['id'])->status);
        $this->assertSame(SpecialistInvoicePayment::STATUS_AWAITING_PAYMENT, $this->paymentFor($invoice['id'])->status);
        $this->assertSame(0, SpecialistSubscription::where('specialist_id', $specialist->id)->count());
        $this->assertSame(0, PlatformPaymentReference::count());
    }

    public function test_14_failed_gateway_status_never_activates(): void
    {
        [$account, $specialist] = $this->specialist();
        $invoice = $this->checkout($account);

        $this->expectInitialize();
        $init = $this->initGateway($account, $invoice['id']);

        $this->expectVerify(15000.0, 'UGX', 'failed', false);
        $response = $this->verifyGateway($account, $init->json('reference'));

        $response->assertStatus(200)->assertJsonPath('status', 'failed');
        $this->assertSame(SpecialistInvoicePayment::STATUS_FAILED, $this->paymentFor($invoice['id'])->status);
        $this->assertSame(SpecialistInvoice::STATUS_AWAITING_PAYMENT, SpecialistInvoice::findOrFail($invoice['id'])->status);
        $this->assertSame(0, SpecialistSubscription::where('specialist_id', $specialist->id)->count());
        $this->assertSame(0, PlatformPaymentReference::count());
        $this->assertTrue($this->auditExists(PlatformPaymentAuditLog::ACTION_GATEWAY_FAILED, $invoice['id']));
    }

    public function test_15_successful_verification_settles_and_activates_atomically(): void
    {
        [$account, $specialist] = $this->specialist();
        $invoice = $this->checkout($account);

        $this->expectInitialize();
        $init = $this->initGateway($account, $invoice['id']);

        $this->expectVerify(15000.0);
        $response = $this->verifyGateway($account, $init->json('reference'));

        $response->assertStatus(200);
        $this->assertSame('completed', $response->json('status'));
        $this->assertTrue($response->json('activated'));

        $this->assertSame(SpecialistInvoice::STATUS_PAID, SpecialistInvoice::findOrFail($invoice['id'])->status);

        $payment = $this->paymentFor($invoice['id']);
        $this->assertSame(SpecialistInvoicePayment::STATUS_VERIFIED, $payment->status);
        $this->assertSame(15000.0, (float) $payment->verified_amount);
        $this->assertSame('FLW-CHG-0001', $payment->transaction_id);
        $this->assertNotNull($payment->processed_at);

        $subscription = SpecialistSubscription::where('specialist_id', $specialist->id)->sole();
        $this->assertSame(SpecialistSubscription::STATUS_ACTIVE, $subscription->status);
        $this->assertSame(Plan::where('slug', 'specialist-starter')->sole()->id, $subscription->plan_id);
        $this->assertSame('monthly', $subscription->billing_cycle);
        $this->assertTrue($subscription->ends_at->isFuture());

        $reference = PlatformPaymentReference::where('invoice_id', $invoice['id'])->sole();
        $this->assertSame(PlatformPaymentReference::DOMAIN_SPECIALIST, $reference->billing_domain);
        $this->assertSame(PlatformPaymentReference::STATE_SETTLED, $reference->claim_state);
        $this->assertSame('FLUTTERWAVE:FLW-CHG-0001', $reference->normalized_reference);

        $this->assertTrue($this->auditExists(PlatformPaymentAuditLog::ACTION_GATEWAY_VERIFIED, $invoice['id']));
        $this->assertTrue($this->auditExists(PlatformPaymentAuditLog::ACTION_INVOICE_SETTLED, $invoice['id']));
        $this->assertTrue($this->auditExists(PlatformPaymentAuditLog::ACTION_SUBSCRIPTION_ACTIVATED, $invoice['id']));
    }

    public function test_16_amount_mismatch_blocks_settlement_and_activation(): void
    {
        [$account, $specialist] = $this->specialist();
        $invoice = $this->checkout($account);

        $this->expectInitialize();
        $init = $this->initGateway($account, $invoice['id']);

        $this->expectVerify(99999.0);
        $this->verifyGateway($account, $init->json('reference'))->assertStatus(500);

        $this->assertSame(SpecialistInvoice::STATUS_AWAITING_PAYMENT, SpecialistInvoice::findOrFail($invoice['id'])->status);
        $this->assertNotSame(SpecialistInvoicePayment::STATUS_VERIFIED, $this->paymentFor($invoice['id'])->status);
        $this->assertSame(0, SpecialistSubscription::where('specialist_id', $specialist->id)->count());
        $this->assertSame(0, PlatformPaymentReference::count());
    }

    public function test_17_currency_mismatch_blocks_settlement_and_activation(): void
    {
        [$account, $specialist] = $this->specialist();
        $invoice = $this->checkout($account);

        $this->expectInitialize();
        $init = $this->initGateway($account, $invoice['id']);

        $this->expectVerify(15000.0, 'USD');
        $this->verifyGateway($account, $init->json('reference'))->assertStatus(500);

        $this->assertSame(SpecialistInvoice::STATUS_AWAITING_PAYMENT, SpecialistInvoice::findOrFail($invoice['id'])->status);
        $this->assertSame(0, SpecialistSubscription::where('specialist_id', $specialist->id)->count());
        $this->assertSame(0, PlatformPaymentReference::count());
    }

    public function test_18_invoice_identity_mismatch_blocks_settlement(): void
    {
        [$account, $specialist] = $this->specialist();
        $invoice = $this->checkout($account);

        $this->expectInitialize();
        $init = $this->initGateway($account, $invoice['id']);

        $this->expectVerify(15000.0, 'UGX', 'successful', true, [
            'meta' => ['invoice_id' => (string) Str::uuid()],
        ]);
        $this->verifyGateway($account, $init->json('reference'))->assertStatus(500);

        $this->assertSame(SpecialistInvoice::STATUS_AWAITING_PAYMENT, SpecialistInvoice::findOrFail($invoice['id'])->status);
        $this->assertSame(0, SpecialistSubscription::where('specialist_id', $specialist->id)->count());
        $this->assertSame(0, PlatformPaymentReference::count());
    }

    public function test_19_one_specialist_cannot_verify_another_specialists_payment(): void
    {
        [$accountA] = $this->specialist();
        [$accountB] = $this->specialist();

        $invoiceA = $this->checkout($accountA);
        $this->expectInitialize();
        $initA = $this->initGateway($accountA, $invoiceA['id']);

        $this->providerMock->shouldNotReceive('verifyPayment');

        $this->verifyGateway($accountB, $initA->json('reference'))->assertStatus(403);
        $this->assertSame(SpecialistInvoice::STATUS_AWAITING_PAYMENT, SpecialistInvoice::findOrFail($invoiceA['id'])->status);
    }

    public function test_20_replaying_an_already_settled_transaction_is_idempotent(): void
    {
        [$account, $specialist] = $this->specialist();
        $invoice = $this->checkout($account);

        $this->expectInitialize();
        $init = $this->initGateway($account, $invoice['id']);
        $reference = $init->json('reference');

        $this->expectVerify(15000.0);
        $this->verifyGateway($account, $reference)->assertJsonPath('status', 'completed');

        $subscription = SpecialistSubscription::where('specialist_id', $specialist->id)->sole();
        $endsAt = $subscription->ends_at->toIso8601String();

        $replay = $this->verifyGateway($account, $reference);
        $replay->assertStatus(200)->assertJsonPath('status', 'already_paid');

        $this->assertSame(SpecialistInvoice::STATUS_PAID, SpecialistInvoice::findOrFail($invoice['id'])->status);
        $this->assertSame(1, SpecialistInvoicePayment::where('specialist_invoice_id', $invoice['id'])->count());
        $this->assertSame(SpecialistInvoicePayment::STATUS_VERIFIED, $this->paymentFor($invoice['id'])->status);
        $this->assertSame(1, PlatformPaymentReference::count());
        $this->assertSame(1, SpecialistSubscription::where('specialist_id', $specialist->id)->count());
        $this->assertSame($endsAt, $subscription->fresh()->ends_at->toIso8601String());
    }

    public function test_21_a_second_transaction_cannot_settle_an_invoice_already_settled(): void
    {
        [$account, $specialist] = $this->specialist();
        $invoice = $this->checkout($account);

        $this->expectInitialize();
        $init = $this->initGateway($account, $invoice['id']);
        $firstReference = $init->json('reference');

        $this->expectVerifySequence([
            [
                'success'            => true,
                'status'             => 'successful',
                'reference'          => $firstReference,
                'provider_reference' => 'FLW-CHG-A',
                'amount'             => 15000.0,
                'currency'           => 'UGX',
                'payment_method'     => 'mobile_money',
                'environment'        => 'sandbox',
                'data'               => [],
            ],
            [
                'success'            => true,
                'status'             => 'successful',
                'reference'          => 'SUB-SECOND000001',
                'provider_reference' => 'FLW-CHG-B',
                'amount'             => 15000.0,
                'currency'           => 'UGX',
                'payment_method'     => 'mobile_money',
                'environment'        => 'sandbox',
                'data'               => [],
            ],
        ]);

        $this->verifyGateway($account, $firstReference)->assertJsonPath('status', 'completed');

        // A different gateway transaction now claims the SAME invoice.
        $record = SpecialistInvoice::findOrFail($invoice['id']);
        $meta = $record->metadata;
        $meta['payment_reference'] = 'SUB-SECOND000001';
        $meta['provider_reference'] = 'FLW-CHG-B';
        $record->update(['metadata' => $meta]);

        $this->verifyGateway($account, 'SUB-SECOND000001')->assertStatus(409);

        $this->assertSame(1, SpecialistInvoicePayment::where('specialist_invoice_id', $invoice['id'])->count());
        $this->assertSame(SpecialistInvoicePayment::STATUS_VERIFIED, $this->paymentFor($invoice['id'])->status);
        $this->assertSame(1, PlatformPaymentReference::count());
        $this->assertSame(1, SpecialistSubscription::where('specialist_id', $specialist->id)->count());
        $this->assertSame(SpecialistInvoice::STATUS_PAID, SpecialistInvoice::findOrFail($invoice['id'])->status);
    }

    public function test_22_stale_renewal_purchase_goes_to_manual_resolution_without_activation(): void
    {
        [$account, $specialist, $subscription] = $this->specialist('active', 'specialist-starter');
        $invoice = $this->checkout($account, 'specialist-starter', 'monthly');
        $this->assertSame(SpecialistInvoice::PURPOSE_RENEWAL, $invoice['billing_purpose']);

        // The subscription lapses between initialization and verification.
        $subscription->update(['status' => SpecialistSubscription::STATUS_EXPIRED, 'ends_at' => now()->subDay()]);

        $this->expectInitialize();
        $init = $this->initGateway($account, $invoice['id']);

        $this->expectVerify(15000.0);
        $response = $this->verifyGateway($account, $init->json('reference'));

        $response->assertStatus(200);
        $this->assertSame('requires_manual_resolution', $response->json('status'));
        $this->assertTrue($response->json('requires_manual_resolution'));

        $payment = $this->paymentFor($invoice['id']);
        $this->assertSame(SpecialistInvoicePayment::STATUS_VERIFIED, $payment->status);
        $this->assertSame(PlatformPaymentVerificationService::RESOLUTION_REQUIRED, $payment->resolution_status);
        $this->assertSame(SpecialistInvoice::STATUS_PAID, SpecialistInvoice::findOrFail($invoice['id'])->status);

        // Funds are recorded in the shared registry (so the gateway transaction
        // can never settle a second invoice), but the subscription is NOT
        // activated or extended — entitlement goes to manual resolution.
        $this->assertSame(SpecialistSubscription::STATUS_EXPIRED, $subscription->fresh()->status);
        $this->assertNull($subscription->fresh()->metadata['scheduled_plan_id'] ?? null);
        $settled = PlatformPaymentReference::sole();
        $this->assertSame(PlatformPaymentReference::DOMAIN_SPECIALIST, $settled->billing_domain);
        $this->assertSame(PlatformPaymentReference::STATE_SETTLED, $settled->claim_state);
        $this->assertSame($invoice['id'], $settled->invoice_id);
        $this->assertTrue($this->auditExists(PlatformPaymentAuditLog::ACTION_PAYMENT_RESOLUTION_REQ, $invoice['id']));
    }

    public function test_23_trial_conversion_via_gateway_activates_the_paid_plan(): void
    {
        [$account, $specialist] = $this->specialist('trialing', 'specialist-starter');
        $invoice = $this->checkout($account, 'specialist-pro', 'monthly');
        $this->assertSame(SpecialistInvoice::PURPOSE_TRIAL_CONVERSION, $invoice['billing_purpose']);

        $this->expectInitialize();
        $init = $this->initGateway($account, $invoice['id']);

        $this->expectVerify(35000.0);
        $response = $this->verifyGateway($account, $init->json('reference'));

        $response->assertStatus(200)->assertJsonPath('status', 'completed');
        $this->assertSame(SpecialistInvoice::STATUS_PAID, SpecialistInvoice::findOrFail($invoice['id'])->status);

        $subscription = SpecialistSubscription::where('specialist_id', $specialist->id)->sole();
        $this->assertSame(SpecialistSubscription::STATUS_ACTIVE, $subscription->status);
        $this->assertSame(Plan::where('slug', 'specialist-pro')->sole()->id, $subscription->plan_id);
        $this->assertSame(35000.0, (float) $this->paymentFor($invoice['id'])->verified_amount);
        $this->assertSame(1, PlatformPaymentReference::where('billing_domain', PlatformPaymentReference::DOMAIN_SPECIALIST)->count());
    }

    // ── 24. Shared cross-domain settlement registry ──────────────────────────

    public function test_24_one_gateway_transaction_cannot_settle_both_domains(): void
    {
        // Same gateway transaction id is used by BOTH an Organization and a
        // Specialist checkout — the shared registry must allow only one.
        $this->providerMock
            ->shouldReceive('initializePayment')
            ->andReturnUsing(fn (array $data) => [
                'success'            => true,
                'reference'          => $data['reference'],
                'provider_reference' => 'FLW-CHG-SHARED',
                'payment_link'       => 'https://pay.example.test/checkout',
            ]);

        $organization = Organization::factory()->create();
        Provider::factory()->forOrganization($organization)->create();
        $orgPlan = Plan::create([
            'provider_type' => 'salon',
            'name'          => 'Org Gateway Plan',
            'slug'          => 'org-gw-' . Str::random(6),
            'monthly_price' => 15000,
            'yearly_price'  => 150000,
            'is_active'     => true,
        ]);

        $orgCheckout = app(PlatformPaymentService::class)->startSubscriptionCheckout(
            $organization,
            $orgPlan->id,
            'monthly',
            'owner@example.test'
        );

        [$account, $specialist] = $this->specialist();
        $specialistInvoice = $this->checkout($account, 'specialist-starter', 'monthly');
        $specialistInit = $this->initGateway($account, $specialistInvoice['id']);

        $this->expectVerify(15000.0, 'UGX', 'successful', true, [
            'provider_reference' => 'FLW-CHG-SHARED',
        ]);
        $this->verifyGateway($account, $specialistInit->json('reference'))
            ->assertJsonPath('status', 'completed');

        // Now the Organization tries to settle the very same gateway transaction.
        $threw = false;
        try {
            app(PlatformPaymentService::class)->verifySubscriptionPayment(
                $orgCheckout['reference'],
                $organization->id
            );
        } catch (ConflictHttpException $e) {
            $threw = true;
            $this->assertStringContainsString('already been used to settle another invoice', $e->getMessage());
        }

        $this->assertTrue($threw, 'Cross-domain reuse of one gateway transaction must be refused.');

        $shared = PlatformPaymentReference::where('normalized_reference', 'FLUTTERWAVE:FLW-CHG-SHARED')->get();
        $this->assertCount(1, $shared);
        $this->assertSame(PlatformPaymentReference::DOMAIN_SPECIALIST, $shared->first()->billing_domain);

        // The Specialist settlement survived; the Organization invoice did not.
        $this->assertSame(
            SpecialistInvoice::STATUS_PAID,
            SpecialistInvoice::findOrFail($specialistInvoice['id'])->status
        );
        $this->assertSame(
            1,
            SpecialistSubscription::where('specialist_id', $specialist->id)->count()
        );

        $orgInvoice = \App\Models\Invoice::where('metadata->organization_id', $organization->id)->latest('created_at')->firstOrFail();
        $this->assertNotSame(\App\Models\Invoice::STATUS_PAID, $orgInvoice->status);
    }

    // ── 25–29. Webhook routing & domain isolation ────────────────────────────

    public function test_25_valid_signed_webhook_routes_to_the_specialist_domain_and_settles(): void
    {
        $secret = $this->useSignedWebhooks();

        [$account, $specialist] = $this->specialist();
        $invoice = $this->checkout($account);

        $this->expectInitialize();
        $init = $this->initGateway($account, $invoice['id']);
        $reference = $init->json('reference');

        $this->expectWebhook([
            'event'     => 'charge.completed',
            'reference' => $reference,
            'status'    => 'successful',
            'data'      => [],
        ]);
        $this->expectVerify(15000.0);

        $request = $this->v4WebhookRequest('/api/v1/webhooks/flutterwave', [
            'event' => 'charge.completed',
            'data'  => ['id' => $reference, 'status' => 'successful'],
        ], $secret);

        $response = app(WebhookController::class)->handleFlutterwave($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(SpecialistInvoice::STATUS_PAID, SpecialistInvoice::findOrFail($invoice['id'])->status);
        $this->assertSame(SpecialistInvoicePayment::STATUS_VERIFIED, $this->paymentFor($invoice['id'])->status);
        $this->assertSame(
            SpecialistSubscription::STATUS_ACTIVE,
            SpecialistSubscription::where('specialist_id', $specialist->id)->sole()->status
        );
        $this->assertSame(1, PlatformPaymentReference::where('billing_domain', PlatformPaymentReference::DOMAIN_SPECIALIST)->count());
    }

    public function test_26_forged_webhook_signature_is_rejected_before_any_processing(): void
    {
        $secret = $this->useSignedWebhooks();

        [$account] = $this->specialist();
        $invoice = $this->checkout($account);
        $this->expectInitialize();
        $init = $this->initGateway($account, $invoice['id']);
        $reference = $init->json('reference');

        $this->providerMock->shouldNotReceive('handleWebhook');
        $this->providerMock->shouldNotReceive('verifyPayment');

        $request = $this->v4WebhookRequest('/api/v1/webhooks/flutterwave', [
            'event' => 'charge.completed',
            'data'  => ['id' => $reference, 'status' => 'successful'],
        ], $secret, 'forged-signature');

        $response = app(WebhookController::class)->handleFlutterwave($request);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame(SpecialistInvoice::STATUS_AWAITING_PAYMENT, SpecialistInvoice::findOrFail($invoice['id'])->status);
        $this->assertSame(0, PlatformPaymentReference::count());
    }

    public function test_27_duplicate_webhook_delivery_settles_only_once(): void
    {
        $secret = $this->useSignedWebhooks();

        [$account, $specialist] = $this->specialist();
        $invoice = $this->checkout($account);
        $this->expectInitialize();
        $init = $this->initGateway($account, $invoice['id']);
        $reference = $init->json('reference');

        $this->expectWebhook([
            'event'     => 'charge.completed',
            'reference' => $reference,
            'status'    => 'successful',
            'data'      => [],
        ]);
        $this->expectVerify(15000.0);

        $payload = [
            'event' => 'charge.completed',
            'data'  => ['id' => $reference, 'status' => 'successful'],
        ];

        $first = app(WebhookController::class)->handleFlutterwave(
            $this->v4WebhookRequest('/api/v1/webhooks/flutterwave', $payload, $secret)
        );
        $second = app(WebhookController::class)->handleFlutterwave(
            $this->v4WebhookRequest('/api/v1/webhooks/flutterwave', $payload, $secret)
        );

        $this->assertSame(200, $first->getStatusCode());
        $this->assertSame(200, $second->getStatusCode());

        $this->assertSame(1, SpecialistInvoicePayment::where('specialist_invoice_id', $invoice['id'])->count());
        $this->assertSame(SpecialistInvoicePayment::STATUS_VERIFIED, $this->paymentFor($invoice['id'])->status);
        $this->assertSame(1, PlatformPaymentReference::count());
        $this->assertSame(1, SpecialistSubscription::where('specialist_id', $specialist->id)->count());
        $this->assertSame(SpecialistInvoice::STATUS_PAID, SpecialistInvoice::findOrFail($invoice['id'])->status);
    }

    public function test_28_out_of_order_failed_webhook_never_undoes_a_settlement(): void
    {
        $secret = $this->useSignedWebhooks();

        [$account, $specialist] = $this->specialist();
        $invoice = $this->checkout($account);
        $this->expectInitialize();
        $init = $this->initGateway($account, $invoice['id']);
        $reference = $init->json('reference');

        $this->expectVerify(15000.0);
        $this->verifyGateway($account, $reference)->assertJsonPath('status', 'completed');

        $this->expectWebhook([
            'event'     => 'charge.failed',
            'reference' => $reference,
            'status'    => 'failed',
            'data'      => [],
        ]);

        $response = app(WebhookController::class)->handleFlutterwave(
            $this->v4WebhookRequest('/api/v1/webhooks/flutterwave', [
                'event' => 'charge.failed',
                'data'  => ['id' => $reference, 'status' => 'failed'],
            ], $secret)
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(SpecialistInvoicePayment::STATUS_VERIFIED, $this->paymentFor($invoice['id'])->status);
        $this->assertSame(SpecialistInvoice::STATUS_PAID, SpecialistInvoice::findOrFail($invoice['id'])->status);
        $this->assertSame(
            SpecialistSubscription::STATUS_ACTIVE,
            SpecialistSubscription::where('specialist_id', $specialist->id)->sole()->status
        );
        $this->assertSame(1, PlatformPaymentReference::count());
    }

    public function test_29_specialist_references_are_rejected_by_the_other_billing_domains_endpoints(): void
    {
        $secret = $this->useSignedWebhooks();

        [$account] = $this->specialist();
        $invoice = $this->checkout($account);
        $this->expectInitialize();
        $init = $this->initGateway($account, $invoice['id']);
        $reference = $init->json('reference');

        $this->providerMock->shouldNotReceive('handleWebhook');
        $this->providerMock->shouldNotReceive('verifyPayment');
        $this->providerMock->shouldNotReceive('handleSubscriptionWebhook');

        $payload = [
            'event' => 'charge.completed',
            'data'  => ['id' => $reference, 'status' => 'successful'],
        ];

        // Organization endpoint must ignore a specialist-owned reference.
        $platform = app(WebhookController::class)->handlePlatformWebhook(
            $this->v4WebhookRequest('/api/v1/webhooks/platform', $payload, $secret)
        );
        $this->assertSame(200, $platform->getStatusCode());
        $this->assertSame('Cross-domain reference ignored', $platform->getData(true)['message']);

        // Booking endpoint must ignore a specialist-owned reference.
        $booking = app(WebhookController::class)->handleBookingWebhook(
            $this->v4WebhookRequest('/api/v1/webhooks/salon', $payload, $secret)
        );
        $this->assertSame(200, $booking->getStatusCode());
        $this->assertSame('Cross-domain reference ignored', $booking->getData(true)['message']);

        // Specialist endpoint must ignore metadata claiming the organization domain.
        $mismatched = app(WebhookController::class)->handleFlutterwave(
            $this->v4WebhookRequest('/api/v1/webhooks/flutterwave', [
                'event' => 'charge.completed',
                'data'  => [
                    'id'       => $reference,
                    'status'   => 'successful',
                    'metadata' => ['type' => 'subscription_payment'],
                ],
            ], $secret)
        );
        $this->assertSame(200, $mismatched->getStatusCode());
        $this->assertSame('Domain mismatch ignored', $mismatched->getData(true)['message']);

        // Nothing settled anywhere.
        $this->assertSame(SpecialistInvoice::STATUS_AWAITING_PAYMENT, SpecialistInvoice::findOrFail($invoice['id'])->status);
        $this->assertSame(SpecialistInvoicePayment::STATUS_AWAITING_PAYMENT, $this->paymentFor($invoice['id'])->status);
        $this->assertSame(0, PlatformPaymentReference::count());
    }

    // ── 30. Admin visibility & manual-approval guard ─────────────────────────

    public function test_30_gateway_attempts_are_visible_to_admins_and_cannot_be_manually_approved(): void
    {
        [$account] = $this->specialist();
        $invoice = $this->checkout($account);
        $this->expectInitialize();
        $init = $this->initGateway($account, $invoice['id']);
        $paymentId = $init->json('payment_id');

        $queue = app(PlatformPaymentVerificationService::class)->getReviewQueue([
            'domain'   => PlatformPaymentVerificationService::DOMAIN_SPECIALIST,
            'status'   => 'pending_gateway',
            'per_page' => 50,
        ]);

        $row = collect($queue['data'] ?? $queue['items'] ?? $queue)
            ->firstWhere('id', $paymentId);

        $this->assertNotNull($row, 'Gateway attempt must appear in the specialist review queue.');
        $this->assertSame('specialist', $row['billing_domain']);
        $this->assertSame('flutterwave', $row['payment_gateway']);
        $this->assertSame('pending_gateway', $row['verification_status']);
        $this->assertSame('gateway', $row['payment_channel_kind'] ?? 'gateway');
        $this->assertSame(15000.0, (float) $row['expected_amount']);

        $admin = User::factory()->create(['status' => 'active']);
        $admin->platform_role = PlatformRole::PLATFORM_OWNER;

        $threw = false;
        try {
            app(PlatformPaymentVerificationService::class)->approvePayment(
                PlatformPaymentVerificationService::DOMAIN_SPECIALIST,
                $paymentId,
                $admin,
                [
                    'verified_amount'          => 15000,
                    'confirmed_funds_received' => true,
                ]
            );
        } catch (\Illuminate\Validation\ValidationException $e) {
            $threw = true;
            $this->assertArrayHasKey('payment', $e->errors());
        }

        $this->assertTrue($threw, 'A Flutterwave gateway transaction must never be manually approved.');

        $this->assertSame(SpecialistInvoicePayment::STATUS_AWAITING_PAYMENT, $this->paymentFor($invoice['id'])->status);
        $this->assertSame(SpecialistInvoice::STATUS_AWAITING_PAYMENT, SpecialistInvoice::findOrFail($invoice['id'])->status);
        $this->assertSame(0, PlatformPaymentReference::count());
        $this->assertSame(0, SpecialistSubscription::where('specialist_id', $account->specialist_id)->count());
    }

    // ── 31–33. Flutterwave v4 `succeeded` status regression ──────────────────

    /**
     * Regression: Flutterwave v4 reports terminal success as `succeeded`
     * (NOT `successful`). Before the fix the adapter only accepted
     * `successful`, so a genuinely settled v4 charge could never activate.
     * Proves the full authoritative settlement chain settles + activates and
     * grants Starter capabilities using the real v4 status.
     */
    public function test_31_v4_succeeded_status_settles_activates_and_grants_starter_capabilities(): void
    {
        [$account, $specialist] = $this->specialist();
        $invoice = $this->checkout($account);

        $this->expectInitialize();
        $init = $this->initGateway($account, $invoice['id']);

        $this->expectVerify(15000.0, 'UGX', FlutterwaveProvider::STATUS_SUCCEEDED);
        $response = $this->verifyGateway($account, $init->json('reference'));

        $response->assertStatus(200);
        $this->assertSame('completed', $response->json('status'));
        $this->assertTrue($response->json('activated'));

        // Payment status
        $payment = $this->paymentFor($invoice['id']);
        $this->assertSame(SpecialistInvoicePayment::STATUS_VERIFIED, $payment->status);
        $this->assertSame(15000.0, (float) $payment->verified_amount);

        // Invoice status
        $this->assertSame(SpecialistInvoice::STATUS_PAID, SpecialistInvoice::findOrFail($invoice['id'])->status);

        // Subscription status
        $subscription = SpecialistSubscription::where('specialist_id', $specialist->id)->sole();
        $this->assertSame(SpecialistSubscription::STATUS_ACTIVE, $subscription->status);
        $this->assertSame(Plan::where('slug', 'specialist-starter')->sole()->id, $subscription->plan_id);

        // Specialist Starter capabilities
        $this->assertTrue(
            app(SpecialistCapabilityResolver::class)->allows($specialist->id, 'SPECIALIST_WORKSPACE'),
            'Starter capabilities must be live after a v4 `succeeded` settlement.'
        );

        // Payment history / shared settlement registry
        $reference = PlatformPaymentReference::where('invoice_id', $invoice['id'])->sole();
        $this->assertSame(PlatformPaymentReference::DOMAIN_SPECIALIST, $reference->billing_domain);
        $this->assertSame(PlatformPaymentReference::STATE_SETTLED, $reference->claim_state);
    }

    /**
     * A bare `succeeded` status must NEVER authorise activation on its own: the
     * exact amount, currency, identity and ownership assertions still decide.
     * Here the gateway reports `succeeded` for the WRONG amount.
     */
    public function test_32_v4_succeeded_status_alone_cannot_bypass_amount_verification(): void
    {
        [$account, $specialist] = $this->specialist();
        $invoice = $this->checkout($account);

        $this->expectInitialize();
        $init = $this->initGateway($account, $invoice['id']);

        $this->expectVerify(99999.0, 'UGX', FlutterwaveProvider::STATUS_SUCCEEDED);
        $this->verifyGateway($account, $init->json('reference'))->assertStatus(500);

        $this->assertSame(SpecialistInvoice::STATUS_AWAITING_PAYMENT, SpecialistInvoice::findOrFail($invoice['id'])->status);
        $this->assertNotSame(SpecialistInvoicePayment::STATUS_VERIFIED, $this->paymentFor($invoice['id'])->status);
        $this->assertSame(0, SpecialistSubscription::where('specialist_id', $specialist->id)->count());
        $this->assertSame(0, PlatformPaymentReference::count());
    }

    /**
     * The v4 webhook event `charge.succeeded` carrying `status: succeeded` must
     * route to the Specialist domain and settle exactly like the interactive
     * verification path.
     */
    public function test_33_v4_charge_succeeded_webhook_settles_the_specialist_domain(): void
    {
        $secret = $this->useSignedWebhooks();

        [$account, $specialist] = $this->specialist();
        $invoice = $this->checkout($account);

        $this->expectInitialize();
        $init = $this->initGateway($account, $invoice['id']);
        $reference = $init->json('reference');

        $this->expectWebhook([
            'event'      => 'charge.succeeded',
            'reference'  => $reference,
            'status'     => FlutterwaveProvider::STATUS_SUCCEEDED,
            'successful' => true,
            'data'       => [],
        ]);
        $this->expectVerify(15000.0, 'UGX', FlutterwaveProvider::STATUS_SUCCEEDED);

        $request = $this->v4WebhookRequest('/api/v1/webhooks/flutterwave', [
            'event' => 'charge.succeeded',
            'data'  => ['id' => $reference, 'status' => FlutterwaveProvider::STATUS_SUCCEEDED],
        ], $secret);

        $response = app(WebhookController::class)->handleFlutterwave($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(SpecialistInvoice::STATUS_PAID, SpecialistInvoice::findOrFail($invoice['id'])->status);
        $this->assertSame(SpecialistInvoicePayment::STATUS_VERIFIED, $this->paymentFor($invoice['id'])->status);
        $this->assertSame(
            SpecialistSubscription::STATUS_ACTIVE,
            SpecialistSubscription::where('specialist_id', $specialist->id)->sole()->status
        );
    }

    /**
     * A resumed checkout can leave the invoice-level metadata pointing at a
     * LATER attempt while an EARLIER attempt is the one the gateway actually
     * settled. Transaction identity must therefore be resolved against the
     * stored per-attempt associations — never the most-recent-attempt pointer
     * alone — so the genuine successful v4 charge still settles against its
     * original invoice instead of being rejected as a reference mismatch.
     */
    public function test_34_an_earlier_successful_attempt_still_settles_against_its_original_invoice(): void
    {
        [$account, $specialist] = $this->specialist();
        $invoice = $this->checkout($account);

        // Two attempts on the SAME invoice; the second supersedes the first in
        // the invoice-level metadata pointer (real v4 `chg_...` charge ids).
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

        $firstReference = $this->initGateway($account, $invoice['id'])->json('reference');
        $secondReference = $this->initGateway($account, $invoice['id'])->json('reference');

        // Invoice metadata now records the LATER attempt…
        $meta = SpecialistInvoice::findOrFail($invoice['id'])->metadata;
        $this->assertSame($secondReference, $meta['payment_reference']);
        $this->assertSame('chg_resumeB', $meta['provider_reference']);

        // …but the gateway settled the EARLIER one. Drive the authoritative
        // service exactly as the portal controller does.
        $this->providerMock->shouldReceive('verifyPayment')->andReturn([
            'success'            => true,
            'status'             => FlutterwaveProvider::STATUS_SUCCEEDED,
            'reference'          => $firstReference,
            'provider_reference' => 'chg_resumeA',
            'amount'             => 15000.0,
            'currency'           => 'UGX',
            'payment_method'     => 'mobile_money',
            'environment'        => 'sandbox',
            'meta'               => ['invoice_id' => $invoice['id']],
            'data'               => [],
        ]);

        $result = app(\App\Services\Payments\SpecialistGatewayCheckoutService::class)
            ->verifyPayment('chg_resumeA', $specialist->id);

        // Payment status
        $this->assertSame('completed', $result['status']);

        // Invoice status
        $this->assertSame(SpecialistInvoice::STATUS_PAID, SpecialistInvoice::findOrFail($invoice['id'])->status);

        // Subscription status
        $subscription = SpecialistSubscription::where('specialist_id', $specialist->id)->sole();
        $this->assertSame(SpecialistSubscription::STATUS_ACTIVE, $subscription->status);
        $this->assertSame(Plan::where('slug', 'specialist-starter')->sole()->id, $subscription->plan_id);

        // Specialist Starter capabilities
        $this->assertTrue(
            app(SpecialistCapabilityResolver::class)->allows($specialist->id, 'SPECIALIST_WORKSPACE'),
            'Starter capabilities must be live after settling the earlier successful attempt.'
        );

        // Payment history / shared settlement registry
        $settled = PlatformPaymentReference::where('invoice_id', $invoice['id'])->sole();
        $this->assertSame(PlatformPaymentReference::DOMAIN_SPECIALIST, $settled->billing_domain);
        $this->assertSame(PlatformPaymentReference::STATE_SETTLED, $settled->claim_state);
    }
}
