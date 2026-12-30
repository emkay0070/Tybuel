<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql_tybuel_superuser';

    /**
     * Automated tests use their guarded test-only admin connection. All
     * development and production CLI applications require the explicitly
     * supplied one-off superuser connection for this role-owned function.
     */
    public function getConnection()
    {
        return app()->environment('testing')
            ? 'pgsql_tybuel_admin'
            : 'pgsql_tybuel_superuser';
    }

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        // Reuse the existing, audited non-login RLS definer role. The function
        // exposes only a boolean and the runtime role receives no table access.
        $db->unprepared(<<<'SQL'
GRANT SELECT ON bookings, booking_service, services, provider_booking_config
    TO tybuel_dependency_definer;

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
    -- The requesting workplace must be visible and the professional assigned
    -- there. Only a boolean leaves this function.
    IF NOT EXISTS (
        SELECT 1 FROM public.providers p
        JOIN public.specialist_assignments a ON a.provider_id = p.id
        JOIN public.specialists sp ON sp.id = a.specialist_id
        WHERE p.id = p_provider AND a.specialist_id = p_specialist
          AND sp.active = true
          AND upper(a.status) = 'ACTIVE'
          AND (a.starts_at IS NULL OR a.starts_at <= CURRENT_DATE)
          AND (a.ends_at IS NULL OR a.ends_at >= CURRENT_DATE)
          AND ((org IS NULL AND p.active = true) OR p.organization_id::text = org)
    ) THEN
        RETURN true;
    END IF;

    -- An exclusion is only valid for a booking belonging to the requested
    -- provider and Specialist within the caller's tenant context.
    IF p_exclude IS NOT NULL AND NOT EXISTS (
        SELECT 1
        FROM public.bookings excluded
        JOIN public.providers ep ON ep.id = excluded.provider_id
        WHERE excluded.id = p_exclude
          AND excluded.provider_id = p_provider
          AND excluded.specialist_id = p_specialist
          AND ((org IS NULL AND ep.active = true) OR ep.organization_id::text = org)
    ) THEN
        RETURN true;
    END IF;

    RETURN EXISTS (
        SELECT 1
        FROM public.bookings b
        LEFT JOIN public.booking_service bs ON bs.booking_id = b.id
        LEFT JOIN public.services s ON s.id = bs.service_id
        LEFT JOIN public.provider_booking_config pc ON pc.provider_id = b.provider_id
        CROSS JOIN LATERAL (
            SELECT
                coalesce(bs.start_time, b.date::date + b.time::time, '-infinity'::timestamp) AS starts,
                CASE
                    WHEN bs.session_status = 'completed' THEN coalesce(bs.actual_end_at, bs.end_time, 'infinity'::timestamp)
                    WHEN bs.session_status = 'in_progress' THEN
                        CASE WHEN bs.expected_finish_at IS NULL AND
                            (bs.started_at IS NULL OR bs.start_time IS NULL OR bs.end_time IS NULL OR bs.end_time <= bs.start_time)
                        THEN 'infinity'::timestamp
                        ELSE greatest(
                            coalesce(bs.end_time, '-infinity'::timestamp),
                            coalesce(bs.expected_finish_at, bs.started_at + (bs.end_time - bs.start_time)),
                            CASE WHEN greatest(bs.end_time, coalesce(bs.expected_finish_at, bs.started_at + (bs.end_time - bs.start_time))) <= p_now
                                THEN p_now + make_interval(mins => greatest(1, p_window))
                                ELSE '-infinity'::timestamp END
                        ) END
                    ELSE coalesce(bs.end_time, 'infinity'::timestamp)
                END AS finishes,
                coalesce(s.buffer_before, 0) AS before_minutes,
                coalesce(nullif(s.buffer_after, 0), (pc.availability_policy->>'buffer_minutes')::integer, 0) AS after_minutes
        ) x
        WHERE b.specialist_id = p_specialist
          AND b.status IN ('confirmed','pending','reserved','pending_payment','arrived','waiting','in_progress')
          AND (b.status <> 'reserved' OR b.slot_locked_until IS NULL OR b.slot_locked_until > p_now)
          AND (p_exclude IS NULL OR b.id <> p_exclude OR b.provider_id <> p_provider)
          AND (bs.session_status IS NULL OR bs.session_status <> 'cancelled')
          AND x.starts - make_interval(mins => greatest(0, x.before_minutes)) < p_end
          AND x.finishes + make_interval(mins => greatest(0, x.after_minutes)) > p_start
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
        $db = DB::connection($this->getConnection());
        $db->unprepared(<<<'SQL'
DROP FUNCTION IF EXISTS public.specialist_occupancy_conflicts(uuid,uuid,timestamp,timestamp,timestamp,integer,uuid);
REVOKE SELECT ON bookings, booking_service, services, provider_booking_config
    FROM tybuel_dependency_definer;
SQL);
        // PostgreSQL roles are cluster-wide and may be used by another database.
    }
};
