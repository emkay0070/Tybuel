<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * REG-01 corrective follow-up.
 *
 * The previous pass (2026_12_25_000002) restored misclassified no-shows but did
 * so destructively: it DELETED the original `no_show_marked` / status_changed
 * lifecycle rows and based eligibility on migration execution time. This
 * follow-up is additive only and never rewrites that migration. It:
 *
 *   1. Keeps every original lifecycle activity (no deletes anywhere).
 *   2. Restores any booking that is STILL misclassified, deciding from the
 *      ORIGINAL no_show transition timestamp (the authoritative audit row) —
 *      never from migration execution time — so a booking wrongly marked while
 *      still within its grace window is caught even once that window has since
 *      elapsed.
 *   3. Records a corrective activity on every restored booking so the timeline
 *      explains the restoration.
 *   4. For bookings the earlier destructive pass already restored, records the
 *      corrective activity too. Their original rows are NOT reconstructed:
 *      no authoritative copy survives, and missing history must not be
 *      fabricated.
 *
 * Safety: eligibility needs authoritative evidence; bookings without it are
 * left untouched. Restoration is transactional with a row lock, re-checks that
 * the booking is still `no_show`, and skips any booking whose service work has
 * already started, so later legitimate activity is preserved. Re-running is a
 * no-op.
 *
 * Run with the admin (BYPASSRLS) maintenance identity, mirroring the earlier
 * REG-01 migrations: `php artisan migrate --database=pgsql_tybuel_admin`.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_tybuel_admin';

    private const GRACE_MINUTES = 15;

    private const DEFAULT_TIMEZONE = 'Africa/Kampala';

    /** Activity type recorded to explain a restoration. */
    private const CORRECTIVE_TYPE = 'no_show_restored';

    /**
     * Bookings already restored by 2026_12_25_000002 in this environment. Their
     * original lifecycle rows were removed before this follow-up could read
     * them and no authoritative copy remains, so the original artifacts are
     * deliberately NOT reconstructed — only a corrective activity is added.
     */
    private const ALREADY_RESTORED = [
        '01a28985-c558-71b5-98f8-41ea6b1da9e0',
    ];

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

        // (1) Bookings still sitting in the erroneous `no_show` state.
        $candidates = $conn->select("
            SELECT b.id,
                   b.date::text AS date,
                   b.time::text AS time,
                   COALESCE(l.timezone, p.timezone) AS timezone
              FROM bookings b
              LEFT JOIN providers p ON p.id = b.provider_id
              LEFT JOIN locations l ON l.id = b.location_id
             WHERE b.status = 'no_show'
        ");

        foreach ($candidates as $row) {
            // Authoritative evidence: when did the no_show transition happen?
            // Only automation-driven transitions qualify (the defect was in the
            // scheduler, not in deliberate staff actions).
            $evidence = $conn->selectOne("
                SELECT MIN(created_at) AS at
                  FROM booking_activities
                 WHERE booking_id = ?
                   AND actor_type = 'system'
                   AND (type = 'no_show_marked'
                        OR (type = 'status_changed' AND data->>'new_status' = 'no_show'))
            ", [$row->id]);

            // No evidence -> do not guess, do not fabricate.
            if (!$evidence || !$evidence->at) {
                continue;
            }

            $timezone = $row->timezone ?: self::DEFAULT_TIMEZONE;
            $graceEndsAt = Carbon::parse("{$row->date} {$row->time}", $timezone)
                ->addMinutes(self::GRACE_MINUTES);
            $markedAt = Carbon::parse($evidence->at, 'UTC');

            // Wrongful only if the marking happened BEFORE grace elapsed.
            // Genuinely overdue no-shows are left as-is.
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
                    return; // state moved since discovery — no conflict
                }

                $conn->update(
                    "UPDATE bookings
                        SET status = 'confirmed',
                            operational_state = 'upcoming'
                      WHERE id = ? AND status = 'no_show'",
                    [$row->id]
                );

                $conn->update(
                    "UPDATE booking_service
                        SET session_status = 'scheduled',
                            cancelled_at = NULL,
                            cancelled_by_actor_type = NULL,
                            cancelled_by_actor_id = NULL
                      WHERE booking_id = ?
                        AND session_status = 'cancelled'
                        AND started_at IS NULL",
                    [$row->id]
                );

                // Original lifecycle rows are kept intact; only a corrective
                // entry is appended.
                $this->recordCorrective($conn, $row->id, [
                    'reason' => 'Marked no-show while the appointment was still in the future.',
                    'original_transition_at' => $markedAt->toIso8601String(),
                    'evidence_recovered' => true,
                ]);

                $restored++;
            });
        }

        // (2) Bookings the earlier destructive pass already restored.
        foreach (self::ALREADY_RESTORED as $bookingId) {
            $booking = $conn->selectOne('SELECT status FROM bookings WHERE id = ?', [$bookingId]);

            if (!$booking || $booking->status !== 'confirmed') {
                continue;
            }

            if ($this->hasCorrective($conn, $bookingId)) {
                continue; // idempotent
            }

            $this->recordCorrective($conn, $bookingId, [
                'reason' => 'Marked no-show while the appointment was still in the future.',
                'original_transition_at' => null,
                'evidence_recovered' => false,
                'note' => 'Original lifecycle entries were removed by an earlier repair '
                    . 'and no authoritative copy remains; they are intentionally not reconstructed.',
            ]);
        }

        if ($restored > 0) {
            Log::warning('REG-01 follow-up: restored misclassified no-show bookings (originals preserved).', [
                'restored' => $restored,
            ]);
        }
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

    private function hasCorrective($conn, string $bookingId): bool
    {
        return $conn->table('booking_activities')
            ->where('booking_id', $bookingId)
            ->where('type', self::CORRECTIVE_TYPE)
            ->exists();
    }

    /**
     * No-op — additive data repair. Reverting would re-break the bookings and
     * could not faithfully restore anything, so nothing is undone.
     */
    public function down(): void
    {
        // Intentionally empty.
    }
};
