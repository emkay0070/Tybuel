<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\BookingService;
use App\Models\ProviderBookingConfig;
use App\Models\Service;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class BookingConflictService
{
    /**
     * Acquire PostgreSQL transaction-scoped advisory lock for a specialist
     *
     * @param string $specialistId
     * @param string $providerId
     * @return void
     */
    public function acquireSpecialistLock(string $specialistId, string $providerId): void
    {
        $lockKey = $this->deriveSpecialistLockKey($specialistId, $providerId);
        DB::statement("SELECT pg_advisory_xact_lock(?)", [$lockKey]);
    }

    /**
     * Acquire PostgreSQL transaction-scoped advisory lock for provider-level booking
     *
     * @param string $providerId
     * @return void
     */
    public function acquireProviderLock(string $providerId): void
    {
        $lockKey = $this->deriveProviderLockKey($providerId);
        DB::statement("SELECT pg_advisory_xact_lock(?)", [$lockKey]);
    }

    /**
     * Acquire PostgreSQL transaction-scoped advisory lock for a resource
     *
     * @param string $resourceId
     * @return void
     */
    public function acquireResourceLock(string $resourceId): void
    {
        $lockKey = $this->deriveResourceLockKey($resourceId);
        DB::statement("SELECT pg_advisory_xact_lock(?)", [$lockKey]);
    }

    /**
     * Acquire multiple resource locks in deterministic order
     *
     * @param array $resourceIds
     * @return void
     */
    public function acquireResourceLocks(array $resourceIds): void
    {
        // Sort by resource_id for deterministic ordering
        sort($resourceIds);
        
        foreach ($resourceIds as $resourceId) {
            $this->acquireResourceLock($resourceId);
        }
    }

    /**
     * Derive lock key for specialist using PostgreSQL hashtextextended
     *
     * @param string $specialistId
     * @param string $providerId
     * @return int
     */
    private function deriveSpecialistLockKey(string $specialistId, string $providerId): int
    {
        // Lock the global professional identity across every workplace.
        $identity = "specialist:{$specialistId}";

        // Use PostgreSQL hashtextextended for stable 64-bit hash
        // Fixed seed of 0 for consistent hashing
        $result = DB::selectOne("SELECT hashtextextended(?, 0) as hash", [$identity]);
        return (int) $result->hash;
    }

    /**
     * Derive lock key for provider-level booking
     *
     * @param string $providerId
     * @return int
     */
    private function deriveProviderLockKey(string $providerId): int
    {
        // Use namespaced identity: provider:<UUID>
        $identity = "provider:{$providerId}";

        // Use PostgreSQL hashtextextended for stable 64-bit hash
        // Fixed seed of 0 for consistent hashing
        $result = DB::selectOne("SELECT hashtextextended(?, 0) as hash", [$identity]);
        return (int) $result->hash;
    }

    /**
     * Derive lock key for resource
     *
     * @param string $resourceId
     * @return int
     */
    private function deriveResourceLockKey(string $resourceId): int
    {
        // Use namespaced identity: resource:<UUID>
        $identity = "resource:{$resourceId}";

        // Use PostgreSQL hashtextextended for stable 64-bit hash
        // Fixed seed of 0 for consistent hashing
        $result = DB::selectOne("SELECT hashtextextended(?, 0) as hash", [$identity]);
        return (int) $result->hash;
    }

    public function resolveProviderBufferMinutes(?string $providerId): int
    {
        if (!$providerId) {
            return 0;
        }
        $config = ProviderBookingConfig::where('provider_id', $providerId)->first();
        $minutes = $config?->availability_policy['buffer_minutes'] ?? 0;
        return max(0, (int) $minutes);
    }

    /**
     * Calculate occupied interval including buffers
     *
     * @param Carbon $serviceStart
     * @param Carbon $serviceEnd
     * @param Service $service
     * @param object|null $locationServiceOverride
     * @return array ['start' => Carbon, 'end' => Carbon]
     */
    public function calculateOccupiedInterval(
        Carbon $serviceStart,
        Carbon $serviceEnd,
        Service $service,
        ?object $locationServiceOverride = null,
        ?int $providerBufferMinutes = null
    ): array {
        $bufferBefore = $this->getBufferBefore($service, $locationServiceOverride);
        $bufferAfter = $this->getBufferAfter($service, $locationServiceOverride);
        if ($bufferAfter === 0) {
            $fallback = $providerBufferMinutes ?? $this->resolveProviderBufferMinutes($service->provider_id);
            if ($fallback > 0) {
                $bufferAfter = $fallback;
            }
        }
        
        $occupiedStart = $serviceStart->copy()->subMinutes($bufferBefore);
        $occupiedEnd = $serviceEnd->copy()->addMinutes($bufferAfter);
        
        return [
            'start' => $occupiedStart,
            'end' => $occupiedEnd,
        ];
    }

    /**
     * Get buffer before value with location override
     *
     * @param Service $service
     * @param object|null $locationServiceOverride
     * @return int
     */
    private function getBufferBefore(Service $service, ?object $locationServiceOverride = null): int
    {
        return $locationServiceOverride?->buffer_before_override
            ?? $service->buffer_before
            ?? 0;
    }

    /**
     * Get buffer after value with location override
     *
     * @param Service $service
     * @param object|null $locationServiceOverride
     * @return int
     */
    private function getBufferAfter(Service $service, ?object $locationServiceOverride = null): int
    {
        return $locationServiceOverride?->buffer_after_override
            ?? $service->buffer_after
            ?? 0;
    }

    /**
     * Determine if a booking currently reserves time (lifecycle-aware)
     *
     * @param Booking $booking
     * @return bool
     */
    public function bookingReservesTime(Booking $booking): bool
    {
        // Check status
        if (!in_array($booking->status, ['confirmed', 'pending', 'reserved', 'pending_payment', 'arrived', 'waiting', 'in_progress'])) {
            return false;
        }
        
        // For reserved status, check if hold is still valid
        if ($booking->status === 'reserved') {
            if ($booking->slot_locked_until && $booking->slot_locked_until < now()) {
                return false; // Expired hold, does not reserve time
            }
        }
        
        return true;
    }

    /**
     * Detect interval conflicts including legacy bookings
     *
     * FLOW-01: professional occupancy follows the GLOBAL specialist identity,
     * not the location or provider of a single workplace. A professional who
     * is expected to remain occupied until 10:50 is not available for an
     * overlapping appointment at another location or provider either. The
     * $locationId argument is retained for call-site compatibility; the
     * professional's own reserved intervals are never narrowed by it.
     * Tenant visibility remains bounded by row-level security.
     *
     * @param string $specialistId
     * @param string|null $locationId Retained for compatibility (see above)
     * @param Carbon $occupiedStart
     * @param Carbon $occupiedEnd
     * @param string|null $excludeBookingId
     * @return bool
     */
    public function hasIntervalConflict(
        string $specialistId,
        ?string $locationId,
        Carbon $occupiedStart,
        Carbon $occupiedEnd,
        ?string $excludeBookingId = null,
        ?string $providerId = null
    ): bool {
        $providerId ??= $locationId
            ? \App\Models\Location::whereKey($locationId)->value('provider_id')
            : \App\Models\SpecialistAssignment::where('specialist_id', $specialistId)
                ->eligible()->value('provider_id');
        if (!$providerId || $this->hasGlobalSpecialistConflict($providerId, $specialistId, $occupiedStart, $occupiedEnd, $excludeBookingId)) {
            return true;
        }

        // Get all bookings for this specialist that reserve time
        $query = Booking::where('specialist_id', $specialistId)
            ->whereIn('status', ['confirmed', 'pending', 'reserved', 'pending_payment', 'arrived', 'waiting', 'in_progress', 'completed'])
            ->where(function ($q) {
                // Lifecycle-aware check for reserved status
                $q->where('status', '!=', 'reserved')
                  ->orWhereNull('slot_locked_until')
                  ->orWhere('slot_locked_until', '>', now());
            });

        if ($excludeBookingId) {
            $query->where('id', '!=', $excludeBookingId);
        }

        $bookings = $query->with(['bookingServices.service', 'service'])->get();
        $lines = $bookings->flatMap(fn (Booking $booking) => $booking->bookingServices->map(
            fn (BookingService $line) => $line->setRelation('booking', $booking)
        ));
        $projections = app(ServiceQueueProjectionService::class)->project($lines);

        foreach ($projections as $projection) {
            if ($this->intervalsOverlap(
                $occupiedStart,
                $occupiedEnd,
                $projection['occupied_start'],
                $projection['occupied_finish']
            )) {
                return true;
            }
        }

        return false;
    }

    /** Boolean-only cross-organization check. No booking details leave the database. */
    public function hasGlobalSpecialistConflict(
        string $providerId,
        string $specialistId,
        Carbon $start,
        Carbon $end,
        ?string $excludeBookingId = null
    ): bool {
        $format = fn (Carbon $time) => $time->copy()->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
        $row = DB::selectOne(
            'SELECT public.specialist_occupancy_conflicts(?::uuid, ?::uuid, ?::timestamp, ?::timestamp, ?::timestamp, ?::integer, ?::uuid) AS conflict',
            [$providerId, $specialistId, $format($start), $format($end), $format(Carbon::now()),
                app(SessionOccupancyService::class)->overtimeWindowMinutes(), $excludeBookingId]
        );
        return (bool) $row->conflict;
    }

    /**
     * Calculate occupied interval for a booking (handles both new and legacy)
     *
     * FLOW-01: the per-line end comes from the canonical occupancy resolver —
     * an active session occupies until its (possibly revised) expected finish
     * or the bounded overtime window, and a completed / early-terminated
     * session releases the unused part of its original reservation. Buffers
     * are applied on top exactly as before, so occupancy is never
     * double-counted.
     *
     * @param Booking $booking
     * @return array ['start' => Carbon, 'end' => Carbon]
     */
    public function calculateBookingOccupiedInterval(Booking $booking): array
    {
        $service = $booking->service;
        $occupancy = app(\App\Services\SessionOccupancyService::class);

        if ($booking->bookingServices->isNotEmpty()) {
            $providerBuffer = $this->resolveProviderBufferMinutes($booking->provider_id);
            $intervals = $booking->bookingServices->sortBy('start_time')->values()->map(function ($row,$i) use ($booking, $providerBuffer, $occupancy) {
                $line = $booking->payment_snapshot['service_lines'][$i] ?? [];
                $bufferAfter = (int) ($line['buffer_after'] ?? $row->service?->buffer_after ?? 0);
                if ($bufferAfter === 0 && $providerBuffer > 0) {
                    $bufferAfter = $providerBuffer;
                }
                $startTime = $row->start_time;
                $endTime = $row->end_time;
                if (!$startTime || !$endTime || $endTime->lte($startTime)) {
                    $startTime ??= Carbon::parse($booking->date)->setTimeFromTimeString($booking->time);
                    $authoritativeEnd = $row->session_status === 'completed'
                        ? $row->actual_end_at
                        : ($row->session_status === 'in_progress' ? $occupancy->occupancyEnd($row) : null);
                    if ($authoritativeEnd) {
                        return [
                            'start' => $startTime->copy()->subMinutes($line['buffer_before'] ?? $row->service?->buffer_before ?? 0),
                            'end' => $authoritativeEnd->copy()->addMinutes($bufferAfter),
                        ];
                    }
                    return [
                        'start' => $startTime->copy()->subMinutes($line['buffer_before'] ?? $row->service?->buffer_before ?? 0),
                        'end' => Carbon::create(9999, 12, 31, 23, 59, 59, 'UTC'),
                    ];
                } else {
                    // Authoritative session occupancy (revised estimate,
                    // overtime safeguard, or released actual end).
                    $sessionEnd = $occupancy->occupancyEnd($row);
                    if ($sessionEnd) {
                        $endTime = $row->session_status === 'completed'
                            ? $sessionEnd
                            : ($sessionEnd->gt($endTime) ? $sessionEnd : $endTime);
                    }
                }
                return [
                    'start'=>$startTime->copy()->subMinutes($line['buffer_before'] ?? $row->service?->buffer_before ?? 0),
                    'end'=>$endTime->copy()->addMinutes($bufferAfter),
                ];
            });
            return ['start'=>$intervals->min('start'),'end'=>$intervals->max('end')];
        } else {
            // A legacy row can only release capacity when it has a persisted
            // interval. The mutable service catalogue is not historical data.
            $serviceStart = $booking->start_time
                ? Carbon::parse($booking->start_time)
                : Carbon::parse(Carbon::parse($booking->date)->toDateString().' '.$booking->time);
            $serviceEnd = $booking->end_time ? Carbon::parse($booking->end_time) : null;
            if (!$serviceEnd || $serviceEnd->lte($serviceStart)) {
                return [
                    'start' => $serviceStart,
                    'end' => Carbon::create(9999, 12, 31, 23, 59, 59, 'UTC'),
                ];
            }
        }

        return $this->calculateOccupiedInterval($serviceStart, $serviceEnd, $service);
    }

    /**
     * Check if two time intervals overlap
     *
     * @param Carbon $start1
     * @param Carbon $end1
     * @param Carbon $start2
     * @param Carbon $end2
     * @return bool
     */
    private function intervalsOverlap(Carbon $start1, Carbon $end1, Carbon $start2, Carbon $end2): bool
    {
        return $start1->lt($end2) && $end1->gt($start2);
    }

    /**
     * Detect interval conflicts for provider-level bookings (no specialist)
     *
     * @param string $providerId
     * @param string|null $locationId
     * @param Carbon $occupiedStart
     * @param Carbon $occupiedEnd
     * @param string|null $excludeBookingId
     * @return bool
     */
    public function hasProviderLevelConflict(
        string $providerId,
        ?string $locationId,
        Carbon $occupiedStart,
        Carbon $occupiedEnd,
        ?string $excludeBookingId = null
    ): bool {
        $query = Booking::where('provider_id', $providerId)
            ->whereNull('specialist_id')
            ->whereIn('status', ['confirmed', 'pending', 'reserved', 'pending_payment', 'arrived', 'waiting', 'in_progress'])
            ->where(function ($q) {
                $q->where('status', '!=', 'reserved')
                  ->orWhereNull('slot_locked_until')
                  ->orWhere('slot_locked_until', '>', now());
            });
        
        if ($locationId) {
            $query->where('location_id', $locationId);
        }
        
        if ($excludeBookingId) {
            $query->where('id', '!=', $excludeBookingId);
        }
        
        foreach ($query->with(['bookingServices.service','service'])->get() as $booking) {
            $interval = $this->calculateBookingOccupiedInterval($booking);
            if ($this->intervalsOverlap($occupiedStart,$occupiedEnd,$interval['start'],$interval['end'])) return true;
        }
        return false;

    }
}
