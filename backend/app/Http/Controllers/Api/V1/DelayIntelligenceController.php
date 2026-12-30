<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\PortalAccount;
use App\Services\DelayIntelligenceService;
use App\Services\EmployeeWorkScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DelayIntelligenceController extends Controller
{
    public function businessIndex(Request $request, DelayIntelligenceService $delays): JsonResponse
    {
        $providerId = $request->attributes->get('provider_id') ?: $request->user()?->currentProvider()?->id;
        abort_unless($providerId, 403);
        $query = Booking::query()->where('provider_id', $providerId)->whereDate('date', '>=', now()->toDateString())
            ->whereNotIn('status', ['cancelled', 'completed', 'no_show']);
        $locationId = $request->attributes->get('location_id');
        if ($locationId) $query->where('location_id', $locationId);
        EmployeeWorkScope::forProvider((string) $providerId, (string) $request->user()->id)->applyToBookingsQuery($query);
        return response()->json(['delays' => $delays->forBookings($query->with(['specialist', 'service'])->orderBy('date')->orderBy('time')->get(), true)]);
    }

    public function specialistIndex(Request $request, DelayIntelligenceService $delays): JsonResponse
    {
        $specialist = $request->user()?->specialist;
        abort_unless($specialist, 403);
        $bookings = Booking::query()->where('specialist_id', $specialist->id)->whereDate('date', '>=', now()->toDateString())
            ->whereNotIn('status', ['cancelled', 'completed', 'no_show'])->with(['specialist', 'service'])->orderBy('date')->orderBy('time')->get();
        return response()->json(['delays' => $delays->forBookings($bookings, true)]);
    }

    public function customerIndex(Request $request, DelayIntelligenceService $delays): JsonResponse
    {
        $principal = auth('portal')->user() ?: $request->user();
        $customerId = $principal instanceof PortalAccount ? $principal->customer_id : $principal?->customer_id;
        abort_unless($customerId, 403);
        $bookings = Booking::query()->where('customer_id', $customerId)->whereDate('date', '>=', now()->toDateString())
            ->whereNotIn('status', ['cancelled', 'completed', 'no_show'])->with(['specialist', 'service'])->orderBy('date')->orderBy('time')->get();
        return response()->json(['delays' => $delays->forBookings($bookings, true)]);
    }

    public function wait(Request $request, string $bookingId, DelayIntelligenceService $delays): JsonResponse
    {
        $data = $request->validate(['reason' => 'nullable|string|max:500']);
        $principal = auth('portal')->user() ?: $request->user();
        $customerId = $principal instanceof PortalAccount ? $principal->customer_id : $principal?->customer_id;
        $booking = Booking::query()->findOrFail($bookingId);
        if ($customerId) {
            abort_unless((string) $booking->customer_id === (string) $customerId, 404);
            $actorType = 'customer'; $actorId = (string) $customerId;
        } else {
            $providerId = $request->attributes->get('provider_id') ?: $request->user()?->currentProvider()?->id;
            abort_unless($providerId && (string) $booking->provider_id === (string) $providerId, 404);
            $scoped = Booking::query()->whereKey($booking->id)->where('provider_id', $providerId);
            EmployeeWorkScope::forProvider((string) $providerId, (string) $request->user()->id)->applyToBookingsQuery($scoped);
            abort_unless($scoped->exists(), 404);
            $actorType = 'staff'; $actorId = (string) $request->user()->id;
        }
        $activity = $delays->wait($booking, $actorType, $actorId, $data['reason'] ?? null);
        return response()->json(['message' => 'Reservation retained; the customer will wait.', 'activity' => $activity]);
    }

    public function options(Request $request, string $bookingId, DelayIntelligenceService $delays): JsonResponse
    {
        [$booking, $customerId] = $this->authorizedBooking($request, $bookingId);
        $isCustomer = $customerId !== null;
        return response()->json(['options' => $delays->options($booking, !$isCustomer)]);
    }

    public function resolve(Request $request, string $bookingId, DelayIntelligenceService $delays): JsonResponse
    {
        [$booking, $customerId] = $this->authorizedBooking($request, $bookingId);
        abort_if($customerId !== null, 403, 'Customer rescheduling uses the existing portal workflow.');
        $data = $request->validate([
            'action' => 'required|in:switch_professional,reschedule',
            'specialist_id' => 'required_if:action,switch_professional|nullable|uuid',
            'date' => 'required_if:action,reschedule|nullable|date|after_or_equal:today',
            'time' => 'required_if:action,reschedule|nullable|date_format:H:i',
        ]);
        $available = $delays->options($booking, true);
        if ($data['action'] === 'switch_professional') {
            $choice = collect($available['switch_professionals'])->firstWhere('specialist_id', $data['specialist_id']);
            abort_unless($choice, 422, 'That professional is not available for the complete appointment. Refresh and choose another option.');
            $request->merge(['specialist_id' => $choice['specialist_id']]);
        } else {
            $choice = collect($available['reschedule_slots'])->first(fn ($slot) => $slot['date'] === $data['date'] && $slot['time'] === $data['time']);
            abort_unless($choice, 422, 'That appointment time is no longer available. Refresh and choose another time.');
            $request->merge(['date' => $choice['date'], 'time' => $choice['time']]);
        }

        // Reuse the canonical authorized mutation path, which acquires the
        // Specialist advisory lock and rechecks booking conflicts transactionally.
        return app(BookingController::class)->update($request, $booking);
    }

    /** @return array{0: Booking, 1: ?string} */
    private function authorizedBooking(Request $request, string $bookingId): array
    {
        $principal = auth('portal')->user() ?: $request->user();
        $customerId = $principal instanceof PortalAccount ? $principal->customer_id : $principal?->customer_id;
        $booking = Booking::query()->findOrFail($bookingId);
        if ($customerId !== null) {
            abort_unless((string) $booking->customer_id === (string) $customerId, 404);
            return [$booking, (string) $customerId];
        }
        $providerId = $request->attributes->get('provider_id') ?: $request->user()?->currentProvider()?->id;
        abort_unless($providerId && (string) $booking->provider_id === (string) $providerId, 404);
        $scope = Booking::query()->whereKey($booking->id)->where('provider_id', $providerId);
        EmployeeWorkScope::forProvider((string) $providerId, (string) $request->user()->id)->applyToBookingsQuery($scope);
        abort_unless($scope->exists(), 404);
        return [$booking, null];
    }
}
