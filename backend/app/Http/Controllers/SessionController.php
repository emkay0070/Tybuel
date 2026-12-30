<?php

namespace App\Http\Controllers;

use App\Http\Resources\BookingServiceResource;
use App\Models\BookingService;
use App\Models\Specialist;
use App\Services\SessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SessionController extends Controller
{
    private SessionService $sessionService;

    public function __construct(SessionService $sessionService)
    {
        $this->sessionService = $sessionService;
    }

    /**
     * Start a session for a booking service.
     *
     * @param Request $request
     * @param string $bookingServiceId
     * @return JsonResponse
     */
    public function start(Request $request, string $bookingServiceId): JsonResponse
    {
        $actor = $request->user();
        
        $bookingService = BookingService::with(['booking', 'booking.location', 'service'])->findOrFail($bookingServiceId);

        try {
            $updatedBookingService = $this->sessionService->startSession($bookingService, $actor);
            return response()->json(new BookingServiceResource($updatedBookingService->load(['booking', 'booking.location', 'service'])));
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Complete a session for a booking service.
     *
     * @param Request $request
     * @param string $bookingServiceId
     * @return JsonResponse
     */
    public function complete(Request $request, string $bookingServiceId): JsonResponse
    {
        $actor = $request->user();
        
        $bookingService = BookingService::with(['booking', 'booking.location', 'service'])->findOrFail($bookingServiceId);

        try {
            $updatedBookingService = $this->sessionService->completeSession($bookingService, $actor);
            return response()->json(new BookingServiceResource($updatedBookingService->load(['booking', 'booking.location', 'service'])));
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Cancel a session for a booking service.
     *
     * @param Request $request
     * @param string $bookingServiceId
     * @return JsonResponse
     */
    public function cancel(Request $request, string $bookingServiceId): JsonResponse
    {
        $actor = $request->user();
        
        $bookingService = BookingService::with(['booking', 'booking.location', 'service'])->findOrFail($bookingServiceId);

        try {
            $updatedBookingService = $this->sessionService->cancelSession($bookingService, $actor);
            return response()->json(new BookingServiceResource($updatedBookingService->load(['booking', 'booking.location', 'service'])));
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * End a session early (before scheduled completion).
     *
     * @param Request $request
     * @param string $bookingServiceId
     * @return JsonResponse
     */
    public function endEarly(Request $request, string $bookingServiceId): JsonResponse
    {
        $actor = $request->user();

        $request->validate([
            'reason' => 'required|string|max:500',
        ]);

        $bookingService = BookingService::with(['booking', 'booking.location', 'service'])->findOrFail($bookingServiceId);

        try {
            $updatedBookingService = $this->sessionService->endSessionEarly($bookingService, $actor, $request->input('reason'));
            return response()->json(new BookingServiceResource($updatedBookingService->load(['booking', 'booking.location', 'service'])));
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Revise the expected finish of an active service session (FLOW-01).
     *
     * Independent specialists remain subject to their existing professional
     * and workplace authorization: SessionService applies the canonical
     * actor authorization, so a specialist may only revise their own active
     * session within an eligible assignment.
     *
     * @param Request $request
     * @param string $bookingServiceId
     * @return JsonResponse
     */
    public function reviseExpectedFinish(Request $request, string $bookingServiceId): JsonResponse
    {
        $actor = $request->user();

        $validated = $request->validate([
            'expected_finish_at' => 'nullable|required_without:add_minutes|date',
            'add_minutes'        => 'nullable|required_without:expected_finish_at|integer|min:1|max:480',
            'reason'             => 'nullable|string|min:3|max:500',
        ]);

        if (isset($validated['expected_finish_at']) && isset($validated['add_minutes'])) {
            return response()->json([
                'message' => 'Provide either expected_finish_at or add_minutes, not both.',
                'errors'  => [
                    'expected_finish_at' => ['Provide either expected_finish_at or add_minutes, not both.'],
                ],
            ], 422);
        }

        $bookingService = BookingService::with(['booking', 'booking.location', 'service'])->findOrFail($bookingServiceId);

        // Disclosure scope: the specialist's own workplace (provider).
        $scope = [
            'provider_id' => $bookingService->booking->provider_id,
            'location_id' => null,
        ];

        try {
            $result = isset($validated['add_minutes'])
                ? $this->sessionService->addMinutesToExpectedFinish(
                    $bookingService,
                    $actor,
                    (int) $validated['add_minutes'],
                    $validated['reason'] ?? null,
                    $scope
                )
                : $this->sessionService->reviseExpectedFinish(
                    $bookingService,
                    $actor,
                    \Carbon\Carbon::parse($validated['expected_finish_at']),
                    $validated['reason'] ?? null,
                    $scope
                );

            return response()->json([
                'booking_service' => new BookingServiceResource(
                    $result['booking_service']->load(['booking', 'booking.location', 'service'])
                ),
                'conflicts' => $result['conflicts'],
                'revised'   => $result['revised'],
                'message'   => $result['revised']
                    ? 'Expected finish revised.'
                    : 'Expected finish already set to that time.',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }
    }
}
