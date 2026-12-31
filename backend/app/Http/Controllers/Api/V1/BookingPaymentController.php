<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Payments\BookingPaymentService;
use App\Models\Booking;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

class BookingPaymentController extends Controller
{
    private BookingPaymentService $bookingPaymentService;

    public function __construct(BookingPaymentService $bookingPaymentService)
    {
        $this->bookingPaymentService = $bookingPaymentService;
    }

    private function providerId(): ?string
    {
        return auth()->user()?->currentProvider()?->id;
    }

    private function authorizeWorkspaceAction(Request $request, string $action, ?string $locationId = null): void
    {
        $providerId = $request->attributes->get('provider_id') ?: $this->providerId();
        abort_unless($providerId && app(\App\Services\ProviderUserAuthorityService::class)
            ->userCanPerformAction($providerId, $request->user()?->id, $action, $locationId), 403);
    }

    /**
     * Initialize payment for a booking.
     * This is used when customers pay for their appointments.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function initializeBookingPayment(Request $request): JsonResponse
    {
        $this->authorizeWorkspaceAction($request, 'record_booking_payment', $request->attributes->get('location_id'));
        $validated = $request->validate([
            'booking_id' => 'required|exists:bookings,id',
            'payment_method_id' => 'required|exists:payment_methods,id',
            'email' => 'required|email',
            'customer_name' => 'required|string|max:255',
            'customer_phone' => 'nullable|string|max:20',
        ]);

        try {
            $providerId = $this->providerId();

            $booking = Booking::find($validated['booking_id']);
            if (!$booking || $booking->provider_id !== $providerId) {
                return response()->json(['success' => false, 'message' => 'Booking not found'], 404);
            }

            if (!app(\App\Services\ProviderUserAuthorityService::class)->userCanPerformAction(
                $providerId, $request->user()?->id, 'record_booking_payment', $booking->location_id,
            )) {
                return response()->json(['success' => false, 'message' => 'You do not have permission to record payment at this location.'], 403);
            }

            $paymentMethod = \App\Models\PaymentMethod::where('id', $validated['payment_method_id'])
                ->where('provider_id', $providerId)
                ->first();

            if (!$paymentMethod) {
                return response()->json(['success' => false, 'message' => 'Payment method not found'], 404);
            }

            $result = $this->bookingPaymentService->initializeBookingPayment(
                $validated['booking_id'],
                $validated['payment_method_id'],
                $validated['email'],
                $validated['customer_name'],
                $validated['customer_phone'] ?? null
            );

            return response()->json([
                'success' => true,
                'payment_link' => $result['payment_link'],
                'reference' => $result['reference'],
                'provider_reference' => $result['provider_reference'],
                'access_code' => $result['access_code'],
                'payment_request_id' => $result['payment_request_id'],
            ], 201);

        } catch (\Exception $e) {
            Log::error('Booking payment initialization failed', [
                'error' => $e->getMessage(),
                'booking_id' => $validated['booking_id'],
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to initialize payment: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Verify a booking payment using the reference.
     * This can be called after payment completion to confirm status.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function verifyBookingPayment(Request $request): JsonResponse
    {
        $this->authorizeWorkspaceAction($request, 'view_payment_receipts', $request->attributes->get('location_id'));
        $validated = $request->validate([
            'reference' => 'required|string',
        ]);

        try {
            $paymentRequest = \App\Models\PaymentRequest::where('provider_reference', $validated['reference'])
                ->where('provider_id', $this->providerId())
                ->first();

            if (!$paymentRequest) {
                return response()->json(['success' => false, 'message' => 'Payment request not found'], 404);
            }

            $result = $this->bookingPaymentService->verifyBookingPayment($validated['reference']);

            return response()->json($result);

        } catch (\Exception $e) {
            Log::error('Booking payment verification failed', [
                'error' => $e->getMessage(),
                'reference' => $validated['reference'],
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Payment verification failed: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Record a manual payment (cash, card terminal, etc.).
     * This is used for walk-in customers or physical payments.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function recordManualPayment(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'booking_id' => 'nullable|exists:bookings,id',
            'customer_id' => 'nullable|exists:customers,id',
            'location_id' => 'nullable|required_without:booking_id|exists:locations,id',
            'amount' => 'required|numeric|min:0',
            'payment_method' => 'required|in:cash,card,terminal',
            'notes' => 'nullable|string|max:500',
        ]);

        $this->authorizeWorkspaceAction($request, 'record_booking_payment', $request->attributes->get('location_id'));

        try {
            $providerId = $request->attributes->get('provider_id') ?: $this->providerId();

            $booking = null;
            if (!empty($validated['booking_id'])) {
                $booking = Booking::find($validated['booking_id']);
                if (!$booking || $booking->provider_id !== $providerId) {
                    return response()->json(['success' => false, 'message' => 'Booking not found'], 404);
                }
            }

            // Derive the location from the booking when omitted.
            $locationId = $validated['location_id'] ?? $booking?->location_id;

            if ($request->attributes->get('location_id') && $locationId !== $request->attributes->get('location_id')) {
                return response()->json(['success' => false, 'message' => 'Payment location does not match the active location.'], 403);
            }
            $location = \App\Models\Location::find($locationId);
            if (!$location || $location->provider_id !== $providerId) {
                return response()->json(['success' => false, 'message' => 'Location not found'], 404);
            }

            $validated['location_id'] = $locationId;

            $result = $this->bookingPaymentService->recordManualPayment($validated);

            return response()->json([
                'success' => true,
                'transaction' => $result['transaction'],
            ], 201);

        } catch (\Exception $e) {
            Log::error('Manual payment recording failed', [
                'error' => $e->getMessage(),
                'data' => $validated,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to record payment: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Refund a booking payment.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function refundBookingPayment(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'transaction_id' => 'required|exists:transactions,id',
            'amount' => 'nullable|numeric|min:0',
        ]);

        $this->authorizeWorkspaceAction($request, 'refund_booking_payment', $request->attributes->get('location_id'));

        try {
            $providerId = $request->attributes->get('provider_id') ?: $this->providerId();
            $transaction = \App\Models\Transaction::where('id', $validated['transaction_id'])
                ->where('provider_id', $providerId)
                ->atLocation($request->attributes->get('location_id'))
                ->first();

            if (!$transaction) {
                return response()->json(['success' => false, 'message' => 'Transaction not found'], 404);
            }

            $result = $this->bookingPaymentService->refundBookingPayment(
                $validated['transaction_id'],
                $validated['amount'] ?? null
            );

            return response()->json($result);

        } catch (\Exception $e) {
            Log::error('Booking payment refund failed', [
                'error' => $e->getMessage(),
                'transaction_id' => $validated['transaction_id'],
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Refund failed: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get payment status for a booking.
     *
     * @param string $bookingId
     * @return JsonResponse
     */
    public function getBookingPaymentStatus(Request $request, string $bookingId): JsonResponse
    {
        $this->authorizeWorkspaceAction($request, 'view_payment_receipts', $request->attributes->get('location_id'));
        try {
            $booking = Booking::with(['paymentRequest', 'transactions'])
                ->whereKey($bookingId)
                ->where('provider_id', $request->attributes->get('provider_id') ?: $this->providerId())
                ->when($request->attributes->get('location_id'), fn ($q, $id) => $q->where('location_id', $id))
                ->first();

            if (!$booking) {
                return response()->json(['success' => false, 'message' => 'Booking not found'], 404);
            }

            return response()->json([
                'booking_id' => $booking->id,
                'payment_status' => $booking->payment_status,
                'total_price' => $booking->total_price,
                'payment_request' => $booking->paymentRequest ? [
                    'id' => $booking->paymentRequest->id,
                    'status' => $booking->paymentRequest->status,
                    'amount' => $booking->paymentRequest->amount,
                    'provider_reference' => $booking->paymentRequest->provider_reference,
                    'requested_at' => $booking->paymentRequest->requested_at,
                    'expires_at' => $booking->paymentRequest->expires_at,
                ] : null,
                'transactions' => $booking->transactions->map(function ($transaction) {
                    return [
                        'id' => $transaction->id,
                        'type' => $transaction->type,
                        'status' => $transaction->status,
                        'amount' => $transaction->net_amount,
                        'currency' => $transaction->currency,
                        'internal_reference' => $transaction->internal_reference,
                        'provider_reference' => $transaction->provider_reference,
                        'paid_at' => $transaction->paid_at,
                    ];
                }),
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to get payment status: ' . $e->getMessage(),
            ], 500);
        }
    }
}
