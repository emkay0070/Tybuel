<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\BookingActivity;
use App\Models\BookingService as BookingServiceModel;
use App\Models\CustomerPreference;
use App\Models\SpecialistAssignment;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Computes safe, read-only slot recovery recommendations for Pulse.
 *
 * A recommendation only exists when a cancelled service released capacity,
 * the existing availability engine still reports the released start time as
 * available for the released professional, and the next eligible waiting
 * customer (in existing queue order) fits that capacity.
 */
class SlotRecoveryService
{
    public function __construct(
        private AvailabilityEngine $availabilityEngine,
        private BookingConflictService $conflictService,
        private SequentialBooking $sequentialBooking,
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function recommendations(string $providerId, ?string $locationId = null): array
    {
        $today = now()->toDateString();

        $sources = $this->releasedSources($providerId, $locationId, $today);
        if ($sources->isEmpty()) {
            return [];
        }

        $dismissedLineIds = $this->dismissedSourceLineIds($sources);

        $queue = Booking::with(['customer', 'bookingServices.service'])
            ->where('provider_id', $providerId)
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->whereDate('date', $today)
            ->whereIn('status', ['arrived', 'waiting'])
            ->orderByRaw("CASE WHEN status = 'waiting' THEN 1 ELSE 2 END")
            ->orderBy('arrived_at')
            ->orderBy('id')
            ->get();

        if ($queue->isEmpty()) {
            return [];
        }

        $preferences = CustomerPreference::whereIn('customer_id', $queue->pluck('customer_id')->filter()->unique())
            ->get()
            ->keyBy('customer_id');

        $confirmedOtherBookings = Booking::where('provider_id', $providerId)
            ->whereIn('customer_id', $queue->pluck('customer_id')->filter()->unique())
            ->where('status', 'confirmed')
            ->whereDate('date', '>=', $today)
            ->get(['id', 'customer_id'])
            ->groupBy('customer_id');

        $recommendations = [];

        foreach ($sources as $source) {
            /** @var BookingServiceModel $line */
            $line = $source['line'];
            /** @var Booking $sourceBooking */
            $sourceBooking = $source['booking'];

            if (isset($dismissedLineIds[$line->id])) {
                continue;
            }

            $specialist = $sourceBooking->specialist;
            if (!$specialist || $specialist->active === false) {
                continue;
            }

            $sourceLocationId = $sourceBooking->location_id;
            $assignmentEligible = SpecialistAssignment::eligible()
                ->where('provider_id', $providerId)
                ->where('specialist_id', $specialist->id)
                ->when($sourceLocationId, fn ($q) => $q->where(
                    fn ($b) => $b->whereNull('location_id')->orWhere('location_id', $sourceLocationId)
                ))
                ->exists();

            if (!$assignmentEligible) {
                continue;
            }

            [$start, $end, $capacityMinutes] = $this->releasedWindow($line, $sourceBooking);
            if (!$start || !$end || $end->lte(now())) {
                continue;
            }

            foreach ($queue as $candidate) {
                if ($candidate->id === $sourceBooking->id) {
                    continue;
                }
                if ((string) $candidate->location_id !== (string) $sourceLocationId) {
                    continue;
                }
                if ($candidate->bookingServices->isEmpty()) {
                    continue;
                }
                if ($candidate->bookingServices->contains(fn ($r) => $r->session_status !== 'scheduled')) {
                    continue;
                }

                $preference = $preferences->get($candidate->customer_id);
                if ($preference?->preferred_staff_id
                    && (string) $sourceBooking->staff_id !== (string) $preference->preferred_staff_id) {
                    continue;
                }

                $otherConfirmed = $confirmedOtherBookings->get($candidate->customer_id, collect());
                if ($otherConfirmed->contains(fn ($b) => $b->id !== $candidate->id)) {
                    continue;
                }

                $serviceIds = $candidate->bookingServices
                    ->pluck('service_id')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();
                if (!$serviceIds) {
                    continue;
                }

                $allocated = DB::table('specialist_service')
                    ->where('specialist_id', $specialist->id)
                    ->whereIn('service_id', $serviceIds)
                    ->distinct()
                    ->count('service_id');
                if ($allocated !== count($serviceIds)) {
                    continue;
                }

                try {
                    $timing = $this->sequentialBooking->timing(
                        $providerId,
                        $sourceLocationId,
                        $serviceIds,
                        false
                    );
                } catch (\Throwable) {
                    continue;
                }

                $sequence = collect($timing)->map(fn ($row) => [
                    'duration' => (int) ($row['duration'] ?? 0),
                    'before'   => (int) ($row['before'] ?? 0),
                    'after'    => (int) ($row['after'] ?? 0),
                ])->values()->all();
                $requiredMinutes = collect($sequence)->sum(
                    fn ($row) => $row['duration'] + $row['before'] + $row['after']
                );
                if ($requiredMinutes <= 0 || $requiredMinutes > $capacityMinutes) {
                    continue;
                }

                // Recalculate availability through the existing engine at the
                // released time for the candidate's service sequence +
                // professional, excluding the candidate's own waiting booking.
                try {
                    $availability = $this->availabilityEngine->getAvailableSlots(
                        $providerId,
                        $sourceLocationId,
                        $today,
                        $serviceIds[0],
                        $specialist->id,
                        15,
                        $sequence,
                        $candidate->id
                    );
                } catch (\Throwable) {
                    continue;
                }
                if ($availability->isClosed) {
                    continue;
                }

                $targetStart = $start->format('H:i');
                $slot = $availability->slots->first(
                    fn ($s) => substr((string) ($s['start'] ?? $s['time'] ?? ''), 0, 5) === $targetStart
                );
                if (!$slot || empty($slot['available'])) {
                    continue;
                }

                // Subsequent bookings on the same professional must remain
                // untouched: only this candidate's own booking is excluded.
                $conflictStart = Carbon::parse($start->toDateString().' '.$targetStart.':00');
                $conflictEnd = $conflictStart->copy()->addMinutes($requiredMinutes);
                if ($conflictEnd->gt($end)) {
                    continue;
                }
                if ($this->conflictService->hasIntervalConflict(
                    $specialist->id,
                    $sourceLocationId,
                    $conflictStart,
                    $conflictEnd,
                    $candidate->id
                )) {
                    continue;
                }

                $candidateLines = $candidate->bookingServices->sortBy('start_time')->values();
                $serviceLabel = $candidateLines
                    ->map(fn ($r) => $r->service?->name)
                    ->filter()
                    ->unique()
                    ->implode(' + ');
                if ($serviceLabel === '') {
                    $serviceLabel = 'service';
                }
                $customerName = $candidate->customer?->name ?: 'Guest';
                $firstName = explode(' ', trim($customerName))[0] ?: 'Guest';

                $recommendations[] = [
                    'id' => hash('sha256', $line->id.'|'.$candidate->id),
                    'cancelled_booking_id' => $sourceBooking->id,
                    'cancelled_booking_service_id' => $line->id,
                    'candidate_booking_id' => $candidate->id,
                    'date' => $today,
                    'start_time' => $start->format('H:i:s'),
                    'end_time' => $end->format('H:i:s'),
                    'capacity_minutes' => $capacityMinutes,
                    'required_minutes' => $requiredMinutes,
                    'message' => sprintf(
                        '%d minutes available with %s. %s is waiting and their %s fits this slot.',
                        $capacityMinutes,
                        $specialist->name,
                        $firstName,
                        strtolower($serviceLabel)
                    ),
                    'customer' => [
                        'id' => $candidate->customer?->id,
                        'name' => $customerName,
                    ],
                    'service' => [
                        'id' => $serviceIds[0],
                        'name' => $serviceLabel,
                        'duration' => $requiredMinutes,
                    ],
                    'specialist' => [
                        'id' => $specialist->id,
                        'name' => $specialist->name,
                    ],
                    'location_id' => $sourceLocationId,
                    'candidate_status' => $candidate->status,
                ];

                // Only the next eligible waiting customer in queue order is
                // recommended for this released slot.
                break;
            }
        }

        usort($recommendations, fn ($a, $b) => strcmp($a['start_time'], $b['start_time']));

        return $recommendations;
    }

    public function findRecommendation(string $id, string $providerId, ?string $locationId = null): ?array
    {
        foreach ($this->recommendations($providerId, $locationId) as $recommendation) {
            if (hash_equals($recommendation['id'], $id)) {
                return $recommendation;
            }
        }

        return null;
    }

    /**
     * @return Collection<int, array{line: BookingServiceModel, booking: Booking}>
     */
    private function releasedSources(string $providerId, ?string $locationId, string $today): Collection
    {
        $sources = [];

        $cancelledLines = BookingServiceModel::with([
            'booking.bookingServices',
            'booking.customer',
            'booking.specialist',
            'service',
        ])
            ->where('session_status', 'cancelled')
            ->whereNotNull('cancelled_at')
            ->whereHas('booking', function ($q) use ($providerId, $locationId, $today) {
                $q->where('provider_id', $providerId)
                    ->whereDate('date', $today)
                    ->when($locationId, fn ($b) => $b->where('location_id', $locationId));
            })
            ->get();

        foreach ($cancelledLines as $line) {
            if (!$line->booking) {
                continue;
            }
            // PSI-04: partial-delivery semantics are resolved — a cancelled
            // line's window is genuinely released capacity even when a
            // sibling line was delivered. The completed sibling keeps its own
            // window and its financial attribution untouched.
            $sources[$line->id] = ['line' => $line, 'booking' => $line->booking];
        }

        // Cancelling the parent booking directly does not rewrite its service
        // lines; those undelivered scheduled lines are released capacity too.
        $cancelledBookings = Booking::with(['bookingServices.service', 'specialist', 'customer', 'service'])
            ->where('provider_id', $providerId)
            ->whereDate('date', $today)
            ->where('status', 'cancelled')
            ->whereNotNull('cancelled_at')
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->get();

        foreach ($cancelledBookings as $booking) {
            // Never derive recovery capacity from a partially delivered visit.
            if ($booking->bookingServices->contains(fn ($line) => $line->session_status === 'completed')) {
                continue;
            }
            if ($booking->bookingServices->isEmpty()) {
                // Legacy/single-service cancellation without BookingService rows.
                $synthetic = new BookingServiceModel([
                    'booking_id'     => $booking->id,
                    'service_id'     => $booking->service_id,
                    'session_status' => 'cancelled',
                    'cancelled_at'   => $booking->cancelled_at,
                ]);
                $synthetic->id = $booking->id;
                $synthetic->setRelation('service', $booking->service);
                $sources[$synthetic->id] = ['line' => $synthetic, 'booking' => $booking];
                continue;
            }
            foreach ($booking->bookingServices as $line) {
                if (in_array($line->session_status, ['completed', 'cancelled'], true)) {
                    continue;
                }
                if (!isset($sources[$line->id])) {
                    $sources[$line->id] = ['line' => $line, 'booking' => $booking];
                }
            }
        }

        // No-show bookings release their scheduled service lines as recovery capacity.
        // No-shows are system-marked (not customer-initiated cancellations) but the
        // released time slot is equally available for assisted slot recovery.
        $noShowBookings = Booking::with(['bookingServices.service', 'specialist', 'customer', 'service'])
            ->where('provider_id', $providerId)
            ->whereDate('date', $today)
            ->where('status', 'no_show')
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->get();

        foreach ($noShowBookings as $booking) {
            // Never derive recovery capacity from a partially delivered visit.
            if ($booking->bookingServices->contains(fn ($line) => $line->session_status === 'completed')) {
                continue;
            }
            if ($booking->bookingServices->isEmpty()) {
                // Legacy/single-service no-show without BookingService rows.
                $synthetic = new BookingServiceModel([
                    'booking_id'     => $booking->id,
                    'service_id'     => $booking->service_id,
                    'session_status' => 'cancelled',
                    'cancelled_at'   => $booking->cancelled_at ?? now(),
                ]);
                $synthetic->id = $booking->id;
                $synthetic->setRelation('service', $booking->service);
                $sources[$synthetic->id] = ['line' => $synthetic, 'booking' => $booking];
                continue;
            }
            foreach ($booking->bookingServices as $line) {
                if (in_array($line->session_status, ['completed', 'cancelled'], true)) {
                    continue;
                }
                if (!isset($sources[$line->id])) {
                    $sources[$line->id] = ['line' => $line, 'booking' => $booking];
                }
            }
        }

        return collect($sources)->sortByDesc(function ($source) {
            return ($source['line']->cancelled_at ?? $source['booking']->cancelled_at)?->getTimestamp() ?? 0;
        })->values();
    }

    /**
     * @param Collection<int, array{line: BookingServiceModel, booking: Booking}> $sources
     * @return array<string, bool>
     */
    private function dismissedSourceLineIds(Collection $sources): array
    {
        $bookingIds = $sources->pluck('booking.id')->filter()->unique()->values();
        if ($bookingIds->isEmpty()) {
            return [];
        }

        $dismissed = [];
        BookingActivity::whereIn('booking_id', $bookingIds)
            ->where('type', 'recovery_dismissed')
            ->get()
            ->each(function (BookingActivity $activity) use (&$dismissed) {
                $lineId = $activity->data['source_line_id'] ?? null;
                if ($lineId) {
                    $dismissed[$lineId] = true;
                }
            });

        return $dismissed;
    }

    /**
     * @return array{0: ?Carbon, 1: ?Carbon, 2: int}
     */
    private function releasedWindow(BookingServiceModel $line, Booking $booking): array
    {
        $start = $line->start_time
            ? Carbon::parse($line->start_time)
            : Carbon::parse($booking->date->toDateString().' '.$booking->time);
        $end = $line->end_time
            ? Carbon::parse($line->end_time)
            : $start->copy()->addMinutes((int) ($line->service?->duration ?? 30));

        if ($end->lte($start)) {
            return [null, null, 0];
        }

        return [$start, $end, (int) abs($start->diffInMinutes($end))];
    }
}
