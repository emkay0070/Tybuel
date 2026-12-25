<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * REG-01 — restore bookings that were misclassified as no-show while their
 * appointment was still in the FUTURE.
 *
 * Symptom: the pre-fix `bookings:mark-no-shows` command resolved eligibility
 * with `Carbon::parse($booking->date, $timezone)`. Because `bookings.date` is
 * cast to a Carbon instance (a DateTimeInterface), the timezone argument was
 * ignored, so the comparison ran against the wrong clock and future
 * appointments fell inside the "grace elapsed" window. Those bookings were
 * driven to `no_show` and their undelivered service lines were cancelled.
 *
 * This migration repairs them WITHOUT destroying history:
 *   - original lifecycle activities (`no_show_marked` / status_changed→no_show)
 *     are preserved as-is — nothing is deleted;
 *   - a corrective `no_show_restored` activity is appended, explaining the fix;
 *   - eligibility is decided from the ORIGINAL transition timestamp (the
 *     authoritative audit row), never from migration execution time, so a
 *     booking wrongly marked while still within its grace window is caught even
 *     if that window has since elapsed;
 *   - before any released capacity is put back, an actual reservation conflict
 *     is checked (same lifecycle/status semantics as BookingConflictService):
 *     lines whose slot is now occupied by another reserving booking are NOT
 *     restored;
 *   - bookings whose service work already started are left untouched, so later
 *     legitimate activity is preserved;
 *   - re-running is a no-op (bookings leave the `no_show` candidate set).
 *
 * Deployment note: this migration is unreleased and amended before any
 * non-development deployment. It is already recorded as applied in the local
 * development database; the amendment therefore does NOT re-run there and no
 * rollback/reset is performed.
 *
 * Connection: cross-tenant discovery must bypass RLS, so this runs on the ADMIN
 * maintenance identity: `php artisan migrate --database=pgsql_tybuel_admin`.
 */
return new class extends Migration
{
    /**
     * Admin (BYPASSRLS) connection for authorized cross-tenant maintenance.
     */
    protected $connection = 'pgsql_tybuel_admin';

    /** Grace window, matching MarkNoShows / ProcessBookingTimeStates defaults. */
    private const GRACE_MINUTES = 15;

    private const DEFAULT_TIMEZONE = 'Africa/Kampala';

    /** Activity type recorded to explain a restoration. */
    private const CORRECTIVE_TYPE = 'no_show_restored';

    /**
     * Test suite provisions its own database and already connects as an
     * RLS-bypassing role, so the repair runs against the test database.
     */
    public function __construct()
    {
        if (app()->environment('testing')) {
            $this->connection = DB::getDefaultConnection();
        }
    }

    public function up(): void
    {
        $conn = DB::connection($this->connection);
        $restored = 0;

        $candidates = $conn->select("
            SELECT b.id,
                   b.provider_id,
                   b.location_id,
                   b.specialist_id,
                   b.date::text AS date,
                   b.time::text AS time,
                   COALESCE(l.timezone, p.timezone) AS timezone
              FROM bookings b
              LEFT JOIN providers p ON p.id = b.provider_id
              LEFT JOIN locations l ON l.id = b.location_id
             WHERE b.status = 'no_show'
        ");

        foreach ($candidates as $row) {
            // Authoritative evidence: when did the (automation-driven) no_show
            // transition actually happen? Only system-authored transitions
            // qualify — deliberate staff actions are not our concern.
            $evidence = $conn->selectOne("
                SELECT MIN(created_at) AS at
                  FROM booking_activities
                 WHERE booking_id = ?
                   AND actor_type = 'system'
                   AND (type = 'no_show_marked'
                        OR (type = 'status_changed' AND data->>'new_status' = 'no_show'))
            ", [$row->id]);

            // No evidence -> do not guess and do not fabricate history.
            if (!$evidence || !$evidence->at) {
                continue;
            }

            $timezone = $row->timezone ?: self::DEFAULT_TIMEZONE;
            $graceEndsAt = Carbon::parse("{$row->date} {$row->time}", $timezone)
                ->addMinutes(self::GRACE_MINUTES);
            $markedAt = Carbon::parse($evidence->at, 'UTC');

            // Wrongful only if the marking happened BEFORE grace elapsed.
            if (!$markedAt->lessThan($graceEndsAt)) {
                continue;
            }

            // Preserve later legitimate activity: never touch a booking whose
            // service work already began.
            $started = (int) $conn->selectOne(
                "SELECT count(*) AS c FROM booking_service WHERE booking_id = ? AND started_at IS NOT NULL",
                [$row->id]
            )->c;

            if ($started > 0) {
                continue;
            }

            $conn->transaction(function () use ($conn, $row, $markedAt, &$restored) {
                $locked = $conn->selectOne(
                    'SELECT status FROM bookings WHERE id = ? FOR UPDATE',
                    [$row->id]
                );

                if (!$locked || $locked->status !== 'no_show') {
                    return; // state moved since discovery — avoid a conflict
                }

                $conn->update(
                    "UPDATE bookings
                        SET status = 'confirmed',
                            operational_state = 'upcoming'
                      WHERE id = ? AND status = 'no_show'",
                    [$row->id]
                );

                // Restore released capacity per line, but only where the slot is
                // genuinely free. A line whose time is now occupied by another
                // reserving booking stays cancelled.
                $released = $conn->select("
                    SELECT id, service_id, start_time, end_time
                      FROM booking_service
                     WHERE booking_id = ?
                       AND session_status = 'cancelled'
                       AND started_at IS NULL
                ", [$row->id]);

                $linesRestored = 0;
                $linesWithheld = 0;

                foreach ($released as $line) {
                    [$start, $end] = $this->resolveInterval($conn, $row, $line);

                    if ($this->hasReservationConflict($conn, $row, $start, $end)) {
                        $linesWithheld++;
                        continue;
                    }

                    $conn->update(
                        "UPDATE booking_service
                            SET session_status = 'scheduled',
                                cancelled_at = NULL,
                                cancelled_by_actor_type = NULL,
                                cancelled_by_actor_id = NULL
                          WHERE id = ?",
                        [$line->id]
                    );
                    $linesRestored++;
                }

                // Original activities are kept; only a corrective entry is added.
                $this->recordCorrective($conn, $row->id, [
                    'reason' => 'Marked no-show while the appointment was still in the future.',
                    'original_transition_at' => $markedAt->toIso8601String(),
                    'evidence_recovered' => true,
                    'capacity_lines_restored' => $linesRestored,
                    'capacity_lines_withheld_on_conflict' => $linesWithheld,
                ]);

                $restored++;
            });
        }

        if ($restored > 0) {
            Log::warning('REG-01 repair: restored misclassified no-show bookings (history preserved).', [
                'restored' => $restored,
            ]);
        }
    }

    /**
     * Resolve the reserve interval for a released line. Prefers the stored
     * line timing; falls back to the booking slot plus the service duration.
     *
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    private function resolveInterval($conn, $row, $line): array
    {
        if ($line->start_time && $line->end_time) {
            return [
                Carbon::parse($line->start_time, 'UTC'),
                Carbon::parse($line->end_time, 'UTC'),
            ];
        }

        $duration = (int) ($conn->selectOne(
            'SELECT duration FROM services WHERE id = ?',
            [$line->service_id]
        )->duration ?? 0);

        if ($duration <= 0) {
            $duration = 60;
        }

        $start = Carbon::parse("{$row->date} {$row->time}", $row->timezone ?: self::DEFAULT_TIMEZONE)->utc();

        return [$start, $start->copy()->addMinutes($duration)];
    }

    /**
     * True when another reserving booking already occupies the interval for the
     * same scheduling resource. Mirrors BookingConflictService semantics:
     * reserving statuses, live `reserved` holds, and specialist-scoped vs
     * provider-scoped ownership.
     */
    private function hasReservationConflict($conn, $row, ?Carbon $start, ?Carbon $end): bool
    {
        if (!$start || !$end) {
            return false; // no interval -> cannot establish a conflict
        }

        if ($row->specialist_id !== null) {
            $scope = 'b.specialist_id = ?';
            $scopeParams = [$row->specialist_id];
        } else {
            $scope = 'b.specialist_id IS NULL AND b.provider_id = ?';
            $scopeParams = [$row->provider_id];
        }

        $hit = $conn->selectOne("
            SELECT 1 AS c
              FROM booking_service bs
              JOIN bookings b ON b.id = bs.booking_id
             WHERE bs.booking_id <> ?
               AND upper(bs.session_status) IN ('SCHEDULED', 'IN_PROGRESS')
               AND b.status IN ('confirmed', 'pending', 'reserved', 'pending_payment', 'arrived', 'waiting', 'in_progress')
               AND (b.status <> 'reserved' OR b.slot_locked_until IS NULL OR b.slot_locked_until > now())
               AND bs.start_time IS NOT NULL
               AND bs.end_time IS NOT NULL
               AND bs.start_time < ?
               AND bs.end_time > ?
               AND {$scope}
             LIMIT 1
        ", array_merge(
            [$row->id, $end->toDateTimeString(), $start->toDateTimeString()],
            $scopeParams
        ));

        return $hit !== null;
    }

    /**
     * Append a corrective lifecycle activity. Never deletes existing rows.
     */
    private function recordCorrective($conn, string $bookingId, array $data): void
    {
        $now = Carbon::now('UTC');

        $conn->table('booking_activities')->insert([
            'booking_id'  => $bookingId,
            'type'        => self::CORRECTIVE_TYPE,
            'title'       => 'No-show corrected',
            'description' => 'This booking was incorrectly marked as no-show while the '
                . 'appointment was still in the future. It has been restored to its '
                . 'correct state (confirmed).',
            'data'        => json_encode($data),
            'actor_id'    => null,
            'actor_type'  => 'system',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
    }

    /**
     * No-op — additive, non-destructive data repair. Originals must never be
     * destroyed and the repair cannot be faithfully reversed.
     */
    public function down(): void
    {
        // Intentionally empty.
    }
};
