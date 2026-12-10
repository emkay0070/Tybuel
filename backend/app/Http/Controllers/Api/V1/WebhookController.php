<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\PaymentRequest;
use App\Models\SpecialistInvoice;
use App\Models\SpecialistInvoicePayment;
use App\Services\Payments\BookingPaymentService;
use App\Services\Payments\FlutterwaveProvider;
use App\Services\Payments\PaymentManager;
use App\Services\Payments\PlatformPaymentService;
use App\Services\Payments\SpecialistGatewayCheckoutService;
use App\Support\TenantBootstrap;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class WebhookController extends Controller
{
    private PlatformPaymentService $platformPaymentService;
    private BookingPaymentService $bookingPaymentService;
    private SpecialistGatewayCheckoutService $specialistGatewayCheckoutService;
    private FlutterwaveProvider $flutterwaveProvider;
    private PaymentManager $paymentManager;

    public function __construct(
        PlatformPaymentService $platformPaymentService,
        BookingPaymentService $bookingPaymentService,
        SpecialistGatewayCheckoutService $specialistGatewayCheckoutService,
        FlutterwaveProvider $flutterwaveProvider,
        PaymentManager $paymentManager
    ) {
        $this->platformPaymentService = $platformPaymentService;
        $this->bookingPaymentService = $bookingPaymentService;
        $this->specialistGatewayCheckoutService = $specialistGatewayCheckoutService;
        $this->flutterwaveProvider = $flutterwaveProvider;
        $this->paymentManager = $paymentManager;
    }

    /**
     * Handle Flutterwave webhook callbacks.
     * Routes ONLY via trusted stored DB associations (subscription Invoice vs
     * Specialist invoice vs booking PaymentRequest), never trusting client
     * metadata alone.
     */
    public function handleFlutterwave(Request $request): JsonResponse
    {
        $payload = $request->all();
        $rawBody = $request->getContent();
        $signature = (string) $request->header('flutterwave-signature', '');

        if (!$this->flutterwaveProvider->validateWebhookSignature($payload, $signature, $rawBody)) {
            Log::warning('Invalid Flutterwave webhook signature', [
                'ip' => $request->ip(),
            ]);
            return response()->json(['message' => 'Invalid signature'], 401);
        }

        $event = $payload['event'] ?? null;
        $data = $payload['data'] ?? [];
        $metaType = $data['metadata']['type'] ?? ($data['meta']['type'] ?? null);
        $ownership = $this->resolveStoredOwnership($data);

        try {
            if ($ownership === 'subscription') {
                if (in_array($metaType, ['booking_payment', 'specialist_subscription_payment'], true)) {
                    Log::warning('Rejected cross-domain metadata claiming subscription invoice', [
                        'event' => $event,
                    ]);
                    return response()->json(['message' => 'Domain mismatch ignored'], 200);
                }

                $result = $this->platformPaymentService->handleSubscriptionWebhook($payload, $signature);
            } elseif ($ownership === 'specialist') {
                if (in_array($metaType, ['booking_payment', 'subscription_payment'], true)) {
                    Log::warning('Rejected cross-domain metadata claiming specialist invoice', [
                        'event' => $event,
                    ]);
                    return response()->json(['message' => 'Domain mismatch ignored'], 200);
                }

                $result = $this->specialistGatewayCheckoutService->handleWebhook($payload, $signature);
            } elseif ($ownership === 'booking') {
                if (in_array($metaType, ['subscription_payment', 'specialist_subscription_payment'], true)) {
                    Log::warning('Rejected cross-domain metadata claiming booking payment', [
                        'event' => $event,
                    ]);
                    return response()->json(['message' => 'Domain mismatch ignored'], 200);
                }

                $result = $this->bookingPaymentService->handleBookingWebhook($payload, $signature);
            } else {
                Log::warning('Unknown or unowned Flutterwave webhook reference ignored', [
                    'event'     => $event,
                    'meta_type' => $metaType,
                ]);
                return response()->json(['message' => 'Unknown payment reference'], 200);
            }

            Log::info('Flutterwave webhook processed successfully', [
                'event'     => $event,
                'ownership' => $ownership,
                'status'    => $result['status'] ?? null,
            ]);

            return response()->json(['message' => 'Webhook processed successfully'], 200);
        } catch (\Exception $e) {
            Log::error('Flutterwave webhook processing failed', [
                'error'     => $e->getMessage(),
                'ownership' => $ownership,
            ]);

            return response()->json(['message' => 'Webhook processing failed'], 500);
        }
    }

    /**
     * Handle platform subscription payment webhooks specifically.
     * Rejects booking payment references cleanly so domains cannot cross-settle.
     */
    public function handlePlatformWebhook(Request $request): JsonResponse
    {
        $payload = $request->all();
        $rawBody = $request->getContent();
        $signature = (string) $request->header('flutterwave-signature', '');

        if (!$this->flutterwaveProvider->validateWebhookSignature($payload, $signature, $rawBody)) {
            Log::warning('Invalid platform webhook signature');
            return response()->json(['message' => 'Invalid signature'], 401);
        }

        $data = $payload['data'] ?? [];
        $ownership = $this->resolveStoredOwnership($data);
        if (in_array($ownership, ['booking', 'specialist'], true)) {
            Log::warning('Platform webhook ignored non-organization payment reference', [
                'ownership' => $ownership,
            ]);
            return response()->json(['message' => 'Cross-domain reference ignored'], 200);
        }

        try {
            $this->platformPaymentService->handleSubscriptionWebhook($payload, $signature);
            return response()->json(['message' => 'Platform webhook processed'], 200);
        } catch (\Exception $e) {
            Log::error('Platform webhook processing failed', [
                'error' => $e->getMessage(),
            ]);
            return response()->json(['message' => 'Webhook processing failed'], 500);
        }
    }

    /**
     * Handle booking payment webhooks specifically.
     * Rejects subscription invoice references cleanly so domains cannot cross-settle.
     */
    public function handleBookingWebhook(Request $request): JsonResponse
    {
        $payload = $request->all();
        $rawBody = $request->getContent();
        $signature = (string) $request->header('flutterwave-signature', '');

        if (!$this->flutterwaveProvider->validateWebhookSignature($payload, $signature, $rawBody)) {
            Log::warning('Invalid booking webhook signature');
            return response()->json(['message' => 'Invalid signature'], 401);
        }

        $data = $payload['data'] ?? [];
        $ownership = $this->resolveStoredOwnership($data);
        if (in_array($ownership, ['subscription', 'specialist'], true)) {
            Log::warning('Booking webhook ignored non-booking payment reference', [
                'ownership' => $ownership,
            ]);
            return response()->json(['message' => 'Cross-domain reference ignored'], 200);
        }

        try {
            $this->bookingPaymentService->handleBookingWebhook($payload, $signature);
            return response()->json(['message' => 'Booking webhook processed'], 200);
        } catch (\Exception $e) {
            Log::error('Booking webhook processing failed', [
                'error' => $e->getMessage(),
            ]);
            return response()->json(['message' => 'Webhook processing failed'], 500);
        }
    }

    /**
     * Handle MTN MoMo webhook callbacks (B2C booking flow — preserved intact).
     */
    public function handleMTN(Request $request): JsonResponse
    {
        $payload = $request->all();
        $signature = $request->header('X-Reference-Id');

        Log::info('MTN MoMo webhook received', [
            'signature' => $signature,
        ]);

        try {
            $result = $this->paymentManager->handleWebhook('mtn_momo', $payload, $signature);

            if (empty($result['event']) && !empty($result['status']) && $result['status'] === 'failed') {
                Log::warning('MTN webhook rejected by provider', [
                    'message' => $result['message'] ?? 'Unknown error',
                ]);
                return response()->json(['message' => $result['message'] ?? 'Webhook rejected'], 400);
            }

            $event = $result['event'] ?? null;
            $reference = $result['reference'] ?? null;
            $status = $result['status'] ?? null;

            if (!in_array($event, ['transaction.updated'], true)) {
                return response()->json(['message' => 'Event not processed: ' . $event], 200);
            }

            if ($status !== 'successful' && $status !== 'completed') {
                $paymentRequest = PaymentRequest::where('provider_reference', $reference)->first();
                if ($paymentRequest) {
                    $paymentRequest->update([
                        'status'       => 'failed',
                        'completed_at' => now(),
                    ]);
                }
                return response()->json(['message' => 'Payment not successful: ' . $status], 200);
            }

            $verifyResult = $this->bookingPaymentService->verifyBookingPayment($reference);

            return response()->json([
                'message' => 'MTN webhook processed successfully',
                'result'  => $verifyResult,
            ], 200);
        } catch (\Exception $e) {
            Log::error('MTN webhook processing failed', [
                'error' => $e->getMessage(),
            ]);

            return response()->json(['message' => 'Webhook processing failed'], 500);
        }
    }

    /**
     * Resolve payment ownership from trusted persisted database associations
     * rather than trusting client/webhook metadata alone.
     */
    private function resolveStoredOwnership(array $data): ?string
    {
        $candidates = array_values(array_unique(array_filter([
            $data['reference'] ?? null,
            $data['id'] ?? null,
            $data['tx_ref'] ?? null,
        ], fn ($v) => is_string($v) && $v !== '')));

        if (empty($candidates)) {
            return null;
        }

        $conn = TenantBootstrap::connectionName();

        $matchesSubscription = Invoice::on($conn)
            ->where(function ($q) use ($candidates) {
                foreach ($candidates as $c) {
                    $q->orWhere('metadata->payment_reference', $c)
                        ->orWhere('metadata->provider_reference', $c);
                }
            })
            ->exists()
            || InvoicePayment::on($conn)
                ->where('payment_gateway', 'flutterwave')
                ->where(function ($q) use ($candidates) {
                    $q->whereIn('transaction_id', $candidates)
                        ->orWhereIn('external_reference', $candidates);
                })
                ->exists();

        $matchesSpecialist = SpecialistInvoice::on($conn)
            ->where(function ($q) use ($candidates) {
                foreach ($candidates as $c) {
                    $q->orWhere('metadata->payment_reference', $c)
                        ->orWhere('metadata->provider_reference', $c);
                }
            })
            ->exists()
            || SpecialistInvoicePayment::on($conn)
                ->where('payment_gateway', 'flutterwave')
                ->where(function ($q) use ($candidates) {
                    $q->whereIn('transaction_id', $candidates)
                        ->orWhereIn('external_reference', $candidates);
                })
                ->exists();

        $matchesBooking = PaymentRequest::on($conn)
            ->whereIn('provider_reference', $candidates)
            ->exists();

        $domains = array_filter([$matchesSubscription, $matchesSpecialist, $matchesBooking]);
        if (count($domains) !== 1) {
            return null; // Missing or ambiguous conflict — never auto-settle across domains.
        }

        if ($matchesSpecialist) {
            return 'specialist';
        }

        if ($matchesSubscription) {
            return 'subscription';
        }

        return 'booking';
    }
}
