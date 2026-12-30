<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\BookingService as SessionLine;
use Carbon\Carbon;

/**
 * FLOW-01 — canonical Dynamic Service Occupancy resolver.
 *
 * Three distinct, non-interchangeable concepts:
 *
 *   A. ORIGINAL RESERVATION — the persisted booked service-line interval
 *      (`start_time` / `end_time`). Historical and immutable; never derived
 *      from the mutable service catalogue or from current location duration
 *      overrides.
 *
 *   B. EXPECTED OCCUPANCY — the currently estimated professional release
 *      time: an explicitly revised `expected_finish_at` when present,
 *      otherwise the actual start plus the ORIGINALLY BOOKED service
 *      duration. An estimate, never a guarantee.
 *
 *   C. ACTUAL OCCUPANCY — the persisted `started_at` / `actual_end_at`.
 *      Elapsed time derives from `started_at` and never resets when an
 *      estimate is revised.
 *
 * While an active session has passed its expected finish it is in OVERTIME:
 * the release time is unknown, so availability applies a bounded, rolling
 * uncertainty window (`flow.overtime_uncertainty_window_minutes`). That
 * window is a derived safeguard only — it is never persisted and never
 * presented as an expected finish.
 */
class SessionOccupancyService
{
    /** Defensive floor so a malformed line can never block for zero minutes. */
    private const MIN_BOOKED_MINUTES = 1;

    /**
     * Rolling uncertainty window (minutes) applied while a session is in
     * overtime. Centrally configured in config/flow.php.
     */
    public function overtimeWindowMinutes(): int
    {
        return max(1, (int) config('flow.overtime_uncertainty_window_minutes', 60));
    }

    /**
     * A. Originally booked service duration, taken from the PERSISTED line
     * interval. An unusable interval has no reliable historical duration.
     */
    public function bookedDurationMinutes(SessionLine $line): ?int
    {
        if ($line->start_time && $line->end_time && $line->end_time->gt($line->start_time)) {
            return max(self::MIN_BOOKED_MINUTES, (int) round($line->start_time->diffInMinutes($line->end_time)));
        }

        return null;
    }

    /**
     * B. Current expected finish: the revised estimate when one exists,
     * otherwise actual start + originally booked duration.
     *
     * Returns null when the session has no start (nothing is expected yet)
     * or was cancelled (no expected finish is published).
     */
    public function expectedFinish(SessionLine $line, ?Carbon $now = null): ?Carbon
    {
        if ($line->session_status === 'cancelled') {
            return null;
        }

        if (!$line->started_at) {
            return null;
        }

        if ($line->expected_finish_at) {
            return $line->expected_finish_at;
        }

        $duration = $this->bookedDurationMinutes($line);
        return $duration === null ? null : $line->started_at->copy()->addMinutes($duration);
    }

    /**
     * Whether the active session has passed its expected finish.
     */
    public function isOvertime(SessionLine $line, ?Carbon $now = null): bool
    {
        if ($line->session_status !== 'in_progress' || $line->actual_end_at !== null) {
            return false;
        }

        $expected = $this->expectedFinish($line, $now);
        if (!$expected) {
            return false;
        }

        return $expected->lt($now ?? Carbon::now());
    }

    /**
     * Authoritative occupancy end of a session line, WITHOUT buffers.
     *
     *  - in progress → max(original reservation, expected finish); once the
     *    expected finish passes, `now + overtime window` (bounded, rolling).
     *  - completed   → the REAL end (completion / early termination releases
     *    the unused part of the originally reserved interval; the reservation
     *    itself stays historical).
     *  - otherwise   → the original reservation (scheduled, cancelled).
     *
     * Callers layer the already-existing service/provider buffers on top and
     * take the max with the original reservation where appropriate, so
     * occupancy is never double-counted.
     */
    public function occupancyEnd(SessionLine $line, ?Carbon $now = null): ?Carbon
    {
        $now ??= Carbon::now();

        switch ($line->session_status) {
            case 'in_progress':
                return $this->activeOccupancyEnd($line, $now);

            case 'completed':
                if ($line->actual_end_at) {
                    return $line->actual_end_at;
                }
                if ($line->start_time && $line->end_time && $line->end_time->gt($line->start_time)) {
                    return $line->end_time;
                }
                return Carbon::create(9999, 12, 31, 23, 59, 59, 'UTC');

            default:
                if ($line->start_time && $line->end_time && $line->end_time->gt($line->start_time)) {
                    return $line->end_time;
                }

                // Without an authoritative persisted interval, retain the
                // professional's capacity until an operator repairs the row.
                return Carbon::create(9999, 12, 31, 23, 59, 59, 'UTC');
        }
    }

    /**
     * Occupancy end of a running session: deterministic until the estimate
     * passes, then the bounded rolling uncertainty safeguard.
     */
    private function activeOccupancyEnd(SessionLine $line, Carbon $now): ?Carbon
    {
        $expected = $this->expectedFinish($line, $now);
        if (!$expected) {
            // Unknown historical duration cannot safely release an active line.
            return Carbon::create(9999, 12, 31, 23, 59, 59, 'UTC');
        }

        $candidates = array_values(array_filter([
            $line->end_time,
            $expected,
        ]));

        if ($candidates === []) {
            return null;
        }

        $base = $candidates[0]->copy();
        foreach ($candidates as $candidate) {
            if ($candidate->gt($base)) {
                $base = $candidate->copy();
            }
        }

        if ($base->gt($now)) {
            return $base;
        }

        // OVERTIME: the actual release time is unknown. Do not advertise
        // immediate availability, do not invent a guaranteed finish, and do
        // not block indefinitely — bound the occupancy to a rolling window.
        $window = $now->copy()->addMinutes($this->overtimeWindowMinutes());

        return $window->gt($base) ? $window : $base;
    }
}
