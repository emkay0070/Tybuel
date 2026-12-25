<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingActivity;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class BookingActivityController extends Controller
{
    public function show(Request $request, string $bookingId): JsonResponse
    {
        $booking = Booking::find($bookingId);

        // The activity feed carries operational detail (including
        // `session_ended_early` terminations). It is only resolvable through the
        // caller's already-resolved permission context, so a manager may see it
        // for their own provider/location while any other principal gets 404.
        abort_unless($booking && $this->canViewActivities($request, $booking), 404);

        $activities = BookingActivity::forBooking($bookingId)
            ->chronological()
            ->get();

        return response()->json([
            'activities' => $activities,
        ]);
    }

    /**
     * Authorize the caller against the booking using the context already
     * resolved by the request middleware (no separate permission system).
     *
     * - Portal (customer) principal: may only read their OWN booking.
     * - Business (staff/manager) principal: the booking must belong to the
     *   provider — and location, when one is in scope — they resolved into.
     */
    private function canViewActivities(Request $request, Booking $booking): bool
    {
        $customerId = $request->attributes->get('customer_id');
        if ($customerId !== null) {
            return (string) $booking->customer_id === (string) $customerId;
        }

        $providerId = $request->attributes->get('provider_id');
        if ($providerId === null || (string) $booking->provider_id !== (string) $providerId) {
            return false;
        }

        $locationId = $request->attributes->get('location_id');
        if ($locationId !== null && (string) $booking->location_id !== (string) $locationId) {
            return false;
        }

        return true;
    }
}
