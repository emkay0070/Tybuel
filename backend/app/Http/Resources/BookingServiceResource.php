<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Carbon\Carbon;

class BookingServiceResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $expectedEndAt = $this->calculateExpectedEndAt();
        $overrun = $this->calculateOverrun($expectedEndAt);
        $projection = app(\App\Services\ServiceQueueProjectionService::class)->forLine($this->resource);

        return [
            'id' => $this->id,
            'booking_id' => $this->booking_id,
            'service_id' => $this->service_id,
            // ORIGINAL RESERVATION — the persisted booked interval. Immutable
            // history: never rewritten when a professional revises an estimate.
            'start_time' => $this->start_time,
            'end_time' => $this->end_time,
            'session_status' => $this->session_status,
            // ACTUAL OCCUPANCY — persisted real execution timestamps.
            'started_at' => $this->started_at,
            'actual_end_at' => $this->actual_end_at,
            'cancelled_at' => $this->cancelled_at,
            // EXPECTED OCCUPANCY — canonical current estimate (revised when a
            // revision exists, otherwise actual start + booked duration).
            'expected_end_at' => $expectedEndAt,
            'expected_finish_at' => $expectedEndAt,
            'estimate_revised' => $this->expected_finish_revised_at !== null,
            'estimate_revised_at' => $this->castTimestamp($this->expected_finish_revised_at),
            // Derived session state: the estimate has passed while the session
            // is still running. Never persisted, never a lifecycle transition.
            'overtime' => $this->isOvertime($expectedEndAt),
            'overrun' => $overrun,
            // Derived queue forecast. Original and actual timestamps above
            // remain the immutable reservation and execution record.
            'queue_projection' => $projection ? [
                'original_start' => $projection['original_start']?->toIso8601String(),
                'original_finish' => $projection['original_finish']?->toIso8601String(),
                'projected_start' => $projection['projected_start']->toIso8601String(),
                'projected_finish' => $projection['projected_finish']->toIso8601String(),
                'expected_delay_seconds' => $projection['expected_delay_seconds'],
                'sequence' => $projection['sequence'],
                'arrival_state' => $projection['arrival_state'],
                'uncertain' => $projection['uncertain'],
            ] : null,
        ];
    }

    /**
     * Normalize an incoming timestamp attribute to ISO-8601.
     */
    private function castTimestamp(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return $value instanceof \DateTimeInterface
            ? \Carbon\Carbon::instance($value)->toIso8601String()
            : \Carbon\Carbon::parse($value)->toIso8601String();
    }

    /**
     * Derived overtime condition: the session is still running and its
     * current expected finish has already passed.
     */
    private function isOvertime(?string $expectedEndAt): bool
    {
        if ($this->session_status !== 'in_progress' || !$expectedEndAt || $this->actual_end_at) {
            return false;
        }

        return \Carbon\Carbon::parse($expectedEndAt)->lt(\Carbon\Carbon::now());
    }

    /**
     * Canonical expected finish (FLOW-01).
     *
     * An explicitly revised estimate wins; otherwise the actual start plus
     * the ORIGINALLY BOOKED service-line duration. Never derived from the
     * mutable service catalogue or current location duration overrides.
     */
    private function calculateExpectedEndAt(): ?string
    {
        // Cancelled sessions have no expected end time
        if ($this->session_status === 'cancelled') {
            return null;
        }

        if (!$this->started_at) {
            return null;
        }

        $expected = app(\App\Services\SessionOccupancyService::class)
            ->expectedFinish($this->resource);

        return $expected?->toIso8601String();
    }

    /**
     * Calculate overrun based on session status and timestamps.
     */
    private function calculateOverrun(?string $expectedEndAt): ?string
    {
        // Cancelled sessions have no overrun
        if ($this->session_status === 'cancelled') {
            return null;
        }

        if (!$expectedEndAt) {
            return null;
        }

        $expectedEnd = Carbon::parse($expectedEndAt);

        switch ($this->session_status) {
            case 'scheduled':
                return null;

            case 'in_progress':
                $now = Carbon::now();
                if ($now->gt($expectedEnd)) {
                    return $now->diff($expectedEnd)->format('%H:%I:%S');
                }
                return null;

            case 'completed':
                if ($this->actual_end_at) {
                    $actualEnd = Carbon::parse($this->actual_end_at);
                    if ($actualEnd->gt($expectedEnd)) {
                        return $actualEnd->diff($expectedEnd)->format('%H:%I:%S');
                    }
                }
                return null;

            default:
                return null;
        }
    }
}
