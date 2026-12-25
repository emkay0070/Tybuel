<?php

namespace App\Console\Commands;

use App\Models\Booking;
use App\Models\BookingActivity;
use App\Services\TimezoneResolverService;
use App\Support\RlsContext;
use App\Support\TenantBootstrap;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Mark bookings as no-show when the grace period has elapsed without a session started.
 *
 * This command replaces the frontend-poll-dependent no-show detection previously
 * handled by Specialist Portal (appointmentsNeedingAttention). It runs server-side
 * on a schedule, so no open browser is required.
 *
 * Rules preserved from the legacy detection:
 *   - Grace period: 15 minutes after the scheduled time (default; same
 *     DEFAULT_GRACE_PERIOD_MINUTES as ProcessBookingTimeStates).
 *   - Never mark a booking that has any started session.
 *   - Only un-resolved, non-terminal bookings are candidates.
 *   - Scheduled time is evaluated in the business timezone (canonical
 *     TimezoneResolverService), not the server clock.
 *
 * PSI-04 architecture (two-role, RLS-safe):
 *   - Tenant discovery is a privileged, pre-tenant operation. Candidate bookings
 *     are discovered across all organizations on the administration connection
 *     (BYPASSRLS) via TenantBootstrap::connectionName(), because the runtime role
 *     (tybuel_app, NOBYPASSRLS) can only see rows once app.current_organization_id
 *     is set — which requires knowing the tenant first.
 *   - Candidates are grouped by organization_id and each organization is
 *     processed through RlsContext::run(), so *every* read and mutation executes
 *     on the runtime NOBYPASSRLS connection under the tenant's RLS context.
 *   - Eligibility is re-validated inside the transaction (status, operational
 *     state, started sessions, grace period) and the booking row is locked, so a
 *     concurrent worker or the legacy endpoint can never double-process a booking.
 *   - Released capacity: remaining service lines are cancelled (with actor
 *     attribution), the availability cache is invalidated, and the cancelled
 *     lines / no-show booking become recovery sources for SlotRecoveryService.
 */
class MarkNoShows extends Command
{
    protected $signature = 'bookings:mark-no-shows';
    protected $description = 'Mark past-grace-period bookings as no-show (server-side, no browser dependency)';

    private const DEFAULT_GRACE_PERIOD_MINUTES = 15;

    public function handle(): int
    {
        $this->info('Marking no-shows...');

        $timezoneResolver = app(TimezoneResolverService::class);
        $graceMinutes = $this->getGracePeriodMinutes();

        // ---------------------------------------------------------------------
        // Privileged (pre-tenant) discovery on the administration connection.
        //
        // Bookings carry provider_id; providers carry organization_id. The join
        // runs on the BYPASSRLS connection so candidates across every
        // organization are visible before any RLS context exists. This is the
        // ONLY privileged step — all subsequent work is tenant-scoped.
        //
        // The date window is widened by one day so bookings whose *business*
        // date is ahead of the server clock (eastern timezones) are not missed;
        // each booking is re-checked in its business timezone below.
        // ---------------------------------------------------------------------
        $candidates = Booking::on(TenantBootstrap::connectionName())
            ->join('providers', 'providers.id', '=', 'bookings.provider_id')
            ->whereIn('bookings.status', ['confirmed', 'pending'])
            ->where(function ($query) {
                $query->whereNull('bookings.operational_state')
                    ->orWhere('bookings.operational_state', '!=', 'resolved');
            })
            ->whereDate('bookings.date', '<=', Carbon::now()->addDay()->toDateString())
            ->select([
                'bookings.id',
                'bookings.provider_id',
                'bookings.date',
                'bookings.time',
                'providers.organization_id',
            ])
            ->get();

        $marked = 0;
        $skipped = 0;

        // ---------------------------------------------------------------------
        // Per-organization execution under RLS on the runtime NOBYPASSRLS role.
        // ---------------------------------------------------------------------
        foreach ($candidates->groupBy('organization_id') as $organizationId => $organizationCandidates) {
            if ($organizationId === null || $organizationId === '') {
                // A provider without an organization cannot be resolved to a
                // tenant context; skip rather than process outside RLS.
                continue;
            }

            try {
                $result = RlsContext::run((string) $organizationId, function () use ($organizationCandidates, $timezoneResolver, $graceMinutes) {
                    $organizationMarked = 0;
                    $organizationSkipped = 0;

                    foreach ($organizationCandidates as $candidate) {
                        if ($this->processCandidate($candidate->id, $timezoneResolver, $graceMinutes)) {
                            $organizationMarked++;
                        } else {
                            $organizationSkipped++;
                        }
                    }

                    return ['marked' => $organizationMarked, 'skipped' => $organizationSkipped];
                });

                $marked += $result['marked'];
                $skipped += $result['skipped'];
            } catch (\Throwable $e) {
                Log::error('MarkNoShows: failed for organization', [
                    'organization_id' => $organizationId,
                    'error'           => $e->getMessage(),
                ]);
            }
        }

        $this->info("Marked {$marked} no-shows, skipped {$skipped} (within grace, active session, or not transitionable).");

        return self::SUCCESS;
    }

    /**
     * Evaluate a single candidate and mark it when eligible.
     *
     * Runs inside RlsContext::run, so all reads use the runtime NOBYPASSRLS
     * connection scoped to the owning organization.
     *
     * @return bool True when the booking was marked as no-show.
     */
    private function processCandidate(string $bookingId, TimezoneResolverService $timezoneResolver, int $graceMinutes): bool
    {
        $booking = Booking::with(['location', 'provider', 'bookingServices'])->find($bookingId);

        if (!$booking) {
            return false;
        }

        $timezone = $timezoneResolver->resolveBusinessTimezone($booking);

        // REG-01: the appointment must already have started AND its grace window
        // must have fully elapsed on the AUTHORITATIVE business clock. Resolving
        // both sides of the comparison in the business timezone guarantees a
        // future appointment can never be eligible (now < scheduled <= scheduled+grace).
        if (!$this->isBeyondGrace($booking, $timezone, $graceMinutes)) {
            return false;
        }

        // Never mark a booking that has any started session (matches the legacy
        // `whereDoesntHave(started_at)` rule exactly).
        if ($booking->bookingServices->contains(fn ($line) => $line->started_at !== null)) {
            return false;
        }

        try {
            return $this->markNoShow($bookingId, $timezoneResolver, $graceMinutes);
        } catch (ValidationException $e) {
            // e.g. `pending` cannot transition to no_show in the canonical state
            // machine. The legacy endpoint also failed on these, so the outcome
            // is preserved — just without error spam.
            Log::debug('No-show transition not permitted; skipped', [
                'booking_id' => $bookingId,
                'reason'     => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Mark a single booking as no-show and release its reserved capacity.
     *
     * The row is locked and eligibility is re-validated inside the transaction,
     * so a concurrent scheduler run or the legacy specialist-portal endpoint can
     * never double-process a booking (idempotent re-run).
     *
     * @return bool True when the booking was marked, false when it was already
     *              resolved or is no longer eligible.
     */
    private function markNoShow(string $bookingId, TimezoneResolverService $timezoneResolver, int $graceMinutes): bool
    {
        return DB::transaction(function () use ($bookingId, $timezoneResolver, $graceMinutes) {
            // Lock the row and re-validate: a concurrent scheduler run or the
            // legacy specialist-portal endpoint may have resolved it already.
            $locked = Booking::lockForUpdate()->find($bookingId);

            if (!$locked
                || !in_array($locked->status, ['confirmed', 'pending'], true)
                || $locked->operational_state === 'resolved') {
                return false;
            }

            // Re-check started sessions under the lock.
            if ($locked->bookingServices()->whereNotNull('started_at')->exists()) {
                return false;
            }

            // Re-check eligibility under the lock, in the authoritative business
            // timezone. A reschedule performed between discovery and this lock
            // (the observed failure mode) is therefore re-evaluated here, so a
            // booking moved into the future is never marked as a no-show.
            $timezone = $timezoneResolver->resolveBusinessTimezone($locked);
            if (!$this->isBeyondGrace($locked, $timezone, $graceMinutes)) {
                return false;
            }

            $graceEndsAt = $this->graceEndsAt($locked, $timezone, $graceMinutes);

            // Transition booking to no_show via the authoritative method
            // (canonical state machine + audit-trail activity). Releasing the
            // undelivered service lines (cancel + availability cache
            // invalidation) is canonical lifecycle behaviour performed inside
            // transitionStatus, so the manual specialist-portal path releases
            // capacity identically.
            app(\App\Services\BookingService::class)->transitionStatus(
                $locked,
                'no_show',
                'system',
                null,
                'No-show: grace period elapsed without session start'
            );

            // Record activity for audit trail.
            BookingActivity::create([
                'booking_id' => $locked->id,
                'type' => 'no_show_marked',
                'title' => 'Booking marked as no-show',
                'description' => 'Grace period elapsed without session start',
                'data' => [
                    'scheduled_date' => $locked->date->toDateString(),
                    'scheduled_time' => $locked->time,
                    'grace_ended_at' => $graceEndsAt->toIso8601String(),
                ],
                'actor_type' => 'system',
                'actor_id' => null,
            ]);

            return true;
        });
    }

    /**
     * Resolve the scheduled appointment instant in the authoritative business
     * timezone.
     *
     * `Bookings.date` is cast to a Carbon instance, which must NOT be handed to
     * `Carbon::parse()` together with a timezone argument: for DateTimeInterface
     * input the argument is ignored and the date is interpreted in the model's
     * own timezone. The raw stored date string is therefore combined with the
     * stored time and parsed explicitly in $timezone, so the comparison below is
     * always made against the business clock the appointment was booked in.
     */
    private function resolveScheduledAt(Booking $booking, string $timezone): Carbon
    {
        $rawDate = $booking->getRawOriginal('date');
        $date = $rawDate instanceof \DateTimeInterface
            ? $rawDate->format('Y-m-d')
            : substr((string) $rawDate, 0, 10);

        return Carbon::parse("{$date} {$booking->time}", $timezone);
    }

    /**
     * The instant the grace window closes, in the business timezone.
     */
    private function graceEndsAt(Booking $booking, string $timezone, int $graceMinutes): Carbon
    {
        return $this->resolveScheduledAt($booking, $timezone)->addMinutes($graceMinutes);
    }

    /**
     * True only when the current business time is at or past the end of the
     * grace window. Future appointments (and appointments still inside their
     * grace window) are never eligible.
     */
    private function isBeyondGrace(Booking $booking, string $timezone, int $graceMinutes): bool
    {
        return Carbon::now($timezone)->greaterThanOrEqualTo(
            $this->graceEndsAt($booking, $timezone, $graceMinutes)
        );
    }

    /**
     * Get grace period in minutes.
     * Same default as ProcessBookingTimeStates (legacy rule preserved).
     */
    private function getGracePeriodMinutes(): int
    {
        return self::DEFAULT_GRACE_PERIOD_MINUTES;
    }
}
