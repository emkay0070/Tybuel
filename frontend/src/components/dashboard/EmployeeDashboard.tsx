'use client';

import { useEffect, useMemo, useState } from 'react';
import Link from 'next/link';
import {
  Activity,
  AlertCircle,
  CalendarDays,
  CheckCircle2,
  ChevronRight,
  FileClock,
  Play,
  Square,
  User2,
} from 'lucide-react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';
import DelayIntelligencePanel from '@/components/delays/DelayIntelligencePanel';
import FlowEmbeddedSession from '@/components/flow/FlowEmbeddedSession';
import type { FlowSessionSnapshot } from '@/components/flow/flow-state';
import { useRole } from '@/contexts/RoleContext';
import { providerRoutes } from '@/lib/routes';
import { ExpressiveSurface } from '@/components/ui/expressive';
import { parseShift } from '@/components/pulse/usePulseSnapshot';
import { normalize, clock, civil, shift, type Appointment } from '@/components/booking/schedule';
import { selectActiveSession, selectNextScheduledLine } from '@/lib/booking-sessions';

interface EmployeeDashboardProps {
  userName: string;
}

/** Terminal booking states — never startable, never counted as remaining work. */
const CLOSED = ['completed', 'cancelled', 'canceled', 'no_show', 'rejected', 'expired'];
const NOT_COUNTED = ['cancelled', 'canceled', 'no_show', 'rejected', 'expired'];

/** Surface the backend's real transition message (SessionService returns 422 {message}). */
const transitionError = (error: unknown, fallback: string): string => {
  const e = error as { response?: { data?: { message?: string } }; message?: string } | null;
  return e?.response?.data?.message || e?.message || fallback;
};

/**
 * Persisted working state derived only from real assignment, session and shift
 * data. upcoming · arrived · waiting · in progress · between services · quiet
 * day · completed day · outside working hours · no schedule (plus a genuine
 * "needs attention" fallback).
 */
type WorkState =
  | 'in_progress'
  | 'arrived'
  | 'waiting'
  | 'between'
  | 'upcoming'
  | 'attention'
  | 'completed'
  | 'off_hours'
  | 'no_schedule'
  | 'quiet';

const STATE: Record<WorkState, { label: string; chip: string }> = {
  in_progress: { label: 'In service', chip: 'bg-ok/15 text-ok' },
  arrived: { label: 'Customer arrived', chip: 'bg-brand/15 text-brand-ink' },
  waiting: { label: 'Customer waiting', chip: 'bg-warn/15 text-warn' },
  between: { label: 'Between services', chip: 'bg-panel-2 text-ink-soft' },
  upcoming: { label: 'Next up', chip: 'bg-brand/10 text-brand-ink' },
  attention: { label: 'Needs attention', chip: 'bg-bad/15 text-bad' },
  completed: { label: 'Day complete', chip: 'bg-ok/10 text-ok' },
  off_hours: { label: 'Outside working hours', chip: 'bg-panel-2 text-ink-soft' },
  no_schedule: { label: 'No schedule set', chip: 'bg-panel-2 text-ink-soft' },
  quiet: { label: 'Quiet day', chip: 'bg-panel-2 text-ink-soft' },
};

/** The employee's own Staff row, incl. the authoritative per-day shift map. */
interface StaffRow {
  id?: string;
  user_id?: string;
  name?: string;
  specialist_id?: string | null;
  hours?: Record<string, string> | null;
}

/** Which contextual day surface replaces the current/next-customer card. */
type DaySurface = 'quiet' | 'off_hours' | 'completed' | 'missing_schedule' | 'idle';

/**
 * Intentional presentations for the days that carry no open customer work.
 * Each variant is derived from real schedule data only — an empty appointment
 * list never implies availability and a closed shift never implies completion.
 */
const DAY_SURFACE: Record<DaySurface, { headline: string; detail: string; pill: string; dot: string }> = {
  quiet: {
    headline: 'A little breathing room.',
    detail: 'No appointments assigned to you today.',
    pill: 'Quiet day',
    dot: 'bg-brand',
  },
  off_hours: {
    headline: 'Outside working hours.',
    detail: 'Your schedule shows no shift at this time of day.',
    pill: 'Off the clock',
    dot: 'bg-ink-mute',
  },
  completed: {
    headline: 'All done for today.',
    detail: 'Every service on today’s schedule is complete.',
    pill: 'Day complete',
    dot: 'bg-ok',
  },
  missing_schedule: {
    headline: 'No schedule set.',
    detail: 'No working hours are set for this day.',
    pill: 'No schedule',
    dot: 'bg-warn',
  },
  idle: {
    headline: 'Nothing open right now.',
    detail: 'Today’s remaining assignments are closed.',
    pill: 'No open work',
    dot: 'bg-ink-mute',
  },
};

type EmployeeSessionLine = { id: string; service_id?: string; status?: string | null; session_status?: string | null; started_at?: string | null; start_time?: string | null; end_time?: string | null; expected_finish_at?: string | null; estimate_revised?: boolean; estimate_revised_at?: string | null; queue_projection?: { original_start?: string | null; original_finish?: string | null } | null; service?: { name?: string | null } | null };

type Row = {
  raw: {
    id: string;
    location_id?: string | null;
    notes?: string | null;
    customer?: { name?: string; phone?: string } | null;
    sessions?: EmployeeSessionLine[] | null;
  };
  a: Appointment;
  activeLine: EmployeeSessionLine | null;
  nextLine: { id: string } | null;
};

export default function EmployeeDashboard({ userName }: EmployeeDashboardProps) {
  const { providerId, providerSlug, user, activeLocation } = useRole();
  const queryClient = useQueryClient();
  const routes = providerRoutes(providerSlug);
  const timezone = activeLocation?.timezone || 'Africa/Kampala';

  const [now, setNow] = useState(() => new Date());
  const [actionError, setActionError] = useState<string | null>(null);
  const [endEarlyTarget, setEndEarlyTarget] = useState<{ bookingId: string; bookingServiceId: string; customerName: string } | null>(null);
  const [endEarlyReason, setEndEarlyReason] = useState('');
  const [showAll, setShowAll] = useState(false);

  useEffect(() => {
    const timer = setInterval(() => setNow(new Date()), 30000);
    return () => clearInterval(timer);
  }, []);

  // The authenticated employee's canonical Staff identity, resolved from the
  // provider-scoped staff list the workspace already authorizes (this projection
  // is the only one that carries the user ↔ staff linkage).
  const { data: staff = [], isLoading: staffLoading, isError: staffError, refetch: refetchStaff } = useQuery({
    queryKey: ['staff', providerId, 'my-work'],
    queryFn: () => apiClient.getStaff({ provider_id: providerId }),
    enabled: !!providerId,
  });

  const currentStaff = (staff as StaffRow[]).find((member) => member.user_id === user?.id);

  // The authoritative per-day shift map is only resolved by the directory
  // projection (business → location → specialist-assignment schedule chain).
  // It carries no user linkage, so it is matched to the identity above by id.
  const { data: directory = [], isFetched: directoryFetched } = useQuery({
    queryKey: ['staff', providerId, 'my-work-directory'],
    queryFn: () => apiClient.getStaff({ provider_id: providerId, directory: 1 }),
    enabled: !!providerId && !!currentStaff?.id,
  });

  const shiftHours = useMemo(
    () => (directory as StaffRow[]).find((member) => member.id === currentStaff?.id)?.hours ?? null,
    [directory, currentStaff?.id],
  );

  // Server-side already filters to this employee's own staff row.
  const { data: bookings = [] } = useQuery({
    queryKey: ['bookings', providerId, 'my-work', currentStaff?.id],
    queryFn: () => apiClient.getBookings({ staff_id: currentStaff?.id }),
    enabled: !!providerId && !!currentStaff,
    refetchInterval: 20000,
  });

  const invalidateBookings = () => queryClient.invalidateQueries({ queryKey: ['bookings'] });

  // Canonical PSI-04 execution — the backend validates the active Specialist
  // Assignment, provider, location and ownership of the assigned session.
  const startSession = useMutation({
    mutationFn: ({ bookingId, bookingServiceId }: { bookingId: string; bookingServiceId: string }) =>
      apiClient.startBookingServiceSession(bookingId, bookingServiceId),
    onMutate: () => setActionError(null),
    onSuccess: () => invalidateBookings(),
    onError: (error) => setActionError(transitionError(error, 'Failed to start the session.')),
  });

  const completeSession = useMutation({
    mutationFn: ({ bookingId, bookingServiceId }: { bookingId: string; bookingServiceId: string }) =>
      apiClient.completeBookingServiceSession(bookingId, bookingServiceId),
    onMutate: () => setActionError(null),
    onSuccess: () => invalidateBookings(),
    onError: (error) => setActionError(transitionError(error, 'Failed to complete the session.')),
  });

  const endEarlySession = useMutation({
    mutationFn: ({ bookingId, bookingServiceId, reason }: { bookingId: string; bookingServiceId: string; reason: string }) =>
      apiClient.endBookingServiceSessionEarly(bookingId, bookingServiceId, reason),
    onMutate: () => setActionError(null),
    onSuccess: () => {
      setEndEarlyTarget(null);
      setEndEarlyReason('');
      invalidateBookings();
    },
    onError: (error) => setActionError(transitionError(error, 'Failed to end the session early.')),
  });

  const { date: today, minute: minuteOfDay } = clock(now, timezone);
  const weekday = new Intl.DateTimeFormat('en-GB', { weekday: 'long', timeZone: timezone }).format(now);

  // The employee's assigned work, enriched with the canonical session selectors.
  // BookingResource.sessions exposes session state under `status`; the selectors
  // read `session_status`, so we adapt that single field rather than forking the
  // selector logic (a second service engine is deliberately avoided).
  const normalized = useMemo<Row[]>(() => {
    const list: Row[] = [];
    for (const raw of bookings as Row['raw'][]) {
      const a = normalize(raw as never, timezone, now);
      if (!a) continue;
      const lines = (raw.sessions ?? []).map((line) => ({ ...line, session_status: line.session_status ?? line.status ?? null }));
      const activeLine = selectActiveSession(lines);
      list.push({ raw, a, activeLine: activeLine ? raw.sessions?.find(line => line.id === activeLine.id) ?? null : null, nextLine: selectNextScheduledLine(lines) });
    }
    return list.sort((x, y) => x.a.start - y.a.start);
  }, [bookings, timezone, now]);

  /** Just today's assigned work. */
  const rows = useMemo(() => normalized.filter((r) => r.a.originalDate === today), [normalized, today]);

  /** Mon–Sun civil keys for the compact weekly date strip. */
  const weekDays = useMemo(() => {
    const monday = shift(today, -((civil(today).getDay() + 6) % 7));
    return Array.from({ length: 7 }, (_, i) => shift(monday, i));
  }, [today]);

  /** True only when the employee genuinely has work on that civil day. */
  const dayHasWork = (key: string) => normalized.some((r) => r.a.originalDate === key);

  const active = rows.find((r) => r.activeLine) ?? null;

  // Loading, authorization failure and a genuinely missing workforce link are
  // three different states — never present one as another. The shift map is
  // awaited once the employee is known, so an unresolved schedule is never
  // briefly misreported as "no schedule set".
  if (staffLoading || (!!currentStaff && !directoryFetched)) {
    return (
      <div className="flex items-center justify-center py-16" role="status">
        <p className="text-sm text-ink-soft">Loading your workspace…</p>
      </div>
    );
  }

  if (staffError) {
    return (
      <div className="flex flex-col items-center justify-center gap-2 py-16" role="alert">
        <p className="text-sm text-ink-soft">Your team directory could not be loaded right now.</p>
        <button className="text-sm text-brand-ink underline" onClick={() => refetchStaff()}>Retry</button>
      </div>
    );
  }

  if (!currentStaff) {
    return (
      <div className="flex items-center justify-center py-16">
        <p className="text-sm text-ink-soft">No staff profile found for your account.</p>
      </div>
    );
  }

  const startable = rows.find((r) => r.nextLine && !CLOSED.includes(r.a.status)) ?? null;
  const arrived = rows.find((r) => !CLOSED.includes(r.a.status) && r.a.status === 'arrived') ?? null;
  const waiting = rows.find((r) => !CLOSED.includes(r.a.status) && ['waiting', 'checked_in'].includes(r.a.status)) ?? null;
  const scheduled = rows.find((r) => !CLOSED.includes(r.a.status) && r.a.upcoming) ?? null;

  const actionable = rows.filter((r) => !NOT_COUNTED.includes(r.a.status));
  const total = actionable.length;
  const done = actionable.filter((r) => r.a.status === 'completed').length;
  const allDone = total > 0 && done >= total;
  // Never fall back to a completed row: with no open work the day surface below
  // (quiet / off-hours / completed) is shown instead of a stale customer card.
  const focused = active ?? arrived ?? waiting ?? startable ?? scheduled ?? null;
  const activeFlowSession: FlowSessionSnapshot | null = active?.activeLine?.started_at ? {
    actor: 'employee', bookingId: active.raw.id, serviceLineId: active.activeLine.id,
    providerId: providerId ?? '', specialistId: currentStaff.specialist_id,
    workspaceRoot: providerSlug ? `/${providerSlug}` : '/dashboard',
    originPath: typeof window === 'undefined' ? '/dashboard' : window.location.pathname,
    staffId: currentStaff.id, workspaceLabel: [providerSlug, activeLocation?.name].filter(Boolean).join(' · ') || null,
    startedAt: active.activeLine.started_at, originalStartAt: active.activeLine.queue_projection?.original_start || active.activeLine.start_time,
    originalFinishAt: active.activeLine.queue_projection?.original_finish || active.activeLine.end_time,
    bookedDurationSeconds: active.activeLine.queue_projection?.original_start && active.activeLine.queue_projection?.original_finish
      ? (new Date(active.activeLine.queue_projection.original_finish).getTime() - new Date(active.activeLine.queue_projection.original_start).getTime()) / 1000
      : null,
    expectedFinishAt: active.activeLine.expected_finish_at,
    estimateRevisedAt: active.activeLine.estimate_revised_at,
    estimateRevised: active.activeLine.estimate_revised, customerName: active.a.customerName,
    customerPhone: active.raw.customer?.phone, serviceName: active.activeLine.service?.name || active.a.service,
  } : null;

  // Shift data comes from the employee's OWN persisted schedule. An empty
  // appointment list never implies availability, and a missing schedule is
  // reported as such rather than presented as a quiet day.
  const hoursMap = shiftHours ?? {};
  const hasSchedule = Object.keys(hoursMap).length > 0;
  const todayShiftRaw = hoursMap[weekday] ?? null;
  const todayShift = parseShift(todayShiftRaw);
  // A weekday that is absent or explicitly reported as "Not set" carries no
  // shift information at all — that is a missing schedule, never a quiet day.
  const shiftUnset = todayShiftRaw === null || /^not\s*set$/i.test(todayShiftRaw.trim());
  const offHours =
    todayShift === 'closed' ||
    (todayShift !== null && (minuteOfDay < todayShift.start || minuteOfDay >= todayShift.end));

  const daySurface: DaySurface = allDone
    ? 'completed'
    : rows.length > 0
      ? 'idle'
      : !hasSchedule || shiftUnset
        ? 'missing_schedule'
        : offHours
          ? 'off_hours'
          : 'quiet';

  const state: WorkState = active
    ? 'in_progress'
    : arrived
      ? 'arrived'
      : waiting
        ? 'waiting'
        : startable
          ? done > 0
            ? 'between'
            : 'upcoming'
          : actionable.some((r) => r.a.attention)
            ? 'attention'
            : daySurface === 'completed'
              ? 'completed'
              : daySurface === 'off_hours'
                ? 'off_hours'
                : daySurface === 'missing_schedule'
                  ? 'no_schedule'
                  : daySurface === 'idle'
                    ? 'between'
                    : 'quiet';

  const progress = total > 0 ? Math.round((done / total) * 100) : 0;
  const visible = showAll ? actionable : actionable.slice(0, 4);
  const notes = focused?.raw.notes?.trim();

  const surface = DAY_SURFACE[daySurface];
  // Wide-screen span of the current/next-work surface: it widens to the full
  // row when there is no daily progress to sit beside it.
  const primarySpan = total > 0 ? 'lg:col-span-2' : 'lg:col-span-3';
  // Only meaningful, non-zero counters — an empty day has no progress to report.
  const counters = [
    { label: 'in service', value: rows.filter((r) => r.activeLine).length },
    { label: 'upcoming', value: rows.filter((r) => r.a.upcoming && !CLOSED.includes(r.a.status)).length },
    { label: 'needing attention', value: rows.filter((r) => r.a.attention).length },
  ].filter((counter) => counter.value > 0);

  const handleStart = (bookingId: string, bookingServiceId: string) => startSession.mutate({ bookingId, bookingServiceId });
  const handleComplete = () => {
    if (active) completeSession.mutate({ bookingId: active.raw.id, bookingServiceId: active.activeLine!.id });
  };
  const submitEndEarly = () => {
    if (!endEarlyTarget) return;
    const reason = endEarlyReason.trim();
    if (reason.length < 3) {
      setActionError('Please provide a reason (at least 3 characters).');
      return;
    }
    endEarlySession.mutate({ ...endEarlyTarget, reason });
  };

  return (
    /* Uses the available desktop content area (≈1280px cap; horizontal padding
       is supplied by the workspace shell) while mobile stays naturally compact. */
    <div className="mx-auto w-full max-w-[80rem] space-y-3 text-ink sm:space-y-4">
      <DelayIntelligencePanel />
      {/* Compact greeting + actual working status */}
      <header className="flex flex-wrap items-center gap-x-3 gap-y-2">
        <div className="min-w-0">
          <h1 className="font-display text-xl font-bold tracking-tight sm:text-2xl">
            {greeting(now)}, {userName}
          </h1>
          <p className="text-xs text-ink-soft sm:text-sm">
            {now.toLocaleDateString('en-US', { weekday: 'long', day: 'numeric', month: 'long' })}
          </p>
        </div>
        <span className={`ml-auto inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold ${STATE[state].chip}`}>
          <Activity size={13} aria-hidden />
          {STATE[state].label}
        </span>
      </header>

      {actionError && (
        <div role="alert" className="flex items-start justify-between gap-3 rounded-xl border border-bad/30 bg-bad/10 px-3 py-2 text-sm text-bad">
          <span className="flex items-start gap-2">
            <AlertCircle size={15} className="mt-0.5 shrink-0" aria-hidden />
            <span>{actionError}</span>
          </span>
          <button onClick={() => setActionError(null)} className="shrink-0 cursor-pointer text-xs font-medium underline">Dismiss</button>
        </div>
      )}

      {/* Wide-screen composition: current/next work and My schedule occupy the
          ~2/3 primary column while daily progress and work history take the
          ~1/3 side column. Every part collapses into one stack on smaller
          screens, and the primary surface widens when there is no progress. */}
      <div className="grid gap-3 sm:gap-4 lg:grid-cols-3 lg:items-start">
        <div className={primarySpan}>
          {/* Current / next customer — one restrained expressive material + subtle geometry */}
          {focused ? (
            <ExpressiveSurface material="soft-atmosphere" pattern="rings" className="p-4 sm:p-5">
              <div className="flex flex-wrap items-center gap-2">
                <span className="text-xs font-semibold uppercase tracking-wide text-ink-soft">
                  {active ? 'Current customer' : 'Next customer'}
                </span>
                <span className={`inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-semibold ${
                  active ? 'bg-ok/20 text-ok' : 'bg-panel-2 text-ink-soft'
                }`}>
                  {active ? 'In service' : `${focused.a.time}${focused.a.endTime ? ` – ${focused.a.endTime}` : ''}`}
                </span>
                {!active && focused.a.status === 'arrived' && <span className="rounded-full bg-brand/20 px-2 py-0.5 text-xs font-semibold text-brand-ink">Arrived</span>}
                {!active && ['waiting', 'checked_in'].includes(focused.a.status) && <span className="rounded-full bg-warn/20 px-2 py-0.5 text-xs font-semibold text-warn">Waiting</span>}
              </div>

              <div className="mt-4 flex items-center gap-3">
                <span className="grid size-11 shrink-0 place-items-center rounded-xl bg-panel-2 text-brand-ink">
                  <User2 size={19} aria-hidden />
                </span>
                <div className="min-w-0">
                  <p className="truncate font-display text-lg font-bold">{focused.a.customerName}</p>
                  <p className="truncate text-sm text-ink-soft">
                    {focused.a.service}
                    {focused.a.duration ? ` · ${focused.a.duration} min` : ''}
                  </p>
                </div>
              </div>

              {activeFlowSession && <FlowEmbeddedSession value={activeFlowSession} />}

              <div className="mt-4 flex flex-wrap gap-2">
                {active ? (
                  <>
                    <button
                      onClick={handleComplete}
                      disabled={completeSession.isPending}
                      className="x-solid-teal inline-flex min-h-10 cursor-pointer items-center gap-2 rounded-xl px-3.5 text-sm font-semibold disabled:opacity-50"
                    >
                      <CheckCircle2 size={16} aria-hidden />
                      {completeSession.isPending ? 'Completing…' : 'Complete service'}
                    </button>
                    <button
                      onClick={() => {
                        setActionError(null);
                        setEndEarlyTarget({
                          bookingId: active.raw.id,
                          bookingServiceId: active.activeLine!.id,
                          customerName: active.a.customerName,
                        });
                      }}
                      disabled={endEarlySession.isPending}
                      className="inline-flex min-h-10 cursor-pointer items-center gap-2 rounded-xl border border-warn/30 bg-warn/10 px-3.5 text-sm font-semibold text-warn disabled:opacity-50"
                    >
                      <Square size={16} aria-hidden />
                      End early
                    </button>
                  </>
                ) : focused.nextLine ? (
                  <button
                    onClick={() => handleStart(focused.raw.id, focused.nextLine!.id)}
                    disabled={startSession.isPending}
                    className="x-solid-indigo inline-flex min-h-10 cursor-pointer items-center gap-2 rounded-xl px-3.5 text-sm font-semibold disabled:opacity-50"
                  >
                    <Play size={16} aria-hidden />
                    {startSession.isPending ? 'Starting…' : 'Start service'}
                  </button>
                ) : (
                  <span className="text-xs text-ink-soft">No session available to start for this appointment.</span>
                )}
                <Link
                  href={routes.bookings}
                  className="inline-flex min-h-10 items-center gap-1.5 rounded-xl border border-edge px-3.5 text-sm font-medium text-ink hover:bg-panel-2"
                >
                  Schedule <ChevronRight size={15} aria-hidden />
                </Link>
              </div>

              {/* Expandable real customer context — only when the booking carries notes */}
              {notes && (
                <details className="mt-4 rounded-xl border border-edge-soft bg-panel/70 px-3 py-2">
                  <summary className="cursor-pointer text-xs font-semibold text-ink-soft">Customer notes</summary>
                  <p className="mt-2 whitespace-pre-line text-sm text-ink">{notes}</p>
                </details>
              )}
            </ExpressiveSurface>
          ) : (
            /* No open customer work — a contextual, expressive day surface built
               from real schedule data (never from the empty appointment list). */
            <ExpressiveSurface
              material="soft-atmosphere"
              pattern="rings"
              className="px-6 py-7 sm:px-9 sm:py-10"
              contentClassName="flex flex-col items-start gap-3"
            >
              <p className="text-[11px] font-semibold uppercase tracking-[0.22em] text-ink-soft">Your day</p>
              <p className="max-w-[24ch] font-display text-[1.6rem] font-bold leading-tight tracking-tight sm:text-[2rem]">
                {surface.headline}
              </p>
              <p className="text-sm text-ink-soft sm:text-base">{surface.detail}</p>
              <span className="mt-1 inline-flex items-center gap-2 rounded-full bg-panel/60 px-3 py-1 text-xs font-semibold text-ink-soft">
                <span className={`size-1.5 rounded-full ${surface.dot}`} aria-hidden />
                {surface.pill}
              </span>
            </ExpressiveSurface>
          )}
        </div>

        {/* Compact daily progress — only when there is real scheduled work */}
        {total > 0 && (
          <div className="rounded-xl border border-edge-soft bg-panel p-4 lg:col-span-1">
            <div className="flex items-center justify-between text-xs">
              <span className="font-semibold text-ink">Today’s progress</span>
              <span className="text-ink-soft">{done} of {total} services completed</span>
            </div>
            <div className="mt-2 h-1.5 overflow-hidden rounded-full bg-panel-2">
              <div className="h-full rounded-full bg-ok transition-[width] duration-300" style={{ width: `${progress}%` }} />
            </div>
            {counters.length > 0 && (
              <div className="mt-2 flex flex-wrap gap-x-3 gap-y-1 text-xs text-ink-soft">
                {counters.map((counter) => (
                  <span key={counter.label}>{counter.value} {counter.label}</span>
                ))}
              </div>
            )}
          </div>
        )}

        {/* Personal schedule — compact weekly date strip (real dates) over today's
            assigned work. Date selection reuses the authorized bookings schedule. */}
        <section className="rounded-xl border border-edge-soft bg-panel p-4 sm:p-5 lg:col-span-2">
          <div className="flex flex-wrap items-baseline justify-between gap-2">
            <h2 className="flex items-center gap-2 font-display text-base font-semibold">
              <CalendarDays size={16} className="text-brand-ink" aria-hidden />
              My schedule
            </h2>
            <Link href={routes.bookings} className="text-xs font-medium text-brand-ink hover:underline">View schedule ↗</Link>
          </div>

          <ul className="mt-4 grid grid-cols-7 gap-1 sm:gap-1.5">
            {weekDays.map((key) => {
              const isToday = key === today;
              const hasWork = dayHasWork(key);
              return (
                <li key={key}>
                  <Link
                    href={`${routes.bookings}?date=${key}`}
                    aria-current={isToday ? 'date' : undefined}
                    aria-label={civil(key).toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long' })}
                    className={`flex flex-col items-center gap-1 rounded-[var(--material-radius)] py-2 text-center transition-colors ${
                      isToday
                        ? 'bg-brand/12 text-brand-ink ring-1 ring-inset ring-brand/30'
                        : 'text-ink-soft hover:bg-panel-2'
                    }`}
                  >
                    <span className="text-[10px] font-semibold uppercase tracking-wide">
                      {civil(key).toLocaleDateString('en-GB', { weekday: 'narrow' })}
                    </span>
                    <span className={`text-sm font-semibold tabular-nums sm:text-base ${isToday ? '' : 'text-ink'}`}>
                      {civil(key).getDate()}
                    </span>
                    <span
                      aria-hidden
                      className={`size-1 rounded-full ${hasWork ? 'bg-brand' : 'bg-transparent'}`}
                    />
                  </Link>
                </li>
              );
            })}
          </ul>

          <div className="mt-4 border-t border-edge-soft pt-4">
            {actionable.length === 0 ? (
              <div className="flex items-center gap-3">
                <span className="grid size-9 shrink-0 place-items-center rounded-xl bg-panel-2 text-brand-ink">
                  <CalendarDays size={16} aria-hidden />
                </span>
                <div className="min-w-0">
                  <p className="text-sm font-medium">Nothing scheduled today</p>
                  <p className="text-xs text-ink-soft">New assignments will appear here.</p>
                </div>
              </div>
            ) : (
              <ul className="divide-y divide-edge-soft">
                {visible.map((r) => (
                  <li key={r.raw.id} className="flex items-center gap-3 py-2.5">
                    <span className="w-12 shrink-0 text-xs font-semibold tabular-nums text-ink-soft">{r.a.time}</span>
                    <span className="min-w-0 flex-1">
                      <span className="block truncate text-sm font-medium">{r.a.customerName}</span>
                      <span className="block truncate text-xs text-ink-soft">
                        {r.a.service}
                        {r.a.duration ? ` · ${r.a.duration} min` : ''}
                      </span>
                    </span>
                    {r.activeLine ? (
                      <span className="shrink-0 rounded-full bg-ok/15 px-2 py-0.5 text-xs font-semibold text-ok">In service</span>
                    ) : r.a.status === 'completed' ? (
                      <span className="shrink-0 rounded-full bg-ok/10 px-2 py-0.5 text-xs font-semibold text-ok">Completed</span>
                    ) : r.nextLine && !CLOSED.includes(r.a.status) ? (
                      <button
                        onClick={() => handleStart(r.raw.id, r.nextLine!.id)}
                        disabled={startSession.isPending}
                        className="shrink-0 cursor-pointer rounded-xl border border-edge px-2.5 py-1 text-xs font-semibold text-brand-ink hover:bg-panel-2 disabled:opacity-50"
                      >
                        Start
                      </button>
                    ) : (
                      <span className="shrink-0 rounded-full bg-panel-2 px-2 py-0.5 text-xs capitalize text-ink-soft">
                        {r.a.status.replaceAll('_', ' ')}
                      </span>
                    )}
                  </li>
                ))}
                {actionable.length > 4 && (
                  <li>
                    <button
                      onClick={() => setShowAll((v) => !v)}
                      className="w-full cursor-pointer py-2 text-left text-xs font-medium text-brand-ink hover:bg-panel-2"
                    >
                      {showAll ? 'Show less' : `Show ${actionable.length - 4} more`}
                    </button>
                  </li>
                )}
              </ul>
            )}
          </div>
        </section>

        {/* Personal record access — one restrained solid expressive material.
            Settings stays in the sidebar; it is not repeated here. */}
        <aside className="lg:col-span-1">
          <Link href={routes.records} className="x-material x-solid-teal flex flex-col gap-4 p-4 sm:p-5">
            <span className="grid size-10 place-items-center rounded-xl bg-white/15">
              <FileClock size={18} aria-hidden />
            </span>
            <span className="min-w-0">
              <span className="block font-display text-base font-bold">Your work history</span>
              <span className="mt-1 block text-sm opacity-85">Revisit your previous services and appointments.</span>
            </span>
            <span className="inline-flex items-center gap-1 text-xs font-semibold opacity-90">
              View records <ChevronRight size={14} aria-hidden />
            </span>
          </Link>
        </aside>
      </div>

      {/* End-early reason modal — the reason is preserved against the session */}
      {endEarlyTarget && (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-[var(--overlay)] p-4 backdrop-blur-sm"
          onClick={() => { setEndEarlyTarget(null); setEndEarlyReason(''); }}
          role="presentation"
        >
          <div
            role="dialog"
            aria-modal="true"
            aria-labelledby="end-early-title"
            className="spatial-dialog w-full max-w-md rounded-2xl p-5 text-ink"
            onClick={(e) => e.stopPropagation()}
          >
            <h2 id="end-early-title" className="font-display text-base font-bold">End session early</h2>
            <p className="mt-1 text-sm text-ink-soft">
              {endEarlyTarget.customerName} · the reason is recorded against the session.
            </p>
            <label className="mt-3 block text-xs font-semibold uppercase tracking-wide text-ink-mute" htmlFor="end-early-reason">
              Reason
            </label>
            <textarea
              id="end-early-reason"
              value={endEarlyReason}
              onChange={(e) => setEndEarlyReason(e.target.value)}
              rows={3}
              maxLength={500}
              placeholder="Reason for ending this session early…"
              className="mt-1 w-full rounded-xl border border-edge-soft bg-panel-2 p-3 text-sm text-ink focus:border-brand/45 focus:outline-none"
            />
            <div className="mt-3 flex gap-2">
              <button
                onClick={() => { setEndEarlyTarget(null); setEndEarlyReason(''); }}
                className="flex-1 cursor-pointer rounded-xl border border-edge-soft bg-panel-2 px-4 py-2.5 text-sm font-medium text-ink"
              >
                Cancel
              </button>
              <button
                onClick={submitEndEarly}
                disabled={endEarlySession.isPending}
                className="flex-1 cursor-pointer rounded-xl bg-warn px-4 py-2.5 text-sm font-semibold text-on-brand disabled:opacity-50"
              >
                {endEarlySession.isPending ? 'Ending…' : 'End session early'}
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}

function greeting(now: Date): string {
  const hour = now.getHours();
  return hour < 12 ? 'Good morning' : hour < 18 ? 'Good afternoon' : 'Good evening';
}
