'use client';

import { useEffect, useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';
import { useRole } from '@/contexts/RoleContext';
import type { ApiBooking } from '@/app/[slug]/(business)/dashboard/page';

export type PulseStaffMember = {
  id: string;
  name: string;
  photo_url?: string | null;
  job_title?: string | null;
  profession?: string | null;
  specialist_id?: string | null;
  hours?: Record<string, string>;
  active?: boolean;
};

export type FloorAvailability = 'occupied' | 'committed' | 'available' | 'off_duty' | 'unknown';
export type SyncState = 'connected' | 'reconnecting' | 'stale' | 'error';
export type BusinessOperatingStatus = 'open' | 'closed' | 'unavailable';
export type FloorActivityState = 'busy' | 'active' | 'quiet' | 'closed_active' | 'closed' | 'unknown';

/** One service line of a booking with its real session execution state. */
export type PulseSession = {
  id: string;
  status?: string | null;
  started_at?: string | null;
  actual_end_at?: string | null;
  cancelled_at?: string | null;
  service_name?: string | null;
  elapsed_min?: number | null;
  expected_end?: string | null;
};

export type SpecialistFloorState = {
  status?: 'BUSY' | 'ON_BREAK' | 'AVAILABLE' | string;
  expected_end_at?: string | null;
};

export type PulseBooking = ApiBooking & {
  started_at?: string | null;
  arrived_at?: string | null;
  completed_at?: string | null;
  cancelled_at?: string | null;
  updated_at?: string | null;
  created_at?: string | null;
  /** All service lines (BookingResource.sessions) with session execution state. */
  sessions?: PulseSession[];
  /** Live session payload of a Floor Snapshot in_progress row (null = between services). */
  session?: PulseSession | null;
  /** BookingService id the floor operator should start next. */
  booking_service_id?: string | null;
  session_status?: string | null;
  session_started_at?: string | null;
  specialist?: { id: string; name: string; floor_state?: SpecialistFloorState | null } | null;
};

export interface PulseProfessional {
  member: PulseStaffMember;
  state: FloorAvailability;
  currentBooking: PulseBooking | null;
  /** The actually running service line, when one exists. */
  activeSession: PulseSession | null;
  elapsedMinutes: number | null;
  shiftLabel: string;
}

export interface PulseActivityEvent {
  id: string;
  kind: 'arrived' | 'started' | 'completed' | 'cancelled' | 'booked';
  title: string;
  detail: string;
  timestamp: string;
  formattedTime: string;
  sortMs: number;
}

export interface PulseAttentionItem {
  id: string;
  severity: 'warn' | 'bad';
  label: string;
  detail: string;
  bookingId?: string;
}

export interface PulseRecoveryRecommendation {
  id: string;
  cancelled_booking_id: string;
  cancelled_booking_service_id: string;
  candidate_booking_id: string;
  date: string;
  start_time: string;
  end_time: string;
  capacity_minutes: number;
  required_minutes: number;
  message: string;
  customer: { id?: string | null; name: string };
  service: { id?: string | null; name: string; duration: number };
  specialist: { id: string; name: string };
  location_id?: string | null;
  candidate_status: string;
}

const INACTIVE_STATUSES = new Set(['cancelled', 'canceled', 'rejected', 'expired', 'no_show']);
const PENDING_STATUSES = new Set(['pending', 'pending_approval', 'pending_payment', 'awaiting_approval']);
const WAITING_STATUSES = new Set(['waiting', 'arrived']);
const IN_SERVICE_STATUSES = new Set(['in_progress', 'in_service']);

const STALE_AFTER_MS = 90_000;

export function parseMinutes(hhmm?: string | null): number | null {
  if (!hhmm) return null;
  const parts = hhmm.slice(0, 5).split(':').map(Number);
  if (parts.length < 2 || Number.isNaN(parts[0]) || Number.isNaN(parts[1])) return null;
  return parts[0] * 60 + parts[1];
}

export function parseShift(raw?: string | null): { start: number; end: number } | 'closed' | null {
  if (!raw) return null;
  const normalized = raw.trim().toLowerCase();
  if (!normalized || normalized === 'not set') return null;
  if (normalized === 'closed' || normalized === 'off') return 'closed';
  const match = raw.match(/(\d{1,2}:\d{2})\s*[–-]\s*(\d{1,2}:\d{2})/);
  if (!match) return null;
  const start = parseMinutes(match[1]);
  const end = parseMinutes(match[2]);
  if (start === null || end === null || end <= start) return null;
  return { start, end };
}

export function elapsedMinutesFrom(timestamp?: string | null, nowMs?: number): number | null {
  if (!timestamp || !nowMs) return null;
  const started = new Date(timestamp).getTime();
  if (Number.isNaN(started) || started > nowMs) return null;
  return Math.floor((nowMs - started) / 60000);
}

export function bookingBelongsTo(b: ApiBooking, member: PulseStaffMember): boolean {
  return (
    b.staff?.id === member.id ||
    b.staff_id === member.id ||
    (!!member.specialist_id && b.specialist?.id === member.specialist_id)
  );
}

/** Session lines carried by a booking or floor-snapshot row. */
export function sessionsOf(b: PulseBooking): PulseSession[] {
  if (Array.isArray(b.sessions)) return b.sessions;
  if (b.session) return [b.session];
  return [];
}

/** The service line that is actually executing right now. */
export function activeSessionOf(b: PulseBooking | null | undefined): PulseSession | null {
  if (!b) return null;
  const fromList = (b.sessions ?? []).find(s => s.status === 'in_progress');
  if (fromList) return fromList;
  if (b.session && (b.session.status ? b.session.status === 'in_progress' : true)) return b.session;
  return null;
}

/**
 * True only when a session is genuinely running.
 * Falls back to the parent booking status when the payload carries no session
 * information at all (older endpoints), so behaviour degrades gracefully.
 */
export function isActiveSessionRow(b: PulseBooking): boolean {
  if (Array.isArray(b.sessions)) return b.sessions.some(s => s.status === 'in_progress');
  if ('session' in b) return activeSessionOf(b) !== null;
  return IN_SERVICE_STATUSES.has(b.status) || b.operational_state === 'in_progress';
}

/** True for an appointment that is committed (parent in_progress) but has no running line. */
export function isBetweenServiceRow(b: PulseBooking): boolean {
  if (isActiveSessionRow(b)) return false;
  return b.status === 'in_progress' || b.operational_state === 'in_progress';
}

/** Earliest persisted session start of a booking (null when nothing ever started). */
export function firstSessionStart(b: PulseBooking): string | null {
  const starts = (b.sessions ?? []).map(s => s.started_at).filter(Boolean) as string[];
  if (starts.length) return starts.sort()[0];
  if (b.session?.started_at) return b.session.started_at;
  return b.started_at ?? null;
}

/** Latest persisted session completion of a booking (null when nothing completed). */
export function lastSessionEnd(b: PulseBooking): string | null {
  const ends = (b.sessions ?? []).map(s => s.actual_end_at).filter(Boolean) as string[];
  if (ends.length) return ends.sort()[ends.length - 1];
  return b.completed_at ?? null;
}

/** Privacy-safe customer label for Floor Display (no full contact details). */
export function anonymizeCustomerName(name?: string | null): string {
  const clean = (name || '').trim();
  if (!clean) return 'Guest';
  const parts = clean.split(/\s+/);
  if (parts.length === 1) return parts[0];
  return `${parts[0]} ${parts[parts.length - 1][0].toUpperCase()}.`;
}

export function formatTimeInZone(iso: string, timeZone?: string): string {
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return '';
  return d.toLocaleTimeString('en-GB', {
    timeZone,
    hour: '2-digit',
    minute: '2-digit',
    hour12: false,
  });
}

export function usePulseSnapshot(enabled: boolean) {
  const { organizationId, providerId, locationId, activeProvider, activeLocation, providerSlug } = useRole();
  const [now, setNow] = useState(() => new Date());

  // Local clock updates every second — zero network requests.
  useEffect(() => {
    const timer = setInterval(() => setNow(new Date()), 1000);
    return () => clearInterval(timer);
  }, []);

  const opsQuery = useQuery({
    queryKey: ['operational-dashboard', organizationId, providerId, locationId],
    queryFn: () => apiClient.getOperationalDashboard(organizationId!, providerId!, locationId),
    enabled: enabled && !!organizationId && !!providerId,
    refetchInterval: 30_000,
    refetchIntervalInBackground: false,
    retry: 2,
    retryDelay: attempt => Math.min(30_000, 1000 * 2 ** attempt),
  });

  const bookingsQuery = useQuery({
    queryKey: ['bookings', providerId, locationId],
    queryFn: () =>
      apiClient.getBookings({
        provider_id: providerId,
        ...(locationId ? { location_id: locationId } : {}),
      }),
    enabled: enabled && !!providerId,
    refetchInterval: 20_000,
    refetchIntervalInBackground: false,
    retry: 2,
    retryDelay: attempt => Math.min(30_000, 1000 * 2 ** attempt),
  });

  const staffQuery = useQuery({
    queryKey: ['staff', providerId, providerSlug, locationId, 'directory'],
    queryFn: () =>
      apiClient.getStaff({
        provider_id: providerId,
        location_id: locationId || undefined,
        directory: 1,
      }),
    enabled: enabled && !!providerId,
    refetchInterval: 60_000,
    refetchIntervalInBackground: false,
  });

  const floorQuery = useQuery({
    queryKey: ['floor-snapshot', providerId, locationId],
    queryFn: () => apiClient.getFloorSnapshot(),
    enabled: enabled && !!providerId && !!locationId,
    refetchInterval: 15_000,
    refetchIntervalInBackground: false,
    retry: 2,
    retryDelay: attempt => Math.min(30_000, 1000 * 2 ** attempt),
  });

  const ops = opsQuery.isError ? undefined : opsQuery.data;
  const timezone = ops?.timezone || activeLocation?.timezone || activeProvider?.timezone || undefined;

  // Freshness & synchronization state
  const lastUpdatedMs = Math.max(
    bookingsQuery.dataUpdatedAt || 0,
    floorQuery.dataUpdatedAt || 0,
    opsQuery.dataUpdatedAt || 0,
  );
  const isFetching = bookingsQuery.isFetching || floorQuery.isFetching || opsQuery.isFetching;
  const isInitialLoading = bookingsQuery.isLoading && !bookingsQuery.data;
  const hasError = bookingsQuery.isError && !bookingsQuery.data;

  const syncState: SyncState = useMemo(() => {
    if (hasError) return 'error';
    if (bookingsQuery.isError || floorQuery.isError) return 'reconnecting';
    if (lastUpdatedMs > 0 && now.getTime() - lastUpdatedMs > STALE_AFTER_MS) return 'stale';
    if (isFetching && lastUpdatedMs === 0) return 'reconnecting';
    return 'connected';
  }, [hasError, bookingsQuery.isError, floorQuery.isError, lastUpdatedMs, now, isFetching]);

  const lastSyncLabel = useMemo(() => {
    if (!lastUpdatedMs) return 'Syncing…';
    return formatTimeInZone(new Date(lastUpdatedMs).toISOString(), timezone);
  }, [lastUpdatedMs, timezone]);

  // Localized clock & date strings
  const dateParts = new Intl.DateTimeFormat('en-CA', {
    timeZone: timezone,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).formatToParts(now);
  const part = (type: string) => dateParts.find(p => p.type === type)?.value;
  const today = ops?.date || `${part('year')}-${part('month')}-${part('day')}`;

  const timeParts = new Intl.DateTimeFormat('en-GB', {
    timeZone: timezone,
    hour: '2-digit',
    minute: '2-digit',
    hour12: false,
  }).formatToParts(now);
  const nowHour = Number(timeParts.find(p => p.type === 'hour')?.value ?? now.getHours());
  const nowMinute = Number(timeParts.find(p => p.type === 'minute')?.value ?? now.getMinutes());
  const nowMinutes = nowHour * 60 + nowMinute;

  const clockDisplay = now.toLocaleTimeString('en-US', {
    timeZone: timezone,
    hour: '2-digit',
    minute: '2-digit',
    hour12: true,
  });
  const [clockTime, clockPeriod] = clockDisplay.split(' ');
  const dateDisplay = now.toLocaleDateString('en-US', {
    timeZone: timezone,
    weekday: 'long',
    month: 'long',
    day: 'numeric',
  });
  const todayWeekday = new Intl.DateTimeFormat('en-GB', { weekday: 'long', timeZone: timezone }).format(now);

  // Deduplicated business + location label
  const businessName = (activeProvider?.display_name || '').trim();
  const locationName = (activeLocation?.name || ops?.scope.label || '').trim();
  const identityLabel = [
    businessName,
    locationName && locationName.toLowerCase() !== businessName.toLowerCase() ? locationName : '',
  ]
    .filter(Boolean)
    .join(' · ');

  // Normalize bookings & floor snapshot rows
  const allBookings: PulseBooking[] = useMemo(() => {
    const raw = bookingsQuery.data;
    return Array.isArray(raw) ? (raw as PulseBooking[]) : [];
  }, [bookingsQuery.data]);

  const todayBookings = useMemo(
    () => allBookings.filter(b => b.date?.slice(0, 10) === today).sort((a, b) => a.time.localeCompare(b.time)),
    [allBookings, today],
  );

  const liveToday = useMemo(
    () => todayBookings.filter(b => !INACTIVE_STATUSES.has(b.status)),
    [todayBookings],
  );

  const floorRows: PulseBooking[] = useMemo(() => {
    const raw = floorQuery.data as
      | { bookings?: PulseBooking[]; snapshot?: Record<string, PulseBooking[]> }
      | PulseBooking[]
      | undefined;
    if (!raw) return liveToday;
    if (Array.isArray(raw)) return raw;
    if (Array.isArray(raw.bookings)) return raw.bookings;
    // GET /floor/snapshot → { date, snapshot: { confirmed, arrived, waiting, in_progress }, counts, specialists }
    const snap = raw.snapshot;
    if (snap && typeof snap === 'object') {
      return [
        ...(snap.in_progress ?? []),
        ...(snap.waiting ?? []),
        ...(snap.arrived ?? []),
        ...(snap.confirmed ?? []),
      ];
    }
    return liveToday;
  }, [floorQuery.data, liveToday]);

  // Professional floor state (BUSY / ON_BREAK / AVAILABLE) from the snapshot payload.
  const floorStates = useMemo(() => {
    const map = new Map<string, SpecialistFloorState>();
    const raw = floorQuery.data as { specialists?: Array<{ id: string; floor_state?: SpecialistFloorState | null }> } | undefined;
    raw?.specialists?.forEach(s => {
      if (s?.id) map.set(s.id, s.floor_state ?? {});
    });
    floorRows.forEach(b => {
      if (b.specialist?.id && b.specialist.floor_state) map.set(b.specialist.id, b.specialist.floor_state);
    });
    return map;
  }, [floorQuery.data, floorRows]);

  const staff: PulseStaffMember[] = useMemo(() => {
    const raw = staffQuery.data;
    return Array.isArray(raw) ? (raw as PulseStaffMember[]).filter(m => m.active !== false) : [];
  }, [staffQuery.data]);

  // Business operating status (independent from floor activity)
  const operatingStatus: BusinessOperatingStatus = ops?.status.hours ?? 'unavailable';
  const hoursLabel =
    ops?.status.open_time && ops?.status.close_time ? `${ops.status.open_time} – ${ops.status.close_time}` : null;

  // In-service (a session is genuinely running) & waiting rows (real statuses only)
  const inServiceBookings = useMemo(
    () => floorRows.filter(b => isActiveSessionRow(b)),
    [floorRows],
  );
  // Committed but not executing: the appointment is in_progress while the next
  // service line has not been started yet (multi-service gap / hand-over).
  const betweenServiceBookings = useMemo(
    () => floorRows.filter(b => isBetweenServiceRow(b)),
    [floorRows],
  );
  const recoveryRecommendations = useMemo<PulseRecoveryRecommendation[]>(() => {
    const raw = floorQuery.data as { recovery?: PulseRecoveryRecommendation[] } | undefined;
    return Array.isArray(raw?.recovery) ? raw.recovery : [];
  }, [floorQuery.data]);

  const waitingQueue = useMemo(
    () =>
      floorRows
        .filter(b => WAITING_STATUSES.has(b.status))
        .sort((a, b) => (a.arrived_at || a.time).localeCompare(b.arrived_at || b.time)),
    [floorRows],
  );

  // Unified professional availability resolution
  const professionals: PulseProfessional[] = useMemo(() => {
    return staff.map(member => {
      // A genuinely running session ALWAYS takes precedence, even after closing time.
      const activeSvc = inServiceBookings.find(b => bookingBelongsTo(b, member)) ?? null;
      const activeSession = activeSessionOf(activeSvc);

      // Between-service commitment: appointment in progress but no line running,
      // or a booking whose scheduled window covers now and has not started yet.
      const betweenService = !activeSvc
        ? betweenServiceBookings.find(b => bookingBelongsTo(b, member)) ?? null
        : null;
      const overlapping =
        !activeSvc && !betweenService
          ? liveToday.find(b => {
              if (b.status === 'completed') return false;
              const s = parseMinutes(b.time);
              if (s === null) return false;
              const e = s + (b.service?.duration ?? 30);
              return nowMinutes >= s && nowMinutes < e && bookingBelongsTo(b, member);
            }) ?? null
          : null;

      const commitment = betweenService ?? overlapping;
      const floorState = member.specialist_id ? floorStates.get(member.specialist_id)?.status : undefined;

      const rawHours = member.hours?.[todayWeekday];
      const shift = parseShift(rawHours);

      let state: FloorAvailability;
      if (activeSvc || floorState === 'BUSY') {
        state = 'occupied';
      } else if (floorState === 'ON_BREAK') {
        state = 'off_duty';
      } else if (commitment) {
        state = 'committed';
      } else if (operatingStatus === 'closed') {
        state = 'off_duty';
      } else if (!member.specialist_id) {
        state = 'unknown';
      } else if (shift === 'closed') {
        state = 'off_duty';
      } else if (shift === null) {
        state = 'unknown';
      } else if (nowMinutes < shift.start || nowMinutes >= shift.end) {
        state = 'off_duty';
      } else {
        state = 'available';
      }

      const currentBooking = activeSvc ?? commitment;
      // Elapsed time always comes from the persisted session start.
      const elapsedMinutes = activeSession?.started_at
        ? elapsedMinutesFrom(activeSession.started_at, now.getTime())
        : null;
      const shiftLabel = rawHours && rawHours.trim() ? rawHours : 'No shift set';

      return { member, state, currentBooking, activeSession, elapsedMinutes, shiftLabel };
    });
  }, [staff, inServiceBookings, betweenServiceBookings, liveToday, floorStates, operatingStatus, todayWeekday, nowMinutes, now]);

  const counts = useMemo(() => {
    const inService = professionals.filter(p => p.state === 'occupied').length;
    const committed = professionals.filter(p => p.state === 'committed').length;
    const available = professionals.filter(p => p.state === 'available').length;
    const offDuty = professionals.filter(p => p.state === 'off_duty').length;
    const unknown = professionals.filter(p => p.state === 'unknown').length;
    const onDuty = inService + committed + available;
    // Utilization denominator is genuinely eligible on-duty professionals ONLY.
    const utilization = onDuty > 0 ? Math.round((inService / onDuty) * 100) : null;
    return {
      inService,
      committed,
      available,
      waiting: waitingQueue.length,
      offDuty,
      unknown,
      onDuty,
      utilization,
    };
  }, [professionals, waitingQueue.length]);

  const floorActivity: { state: FloorActivityState; headline: string } = useMemo(() => {
    if (operatingStatus === 'closed') {
      if (counts.inService > 0 || counts.committed > 0 || counts.waiting > 0) {
        return { state: 'closed_active', headline: 'Finishing active visits' };
      }
      return { state: 'closed', headline: 'The day has ended.' };
    }
    if (counts.utilization !== null && counts.utilization >= 75) {
      return { state: 'busy', headline: 'Peak activity' };
    }
    if (counts.inService > 0 || counts.committed > 0 || counts.waiting > 0) {
      return { state: 'active', headline: 'The floor is moving.' };
    }
    if (counts.onDuty === 0) {
      return { state: 'unknown', headline: 'No professionals on duty.' };
    }
    return { state: 'quiet', headline: 'A quiet moment.' };
  }, [operatingStatus, counts]);

  // Upcoming appointments (exclude already in-service / waiting / completed)
  const upcomingAppointments = useMemo(() => {
    return liveToday.filter(b => {
      if (b.status === 'completed' || IN_SERVICE_STATUSES.has(b.status) || WAITING_STATUSES.has(b.status)) {
        return false;
      }
      const m = parseMinutes(b.time);
      return m === null || m >= nowMinutes - 15;
    });
  }, [liveToday, nowMinutes]);

  // Operational exceptions requiring attention
  const attentionItems: PulseAttentionItem[] = useMemo(() => {
    const items: PulseAttentionItem[] = [];
    for (const b of liveToday) {
      if (PENDING_STATUSES.has(b.status)) {
        items.push({
          id: `pending-${b.id}`,
          severity: 'warn',
          label: `${b.customer?.name || 'Guest'} needs confirmation`,
          detail: `${b.time.slice(0, 5)} · ${b.service?.name || 'Appointment'}`,
          bookingId: b.id,
        });
      }
      if (!b.specialist?.id && !b.staff?.id && !b.staff_id && b.status !== 'completed') {
        items.push({
          id: `unassigned-${b.id}`,
          severity: 'warn',
          label: `${b.time.slice(0, 5)} booking is unassigned`,
          detail: `${b.customer?.name || 'Guest'} · ${b.service?.name || 'Appointment'}`,
          bookingId: b.id,
        });
      }
    }
    return items;
  }, [liveToday]);

  // Real activity stream derived strictly from persisted execution timestamps.
  // Never substitutes updated_at for an execution event.
  const activityStream: PulseActivityEvent[] = useMemo(() => {
    const events: PulseActivityEvent[] = [];
    for (const b of todayBookings) {
      const cust = b.customer?.name || 'Guest';
      const svc = b.service?.name || 'Appointment';
      const pro = b.specialist?.name || b.staff?.name;

      if (b.arrived_at) {
        events.push({
          id: `arr-${b.id}`,
          kind: 'arrived',
          title: `${cust} arrived`,
          detail: pro ? `${svc} · ${pro}` : svc,
          timestamp: b.arrived_at,
          formattedTime: formatTimeInZone(b.arrived_at, timezone),
          sortMs: new Date(b.arrived_at).getTime(),
        });
      }
      const startedAt = firstSessionStart(b);
      if (startedAt) {
        events.push({
          id: `start-${b.id}`,
          kind: 'started',
          title: `${pro || 'Team'} started a service`,
          detail: `${cust} · ${svc}`,
          timestamp: startedAt,
          formattedTime: formatTimeInZone(startedAt, timezone),
          sortMs: new Date(startedAt).getTime(),
        });
      }
      const finishedAt = lastSessionEnd(b);
      if (b.status === 'completed' && finishedAt) {
        events.push({
          id: `done-${b.id}`,
          kind: 'completed',
          title: 'Appointment completed',
          detail: `${cust} · ${svc}`,
          timestamp: finishedAt,
          formattedTime: formatTimeInZone(finishedAt, timezone),
          sortMs: new Date(finishedAt).getTime(),
        });
      }
      if (INACTIVE_STATUSES.has(b.status) && b.cancelled_at) {
        events.push({
          id: `cancel-${b.id}`,
          kind: 'cancelled',
          title: 'Appointment cancelled',
          detail: `${cust} · ${svc}`,
          timestamp: b.cancelled_at,
          formattedTime: formatTimeInZone(b.cancelled_at, timezone),
          sortMs: new Date(b.cancelled_at).getTime(),
        });
      } else if (!b.cancelled_at) {
        // Genuine per-session cancellation timestamps (booking still active).
        for (const s of b.sessions ?? []) {
          if (s.cancelled_at) {
            events.push({
              id: `cancel-line-${s.id}`,
              kind: 'cancelled',
              title: 'Service cancelled',
              detail: `${cust} · ${svc}`,
              timestamp: s.cancelled_at,
              formattedTime: formatTimeInZone(s.cancelled_at, timezone),
              sortMs: new Date(s.cancelled_at).getTime(),
            });
          }
        }
      }
    }
    return events
      .filter(e => Number.isFinite(e.sortMs))
      .sort((a, b) => b.sortMs - a.sortMs)
      .slice(0, 12);
  }, [todayBookings, timezone]);

  const refetchAll = () => {
    void opsQuery.refetch();
    void bookingsQuery.refetch();
    void staffQuery.refetch();
    void floorQuery.refetch();
  };

  return {
    now,
    clockTime,
    clockPeriod,
    dateDisplay,
    timezone,
    identityLabel,
    operatingStatus,
    hoursLabel,
    floorActivity,
    counts,
    professionals,
    waitingQueue,
    upcomingAppointments,
    attentionItems,
    recoveryRecommendations,
    activityStream,
    totalBookingsToday: liveToday.length,
    syncState,
    lastSyncLabel,
    isInitialLoading,
    hasError,
    refetchAll,
  };
}

export type PulseSnapshot = ReturnType<typeof usePulseSnapshot>;
