<?php

namespace App\Services\Payments;

use App\Events\PaymentConfirmed;
use App\Models\Booking;
use App\Models\PaymentMethod;
use App\Models\PaymentRequest;
use App\Models\Transaction;
use App\Services\FeeEngine;
use App\Services\BookingConfigurationService;
use App\Support\TenantBootstrap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

class BookingPaymentService
{
    private PaymentManager $paymentManager;
    private FeeEngine $feeEngine;
    private PaymentRoutingService $paymentRoutingService;
    private BookingConfigurationService $configService;

    public function __construct(
        PaymentManager $paymentManager,
        FeeEngine $feeEngine,
        PaymentRoutingService $paymentRoutingService,
        BookingConfigurationService $configService
    ) {
        $this->paymentManager = $paymentManager;
        $this->feeEngine = $feeEngine;
        $this->paymentRoutingService = $paymentRoutingService;
        $this->configService = $configService;
    }

    /**
     * Resolve the correct payment provider for a given payment method.
     *
     * @param PaymentMethod $paymentMethod
     * @return \App\Services\Payments\Contracts\PaymentProviderInterface
     * @throws \Exception if the provider is not registered
     */
    private function getProvider(PaymentMethod $paymentMethod): \App\Services\Payments\Contracts\PaymentProviderInterface
    {
        $provider = $this->paymentManager->getProvider($paymentMethod->provider);

        if (!$provider) {
            throw new \Exception("Payment provider not registered: {$paymentMethod->provider}");
        }

        // Configure per-salon credentials if available on the payment method
        $credentials = null;
        if ($paymentMethod->provider === 'mtn_momo') {
            $credentials = [
                'api_subscription_key' => $paymentMethod->api_subscription_key,
                'api_key' => $paymentMethod->api_key,
                'merchant_id' => $paymentMethod->merchant_id,
                'environment' => $paymentMethod->environment ?? 'sandbox',
            ];
        } elseif ($paymentMethod->provider === 'airtel') {
            $credentials = [
                'api_key' => $paymentMethod->api_key,
                'api_secret' => $paymentMethod->api_secret,
                'country' => $paymentMethod->country ?? 'UG',
                'currency' => $paymentMethod->currency ?? 'UGX',
                'environment' => $paymentMethod->environment ?? 'sandbox',
            ];
        }

        if ($credentials && method_exists($provider, 'setCredentials')) {
            $provider->setCredentials($credentials);
        }

        return $provider;
    }

    /**
     * Initialize payment for a booking.
     *
     * @param string $bookingId
     * @param string $paymentMethodId
     * @param string $customerEmail
     * @param string $customerName
     * @param string|null $customerPhone
     * @return array
     */
    public function initializeBookingPayment(
        string $bookingId,
        string $paymentMethodId,
        string $customerEmail,
        string $customerName,
        ?string $customerPhone = null,
        ?string $redirectUrl = null
    ): array {
        $booking = Booking::with(['location', 'customer'])->find($bookingId);

        if (!$booking) {
            throw new \Exception('Booking not found');
        }

        $paymentMethod = PaymentMethod::find($paymentMethodId);

        if (!$paymentMethod) {
            throw new \Exception('Payment method not found');
        }

        // Derive location from payment method's provider for comparison
        $provider = \App\Models\Provider::find($paymentMethod->provider_id);
        if ($provider && $booking->location_id) {
            $location = \App\Models\Location::find($booking->location_id);
            if ($location && $location->provider_id !== $provider->id) {
                throw new \Exception('Payment method does not belong to this location');
            }
        }

        if ($booking->bookingServices()->count() > 1) {
            // Never reprice a sequence or collect the full bill in place of its advance.
            $balance = app(\App\Services\Finance\BookingObligations::class)->classify($booking);
            $lines = $booking->payment_snapshot['service_lines'] ?? [];
            if (!$paymentMethod->is_active || $paymentMethod->provider_id !== $booking->provider_id
                || $paymentMethod->currency !== $balance['currency'] || !($balance['due'] > 0)
                || count($lines) !== $booking->bookingServices()->count()
                || array_sum(array_column($lines,'amount')) !== \App\Services\Finance\FinanceAnalyticsService::cents($balance['total'])) {
                throw new \Exception('No verified multi-service amount is due for this payment method.');
            }
            $totalPrice = $balance['due'];
        } else {
            $totalPrice = (float) $booking->services()->sum('price');
            if ($totalPrice <= 0 && $booking->service_id) {
                $totalPrice = (float) (\App\Models\Service::find($booking->service_id)?->price ?? 0);
            }
            if ($totalPrice <= 0) {
                $totalPrice = (float) ($booking->amount_due ?? 0);
            }
        }

        // Calculate fees
        $fees = $this->feeEngine->calculateFees($totalPrice, $paymentMethod);

        $reference = 'BOOKING-' . strtoupper(Str::random(12));

        $redirectUrl = $this->resolvePaymentRedirectUrl($redirectUrl, $booking, $paymentMethod->provider);

        if ($paymentMethod->provider === 'flutterwave' && !$this->isPublicHttpsUrl($redirectUrl)) {
            throw new \Exception(
                'Flutterwave requires a public HTTPS redirect URL. Set FLUTTERWAVE_REDIRECT_URL to your public app URL (use a tunnel for local development).'
            );
        }

        $paymentData = [
            'reference' => $reference,
            'amount' => $fees['gross_amount'],
            'currency' => $paymentMethod->currency ?: 'UGX',
            'email' => $customerEmail,
            'customer_name' => $customerName,
            'phone' => $customerPhone,
            'title' => $booking->location->name,
            'description' => "Payment for booking #{$booking->id}",
            'metadata' => [
                'booking_id' => $booking->id,
                'location_id' => $booking->location_id,
                'customer_id' => $booking->customer_id,
                'payment_method_id' => $paymentMethodId,
                'type' => 'booking_payment',
                'gross_amount' => $fees['gross_amount'],
                'gateway_fee' => $fees['gateway_fee'],
                'platform_fee' => $fees['platform_fee'],
                'tax_amount' => $fees['tax_amount'],
                'net_amount' => $fees['net_amount'],
            ],
            'redirect_url' => $redirectUrl,
        ];

        // Customize payment options based on payment method type
        if ($paymentMethod->type === 'manual') {
            // For manual payment, return instructions instead of calling provider
            $paymentRequest = PaymentRequest::create([
                'provider_id' => $paymentMethod->provider_id,
                'location_id' => $booking->location_id,
                'booking_id' => $booking->id,
                'customer_id' => $booking->customer_id,
                'payment_method_id' => $paymentMethodId,
                'amount' => $fees['gross_amount'],
                'status' => 'pending',
                'provider_reference' => $reference,
                'requested_at' => now(),
                'expires_at' => now()->addMinutes(60), // Manual payments have longer expiry
            ]);

            return [
                'success' => true,
                'type' => 'manual',
                'payment_request_id' => $paymentRequest->id,
                'reference' => $reference,
                'instructions' => [
                    'method' => $paymentMethod->display_name,
                    'phone' => $paymentMethod->account_identifier,
                    'amount' => $fees['gross_amount'],
                    'message' => "Please send {$fees['gross_amount']} UGX to {$paymentMethod->account_identifier} and upload your payment proof.",
                ],
            ];
        }

        if ($paymentMethod->type === 'offline') {
            // For offline payment (pay at location), no payment initialization needed
            return [
                'success' => true,
                'type' => 'offline',
                'message' => 'Payment will be collected at the location.',
            ];
        }

        // Only call provider for 'api', 'gateway', or 'mobile_money' type payment methods
        if ($paymentMethod->provider === 'flutterwave') {
            $paymentData['payment_options'] = 'card, mobilemoneyuganda, ussd, account';
        } elseif ($paymentMethod->provider === 'mtn') {
            $paymentData['payment_options'] = 'mobilemoneyuganda';
        } elseif ($paymentMethod->provider === 'airtel') {
            $paymentData['payment_options'] = 'mobilemoneyuganda';
        }

        $result = $this->getProvider($paymentMethod)->initializePayment($paymentData);

        // Create payment request
        $paymentRequest = PaymentRequest::create([
            'provider_id' => $paymentMethod->provider_id,
            'location_id' => $booking->location_id,
            'booking_id' => $booking->id,
            'customer_id' => $booking->customer_id,
            'payment_method_id' => $paymentMethodId,
            'amount' => $fees['gross_amount'],
            'status' => 'sent',
            'provider_reference' => $result['provider_reference'],
            'requested_at' => now(),
            'expires_at' => now()->addMinutes(15),
        ]);

        // Update booking payment status
        $booking->update(['payment_status' => 'pending']);

        return array_merge($result, [
            'payment_request_id' => $paymentRequest->id,
        ]);
    }

    /**
     * Verify a booking payment and create transaction.
     *
     * The verification runs under the RLS context of the organization that owns
     * the payment. Authenticated callers already execute inside an
     * organization-contextualized transaction (SetOrganizationDatabaseContext),
     * so their context is reused untouched. Public callers — the Flutterwave and
     * MTN webhooks — arrive with no organization context, where bookings are
     * deliberately invisible under RLS; for those the owning organization is
     * resolved on the privileged bootstrap connection and the verification is
     * scoped to it, mirroring the public checkout path. RLS policies are never
     * weakened.
     *
     * @param string $reference The provider's transaction reference
     * @param array|null $verificationResult Optional pre-verified result (for webhook-initiated verification)
     * @return array
     */
    public function verifyBookingPayment(string $reference, ?array $verificationResult = null): array
    {
        // An authenticated caller is already inside a tenant-scoped transaction;
        // re-scoping would be redundant and could override its context.
        if ($this->currentOrganizationContext() !== '') {
            return $this->performBookingPaymentVerification($reference, $verificationResult);
        }

        $organizationId = $this->resolveOrganizationForPaymentReference($reference);

        if ($organizationId === null) {
            // Unknown reference: fall through so the verification returns its
            // canonical "payment request not found" result.
            return $this->performBookingPaymentVerification($reference, $verificationResult);
        }

        // SET LOCAL (set_config is_local = true) only applies inside a
        // transaction block, so scope the organization context to every query
        // performed by the verification. The context resets when the
        // transaction completes.
        return DB::transaction(function () use ($organizationId, $reference, $verificationResult) {
            DB::statement(
                "SELECT set_config('app.current_organization_id', ?, true)",
                [(string) $organizationId]
            );

            return $this->performBookingPaymentVerification($reference, $verificationResult);
        });
    }

    /**
     * Perform the booking payment verification under the caller's RLS context.
     *
     * @param string $reference
     * @param array|null $verificationResult
     * @return array
     */
    private function performBookingPaymentVerification(string $reference, ?array $verificationResult = null): array
    {
        // Find payment request first to determine the correct payment provider
        $paymentRequest = PaymentRequest::where('provider_reference', $reference)->first();

        if (!$paymentRequest) {
            return [
                'success' => false,
                'status' => 'not_found',
                'message' => 'Payment request not found for this reference',
            ];
        }

        $paymentMethod = PaymentMethod::find($paymentRequest->payment_method_id);

        if (!$paymentMethod) {
            return [
                'success' => false,
                'status' => 'payment_method_not_found',
                'message' => 'Payment method not found',
            ];
        }

        // If no pre-verified result (e.g., client-initiated verification), call the provider
        if ($verificationResult === null) {
            $provider = $this->getProvider($paymentMethod);
            $verificationResult = $provider->verifyPayment($reference);

            $verifiedStatus = strtolower((string) ($verificationResult['status'] ?? ''));

            // `paid` is a booking-domain status; all gateway success statuses
            // are normalised centrally by the Flutterwave adapter.
            $statusIsSuccessful = $verifiedStatus === 'paid'
                || FlutterwaveProvider::isSuccessfulStatus($verifiedStatus);

            if (!($verificationResult['success'] ?? false) || !$statusIsSuccessful) {
                if (in_array($verifiedStatus, ['failed', 'cancelled'], true)) {
                    DB::transaction(function () use ($reference) {
                        $lockedRequest = PaymentRequest::where('provider_reference', $reference)
                            ->lockForUpdate()
                            ->first();

                        if ($lockedRequest && in_array($lockedRequest->status, ['sent', 'pending'], true)) {
                            $lockedRequest->update([
                                'status' => 'failed',
                                'completed_at' => now(),
                            ]);
                        }
                    });
                }

                return [
                    'success' => false,
                    'status' => $verifiedStatus ?: 'pending',
                    'message' => ($verificationResult['success'] ?? false)
                        ? 'Payment has not completed successfully'
                        : 'Payment verification failed',
                ];
            }
        }

        // Validate provider reference, booking association, exact amount, and currency
        if (
            $paymentMethod->provider === 'flutterwave'
            && array_key_exists('provider_reference', $verificationResult)
            && (!is_string($verificationResult['provider_reference']) || $verificationResult['provider_reference'] !== $paymentRequest->provider_reference)
        ) {
            Log::warning('Payment verification rejected due to reference mismatch', [
                'payment_request_id' => $paymentRequest->id,
                'expected_reference' => $paymentRequest->provider_reference,
                'verified_reference' => $verificationResult['provider_reference'],
            ]);

            return [
                'success' => false,
                'status' => 'reference_mismatch',
                'message' => 'Verified transaction reference does not match payment request',
            ];
        }

        $verifiedBookingId = $verificationResult['data']['metadata']['booking_id']
            ?? $verificationResult['data']['meta']['booking_id']
            ?? null;

        if ($verifiedBookingId !== null && (string) $verifiedBookingId !== (string) $paymentRequest->booking_id) {
            Log::warning('Payment verification rejected due to booking metadata mismatch', [
                'payment_request_id' => $paymentRequest->id,
                'expected_booking_id' => $paymentRequest->booking_id,
                'verified_booking_id' => $verifiedBookingId,
            ]);

            return [
                'success' => false,
                'status' => 'booking_mismatch',
                'message' => 'Verified transaction booking does not match payment request',
            ];
        }

        if (array_key_exists('amount', $verificationResult)) {
            $verifiedAmount = $verificationResult['amount'];

            if (
                !is_numeric($verifiedAmount)
                || (float) $verifiedAmount <= 0
                || round((float) $verifiedAmount, 2) !== round((float) $paymentRequest->amount, 2)
            ) {
                Log::warning('Payment verification rejected due to amount mismatch', [
                    'payment_request_id' => $paymentRequest->id,
                    'expected_amount' => (float) $paymentRequest->amount,
                    'verified_amount' => $verifiedAmount,
                ]);

                return [
                    'success' => false,
                    'status' => 'amount_mismatch',
                    'message' => 'Verified payment amount does not match expected amount',
                ];
            }
        }

        $expectedCurrency = strtoupper((string) ($paymentMethod->currency ?: 'UGX'));

        if (array_key_exists('currency', $verificationResult)) {
            $verifiedCurrency = $verificationResult['currency'];

            if (!is_string($verifiedCurrency) || strtoupper(trim($verifiedCurrency)) !== $expectedCurrency) {
                Log::warning('Payment verification rejected due to currency mismatch', [
                    'payment_request_id' => $paymentRequest->id,
                    'expected_currency' => $expectedCurrency,
                    'verified_currency' => $verifiedCurrency,
                ]);

                return [
                    'success' => false,
                    'status' => 'currency_mismatch',
                    'message' => 'Verified payment currency does not match expected currency',
                ];
            }
        }

        $result = DB::transaction(function () use ($verificationResult, $reference, $expectedCurrency) {
            // Find payment request by provider reference. Lock the row so two
            // concurrent webhook/verification calls cannot both create a
            // completed transaction for the same payment.
            $paymentRequest = PaymentRequest::where('provider_reference', $reference)
                ->lockForUpdate()
                ->first();

            if (!$paymentRequest) {
                throw new \Exception('Payment request not found for this reference');
            }

            if ($paymentRequest->status === 'paid') {
                return [
                    'success' => true,
                    'status' => 'already_paid',
                    'message' => 'Payment already processed',
                    'transaction' => $paymentRequest->transaction,
                ];
            }

            $existingTransaction = Transaction::where('provider_reference', $paymentRequest->provider_reference)
                ->where('type', 'payment')
                ->where('status', 'completed')
                ->first();

            if ($existingTransaction) {
                $paymentRequest->update([
                    'status' => 'paid',
                    'completed_at' => $paymentRequest->completed_at ?? now(),
                ]);

                return [
                    'success' => true,
                    'status' => 'already_paid',
                    'message' => 'Payment already processed',
                    'transaction' => $existingTransaction,
                ];
            }

            // Reject payment if payment request has expired
            if ($paymentRequest->status === 'expired') {
                return $this->handleLatePayment($paymentRequest, $verificationResult, 'expired');
            }

            // Reject payment if payment request expiry time has passed
            if ($paymentRequest->expires_at && $paymentRequest->expires_at < now()) {
                // Mark as expired if not already
                if (!in_array($paymentRequest->status, ['expired', 'paid'])) {
                    $paymentRequest->update([
                        'status' => 'expired',
                        'completed_at' => now(),
                    ]);
                }
                return $this->handleLatePayment($paymentRequest, $verificationResult, 'expired');
            }

            // Reject payment if associated booking is missing, mismatched, cancelled, or already paid
            if ($paymentRequest->booking_id) {
                $booking = Booking::find($paymentRequest->booking_id);
                if (!$booking || (string) $booking->provider_id !== (string) $paymentRequest->provider_id) {
                    return $this->handleLatePayment($paymentRequest, $verificationResult, 'booking_mismatch');
                }
                if ($booking->status === 'cancelled') {
                    return $this->handleLatePayment($paymentRequest, $verificationResult, 'booking_cancelled');
                }
                if ($booking->payment_status === 'paid') {
                    return $this->handleLatePayment($paymentRequest, $verificationResult, 'already_paid');
                }
            }

            $paymentMethod = PaymentMethod::find($paymentRequest->payment_method_id);
            
            // Use provider's actual fees if available, otherwise use default zero fees
            if (isset($verificationResult['fees'])) {
                $fees = $this->feeEngine->calculateFeesFromProvider(
                    (float) $paymentRequest->amount,
                    $paymentMethod,
                    $verificationResult
                );
            } else {
                $fees = $this->feeEngine->calculateFees((float) $paymentRequest->amount, $paymentMethod);
            }
            
            // Determine payment account
            $paymentAccount = $this->paymentRoutingService->determinePaymentAccount($paymentMethod);

            // Create transaction
            $transaction = Transaction::create([
                'provider_id' => $paymentRequest->provider_id,
                'booking_id' => $paymentRequest->booking_id,
                'customer_id' => $paymentRequest->customer_id,
                'payment_method_id' => $paymentRequest->payment_method_id,
                'payment_account_id' => $paymentAccount?->id,
                'type' => 'payment',
                'status' => 'completed',
                'gross_amount' => $fees['gross_amount'],
                'gateway_fee' => $fees['gateway_fee'],
                'platform_fee' => $fees['platform_fee'],
                'tax_amount' => $fees['tax_amount'],
                'net_amount' => $fees['net_amount'],
                'currency' => $expectedCurrency,
                'internal_reference' => 'TXN-' . strtoupper(Str::random(10)),
                'provider_reference' => $verificationResult['provider_reference'] ?? $paymentRequest->provider_reference,
                'paid_at' => now(),
            ]);

            // Update payment request
            $paymentRequest->update([
                'status' => 'paid',
                'completed_at' => now(),
            ]);

            // Update booking payment status
            if ($paymentRequest->booking_id) {
                $booking = Booking::find($paymentRequest->booking_id);
                if ($booking) {
                    $booking->update(['payment_status' => 'paid']);

                    // Transition booking status based on payment completion and approval policy
                    // Only transition from pending_payment to avoid disrupting other states
                    if ($booking->status === 'pending_payment') {
                        $requiresApproval = $this->configService->requiresApproval(
                            $booking->service_id,
                            $booking->provider_id,
                            $booking->location_id
                        );

                        if ($requiresApproval) {
                            // Manual approval required: move to pending state
                            $booking->update(['status' => 'pending']);
                        } else {
                            // No approval required: confirm the booking
                            $booking->update(['status' => 'confirmed']);
                        }
                    }
                }
            }

            return [
                'success' => true,
                'status' => 'completed',
                'message' => 'Payment verified successfully',
                'transaction' => $transaction,
                'payment_request_id' => $paymentRequest->id,
            ];
        });

        // Dispatch PaymentConfirmed event AFTER payment transaction commits
        // Skip in testing environment to prevent finance domain listener errors from aborting test transaction
        if ($result['success'] && $result['status'] === 'completed' && app()->environment() !== 'testing') {
            try {
                $paymentRequest = PaymentRequest::find($result['payment_request_id']);
                $transaction = $result['transaction'];
                $booking = Booking::find($paymentRequest->booking_id);
                if ($booking) {
                    Event::dispatch(new PaymentConfirmed(
                        $booking,
                        $transaction,
                        $booking->customer_id
                    ));
                }
            } catch (\Throwable $e) {
                // Log but don't throw - payment is committed, listeners are secondary
                \Log::error('PaymentConfirmed event listener error (non-blocking)', [
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
            }
        }

        return $result;
    }

    /**
     * Handle webhook callback for booking payments.
     *
     * @param array $payload
     * @param string $signature
     * @return array
     */
    public function handleBookingWebhook(array $payload, string $signature): array
    {
        $webhookData = $this->paymentManager->getProvider('flutterwave')->handleWebhook($payload, $signature);

        $event = $webhookData['event'];
        $reference = $webhookData['reference'];

        // Only process successful payment events (v4 emits charge.succeeded).
        if (!in_array($event, ['charge.completed', 'transaction.successful', 'charge.succeeded'], true)) {
            return [
                'success' => true,
                'status' => 'ignored',
                'message' => 'Event not processed: ' . $event,
            ];
        }

        if (!FlutterwaveProvider::isSuccessfulStatus($webhookData['status'] ?? null)) {
            return [
                'success' => true,
                'status' => 'ignored',
                'message' => 'Payment not successful: ' . $webhookData['status'],
            ];
        }

        return $this->verifyBookingPayment($reference);
    }

    /**
     * Record a manual payment (cash, card terminal, etc.).
     *
     * @param array $data
     * @return array
     */
    public function recordManualPayment(array $data): array
    {
        $result = DB::transaction(function () use ($data) {
            $bookingId = $data['booking_id'] ?? null;
            $customerId = $data['customer_id'] ?? null;
            $locationId = $data['location_id'] ?? null;
            $amount = $data['amount'];
            $paymentMethod = $data['payment_method'] ?? 'cash';

            $booking = $bookingId ? Booking::find($bookingId) : null;
            if ($bookingId && !$booking) {
                throw new \Exception('Booking not found');
            }

            // A manual payment for a booking can be recorded without an
            // explicit location: the booking already carries the location.
            if (!$locationId && $booking) {
                $locationId = $booking->location_id;
            }

            // Get provider from location for payment method
            $location = \App\Models\Location::find($locationId);
            if (!$location) {
                throw new \Exception('Location not found');
            }
            $providerId = $location->provider_id;

            if ($booking && $booking->provider_id !== $providerId) {
                throw new \Exception('Booking does not belong to this location');
            }

            if (!$customerId && $booking) {
                $customerId = $booking->customer_id;
            }

            // Get or create payment method
            $paymentMethodRecord = PaymentMethod::firstOrCreate(
                [
                    'provider_id' => $providerId,
                    'provider' => $paymentMethod,
                ],
                [
                    'type' => $paymentMethod === 'cash' ? 'cash' : 'card',
                    'display_name' => ucfirst($paymentMethod),
                    'is_active' => true,
                ]
            );

            // Calculate fees
            $fees = $this->feeEngine->calculateFees($amount, $paymentMethodRecord);
            
            // Determine payment account
            $paymentAccount = $this->paymentRoutingService->determinePaymentAccount($paymentMethodRecord);

            // Create transaction
            $transaction = Transaction::create([
                'provider_id' => $providerId,
                'booking_id' => $bookingId,
                'customer_id' => $customerId,
                'payment_method_id' => $paymentMethodRecord->id,
                'payment_account_id' => $paymentAccount?->id,
                'type' => 'payment',
                'status' => 'completed',
                'gross_amount' => $fees['gross_amount'],
                'gateway_fee' => $fees['gateway_fee'],
                'platform_fee' => $fees['platform_fee'],
                'tax_amount' => $fees['tax_amount'],
                'net_amount' => $fees['net_amount'],
                'currency' => 'UGX',
                'internal_reference' => 'TXN-' . strtoupper(Str::random(10)),
                'provider_reference' => 'MANUAL-' . strtoupper(Str::random(8)),
                'paid_at' => now(),
                'notes' => $data['notes'] ?? null,
            ]);

            // Update booking payment status
            if ($bookingId) {
                Booking::where('id', $bookingId)
                    ->update(['payment_status' => 'paid']);
            }

            return [
                'success' => true,
                'transaction' => $transaction,
            ];
        });

        // Manual payments must enter the same finance pipeline as verified
        // gateway payments. Dispatch after commit so listeners observe the
        // persisted transaction. Listeners are non-blocking by design.
        if ($result['success'] && !empty($result['transaction']->booking_id)) {
            try {
                $transaction = $result['transaction'];
                $booking = Booking::find($transaction->booking_id);

                if ($booking) {
                    Event::dispatch(new PaymentConfirmed(
                        $booking,
                        $transaction,
                        $transaction->customer_id ?? $booking->customer_id
                    ));
                }
            } catch (\Throwable $e) {
                Log::error('PaymentConfirmed event listener error for manual payment (non-blocking)', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $result;
    }

    /**
     * Refund a booking payment.
     *
     * @param string $transactionId
     * @param float|null $amount
     * @return array
     */
    public function refundBookingPayment(string $transactionId, ?float $amount = null): array
    {
        $transaction = Transaction::find($transactionId);

        if (!$transaction) {
            throw new \Exception('Transaction not found');
        }

        if ($transaction->status !== 'completed') {
            throw new \Exception('Transaction is not completed');
        }

        if ($transaction->type !== 'payment') {
            throw new \Exception('Only captured payments can be refunded');
        }

        // Refund against the net amount the customer actually paid, and never
        // allow cumulative refunds to exceed it.
        $alreadyRefunded = (float) ($transaction->metadata['refunded_amount'] ?? 0);
        $refundable = abs((float) $transaction->net_amount) - $alreadyRefunded;

        if ($refundable <= 0) {
            throw new \Exception('Transaction has already been fully refunded');
        }

        $refundAmount = $amount ?? $refundable;

        if ($refundAmount <= 0 || $refundAmount > $refundable) {
            throw new \Exception('Refund amount exceeds the remaining refundable amount');
        }

        // For manual payments, just create a refund transaction
        if (str_starts_with((string) $transaction->provider_reference, 'MANUAL-')) {
            return $this->createRefundTransaction($transaction, $refundAmount);
        }

        // For digital payments, use provider
        $paymentMethod = PaymentMethod::find($transaction->payment_method_id);
        $provider = $this->getProvider($paymentMethod);
        $refundResult = $provider->refundPayment($transaction->provider_reference, $refundAmount);

        if ($refundResult['success']) {
            return $this->createRefundTransaction(
                $transaction,
                $refundAmount,
                $refundResult['reference'] ?? null
            );
        }

        return $refundResult;
    }

    /**
     * Create a refund transaction record.
     *
     * @param Transaction $originalTransaction
     * @param float $refundAmount
     * @param string|null $providerReference
     * @return array
     */
    private function createRefundTransaction(
        Transaction $originalTransaction,
        float $refundAmount,
        ?string $providerReference = null
    ): array {
        $refundTransaction = DB::transaction(function () use ($originalTransaction, $refundAmount, $providerReference) {
            // Lock the original row so concurrent refunds cannot both pass the
            // remaining-amount check and over-refund the customer.
            $original = Transaction::whereKey($originalTransaction->id)->lockForUpdate()->firstOrFail();

            $alreadyRefunded = (float) ($original->metadata['refunded_amount'] ?? 0);
            $refundable = abs((float) $original->net_amount) - $alreadyRefunded;

            if ($refundAmount <= 0 || $refundAmount > $refundable + 0.001) {
                throw new \Exception('Refund amount exceeds the remaining refundable amount');
            }

            $refundTransaction = Transaction::create([
                'provider_id' => $original->provider_id,
                'booking_id' => $original->booking_id,
                'customer_id' => $original->customer_id,
                'payment_method_id' => $original->payment_method_id,
                'payment_account_id' => $original->payment_account_id,
                'type' => 'refund',
                'status' => 'completed',
                'gross_amount' => -$refundAmount,
                'gateway_fee' => 0,
                'platform_fee' => 0,
                'tax_amount' => 0,
                'net_amount' => -$refundAmount,
                'currency' => 'UGX',
                'internal_reference' => 'REF-' . strtoupper(Str::random(10)),
                'provider_reference' => $providerReference ?? 'MANUAL-REF-' . strtoupper(Str::random(8)),
                'paid_at' => now(),
                'notes' => 'Refund for transaction ' . $original->internal_reference,
            ]);

            $totalRefunded = $alreadyRefunded + $refundAmount;

            // Update original transaction metadata
            $original->update([
                'metadata' => array_merge($original->metadata ?? [], [
                    'refunded' => $totalRefunded >= abs((float) $original->net_amount) - 0.001,
                    'refund_transaction_id' => $refundTransaction->id,
                    'refund_amount' => $refundAmount,
                    'refunded_amount' => $totalRefunded,
                ]),
            ]);

            return $refundTransaction;
        });

        // Dispatch RefundConfirmed event to trigger Finance domain processing
        // Skip in testing environment to prevent finance domain listener errors from aborting test transaction
        if (app()->environment() !== 'testing') {
            $booking = $originalTransaction->booking;
            if ($booking) {
                try {
                    event(new \App\Events\RefundConfirmed(
                        $originalTransaction,
                        $refundTransaction,
                        $booking,
                        $originalTransaction->customer_id,
                        $refundAmount,
                        'UGX'
                    ));
                } catch (\Throwable $e) {
                    // Log but don't throw - payment is committed, listeners are secondary
                    \Log::error('RefundConfirmed event listener error (non-blocking)', [
                        'error' => $e->getMessage(),
                        'trace' => $e->getTraceAsString(),
                    ]);
                }
            }
        }

        return [
            'success' => true,
            'transaction' => $refundTransaction,
        ];
    }

    /**
     * Handle a late payment that arrived after expiry or booking cancellation.
     * Rejects the payment — no transaction is created, booking is left unchanged.
     * The expired payment request remains as the trace for reconciliation.
     *
     * @param PaymentRequest $paymentRequest
     * @param array $verificationResult
     * @param string $rejectionReason
     * @return array
     */
    private function handleLatePayment(PaymentRequest $paymentRequest, array $verificationResult, string $rejectionReason): array
    {
        // Idempotency: if already processed, return consistent result
        if ($paymentRequest->status === 'paid') {
            return [
                'success' => false,
                'status' => $rejectionReason,
                'message' => 'Payment already processed',
            ];
        }

        // Log the late payment attempt for reconciliation traceability
        \Log::warning('Late payment rejected', [
            'payment_request_id' => $paymentRequest->id,
            'booking_id' => $paymentRequest->booking_id,
            'rejection_reason' => $rejectionReason,
            'provider_reference' => $verificationResult['reference'] ?? null,
            'amount' => $paymentRequest->amount,
        ]);

        // Reject the late payment — no transaction created, booking unchanged
        return [
            'success' => false,
            'status' => $rejectionReason,
            'message' => "Payment received late: {$rejectionReason}",
        ];
    }

    /**
     * Build the callback URL used by payment providers.
     *
     * A configured FLUTTERWAVE_REDIRECT_URL always wins so the server controls
     * the destination and local development can use a public HTTPS tunnel.
     */
    private function resolvePaymentRedirectUrl(?string $clientRedirectUrl, Booking $booking, string $provider): string
    {
        if ($provider === 'flutterwave') {
            $configuredBase = config('services.flutterwave.redirect_url');

            if (is_string($configuredBase) && trim($configuredBase) !== '') {
                return rtrim($configuredBase, '/')
                    . '/payment/flutterwave/callback?booking_id=' . urlencode($booking->id);
            }
        }

        if ($clientRedirectUrl) {
            return $clientRedirectUrl;
        }

        return rtrim((string) config('app.url'), '/')
            . "/location/{$booking->location_id}/payment/callback";
    }

    /**
     * Determine whether a URL is a publicly reachable HTTPS callback.
     */
    private function isPublicHttpsUrl(string $url): bool
    {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');

        if ($scheme !== 'https' || $host === '') {
            return false;
        }

        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true) || str_ends_with($host, '.local')) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return (bool) filter_var(
                $host,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            );
        }

        return true;
    }

    /**
     * Read the active organization context on the connection Eloquent uses.
     *
     * Returns '' for guest/public callers (webhooks) that have no tenant
     * context, and the organization id for authenticated callers whose context
     * was set by SetOrganizationDatabaseContext.
     */
    private function currentOrganizationContext(): string
    {
        try {
            $row = DB::selectOne("SELECT current_setting('app.current_organization_id', true) AS org_id");

            return (string) ($row->org_id ?? '');
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Resolve the organization that owns a payment reference.
     *
     * Tenant discovery is an explicitly privileged, pre-tenant operation and is
     * executed on the bootstrap connection (BYPASSRLS): without an organization
     * context neither payment_requests nor providers is visible on the runtime
     * role.
     */
    private function resolveOrganizationForPaymentReference(string $reference): ?string
    {
        $organizationId = DB::connection(TenantBootstrap::connectionName())
            ->table('payment_requests')
            ->join('providers', 'providers.id', '=', 'payment_requests.provider_id')
            ->where('payment_requests.provider_reference', $reference)
            ->value('providers.organization_id');

        return $organizationId ? (string) $organizationId : null;
    }
}
