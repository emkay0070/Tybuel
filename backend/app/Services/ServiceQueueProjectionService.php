<?php

namespace App\Services;

use App\Models\BookingService as ServiceLine;
use Carbon\Carbon;

/**
 * Derived, read-only projection of one Specialist's service queue.
 *
 * Original reservation timestamps are inputs only. The projection is rebuilt
 * from current session state each time so estimate revisions, completion,
 * cancellation and early termination take effect without forecast writes.
 */
class ServiceQueueProjectionService
{
    private const ELIGIBLE_BOOKING_STATUSES = [
        'confirmed', 'pending', 'reserved', 'pending_payment', 'arrived', 'waiting', 'in_progress', 'completed',
    ];

    /** @return array<string, array<string, mixed>> keyed by service-line ID */
    public function project(iterable $lines, ?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        $occupancy = app(SessionOccupancyService::class);
        $rows = collect($lines)->filter(fn ($line) => $line instanceof ServiceLine && $line->booking)
            ->filter(fn (ServiceLine $line) => in_array($line->booking->status, self::ELIGIBLE_BOOKING_STATUSES, true))
            ->reject(fn (ServiceLine $line) => $line->session_status === 'cancelled')
            ->sort(function (ServiceLine $a, ServiceLine $b) {
                $aStart = $a->start_time?->getTimestamp() ?? Carbon::parse($a->booking->date->toDateString().' '.$a->booking->time)->getTimestamp();
                $bStart = $b->start_time?->getTimestamp() ?? Carbon::parse($b->booking->date->toDateString().' '.$b->booking->time)->getTimestamp();
                return ($aStart <=> $bStart) ?: (($a->booking_id <=> $b->booking_id) ?: ($a->id <=> $b->id));
            })->values();

        $projected = [];
        $priorOccupiedEnd = null;
        $priorUncertain = false;
        $sequence = 0;

        foreach ($rows as $line) {
            $booking = $line->booking;
            $originalStart = $line->start_time?->copy();
            $originalEnd = $line->end_time?->copy();
            $bookedMinutes = $occupancy->bookedDurationMinutes($line);
            $invalidReservation = !$originalStart || !$originalEnd || $bookedMinutes === null;
            $uncertain = false;
            $buffers = $this->buffers($line, $booking);
            $before = $buffers['before'];
            $after = $buffers['after'];

            if ($line->session_status === 'in_progress') {
                $projectedStart = $line->started_at?->copy()
                    ?? $originalStart?->copy()
                    ?? Carbon::parse($booking->date->toDateString().' '.$booking->time);
                $projectedFinish = $occupancy->occupancyEnd($line, $now)
                    ?? Carbon::create(9999, 12, 31, 23, 59, 59, 'UTC');
                // A running session's expected finish remains a forecast,
                // including a revised estimate; elapsed execution is distinct.
                $uncertain = true;
            } elseif ($line->session_status === 'completed') {
                $projectedStart = $line->started_at?->copy()
                    ?? $originalStart?->copy()
                    ?? Carbon::parse($booking->date->toDateString().' '.$booking->time);
                if ($line->actual_end_at) {
                    $projectedFinish = $line->actual_end_at->copy();
                } elseif (!$invalidReservation) {
                    $projectedFinish = $originalEnd->copy();
                } else {
                    // A missing actual end plus invalid booked interval cannot
                    // safely release capacity; mutable catalogue duration is
                    // never used to fill the historical gap.
                    $projectedFinish = Carbon::create(9999, 12, 31, 23, 59, 59, 'UTC');
                    $uncertain = true;
                }
            } elseif ($invalidReservation) {
                // Missing historical duration must retain capacity. Never use
                // the mutable catalogue to invent a finish.
                $projectedStart = $originalStart ?? Carbon::parse($booking->date->toDateString().' '.$booking->time);
                $projectedFinish = Carbon::create(9999, 12, 31, 23, 59, 59, 'UTC');
                $uncertain = true;
            } else {
                $projectedStart = $originalStart->copy();
                if ($priorOccupiedEnd && $priorOccupiedEnd->gt($projectedStart->copy()->subMinutes($before))) {
                    $projectedStart = $priorOccupiedEnd->copy()->addMinutes($before);
                }
                $projectedFinish = $projectedStart->copy()->addMinutes($bookedMinutes);
                $uncertain = $uncertain || $priorUncertain;
            }

            $occupiedStart = $projectedStart->copy()->subMinutes($before);
            $occupiedEnd = $projectedFinish->copy()->addMinutes($after);
            $delay = $originalStart && $projectedStart->gt($originalStart)
                ? (int) $originalStart->diffInSeconds($projectedStart)
                : 0;
            $sequence++;

            $projected[$line->id] = [
                'booking_id' => $booking->id,
                'service_line_id' => $line->id,
                'sequence' => $sequence,
                'original_start' => $originalStart,
                'original_finish' => $originalEnd,
                'projected_start' => $projectedStart,
                'projected_finish' => $projectedFinish,
                'occupied_start' => $occupiedStart,
                'occupied_finish' => $occupiedEnd,
                'expected_delay_seconds' => $delay,
                'arrival_state' => $this->arrivalState($booking),
                'uncertain' => $uncertain,
                'session_status' => $line->session_status,
            ];

            if (!$priorOccupiedEnd || $occupiedEnd->gt($priorOccupiedEnd)) {
                $priorOccupiedEnd = $occupiedEnd;
            }
            $priorUncertain = $priorUncertain || $uncertain;
        }

        return $projected;
    }

    /** Project the RLS-visible queue for an authorized booking's date. */
    public function forLine(ServiceLine $line, ?Carbon $now = null): ?array
    {
        $line->loadMissing('booking');
        $booking = $line->booking;
        if (!$booking?->specialist_id) {
            return null;
        }

        $load = fn () => ServiceLine::with(['booking', 'service'])
            ->whereHas('booking', fn ($q) => $q->where('specialist_id', $booking->specialist_id)
                ->whereDate('date', $booking->date)
                ->whereIn('status', self::ELIGIBLE_BOOKING_STATUSES))
            ->get();

        $org = null;
        try {
            $org = \DB::selectOne("SELECT NULLIF(current_setting('app.current_organization_id', true), '') AS org_id")?->org_id;
        } catch (\Throwable) {
            // A non-PostgreSQL unit-test connection needs no tenant switch.
        }

        if (!$org && $booking->provider?->organization_id) {
            $lines = \App\Support\RlsContext::run($booking->provider->organization_id, $load);
        } else {
            $lines = $load();
        }

        return $this->project($lines, $now)[$line->id] ?? null;
    }

    private function buffers(ServiceLine $line, $booking): array
    {
        $service = $line->service;
        $before = (int) ($service?->buffer_before ?? 0);
        $after = (int) ($service?->buffer_after ?? 0);

        if ($service && $booking->location_id) {
            $location = $booking->relationLoaded('location')
                ? $booking->location
                : \App\Models\Location::find($booking->location_id);
            if ($location) {
                $resolved = (new LocationServiceCatalogResolver())->queryAllServices($location)
                    ->where('services.id', $service->id)->first();
                $before = (int) ($resolved?->pivot_buffer_before_override ?? $before);
                $after = (int) ($resolved?->pivot_buffer_after_override ?? $after);
            }
        }

        $snapshot = $booking->payment_snapshot['service_lines'] ?? [];
        foreach ($snapshot as $item) {
            if (($item['booking_service_id'] ?? null) === $line->id || ($item['service_id'] ?? null) === $line->service_id) {
                $before = (int) ($item['buffer_before'] ?? $before);
                $after = (int) ($item['buffer_after'] ?? $after);
                break;
            }
        }

        if ($after === 0) {
            $after = app(BookingConflictService::class)->resolveProviderBufferMinutes($booking->provider_id);
        }

        return ['before' => max(0, $before), 'after' => max(0, $after)];
    }

    private function arrivalState($booking): string
    {
        if ($booking->status === 'waiting' || $booking->waiting_since) {
            return 'waiting';
        }
        if ($booking->status === 'arrived' || $booking->arrived_at) {
            return 'arrived';
        }
        return 'expected_later';
    }
}
