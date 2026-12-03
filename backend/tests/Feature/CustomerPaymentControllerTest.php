<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\PaymentMethod;
use App\Models\PaymentRequest;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\Service;
use App\Models\Transaction;
use App\Models\User;
use App\Services\OrganizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * CustomerPaymentControllerTest
 *
 * Focused verification of the public customer Flutterwave payment
 * initialization endpoint (POST /api/payments/customer/initialize).
 *
 * Covers:
 * - Successful Flutterwave payment initialization for a guest booking
 * - Rejection when the payment method is not Flutterwave
 * - Rejection when the payment method does not belong to the booking's provider
 * - Rejection when the payment method is inactive
 * - Payment status lookup (GET /api/payments/customer/status)
 */
class CustomerPaymentControllerTest extends TestCase
{
    use RefreshDatabase;

    protected OrganizationService $organizationService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organizationService = app(OrganizationService::class);

        // Flutterwave only accepts public HTTPS callback URLs. Pin a stable
        // test value so the suite never depends on the developer's .env or a
        // running tunnel.
        config([
            'services.flutterwave.redirect_url' => 'https://app.example.com',
        ]);

        ProviderType::firstOrCreate(
            ['key' => 'salon'],
            ['name' => 'Salon', 'is_active' => true, 'is_independent' => false, 'is_owner_managed' => false]
        );
    }

    protected function createOwnerAndProvider(string $orgName, string $providerName): array
    {
        $owner = User::factory()->create();
        $org = $this->organizationService->createForBusinessOwner($owner, ['name' => $orgName]);

        $provider = Provider::create([
            'organization_id'  => $org->id,
            'provider_type_id' => ProviderType::byKey('salon')->first()->id,
            'display_name'     => $providerName,
            'slug'             => Str::slug($providerName),
            'status'           => 'active',
            'active'           => true,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        $location = Location::create([
            'provider_id' => $provider->id,
            'name'        => $providerName . ' Location',
            'slug'        => Str::slug($providerName . '-location'),
            'address'     => '123 Test Street',
            'city'        => 'Kampala',
            'country'     => 'UG',
            'is_primary'  => true,
            'is_active'   => true,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        $customer = \App\Models\Customer::createGuest($provider->id, 'Test Customer');

        return ['owner' => $owner, 'org' => $org, 'provider' => $provider, 'location' => $location, 'customer' => $customer];
    }

    protected function createFlutterwavePaymentMethod(Provider $provider): PaymentMethod
    {
        return PaymentMethod::create([
            'provider_id'       => $provider->id,
            'provider'          => 'flutterwave',
            'type'              => 'gateway',
            'display_name'      => 'Flutterwave Checkout',
            'account_identifier' => 'FLWPUBK_TEST123',
            'metadata'          => ['secret' => 'FLWSECK_TEST123'],
            'currency'          => 'UGX',
            'is_primary'        => true,
            'is_active'         => true,
            'supports_online_payment' => true,
        ]);
    }

    protected function createBooking(Provider $provider, Location $location, Customer $customer): Booking
    {
        $service = Service::create([
            'provider_id'      => $provider->id,
            'location_id'      => $location->id,
            'name'             => 'Test Haircut',
            'price'            => 50000,
            'duration'         => 30,
            'active'           => true,
        ]);

        return Booking::create([
            'provider_id'       => $provider->id,
            'location_id'       => $location->id,
            'customer_id'       => $customer->id,
            'service_id'        => $service->id,
            'date'              => now()->addDay()->toDateString(),
            'time'              => '10:00',
            'status'            => 'pending_payment',
            'payment_status'    => 'pending',
            'total_price'       => 50000,
            'amount_due'        => 50000,
        ]);
    }

    #[Test]
    public function guest_can_initialize_flutterwave_payment_for_booking(): void
    {
        Http::fake([
            'https://idp.flutterwave.com/*' => Http::response([
                'access_token' => 'mock-token',
                'expires_in' => 3600,
            ], 200),
            '*/customers*' => Http::response([
                'data' => [
                    ['id' => 'flw_cust_123', 'email' => 'customer@example.com'],
                ],
            ], 200),
            '*/payment-methods' => Http::response([
                'data' => [
                    'id' => 'flw_pm_123',
                ],
            ], 200),
            '*/charges' => Http::response([
                'data' => [
                    'id' => 'flw_chg_123',
                    'next_action' => [
                        'redirect_url' => [
                            'url' => 'https://checkout.flutterwave.com/pay/mock123',
                        ],
                    ],
                ],
            ], 200),
        ]);

        $fixtures = $this->createOwnerAndProvider('Alpha Salon', 'Alpha Provider');
        $provider = $fixtures['provider'];
        $location = $fixtures['location'];
        $customer = $fixtures['customer'];

        $paymentMethod = $this->createFlutterwavePaymentMethod($provider);
        $booking = $this->createBooking($provider, $location, $customer);

        $response = $this->postJson('/api/payments/customer/initialize', [
            'booking_id'       => $booking->id,
            'payment_method_id' => $paymentMethod->id,
            'email'            => 'customer@example.com',
            'customer_name'    => 'Test Customer',
            'customer_phone'   => '+256700000000',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('payment_link', 'https://checkout.flutterwave.com/pay/mock123')
            ->assertJsonPath('provider_reference', 'flw_chg_123');
    }

    #[Test]
    public function configured_public_redirect_url_overrides_localhost_callback(): void
    {
        Http::fake([
            'https://idp.flutterwave.com/*' => Http::response([
                'access_token' => 'mock-token',
                'expires_in' => 3600,
            ], 200),
            '*/customers*' => Http::response([
                'data' => [
                    ['id' => 'flw_cust_123', 'email' => 'customer@example.com'],
                ],
            ], 200),
            '*/payment-methods' => Http::response([
                'data' => [
                    'id' => 'flw_pm_123',
                ],
            ], 200),
            '*/charges' => Http::response([
                'data' => [
                    'id' => 'flw_chg_123',
                    'next_action' => [
                        'redirect_url' => [
                            'url' => 'https://checkout.flutterwave.com/pay/mock123',
                        ],
                    ],
                ],
            ], 200),
        ]);

        $fixtures = $this->createOwnerAndProvider('Gamma Salon', 'Gamma Provider');
        $paymentMethod = $this->createFlutterwavePaymentMethod($fixtures['provider']);
        $booking = $this->createBooking($fixtures['provider'], $fixtures['location'], $fixtures['customer']);

        $response = $this->postJson('/api/payments/customer/initialize', [
            'booking_id'       => $booking->id,
            'payment_method_id' => $paymentMethod->id,
            'email'            => 'customer@example.com',
            'customer_name'    => 'Test Customer',
            'customer_phone'   => '+256700000000',
            'redirect_url'     => 'http://localhost:3000/payment/flutterwave/callback?booking_id=' . $booking->id,
        ]);

        $response->assertStatus(201);

        Http::assertSent(function ($request) use ($booking) {
            if (!str_ends_with($request->url(), '/charges')) {
                return false;
            }

            return $request['redirect_url'] ===
                'https://app.example.com/payment/flutterwave/callback?booking_id=' . $booking->id;
        });
    }

    #[Test]
    public function flutterwave_rejects_localhost_callback_when_no_public_url_is_configured(): void
    {
        config(['services.flutterwave.redirect_url' => null]);

        Http::fake([
            'https://idp.flutterwave.com/*' => Http::response([
                'access_token' => 'mock-token',
                'expires_in' => 3600,
            ], 200),
        ]);

        $fixtures = $this->createOwnerAndProvider('Delta Salon', 'Delta Provider');
        $paymentMethod = $this->createFlutterwavePaymentMethod($fixtures['provider']);
        $booking = $this->createBooking($fixtures['provider'], $fixtures['location'], $fixtures['customer']);

        $response = $this->postJson('/api/payments/customer/initialize', [
            'booking_id'       => $booking->id,
            'payment_method_id' => $paymentMethod->id,
            'email'            => 'customer@example.com',
            'customer_name'    => 'Test Customer',
            'customer_phone'   => '+256700000000',
            'redirect_url'     => 'http://localhost:3000/payment/flutterwave/callback?booking_id=' . $booking->id,
        ]);

        $response->assertStatus(500)
            ->assertJsonPath('success', false)
            ->assertJsonPath(
                'message',
                'Failed to initialize payment: Flutterwave requires a public HTTPS redirect URL. Set FLUTTERWAVE_REDIRECT_URL to your public app URL (use a tunnel for local development).'
            );
    }

    #[Test]
    public function non_flutterwave_payment_method_is_rejected(): void
    {
        $fixtures = $this->createOwnerAndProvider('Beta Salon', 'Beta Provider');
        $provider = $fixtures['provider'];
        $location = $fixtures['location'];
        $customer = $fixtures['customer'];

        $cashMethod = PaymentMethod::create([
            'provider_id'       => $provider->id,
            'provider'          => 'cash',
            'type'              => 'cash',
            'display_name'      => 'Cash',
            'currency'          => 'UGX',
            'is_primary'        => true,
            'is_active'         => true,
            'supports_online_payment' => false,
            'created_at'        => now(),
            'updated_at'        => now(),
        ]);

        $booking = $this->createBooking($provider, $location, $customer);

        $response = $this->postJson('/api/payments/customer/initialize', [
            'booking_id'       => $booking->id,
            'payment_method_id' => $cashMethod->id,
            'email'            => 'customer@example.com',
            'customer_name'    => 'Test Customer',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    #[Test]
    public function payment_method_from_different_provider_is_rejected(): void
    {
        $fixturesA = $this->createOwnerAndProvider('Salon A', 'Provider A');
        $fixturesB = $this->createOwnerAndProvider('Salon B', 'Provider B');

        $providerA = $fixturesA['provider'];
        $locationA = $fixturesA['location'];
        $customerA = $fixturesA['customer'];

        $providerB = $fixturesB['provider'];

        // Flutterwave method belonging to Provider B
        $paymentMethodB = $this->createFlutterwavePaymentMethod($providerB);

        // Booking belonging to Provider A
        $booking = $this->createBooking($providerA, $locationA, $customerA);

        $response = $this->postJson('/api/payments/customer/initialize', [
            'booking_id'       => $booking->id,
            'payment_method_id' => $paymentMethodB->id,
            'email'            => 'customer@example.com',
            'customer_name'    => 'Test Customer',
        ]);

        $response->assertStatus(404)
            ->assertJsonPath('success', false);
    }

    #[Test]
    public function inactive_payment_method_is_rejected(): void
    {
        $fixtures = $this->createOwnerAndProvider('Gamma Salon', 'Gamma Provider');
        $provider = $fixtures['provider'];
        $location = $fixtures['location'];
        $customer = $fixtures['customer'];

        $paymentMethod = $this->createFlutterwavePaymentMethod($provider);
        $paymentMethod->update(['is_active' => false]);

        $booking = $this->createBooking($provider, $location, $customer);

        $response = $this->postJson('/api/payments/customer/initialize', [
            'booking_id'       => $booking->id,
            'payment_method_id' => $paymentMethod->id,
            'email'            => 'customer@example.com',
            'customer_name'    => 'Test Customer',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    #[Test]
    public function customer_can_lookup_payment_status(): void
    {
        $fixtures = $this->createOwnerAndProvider('Delta Salon', 'Delta Provider');
        $provider = $fixtures['provider'];
        $location = $fixtures['location'];
        $customer = $fixtures['customer'];

        $paymentMethod = $this->createFlutterwavePaymentMethod($provider);
        $booking = $this->createBooking($provider, $location, $customer);

        $response = $this->getJson('/api/payments/customer/status?booking_id=' . $booking->id);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('booking_id', $booking->id)
            ->assertJsonPath('payment_status', 'pending');
    }

    #[Test]
    public function unknown_booking_returns_404(): void
    {
        $response = $this->getJson('/api/payments/customer/status?booking_id=' . Str::uuid());

        $response->assertStatus(404);
    }

    protected function createSentPaymentRequest(
        Provider $provider,
        Location $location,
        Customer $customer,
        Booking $booking,
        PaymentMethod $paymentMethod,
        string $reference = 'flw_chg_verify_1',
        array $overrides = []
    ): PaymentRequest {
        return PaymentRequest::create(array_merge([
            'provider_id'        => $provider->id,
            'location_id'        => $location->id,
            'booking_id'         => $booking->id,
            'customer_id'        => $customer->id,
            'payment_method_id'  => $paymentMethod->id,
            'amount'             => 50000,
            'status'             => 'sent',
            'provider_reference' => $reference,
            'requested_at'       => now(),
            'expires_at'         => now()->addMinutes(15),
        ], $overrides));
    }

    protected function fakeFlutterwaveVerify(array $chargeData, int $httpStatus = 200): void
    {
        Config::set('services.flutterwave.client_id', 'test_client_id');
        Config::set('services.flutterwave.client_secret', 'test_client_secret');
        Config::set('services.flutterwave.webhook_secret', 'test_webhook_secret');
        Config::set('services.flutterwave.base_url', 'https://developersandbox-api.flutterwave.com');

        Http::fake(function ($request) use ($chargeData, $httpStatus) {
            $url = $request->url();

            if (str_contains($url, 'idp.flutterwave.com')) {
                return Http::response([
                    'access_token' => 'mock-oauth-token',
                    'expires_in'   => 600,
                ], 200);
            }

            if (str_contains($url, '/charges/')) {
                return Http::response([
                    'status' => $httpStatus === 200 ? 'success' : 'error',
                    'data'   => $chargeData,
                    'error'  => $httpStatus === 200 ? null : ['message' => 'Provider error'],
                ], $httpStatus);
            }

            return Http::response(['status' => 'error', 'message' => 'Unexpected request'], 404);
        });
    }

    #[Test]
    public function status_endpoint_verifies_successful_payment_server_side_and_ignores_client_params(): void
    {
        $fixtures = $this->createOwnerAndProvider('Verify Success Salon', 'Verify Success Provider');
        $provider = $fixtures['provider'];
        $location = $fixtures['location'];
        $customer = $fixtures['customer'];

        $paymentMethod = $this->createFlutterwavePaymentMethod($provider);
        $booking = $this->createBooking($provider, $location, $customer);
        $paymentRequest = $this->createSentPaymentRequest(
            $provider,
            $location,
            $customer,
            $booking,
            $paymentMethod,
            'flw_chg_success_1'
        );

        $observedOrgId = null;

        Config::set('services.flutterwave.client_id', 'test_client_id');
        Config::set('services.flutterwave.client_secret', 'test_client_secret');
        Config::set('services.flutterwave.webhook_secret', 'test_webhook_secret');
        Config::set('services.flutterwave.base_url', 'https://developersandbox-api.flutterwave.com');

        Http::fake(function ($request) use ($booking, &$observedOrgId) {
            $url = $request->url();

            if (str_contains($url, 'idp.flutterwave.com')) {
                return Http::response([
                    'access_token' => 'mock-oauth-token',
                    'expires_in'   => 600,
                ], 200);
            }

            if (str_contains($url, '/charges/flw_chg_success_1')) {
                $observedOrgId = \Illuminate\Support\Facades\DB::selectOne(
                    "SELECT current_setting('app.current_organization_id', true) AS org_id"
                )->org_id ?? '';

                return Http::response([
                    'status' => 'success',
                    'data'   => [
                        'id'       => 'flw_chg_success_1',
                        'amount'   => 50000,
                        'currency' => 'UGX',
                        'status'   => 'successful',
                        'metadata' => ['booking_id' => $booking->id],
                    ],
                ], 200);
            }

            return Http::response(['status' => 'error', 'message' => 'Unexpected request'], 404);
        });

        // Even if client passes untrusted query params, server uses stored reference
        $response = $this->getJson(
            '/api/payments/customer/status?booking_id=' . $booking->id
            . '&status=failed&transaction_id=forged_ref&provider_reference=forged_ref'
        );

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('booking_id', $booking->id)
            ->assertJsonPath('payment_status', 'paid')
            ->assertJsonPath('verification_retryable', false)
            ->assertJsonPath('payment_request.status', 'paid');

        $this->assertSame((string) $fixtures['org']->id, (string) $observedOrgId);

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/charges/flw_chg_success_1'));

        $this->assertDatabaseHas('payment_requests', [
            'id'     => $paymentRequest->id,
            'status' => 'paid',
        ]);
        $this->assertDatabaseHas('bookings', [
            'id'             => $booking->id,
            'payment_status' => 'paid',
        ]);
        $this->assertSame(1, Transaction::where('booking_id', $booking->id)->count());
        $this->assertDatabaseHas('transactions', [
            'booking_id'         => $booking->id,
            'provider_reference' => 'flw_chg_success_1',
            'gross_amount'       => 50000,
            'currency'           => 'UGX',
            'status'             => 'completed',
        ]);
    }

    #[Test]
    public function status_endpoint_keeps_booking_pending_when_provider_reports_pending(): void
    {
        $fixtures = $this->createOwnerAndProvider('Pending Salon', 'Pending Provider');
        $provider = $fixtures['provider'];
        $location = $fixtures['location'];
        $customer = $fixtures['customer'];

        $paymentMethod = $this->createFlutterwavePaymentMethod($provider);
        $booking = $this->createBooking($provider, $location, $customer);
        $paymentRequest = $this->createSentPaymentRequest(
            $provider,
            $location,
            $customer,
            $booking,
            $paymentMethod,
            'flw_chg_pending_1'
        );

        $this->fakeFlutterwaveVerify([
            'id'       => 'flw_chg_pending_1',
            'amount'   => 50000,
            'currency' => 'UGX',
            'status'   => 'pending',
        ]);

        $response = $this->getJson('/api/payments/customer/status?booking_id=' . $booking->id);

        $response->assertStatus(200)
            ->assertJsonPath('payment_status', 'pending')
            ->assertJsonPath('payment_request.status', 'sent');

        $this->assertDatabaseHas('payment_requests', [
            'id'     => $paymentRequest->id,
            'status' => 'sent',
        ]);
        $this->assertDatabaseHas('bookings', [
            'id'             => $booking->id,
            'payment_status' => 'pending',
            'status'         => 'pending_payment',
        ]);
        $this->assertSame(0, Transaction::where('booking_id', $booking->id)->count());
    }

    #[Test]
    public function status_endpoint_marks_failed_provider_transaction_without_confirming_booking(): void
    {
        $fixtures = $this->createOwnerAndProvider('Failed Salon', 'Failed Provider');
        $provider = $fixtures['provider'];
        $location = $fixtures['location'];
        $customer = $fixtures['customer'];

        $paymentMethod = $this->createFlutterwavePaymentMethod($provider);
        $booking = $this->createBooking($provider, $location, $customer);
        $paymentRequest = $this->createSentPaymentRequest(
            $provider,
            $location,
            $customer,
            $booking,
            $paymentMethod,
            'flw_chg_failed_1'
        );

        $this->fakeFlutterwaveVerify([
            'id'       => 'flw_chg_failed_1',
            'amount'   => 50000,
            'currency' => 'UGX',
            'status'   => 'failed',
        ]);

        $response = $this->getJson('/api/payments/customer/status?booking_id=' . $booking->id);

        $response->assertStatus(200)
            ->assertJsonPath('payment_status', 'pending')
            ->assertJsonPath('payment_request.status', 'failed');

        $this->assertDatabaseHas('bookings', [
            'id'             => $booking->id,
            'payment_status' => 'pending',
            'status'         => 'pending_payment',
        ]);
        $this->assertSame(0, Transaction::where('booking_id', $booking->id)->count());
    }

    #[Test]
    public function status_endpoint_never_marks_expired_payment_as_paid(): void
    {
        $fixtures = $this->createOwnerAndProvider('Expired Salon', 'Expired Provider');
        $provider = $fixtures['provider'];
        $location = $fixtures['location'];
        $customer = $fixtures['customer'];

        $paymentMethod = $this->createFlutterwavePaymentMethod($provider);
        $booking = $this->createBooking($provider, $location, $customer);
        $paymentRequest = $this->createSentPaymentRequest(
            $provider,
            $location,
            $customer,
            $booking,
            $paymentMethod,
            'flw_chg_expired_1',
            ['expires_at' => now()->subMinutes(5)]
        );

        $this->fakeFlutterwaveVerify([
            'id'       => 'flw_chg_expired_1',
            'amount'   => 50000,
            'currency' => 'UGX',
            'status'   => 'successful',
        ]);

        $response = $this->getJson('/api/payments/customer/status?booking_id=' . $booking->id);

        $response->assertStatus(200)
            ->assertJsonPath('payment_status', 'pending')
            ->assertJsonPath('payment_request.status', 'expired');

        $this->assertDatabaseHas('bookings', [
            'id'             => $booking->id,
            'payment_status' => 'pending',
        ]);
        $this->assertSame(0, Transaction::where('booking_id', $booking->id)->count());
    }

    #[Test]
    public function status_endpoint_rejects_amount_mismatch_and_never_marks_paid(): void
    {
        $fixtures = $this->createOwnerAndProvider('Amount Mismatch Salon', 'Amount Mismatch Provider');
        $provider = $fixtures['provider'];
        $location = $fixtures['location'];
        $customer = $fixtures['customer'];

        $paymentMethod = $this->createFlutterwavePaymentMethod($provider);
        $booking = $this->createBooking($provider, $location, $customer);
        $paymentRequest = $this->createSentPaymentRequest(
            $provider,
            $location,
            $customer,
            $booking,
            $paymentMethod,
            'flw_chg_amount_mismatch'
        );

        $this->fakeFlutterwaveVerify([
            'id'       => 'flw_chg_amount_mismatch',
            'amount'   => 1000, // Underpaid vs 50000
            'currency' => 'UGX',
            'status'   => 'successful',
        ]);

        $response = $this->getJson('/api/payments/customer/status?booking_id=' . $booking->id);

        $response->assertStatus(200)
            ->assertJsonPath('payment_status', 'pending')
            ->assertJsonPath('payment_request.status', 'sent');

        $this->assertDatabaseHas('payment_requests', [
            'id'     => $paymentRequest->id,
            'status' => 'sent',
        ]);
        $this->assertDatabaseHas('bookings', [
            'id'             => $booking->id,
            'payment_status' => 'pending',
        ]);
        $this->assertSame(0, Transaction::where('booking_id', $booking->id)->count());
    }

    #[Test]
    public function status_endpoint_rejects_currency_mismatch_and_never_marks_paid(): void
    {
        $fixtures = $this->createOwnerAndProvider('Currency Mismatch Salon', 'Currency Mismatch Provider');
        $provider = $fixtures['provider'];
        $location = $fixtures['location'];
        $customer = $fixtures['customer'];

        $paymentMethod = $this->createFlutterwavePaymentMethod($provider);
        $booking = $this->createBooking($provider, $location, $customer);
        $paymentRequest = $this->createSentPaymentRequest(
            $provider,
            $location,
            $customer,
            $booking,
            $paymentMethod,
            'flw_chg_currency_mismatch'
        );

        $this->fakeFlutterwaveVerify([
            'id'       => 'flw_chg_currency_mismatch',
            'amount'   => 50000,
            'currency' => 'USD', // Expected UGX
            'status'   => 'successful',
        ]);

        $response = $this->getJson('/api/payments/customer/status?booking_id=' . $booking->id);

        $response->assertStatus(200)
            ->assertJsonPath('payment_status', 'pending')
            ->assertJsonPath('payment_request.status', 'sent');

        $this->assertDatabaseHas('payment_requests', [
            'id'     => $paymentRequest->id,
            'status' => 'sent',
        ]);
        $this->assertDatabaseHas('bookings', [
            'id'             => $booking->id,
            'payment_status' => 'pending',
        ]);
        $this->assertSame(0, Transaction::where('booking_id', $booking->id)->count());
    }

    #[Test]
    public function status_endpoint_rejects_reference_and_booking_association_mismatch(): void
    {
        $fixturesA = $this->createOwnerAndProvider('Assoc Salon A', 'Assoc Provider A');
        $fixturesB = $this->createOwnerAndProvider('Assoc Salon B', 'Assoc Provider B');

        $paymentMethodA = $this->createFlutterwavePaymentMethod($fixturesA['provider']);
        $bookingA = $this->createBooking($fixturesA['provider'], $fixturesA['location'], $fixturesA['customer']);
        $this->createSentPaymentRequest(
            $fixturesA['provider'],
            $fixturesA['location'],
            $fixturesA['customer'],
            $bookingA,
            $paymentMethodA,
            'flw_chg_assoc_a'
        );

        $bookingB = $this->createBooking($fixturesB['provider'], $fixturesB['location'], $fixturesB['customer']);

        // Flutterwave payload claims metadata belongs to bookingB or a different charge ID
        $this->fakeFlutterwaveVerify([
            'id'       => 'flw_chg_other_b',
            'amount'   => 50000,
            'currency' => 'UGX',
            'status'   => 'successful',
            'metadata' => ['booking_id' => $bookingB->id],
        ]);

        $response = $this->getJson('/api/payments/customer/status?booking_id=' . $bookingA->id);

        $response->assertStatus(200)
            ->assertJsonPath('payment_status', 'pending')
            ->assertJsonPath('payment_request.status', 'sent');

        $this->assertDatabaseHas('bookings', [
            'id'             => $bookingA->id,
            'payment_status' => 'pending',
        ]);
        $this->assertSame(0, Transaction::where('booking_id', $bookingA->id)->count());
    }

    #[Test]
    public function status_endpoint_does_not_disclose_pii_or_cross_booking_payments(): void
    {
        $fixturesA = $this->createOwnerAndProvider('Isolation Salon A', 'Isolation Provider A');
        $fixturesB = $this->createOwnerAndProvider('Isolation Salon B', 'Isolation Provider B');

        $pmA = $this->createFlutterwavePaymentMethod($fixturesA['provider']);
        $bookingA = $this->createBooking($fixturesA['provider'], $fixturesA['location'], $fixturesA['customer']);
        $this->createSentPaymentRequest(
            $fixturesA['provider'],
            $fixturesA['location'],
            $fixturesA['customer'],
            $bookingA,
            $pmA,
            'flw_chg_iso_a'
        );

        $pmB = $this->createFlutterwavePaymentMethod($fixturesB['provider']);
        $bookingB = $this->createBooking($fixturesB['provider'], $fixturesB['location'], $fixturesB['customer']);
        $this->createSentPaymentRequest(
            $fixturesB['provider'],
            $fixturesB['location'],
            $fixturesB['customer'],
            $bookingB,
            $pmB,
            'flw_chg_iso_b',
            ['status' => 'paid', 'completed_at' => now()]
        );

        $this->fakeFlutterwaveVerify([
            'id'       => 'flw_chg_iso_a',
            'amount'   => 50000,
            'currency' => 'UGX',
            'status'   => 'pending',
        ]);

        // Caller tries to verify Booking A using Booking B's paid reference in query params
        $response = $this->getJson(
            '/api/payments/customer/status?booking_id=' . $bookingA->id
            . '&provider_reference=flw_chg_iso_b&reference=flw_chg_iso_b'
        );

        $response->assertStatus(200)
            ->assertJsonPath('booking_id', $bookingA->id)
            ->assertJsonPath('payment_status', 'pending')
            ->assertJsonPath('payment_request.provider_reference', 'flw_chg_iso_a')
            ->assertJsonMissingPath('customer')
            ->assertJsonMissingPath('email')
            ->assertJsonMissingPath('phone');

        // Malformed booking_id is cleanly rejected with 422 instead of 500
        $this->getJson('/api/payments/customer/status?booking_id=not-a-uuid')
            ->assertStatus(422);
    }

    #[Test]
    public function repeated_polling_is_idempotent_and_creates_single_transaction(): void
    {
        $fixtures = $this->createOwnerAndProvider('Polling Salon', 'Polling Provider');
        $provider = $fixtures['provider'];
        $location = $fixtures['location'];
        $customer = $fixtures['customer'];

        $paymentMethod = $this->createFlutterwavePaymentMethod($provider);
        $booking = $this->createBooking($provider, $location, $customer);
        $this->createSentPaymentRequest(
            $provider,
            $location,
            $customer,
            $booking,
            $paymentMethod,
            'flw_chg_poll_1'
        );

        $this->fakeFlutterwaveVerify([
            'id'       => 'flw_chg_poll_1',
            'amount'   => 50000,
            'currency' => 'UGX',
            'status'   => 'successful',
        ]);

        $first = $this->getJson('/api/payments/customer/status?booking_id=' . $booking->id);
        $second = $this->getJson('/api/payments/customer/status?booking_id=' . $booking->id);
        $third = $this->getJson('/api/payments/customer/status?booking_id=' . $booking->id);

        $first->assertStatus(200)->assertJsonPath('payment_status', 'paid');
        $second->assertStatus(200)->assertJsonPath('payment_status', 'paid');
        $third->assertStatus(200)->assertJsonPath('payment_status', 'paid');

        $this->assertSame(1, Transaction::where('booking_id', $booking->id)->count());

        // Provider verify endpoint was called only once before status became paid
        $chargeCalls = collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), '/charges/flw_chg_poll_1'))
            ->count();
        $this->assertSame(1, $chargeCalls);
    }

    /**
     * Dispatch a Flutterwave v4 webhook with the raw JSON body and a Base64
     * HMAC-SHA256 `flutterwave-signature` header (computed from the raw body
     * unless an explicit signature is supplied).
     */
    private function postFlutterwaveWebhook(array $payload, string $secret = 'test_webhook_secret', ?string $signature = null)
    {
        $body = json_encode($payload);
        $signature ??= base64_encode(hash_hmac('sha256', $body, $secret, true));

        return $this->call(
            'POST',
            '/api/v1/webhooks/flutterwave',
            [],
            [],
            [],
            [
                'CONTENT_TYPE'               => 'application/json',
                'HTTP_ACCEPT'                => 'application/json',
                'HTTP_FLUTTERWAVE_SIGNATURE' => $signature,
            ],
            $body
        );
    }

    #[Test]
    public function webhook_and_status_endpoint_race_is_idempotent_in_both_orders(): void
    {
        // Case 1: Status endpoint verifies first, then webhook arrives
        $fixtures1 = $this->createOwnerAndProvider('Race Salon 1', 'Race Provider 1');
        $pm1 = $this->createFlutterwavePaymentMethod($fixtures1['provider']);
        $booking1 = $this->createBooking($fixtures1['provider'], $fixtures1['location'], $fixtures1['customer']);
        $this->createSentPaymentRequest(
            $fixtures1['provider'],
            $fixtures1['location'],
            $fixtures1['customer'],
            $booking1,
            $pm1,
            'flw_chg_race_1'
        );

        Config::set('services.flutterwave.client_id', 'test_client_id');
        Config::set('services.flutterwave.client_secret', 'test_client_secret');
        Config::set('services.flutterwave.webhook_secret', 'test_webhook_secret');
        Config::set('services.flutterwave.base_url', 'https://developersandbox-api.flutterwave.com');

        Http::fake(function ($request) {
            $url = $request->url();

            if (str_contains($url, 'idp.flutterwave.com')) {
                return Http::response([
                    'access_token' => 'mock-oauth-token',
                    'expires_in'   => 600,
                ], 200);
            }

            if (str_ends_with($url, '/charges/flw_chg_race_1')) {
                return Http::response([
                    'status' => 'success',
                    'data'   => [
                        'id'       => 'flw_chg_race_1',
                        'amount'   => 50000,
                        'currency' => 'UGX',
                        'status'   => 'successful',
                    ],
                ], 200);
            }

            if (str_ends_with($url, '/charges/flw_chg_race_2')) {
                return Http::response([
                    'status' => 'success',
                    'data'   => [
                        'id'       => 'flw_chg_race_2',
                        'amount'   => 50000,
                        'currency' => 'UGX',
                        'status'   => 'successful',
                    ],
                ], 200);
            }

            return Http::response(['status' => 'error', 'message' => 'Unexpected request'], 404);
        });

        $this->getJson('/api/payments/customer/status?booking_id=' . $booking1->id)
            ->assertStatus(200)
            ->assertJsonPath('payment_status', 'paid');

        $webhookPayload1 = [
            'event' => 'charge.completed',
            'data'  => [
                'id'       => 'flw_chg_race_1',
                'status'   => 'successful',
                'metadata' => ['type' => 'booking_payment'],
            ],
        ];
        $this->postFlutterwaveWebhook($webhookPayload1)
            ->assertStatus(200);

        $this->assertSame(1, Transaction::where('booking_id', $booking1->id)->count());

        // Case 2: Webhook arrives first, then status endpoint is called
        $fixtures2 = $this->createOwnerAndProvider('Race Salon 2', 'Race Provider 2');
        $pm2 = $this->createFlutterwavePaymentMethod($fixtures2['provider']);
        $booking2 = $this->createBooking($fixtures2['provider'], $fixtures2['location'], $fixtures2['customer']);
        $this->createSentPaymentRequest(
            $fixtures2['provider'],
            $fixtures2['location'],
            $fixtures2['customer'],
            $booking2,
            $pm2,
            'flw_chg_race_2'
        );

        $webhookPayload2 = [
            'event' => 'charge.completed',
            'data'  => [
                'id'       => 'flw_chg_race_2',
                'status'   => 'successful',
                'metadata' => ['type' => 'booking_payment'],
            ],
        ];
        $this->postFlutterwaveWebhook($webhookPayload2)
            ->assertStatus(200);

        // Duplicate webhook delivery
        $this->postFlutterwaveWebhook($webhookPayload2)
            ->assertStatus(200);

        // Followed by customer status poll
        $this->getJson('/api/payments/customer/status?booking_id=' . $booking2->id)
            ->assertStatus(200)
            ->assertJsonPath('payment_status', 'paid');

        $this->assertSame(1, Transaction::where('booking_id', $booking2->id)->count());

        // Missing signature is rejected with 401
        $this->call(
            'POST',
            '/api/v1/webhooks/flutterwave',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT'  => 'application/json',
            ],
            json_encode($webhookPayload2)
        )->assertStatus(401);

        // Forged signature is rejected with 401
        $this->postFlutterwaveWebhook($webhookPayload2, 'test_webhook_secret', 'forged-signature')
            ->assertStatus(401);

        // A valid signature over a different body is rejected with 401
        $this->postFlutterwaveWebhook(
            array_merge($webhookPayload2, ['data' => array_merge($webhookPayload2['data'], ['amount' => 999999])]),
            'test_webhook_secret',
            base64_encode(hash_hmac('sha256', json_encode($webhookPayload2), 'test_webhook_secret', true))
        )->assertStatus(401);
    }

    #[Test]
    public function status_endpoint_leaves_payment_pending_and_retryable_on_provider_api_failure(): void
    {
        $fixtures = $this->createOwnerAndProvider('Outage Salon', 'Outage Provider');
        $provider = $fixtures['provider'];
        $location = $fixtures['location'];
        $customer = $fixtures['customer'];

        $paymentMethod = $this->createFlutterwavePaymentMethod($provider);
        $booking = $this->createBooking($provider, $location, $customer);
        $paymentRequest = $this->createSentPaymentRequest(
            $provider,
            $location,
            $customer,
            $booking,
            $paymentMethod,
            'flw_chg_outage_1'
        );

        $this->fakeFlutterwaveVerify([], 503);

        $response = $this->getJson('/api/payments/customer/status?booking_id=' . $booking->id);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('payment_status', 'pending')
            ->assertJsonPath('verification_retryable', true)
            ->assertJsonPath('payment_request.status', 'sent');

        $this->assertDatabaseHas('payment_requests', [
            'id'     => $paymentRequest->id,
            'status' => 'sent',
        ]);
        $this->assertDatabaseHas('bookings', [
            'id'             => $booking->id,
            'payment_status' => 'pending',
        ]);
        $this->assertSame(0, Transaction::where('booking_id', $booking->id)->count());
    }
}
