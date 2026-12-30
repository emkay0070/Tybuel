<?php

namespace App\Console\Commands;

use App\Models\Booking;
use App\Models\BookingActivity;
use App\Support\RlsContext;
use App\Support\TenantBootstrap;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Mark bookings as no-show when the grace period has elapsed without a
 * session started.
 *
 * This command replaces the frontend-poll-dependent no-show detection
 * previously handled by Specialist Portal (`appointmentsNeedingAttention`).
 * It runs server-side on a schedule, so no open browser is required.
 *
 * Rules preserved from the legacy detection:
 *   - Grace period: 15 minutes after the scheduled time (the same
 *     DEFAULT_GRACE_PERIOD_MINUTES used by ProcessBookingTimeStates).
 *   - Never mark a booking that has any started session.
 *   - Only unresolved, non-terminal bookings are candidates.
 *
 * Execution model (privileged discovery / tenant-scoped runtime, mirroring
 * SubscriptionService::expireDueTrials):
 *   1. `bookings` is FORCE ROW LEVEL SECURITY protected, so the runtime role
 *      (tybuel_app, NOBYPASSRLS) cannot see any row without an
 *      app.current_organization_id. Discovery is therefore a cross-tenant,
 *      pre-tenant operation performed on the sanctioned privileged
 *      administration connection (TenantBootstrap).
 *   2. Each candidate is then executed inside its own Organization's RLS
 *      context (RlsContext::run) on the runtime connection, so every read,
 *      write and WITH CHECK clause is scoped to the owning tenant — tenant
 *      isolation is never weakened by the sweep.
 *
 * Safety:
 *   - The scheduled time is evaluated in the business timezone (canonical
 *     TimezoneResolverService), not the server clock.
 *   - Idempotent and concurrency-safe: the booking row is locked and
 *     re-validated inside the tenant-scoped transaction, so a concurrent
 *     worker or a legacy endpoint call can never double-process a booking.
 *   - Released capacity: remaining service lines are cancelled with actor
 *     attribution, the availability cache is invalidated, and the cancelled
 *     lines become recovery sources for SlotRecoveryService (assisted slot
 *     recovery).
 *   - No financial side effects: no-show marking never issues refunds and
 *     never recognizes revenue for undelivered services.
 */
class MarkNoShows extends Command
{
    protected $signature = 'bookings:mark-no-shows';
    protected $description = 'Mark past-grace-period bookings as no-show (server-side, no browser dependency)';

    private const DEFAULT_GRACE_PERIOD_MINUTES = 15;

    /**
     * Operational states that are terminal for time-state processing.
     */
    private const EXCLUDED_OPERATIONAL_STATES = ['resolved'];

    public function handle(): int
    {
        $this->info('Marking no-shows...');

        $timezoneResolver = app(\App\Services\TimezoneResolverService::class);
        $graceMinutes = $this->getGracePeriodMinutes();

        // Cross-tenant discovery on the privileged administration connection.
        // The date window is widened by one day so bookings whose *business*
        // date is ahead of the server clock (eastern timezones) are not
        // missed; each booking is re-checked in its business timezone below.
        $candidates = Booking::on(TenantBootstrap::connectionName())
            ->join('providers as candidate_providers', 'bookings.provider_id', '=', 'candidate_providers.id')
            ->with(['location', 'provider', 'bookingServices'])
            ->whereIn('bookings.status', ['confirmed', 'pending'])
            ->where(function ($query) {
                $query->whereNull('bookings.operational_state')
                    ->orWhereNotIn('bookings.operational_state', self::EXCLUDED_OPERATIONAL_STATES);
            })
            ->whereDate('bookings.date', '<=', Carbon::now()->addDay()->toDateString())
            ->get([
                'bookings.id',
                'candidate_providers.organization_id as organization_id',
                'bookings.provider_id',
                'bookings.location_id',
                'bookings.date',
                'bookings.time',
                'bookings.status',
                'bookings.operational_state',
            ]);

        // A model loaded on the privileged connection must not keep using it:
        // all follow-up reads/writes must resolve through the request/sweep
        // default connection, which RlsContext::run scopes per tenant.
        $candidates->each(fn (Booking $booking) => $booking->setConnection(null));

        $marked = 0;
        $skipped = 0;
        $tenants = 0;

        // Group by owning organization so each tenant is processed inside a
        // single RLS context (one privileged discovery, N tenant executions).
        $byOrganization = $candidates->groupBy(fn (Booking $booking) => (string) $booking->organization_id);

        foreach ($byOrganization as $organizationId => $bookings) {
            $tenants++;
            $result = RlsContext::run((string) $organizationId, function () use (
                $bookings,
                $timezoneResolver,
                $graceMinutes
            ) {
                $markedHere = 0;
                $skippedHere = 0;

                foreach ($bookings as $booking) {
                    $timezone = $timezoneResolver->resolveBusinessTimezone($booking);
                    $scheduledDate = Carbon::parse($booking->date, $timezone)->startOfDay();
                    $scheduledAt = $scheduledDate->setTimeFromTimeString($booking->time);
                    $graceEndsAt = $scheduledAt->copy()->addMinutes($graceMinutes);
                    $now = Carbon::now($timezone);

                    // Still within grace period — skip
                    if ($now->lt($graceEndsAt)) {
                        $skippedHere++;
                        continue;
                    }

                    // Never mark a booking that has any started session (the
                    // legacy `whereDoesntHave(started_at)` rule, preserved).
                    $hasStartedSession = $booking->bookingServices
                        ->contains(fn ($line) => $line->started_at !== null);

                    if ($hasStartedSession) {
                        $skippedHere++;
                        continue;
                    }

                    try {
                        if ($this->markNoShow($booking, $graceEndsAt)) {
                            $markedHere++;
                        } else {
                            $skippedHere++;
                        }
                    } catch (ValidationException $e) {
                        // e.g. `pending` cannot transition to no_show in the
                        // canonical state machine. The legacy endpoint also
                        // failed on these, so the outcome is preserved — just
                        // without error spam.
                        $skippedHere++;
                        \Log::debug('No-show transition not permitted; skipped', [
                            'booking_id' => $booking->id,
                            'status' => $booking->status,
                            'reason' => $e->getMessage(),
                        ]);
                    } catch (\Throwable $e) {
                        \Log::error('Failed to mark booking as no-show', [
                            'booking_id' => $booking->id,
                            'organization_id' => $organizationId,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }

                return [$markedHere, $skippedHere];
            });

            $marked += $result[0];
            $skipped += $result[1];
        }

        $this->info(
            "Marked {$marked} no-shows across {$tenants} organization(s), "
            . "skipped {$skipped} (within grace, active session, or not transitionable)."
        );

        return self::SUCCESS;
    }

    /**
     * Mark a single booking as no-show and release its reserved capacity.
     *
     * MUST be called inside RlsContext::run($booking->organization_id) so the
     * row lock, the state transition and the released capacity are all
     * performed under the owning tenant's RLS context.
     *
     * @return bool True when the booking was marked, false when a concurrent
     *              worker already resolved it (idempotent re-run).
     */
    private function markNoShow(Booking $booking, Carbon $graceEndsAt): bool
    {
        return DB::transaction(function () use ($booking, $graceEndsAt) {
            // Lock the row and re-validate: a concurrent scheduler run or the
            // legacy specialist-portal endpoint may have resolved it already.
            $locked = Booking::whereKey($booking->id)
                ->whereIn('status', ['confirmed', 'pending'])
                ->where(function ($query) {
                    $query->whereNull('operational_state')
                        ->orWhereNotIn('operational_state', self::EXCLUDED_OPERATIONAL_STATES);
                })
                ->lockForUpdate()
                ->first();

            if (!$locked) {
                return false;
            }

            // Re-check started sessions under the lock: a session started
            // between discovery and this transaction must win.
            if ($locked->bookingServices()->whereNotNull('started_at')->exists()) {
                return false;
            }

            // A late preceding service may have moved this reservation past
            // its original grace deadline. Do not label that customer absent
            // while the authoritative queue projection says the service is
            // not expected yet. Unknown booked duration is also not proof of
            // customer absence, so retain the reservation for staff review.
            $firstLine = $locked->bookingServices()->where('session_status', 'scheduled')
                ->orderBy('start_time')->orderBy('id')->first();
            if ($firstLine && $locked->specialist_id) {
                $projection = app(\App\Services\ServiceQueueProjectionService::class)->forLine($firstLine);
                if (!$projection || $projection['projected_start']->gt($graceEndsAt)) {
                    return false;
                }
            }

            $lines = $locked->bookingServices()->get();

            // Transition booking to no_show via the authoritative method
            // (canonical state machine + audit-trail activity).
            app(\App\Services\BookingService::class)->transitionStatus(
                $locked,
                'no_show',
                'system',
                null,
                'No-show: grace period elapsed without session start'
            );

            // Cancel any remaining scheduled/in_progress service lines to
            // release their reserved capacity. Cancelled lines (with
            // cancelled_at set) become recovery sources for the assisted
            // SlotRecoveryService. Completed/delivered lines are untouched.
            $releasedServiceIds = [];
            foreach ($lines as $line) {
                if (in_array($line->session_status, ['scheduled', 'in_progress'], true)) {
                    $line->update([
                        'session_status' => 'cancelled',
                        'cancelled_at' => now(),
                        'cancelled_by_actor_type' => 'system',
                        'cancelled_by_actor_id' => null,
                    ]);
                    $releasedServiceIds[] = $line->service_id;
                }
            }

            // Invalidate the availability cache so the released capacity is
            // immediately visible to the normal booking engine.
            foreach (array_unique($releasedServiceIds) as $serviceId) {
                app(\App\Services\AvailabilityEngine::class)->clearAvailabilityCacheForSession(
                    $locked->location_id,
                    $locked->date->toDateString(),
                    $serviceId,
                    $locked->specialist_id,
                    $locked->provider_id
                );
            }

            // Record activity for the audit trail (and for SlotRecoveryService,
            // which reads released/undelivered lines as recovery sources).
            BookingActivity::create([
                'booking_id' => $locked->id,
                'type' => 'no_show_marked',
                'title' => 'Booking marked as no-show',
                'description' => 'Grace period elapsed without session start',
                'data' => [
                    'scheduled_date' => $locked->date->toDateString(),
                    'scheduled_time' => $locked->time,
                    'grace_ended_at' => $graceEndsAt->toIso8601String(),
                    'released_service_ids' => $releasedServiceIds,
                ],
                'actor_type' => 'system',
                'actor_id' => null,
            ]);

            return true;
        });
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
