<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function getConnection()
    {
        return app()->environment('testing') ? 'pgsql_tybuel_admin' : 'pgsql_tybuel_superuser';
    }

    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION public.specialist_occupancy_conflicts(
    p_provider uuid, p_specialist uuid, p_start timestamp, p_end timestamp,
    p_now timestamp, p_window integer, p_exclude uuid
) RETURNS boolean
LANGUAGE plpgsql SECURITY DEFINER
SET search_path = pg_catalog, public
SET row_security = off
AS $$
DECLARE
    org text := nullif(current_setting('app.current_organization_id', true), '');
BEGIN
    IF p_start IS NULL OR p_end IS NULL OR p_end <= p_start THEN
        RETURN true;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM public.providers p
        JOIN public.specialist_assignments a ON a.provider_id = p.id
        JOIN public.specialists sp ON sp.id = a.specialist_id
        WHERE p.id = p_provider AND a.specialist_id = p_specialist
          AND sp.active = true AND upper(a.status) = 'ACTIVE'
          AND (a.starts_at IS NULL OR a.starts_at <= CURRENT_DATE)
          AND (a.ends_at IS NULL OR a.ends_at >= CURRENT_DATE)
          AND ((org IS NULL AND p.active = true) OR p.organization_id::text = org)
    ) THEN
        RETURN true;
    END IF;

    IF p_exclude IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM public.bookings excluded
        JOIN public.providers ep ON ep.id = excluded.provider_id
        WHERE excluded.id = p_exclude
          AND excluded.provider_id = p_provider
          AND excluded.specialist_id = p_specialist
          AND ((org IS NULL AND ep.active = true) OR ep.organization_id::text = org)
    ) THEN
        RETURN true;
    END IF;

    RETURN EXISTS (
        WITH RECURSIVE base AS (
            SELECT
                row_number() OVER (ORDER BY
                    coalesce(bs.start_time, b.date::date + b.time::time), b.id, bs.id
                )::bigint AS seq,
                b.id AS booking_id,
                b.provider_id,
                coalesce(bs.start_time, b.date::date + b.time::time) AS reserved_start,
                bs.end_time AS reserved_end,
                bs.session_status,
                bs.started_at,
                bs.actual_end_at,
                bs.expected_finish_at,
                CASE
                    WHEN bs.start_time IS NOT NULL AND bs.end_time > bs.start_time
                    THEN bs.end_time - bs.start_time
                    ELSE NULL
                END AS booked_duration,
                greatest(0, coalesce(s.buffer_before, 0)) AS buffer_before,
                greatest(0, coalesce(nullif(s.buffer_after, 0),
                    (pc.availability_policy->>'buffer_minutes')::integer, 0)) AS buffer_after
            FROM public.bookings b
            LEFT JOIN public.booking_service bs ON bs.booking_id = b.id
            LEFT JOIN public.services s ON s.id = coalesce(bs.service_id, b.service_id)
            LEFT JOIN public.provider_booking_config pc ON pc.provider_id = b.provider_id
            WHERE b.specialist_id = p_specialist
              AND b.status IN ('confirmed','pending','reserved','pending_payment','arrived','waiting','in_progress','completed')
              AND (b.status <> 'reserved' OR b.slot_locked_until IS NULL OR b.slot_locked_until > p_now)
              AND (p_exclude IS NULL OR b.id <> p_exclude OR b.provider_id <> p_provider)
              AND (bs.session_status IS NULL OR bs.session_status <> 'cancelled')
        ),
        queue AS (
            SELECT
                b.seq, b.booking_id, b.provider_id, b.reserved_start, b.reserved_end,
                b.session_status, b.started_at, b.actual_end_at, b.expected_finish_at,
                b.booked_duration, b.buffer_before, b.buffer_after,
                CASE
                    WHEN b.session_status IN ('in_progress','completed') THEN coalesce(b.started_at, b.reserved_start)
                    ELSE b.reserved_start
                END AS projected_start,
                CASE
                    WHEN b.session_status = 'completed'
                        THEN coalesce(b.actual_end_at, b.reserved_end, 'infinity'::timestamp)
                    WHEN b.session_status = 'in_progress' THEN
                        CASE
                            WHEN coalesce(b.expected_finish_at, b.started_at + b.booked_duration) IS NULL
                                THEN 'infinity'::timestamp
                            WHEN greatest(coalesce(b.reserved_end, '-infinity'::timestamp),
                                          coalesce(b.expected_finish_at, b.started_at + b.booked_duration)) <= p_now
                                THEN p_now + make_interval(mins => greatest(1, p_window))
                            ELSE greatest(coalesce(b.reserved_end, '-infinity'::timestamp),
                                          coalesce(b.expected_finish_at, b.started_at + b.booked_duration))
                        END
                    WHEN b.booked_duration IS NULL THEN 'infinity'::timestamp
                    ELSE b.reserved_end
                END AS projected_finish
            FROM base b WHERE b.seq = 1

            UNION ALL

            SELECT
                b.seq, b.booking_id, b.provider_id, b.reserved_start, b.reserved_end,
                b.session_status, b.started_at, b.actual_end_at, b.expected_finish_at,
                b.booked_duration, b.buffer_before, b.buffer_after,
                CASE
                    WHEN b.session_status IN ('in_progress','completed') THEN coalesce(b.started_at, b.reserved_start)
                    ELSE greatest(b.reserved_start,
                        q.projected_finish + make_interval(mins => q.buffer_after + b.buffer_before))
                END AS projected_start,
                CASE
                    WHEN b.session_status = 'completed'
                        THEN coalesce(b.actual_end_at, b.reserved_end, 'infinity'::timestamp)
                    WHEN b.session_status = 'in_progress' THEN
                        CASE
                            WHEN coalesce(b.expected_finish_at, b.started_at + b.booked_duration) IS NULL
                                THEN 'infinity'::timestamp
                            WHEN greatest(coalesce(b.reserved_end, '-infinity'::timestamp),
                                          coalesce(b.expected_finish_at, b.started_at + b.booked_duration)) <= p_now
                                THEN p_now + make_interval(mins => greatest(1, p_window))
                            ELSE greatest(coalesce(b.reserved_end, '-infinity'::timestamp),
                                          coalesce(b.expected_finish_at, b.started_at + b.booked_duration))
                        END
                    WHEN b.booked_duration IS NULL THEN 'infinity'::timestamp
                    ELSE greatest(b.reserved_end,
                        q.projected_finish + make_interval(mins => q.buffer_after + b.buffer_before)
                            + b.booked_duration)
                END AS projected_finish
            FROM queue q
            JOIN base b ON b.seq = q.seq + 1
        )
        SELECT 1 FROM queue q
        WHERE q.projected_start - make_interval(mins => q.buffer_before) < p_end
          AND q.projected_finish + make_interval(mins => q.buffer_after) > p_start
    );
END $$;

ALTER FUNCTION public.specialist_occupancy_conflicts(uuid,uuid,timestamp,timestamp,timestamp,integer,uuid)
    OWNER TO tybuel_dependency_definer;
REVOKE ALL ON FUNCTION public.specialist_occupancy_conflicts(uuid,uuid,timestamp,timestamp,timestamp,integer,uuid) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION public.specialist_occupancy_conflicts(uuid,uuid,timestamp,timestamp,timestamp,integer,uuid) TO tybuel_app;
SQL);
    }

    public function down(): void
    {
        // Keep the FLOW-01 boolean guard in place; rolling back only this
        // projection would reintroduce stale cross-workplace availability.
    }
};
