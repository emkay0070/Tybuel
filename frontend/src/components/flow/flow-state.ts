// TYBUEL FLOW — canonical, framework-free state derivation.
//
// FLOW is not a second session engine. Every value here is derived from
// persisted operational data (real session timestamps, real assignment and
// shift data, real booking events). Timers are computed from persisted
// timestamps at render time rather than accumulated by independent counters,
// so backgrounding, sleep, refresh and network interruption recover exactly.

import type { BookingServiceLine } from '@/lib/booking-sessions';

export type FlowActor = 'employee' | 'specialist';
export type FlowPresentation = 'focus' | 'embedded' | 'floating';

/** Shared snapshot of one persisted active service line across all presentations. */
export type FlowSessionSnapshot = {
  actor: FlowActor;
  bookingId: string;
  serviceLineId: string;
  providerId: string;
  specialistId?: string | null;
  staffId?: string | null;
  workspaceLabel?: string | null;
  workspaceRoot: string;
  originPath: string;
  startedAt: string;
  originalStartAt?: string | null;
  originalFinishAt?: string | null;
  expectedFinishAt?: string | null;
  estimateRevisedAt?: string | null;
  /** Persisted historical reservation interval, when returned by the API. */
  bookedDurationSeconds?: number | null;
  estimateRevised?: boolean;
  customerName: string;
  customerPhone?: string | null;
  serviceName: string;
};

/** A single service line, in the canonical shape the selectors understand. */
export type FlowLine = BookingServiceLine;

export type FlowCustomer = {
  id?: string;
  name?: string | null;
  phone?: string | null;
  email?: string | null;
} | null;

/** A normalized appointment, independent of the workspace that produced it. */
export type FlowBooking = {
  id: string;
  status?: string | null;
  date?: string | null;
  time?: string | null;
  endTime?: string | null;
  notes?: string | null;
  customer?: FlowCustomer;
  serviceName?: string | null;
  durationMinutes?: number | null;
  attention?: boolean;
  lines: FlowLine[];
};

/** The living atmosphere states (spec §4). */
export type FlowAtmosphere =
  | 'anticipation'
  | 'harmony'
  | 'approaching'
  | 'overtime'
  | 'fulfilment'
  | 'stillness';

/** The operational moment, derived from persisted data only. */
export type FlowMoment =
  | 'in_progress'
  | 'arrived'
  | 'waiting'
  | 'upcoming'
  | 'between'
  | 'completed'
  | 'off_hours'
  | 'missing_schedule'
  | 'quiet'
  | 'attention';

export type FlowTiming = {
  expectedSeconds: number;
  elapsedSeconds: number;
  remainingSeconds: number;
  overtimeSeconds: number;
  /** Elapsed against the estimate (0…1, clamped). Estimated, not measured work. */
  progress: number;
  hasOvertime: boolean;
};

export type FlowDrawerKey =
  | 'session'
  | 'agenda'
  | 'customer'
  | 'booking'
  | 'activity'
  | 'ambience'
  | 'workplace';

export type FlowSignalKey = 'bookings' | 'arrivals' | 'checkins' | 'attention' | 'activity';

/** Section 8 — the FLOW Signals dock categories. */
export const FLOW_SIGNALS: { key: FlowSignalKey; label: string; drawer: FlowDrawerKey }[] = [
  { key: 'bookings', label: 'Bookings', drawer: 'agenda' },
  { key: 'arrivals', label: 'Customer arrivals', drawer: 'agenda' },
  { key: 'checkins', label: 'Customer check-ins', drawer: 'agenda' },
  { key: 'attention', label: 'Needs attention', drawer: 'activity' },
  { key: 'activity', label: 'All activity', drawer: 'activity' },
];

/** Atmosphere → headline copy (spec §12 suggests the completion language). */
export const FLOW_HEADLINE: Record<FlowAtmosphere, string> = {
  anticipation: 'Ready when you are.',
  harmony: 'In your element.',
  approaching: 'Nearly there.',
  overtime: 'Still going — take your time.',
  fulfilment: 'Beautifully done.',
  stillness: 'Calm waters.',
};

export const FLOW_ATMOSPHERE_LABEL: Record<FlowAtmosphere, string> = {
  anticipation: 'Anticipation',
  harmony: 'Harmony',
  approaching: 'Approaching',
  overtime: 'Overtime',
  fulfilment: 'Fulfilment',
  stillness: 'Stillness',
};

/** Human-readable moment label used in the clock's contextual status line. */
export const FLOW_MOMENT_LABEL: Record<FlowMoment, string> = {
  in_progress: 'Service in progress',
  arrived: 'Customer arrived',
  waiting: 'Customer waiting',
  upcoming: 'Next up',
  between: 'Between services',
  completed: 'Day complete',
  off_hours: 'Outside working hours',
  missing_schedule: 'No schedule set',
  quiet: 'Quiet day',
  attention: 'Needs attention',
};

const CLOSED = ['completed', 'cancelled', 'canceled', 'no_show', 'rejected', 'expired'];
const NOT_COUNTED = ['cancelled', 'canceled', 'no_show', 'rejected', 'expired'];

export const isClosedStatus = (status?: string | null): boolean =>
  CLOSED.includes((status ?? '').toLowerCase());

export const isCountedStatus = (status?: string | null): boolean =>
  !NOT_COUNTED.includes((status ?? '').toLowerCase());

/** MM:SS, or H:MM:SS beyond an hour. Always non-negative input. */
export function formatClock(totalSeconds: number): string {
  const s = Math.max(0, Math.floor(totalSeconds));
  const h = Math.floor(s / 3600);
  const m = Math.floor((s % 3600) / 60);
  const sec = s % 60;
  const pad = (n: number) => String(n).padStart(2, '0');
  return h > 0 ? `${h}:${pad(m)}:${pad(sec)}` : `${pad(m)}:${pad(sec)}`;
}

/** Compact duration label (e.g. "30 min", "1h 05m"). */
export function formatDuration(totalSeconds: number): string {
  const s = Math.max(0, Math.floor(totalSeconds));
  const h = Math.floor(s / 3600);
  const m = Math.round((s % 3600) / 60);
  if (h > 0) return m > 0 ? `${h}h ${String(m).padStart(2, '0')}m` : `${h}h`;
  return `${m} min`;
}

/**
 * Derive persisted-timestamp-based timing. `startedAt` is the real execution
 * start; when absent (no session running) elapsed is zero and the caller shows
 * local time or time-to-next instead.
 */
export function deriveTiming(
  startedAt: string | null | undefined,
  expectedMinutes: number | null | undefined,
  nowMs: number,
): FlowTiming {
  const expectedSeconds = Math.max(0, Math.round((expectedMinutes ?? 0) * 60));
  const started = startedAt ? new Date(startedAt).getTime() : NaN;
  const valid = Number.isFinite(started);
  const elapsedSeconds = valid ? Math.max(0, Math.floor((nowMs - started) / 1000)) : 0;
  const remainingRaw = expectedSeconds - elapsedSeconds;
  const hasOvertime = valid && expectedSeconds > 0 && remainingRaw < 0;
  const progress = expectedSeconds > 0 && valid
    ? Math.min(1, elapsedSeconds / expectedSeconds)
    : 0;
  return {
    expectedSeconds,
    elapsedSeconds,
    remainingSeconds: remainingRaw,
    overtimeSeconds: hasOvertime ? -remainingRaw : 0,
    progress,
    hasOvertime,
  };
}

/**
 * Atmosphere derivation (spec §4). The estimate is not a deadline: reaching
 * zero keeps the session active and moves into overtime rather than completing.
 */
export function deriveAtmosphere(moment: FlowMoment, timing: FlowTiming): FlowAtmosphere {
  switch (moment) {
    case 'in_progress':
      if (timing.hasOvertime) return 'overtime';
      if (timing.progress >= 0.8) return 'approaching';
      return 'harmony';
    case 'completed':
      return 'fulfilment';
    case 'arrived':
    case 'waiting':
    case 'upcoming':
      return 'anticipation';
    case 'attention':
    case 'between':
    case 'off_hours':
    case 'missing_schedule':
    case 'quiet':
    default:
      return 'stillness';
  }
}

export type FlowMomentInput = {
  hasActiveSession: boolean;
  hasArrived: boolean;
  hasWaiting: boolean;
  hasStartable: boolean;
  hasOpenWork: boolean;
  allDone: boolean;
  hasSchedule: boolean;
  shiftUnset: boolean;
  offHours: boolean;
  hasAttention: boolean;
  hasWorkToday: boolean;
};

/** Moment derivation — mirrors the existing workspace rules exactly. */
export function deriveMoment(input: FlowMomentInput): FlowMoment {
  if (input.hasActiveSession) return 'in_progress';
  if (input.hasArrived) return 'arrived';
  if (input.hasWaiting) return 'waiting';
  if (input.hasStartable) return 'upcoming';
  if (input.hasAttention) return 'attention';
  if (input.allDone) return 'completed';
  if (!input.hasSchedule || input.shiftUnset) return 'missing_schedule';
  if (input.offHours) return 'off_hours';
  if (!input.hasWorkToday) return 'quiet';
  return 'between';
}

/** Map a booking/activity event type onto a FLOW Signals category. */
export function signalCategoryForEvent(type?: string | null): FlowSignalKey {
  const t = (type ?? '').toLowerCase();
  if (t.includes('arriv')) return 'arrivals';
  if (t.includes('check') || t.includes('waiting') || t.includes('wait')) return 'checkins';
  if (t.includes('attention') || t.includes('no_show') || t.includes('no-show') || t.includes('overdue') || t.includes('resolution')) {
    return 'attention';
  }
  if (t.includes('book') || t.includes('reschedul') || t.includes('assign') || t.includes('cancel')) {
    return 'bookings';
  }
  return 'activity';
}

/** The line the professional should start next (canonical ordering). */
export function nextScheduledLine(lines: readonly FlowLine[] | null | undefined): FlowLine | null {
  if (!lines?.length) return null;
  return (
    lines
      .filter(line => line.session_status === 'scheduled')
      .sort(
        (a, b) =>
          String(a.start_time ?? '').localeCompare(String(b.start_time ?? '')) ||
          String(a.id).localeCompare(String(b.id)),
      )[0] ?? null
  );
}

/** The line currently executing, if any. */
export function activeLine(lines: readonly FlowLine[] | null | undefined): FlowLine | null {
  if (!lines?.length) return null;
  return lines.find(line => line.session_status === 'in_progress') ?? null;
}

/** A booking is fully done only when every line is completed. */
export function bookingFullyCompleted(lines: readonly FlowLine[] | null | undefined): boolean {
  if (!lines?.length) return false;
  return lines.every(line => line.session_status === 'completed');
}

/** Real execution start of the running session — never a derived timestamp. */
export function runningStartedAt(lines: readonly FlowLine[] | null | undefined): string | null {
  return activeLine(lines)?.started_at ?? null;
}
