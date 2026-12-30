'use client';

import { useEffect, useMemo, useState } from 'react';
import Link from 'next/link';
import Image from 'next/image';
import { useRouter } from 'next/navigation';
import { useQuery } from '@tanstack/react-query';
import {
  AlertCircle,
  ArrowUpRight,
  CalendarPlus,
  Check,
  CheckCircle2,
  CreditCard,
  UserPlus,
} from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { useRole } from '@/contexts/RoleContext';
import { useCategory } from '@/contexts/CategoryContext';
import { providerRoutes } from '@/lib/routes';
import WalkInModal from '@/components/booking/WalkInModal';
import DelayIntelligencePanel from '@/components/delays/DelayIntelligencePanel';
import FloatingControlCentre, { type ControlCentreAction } from '@/components/ui/FloatingControlCentre';
import type { ApiBooking } from '@/app/[slug]/(business)/dashboard/page';
import { isActiveSessionRow, isBetweenServiceRow, type PulseBooking } from '@/components/pulse/usePulseSnapshot';

export type ManagerStaffMember = {
  id: string;
  name: string;
  photo_url?: string | null;
  job_title?: string | null;
  profession?: string | null;
  specialist_id?: string | null;
  hours?: Record<string, string>;
  active?: boolean;
};

interface ManagerDashboardProps {
  userName: string;
  bookings?: ApiBooking[];
  staff?: ManagerStaffMember[];
}

type ContextKey = 'morning' | 'active' | 'closing' | 'planning';
type AvailabilityState = 'available' | 'booked' | 'off_duty' | 'unknown';

const CONTEXTS: { key: ContextKey; label: string }[] = [
  { key: 'morning', label: 'Morning' },
  { key: 'active', label: 'During work' },
  { key: 'closing', label: 'Closing' },
  { key: 'planning', label: 'Planning' },
];

const INACTIVE_STATUSES = new Set(['cancelled', 'canceled', 'rejected', 'expired', 'no_show']);
const ATTENTION_STATUSES = new Set(['pending', 'pending_approval', 'pending_payment', 'awaiting_approval', 'waiting']);

const AVATAR_TONES = [
  'bg-brand/15 text-brand-ink',
  'bg-ok/15 text-ok',
  'bg-warn/15 text-warn',
  'bg-panel-2 text-ink',
];

function parseMinutes(hhmm?: string | null): number | null {
  if (!hhmm) return null;
  const parts = hhmm.slice(0, 5).split(':').map(Number);
  if (parts.length < 2 || Number.isNaN(parts[0]) || Number.isNaN(parts[1])) return null;
  return parts[0] * 60 + parts[1];
}

function formatHour(minutes: number): string {
  const h = Math.floor(minutes / 60);
  const m = minutes % 60;
  return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}`;
}

function addDaysISO(iso: string, days: number): string {
  const d = new Date(iso + 'T12:00:00Z');
  d.setUTCDate(d.getUTCDate() + days);
  return d.toISOString().slice(0, 10);
}

function formatMoney(value: number | null | undefined, currency?: string | null): string {
  if (value === null || value === undefined) return 'Unavailable';
  const n = value.toLocaleString(undefined, { maximumFractionDigits: 2 });
  return currency ? `${currency} ${n}` : n;
}

function getInitials(name?: string | null): string {
  const words = (name || '').trim().split(/\s+/).filter(Boolean);
  if (!words.length) return 'M';
  return words.slice(0, 2).map(w => w[0]).join('').toUpperCase();
}

function suggestContext(
  nowMinutes: number,
  openTime?: string | null,
  closeTime?: string | null,
): ContextKey {
  const openMin = parseMinutes(openTime);
  const closeMin = parseMinutes(closeTime);
  if (openMin !== null && closeMin !== null && closeMin > openMin) {
    if (nowMinutes < openMin + 30) return 'morning';
    if (nowMinutes >= closeMin - 90 && nowMinutes < closeMin + 60) return 'closing';
    if (nowMinutes >= closeMin + 60) return 'planning';
    return 'active';
  }
  if (nowMinutes < 9 * 60) return 'morning';
  if (nowMinutes < 17 * 60) return 'active';
  if (nowMinutes < 20 * 60) return 'closing';
  return 'planning';
}

function greetingForHour(hour: number): string {
  if (hour < 12) return 'Good morning';
  if (hour < 17) return 'Good afternoon';
  if (hour < 22) return 'Good evening';
  return 'Working late';
}

function elapsedMinutesFrom(timestamp?: string | null, nowMs?: number): number | null {
  if (!timestamp || !nowMs) return null;
  const started = new Date(timestamp).getTime();
  if (Number.isNaN(started) || started > nowMs) return null;
  return Math.floor((nowMs - started) / 60000);
}

/**
 * Parse a configured daily hours string like "09:00 - 18:00" or "09:00–18:00".
 * Returns 'closed' when explicitly closed, or null when missing/unparseable.
 */
function parseShift(raw?: string | null): { start: number; end: number } | 'closed' | null {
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

function bookingBelongsTo(b: ApiBooking, member: ManagerStaffMember): boolean {
  return (
    b.staff?.id === member.id ||
    b.staff_id === member.id ||
    (!!member.specialist_id && b.specialist?.id === member.specialist_id)
  );
}

function StaffAvatar({ member, toneIndex, size = 36 }: { member: ManagerStaffMember; toneIndex: number; size?: number }) {
  const cls = size <= 32 ? 'size-8 text-[11px]' : 'size-9 text-xs';
  return (
    <span
      className={`grid shrink-0 place-items-center overflow-hidden rounded-full font-semibold ${cls} ${
        AVATAR_TONES[toneIndex % AVATAR_TONES.length]
      }`}
    >
      {member.photo_url ? (
        <Image unoptimized src={member.photo_url} alt="" width={size} height={size} className="size-full object-cover" />
      ) : (
        getInitials(member.name)
      )}
    </span>
  );
}

function availabilityBadge(state: AvailabilityState) {
  switch (state) {
    case 'available':
      return { label: 'Available', cls: 'bg-ok/10 text-ok' };
    case 'booked':
      return { label: 'Booked', cls: 'bg-brand/15 text-brand-ink' };
    case 'off_duty':
      return { label: 'Off duty', cls: 'bg-panel-2 text-ink-soft' };
    case 'unknown':
    default:
      return { label: 'Schedule unknown', cls: 'bg-panel-2 text-ink-soft' };
  }
}

export default function ManagerDashboard({
  userName,
  bookings: initialBookings,
  staff: initialStaff,
}: ManagerDashboardProps) {
  const router = useRouter();
  const {
    user,
    role,
    organizationId,
    providerId,
    locationId,
    activeProvider,
    activeLocation,
    providerSlug,
    capabilities,
  } = useRole();
  const { terminology } = useCategory();
  const routes = providerRoutes(providerSlug);

  const [now, setNow] = useState(() => new Date());
  const [manualContext, setManualContext] = useState<ContextKey | null>(null);
  const [walkInOpen, setWalkInOpen] = useState(false);

  useEffect(() => {
    const timer = setInterval(() => setNow(new Date()), 60000);
    return () => clearInterval(timer);
  }, []);

  const bookingsQuery = useQuery({
    queryKey: ['bookings', providerId, locationId],
    queryFn: () =>
      apiClient.getBookings({
        provider_id: providerId,
        ...(locationId ? { location_id: locationId } : {}),
      }),
    enabled: !!providerId && !initialBookings,
    refetchInterval: 15000,
    refetchIntervalInBackground: false,
  });

  const staffQuery = useQuery({
    queryKey: ['staff', providerId, providerSlug, locationId, 'directory'],
    queryFn: () =>
      apiClient.getStaff({
        provider_id: providerId,
        location_id: locationId || undefined,
        directory: 1,
      }),
    enabled: !!providerId && !initialStaff,
  });

  const summary = useQuery({
    queryKey: ['operational-dashboard', organizationId, providerId, locationId],
    queryFn: () => apiClient.getOperationalDashboard(organizationId!, providerId!, locationId),
    enabled: !!organizationId && !!providerId,
    refetchInterval: 60000,
    retry: false,
  });

  // Authoritative daily collections for the active location's timezone & scope.
  const canViewPayments = capabilities?.view_payments ?? capabilities?.manage_payments ?? true;
  const dailyTxQuery = useQuery({
    queryKey: ['transactions-daily', providerId, locationId, organizationId],
    queryFn: () => apiClient.getTransactions({ workspace: 1 }),
    enabled: !!providerId && canViewPayments,
    refetchInterval: 60000,
    retry: false,
  });

  const floorQuery = useQuery({
    queryKey: ['floor-snapshot', providerId, locationId],
    queryFn: () => apiClient.getFloorSnapshot(),
    enabled: !!providerId && !!locationId,
    refetchInterval: 20000,
    retry: false,
  });

  const bookings: ApiBooking[] = useMemo(() => {
    if (Array.isArray(initialBookings)) return initialBookings;
    return Array.isArray(bookingsQuery.data) ? bookingsQuery.data : [];
  }, [initialBookings, bookingsQuery.data]);

  const staff: ManagerStaffMember[] = useMemo(() => {
    if (Array.isArray(initialStaff)) return initialStaff;
    return Array.isArray(staffQuery.data) ? staffQuery.data : [];
  }, [initialStaff, staffQuery.data]);

  const ops = summary.isError ? undefined : summary.data;
  const timezone = ops?.timezone || activeLocation?.timezone || activeProvider?.timezone || undefined;

  const dateParts = new Intl.DateTimeFormat('en-CA', {
    timeZone: timezone,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).formatToParts(now);
  const part = (type: string) => dateParts.find(p => p.type === type)?.value;
  const today = ops?.date || `${part('year')}-${part('month')}-${part('day')}`;
  const tomorrow = addDaysISO(today, 1);

  const timeParts = new Intl.DateTimeFormat('en-GB', {
    timeZone: timezone,
    hour: '2-digit',
    minute: '2-digit',
    hour12: false,
  }).formatToParts(now);
  const nowHour = Number(timeParts.find(p => p.type === 'hour')?.value ?? now.getHours());
  const nowMinute = Number(timeParts.find(p => p.type === 'minute')?.value ?? now.getMinutes());
  const nowMinutes = nowHour * 60 + nowMinute;

  const suggested = suggestContext(nowMinutes, ops?.status.open_time, ops?.status.close_time);
  const activeContext = manualContext ?? suggested;

  // Personalized operator identity — never substitute business name.
  const operatorName = (user?.name || userName || '').trim();
  const operatorFirstName =
    operatorName && !operatorName.includes('@') ? operatorName.split(/\s+/)[0] : '';
  const operatorInitial = operatorName ? operatorName[0].toUpperCase() : 'M';
  const greeting = `${greetingForHour(nowHour)}${operatorFirstName ? `, ${operatorFirstName}` : ''}.`;

  // Deduplicate identical business & location names.
  const businessName = (activeProvider?.display_name || '').trim();
  const locationName = (activeLocation?.name || ops?.scope.label || '').trim();
  const roleLabel = role === 'manager' ? 'Manager' : role;
  const contextLine = [
    businessName,
    locationName && locationName.toLowerCase() !== businessName.toLowerCase() ? locationName : '',
    roleLabel,
  ]
    .filter(Boolean)
    .join(' · ');

  // Actual current operating state (distinct from manual tab preview).
  const operatingBadge = useMemo(() => {
    const h = ops?.status.hours;
    const range =
      ops?.status.open_time && ops.status.close_time
        ? `${ops.status.open_time} – ${ops.status.close_time}`
        : null;
    if (h === 'open') return { label: range ? `Open · ${range}` : 'Open', cls: 'bg-ok/10 text-ok' };
    if (h === 'closed') return { label: range ? `Closed · ${range}` : 'Closed', cls: 'bg-panel text-ink-soft' };
    return { label: range ? `Hours · ${range}` : 'Hours unavailable', cls: 'bg-panel text-ink-soft' };
  }, [ops?.status]);

  const formattedDate = now.toLocaleDateString('en-US', {
    timeZone: timezone,
    weekday: 'long',
    day: 'numeric',
    month: 'long',
  });
  const tomorrowFormatted = new Date(tomorrow + 'T12:00:00Z').toLocaleDateString('en-US', {
    timeZone: 'UTC',
    weekday: 'long',
    day: 'numeric',
    month: 'long',
  });
  const todayWeekday = new Intl.DateTimeFormat('en-GB', { weekday: 'long', timeZone: timezone }).format(now);
  const tomorrowWeekday = new Intl.DateTimeFormat('en-GB', { weekday: 'long', timeZone: 'UTC' }).format(
    new Date(tomorrow + 'T12:00:00Z'),
  );

  // Real bookings lists
  const todayBookings = useMemo(
    () => bookings.filter(b => b.date?.slice(0, 10) === today).sort((a, b) => a.time.localeCompare(b.time)),
    [bookings, today],
  );
  const tomorrowBookings = useMemo(
    () => bookings.filter(b => b.date?.slice(0, 10) === tomorrow).sort((a, b) => a.time.localeCompare(b.time)),
    [bookings, tomorrow],
  );

  const liveToday = useMemo(
    () => todayBookings.filter(b => !INACTIVE_STATUSES.has(b.status)),
    [todayBookings],
  );
  const liveTomorrow = useMemo(
    () => tomorrowBookings.filter(b => !INACTIVE_STATUSES.has(b.status)),
    [tomorrowBookings],
  );
  const completedToday = useMemo(
    () => todayBookings.filter(b => b.status === 'completed'),
    [todayBookings],
  );
  const cancelledToday = useMemo(
    () => todayBookings.filter(b => INACTIVE_STATUSES.has(b.status)),
    [todayBookings],
  );
  const pendingToday = useMemo(
    () => liveToday.filter(b => ATTENTION_STATUSES.has(b.status)),
    [liveToday],
  );
  const unassignedToday = useMemo(
    () => liveToday.filter(b => !b.specialist?.id && !b.staff?.id && !b.staff_id && b.status !== 'completed'),
    [liveToday],
  );
  const upcomingToday = useMemo(
    () =>
      liveToday.filter(b => {
        if (b.status === 'completed') return false;
        const m = parseMinutes(b.time);
        return m === null || m >= nowMinutes - 15;
      }),
    [liveToday, nowMinutes],
  );
  const unresolvedToday = useMemo(() => liveToday.filter(b => b.status !== 'completed'), [liveToday]);

  // Live Floor snapshot rows
  const floorRows = useMemo(() => {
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

  // Only rows where a service session is genuinely executing count as "in service";
  // appointments between services stay visible as commitments instead.
  const inServiceRows = useMemo(
    () => floorRows.filter(b => isActiveSessionRow(b)),
    [floorRows],
  );
  const betweenServiceRows = useMemo(
    () => floorRows.filter(b => isBetweenServiceRow(b)),
    [floorRows],
  );
  const waitingRows = useMemo(
    () => floorRows.filter(b => b.status === 'waiting' || b.status === 'arrived'),
    [floorRows],
  );

  // Unified schedule integrity across Morning, Live Floor, and Planning
  const activeMembers = useMemo(() => staff.filter(m => m.active !== false), [staff]);

  const occupiedNowIds = useMemo(() => {
    const set = new Set<string>();
    // Actively executing sessions first, then committed (between-service) appointments.
    for (const b of [...inServiceRows, ...betweenServiceRows]) {
      if (b.staff?.id) set.add(b.staff.id);
      if (b.staff_id) set.add(b.staff_id);
      if (b.specialist?.id) set.add(b.specialist.id);
    }
    for (const b of liveToday) {
      if (b.status === 'completed') continue;
      const start = parseMinutes(b.time);
      if (start === null) continue;
      const end = start + (b.service?.duration ?? 30);
      if (nowMinutes >= start && nowMinutes < end) {
        if (b.staff?.id) set.add(b.staff.id);
        if (b.staff_id) set.add(b.staff_id);
        if (b.specialist?.id) set.add(b.specialist.id);
      }
    }
    return set;
  }, [inServiceRows, betweenServiceRows, liveToday, nowMinutes]);

  const todayStaffStatus = useMemo(() => {
    return activeMembers.map(member => {
      const busy =
        occupiedNowIds.has(member.id) || (!!member.specialist_id && occupiedNowIds.has(member.specialist_id));
      const rawHours = member.hours?.[todayWeekday];
      const shift = parseShift(rawHours);
      let state: AvailabilityState;
      if (busy) state = 'booked';
      else if (!member.specialist_id) state = 'unknown';
      else if (shift === 'closed') state = 'off_duty';
      else if (shift === null) state = 'unknown';
      else if (nowMinutes < shift.start || nowMinutes >= shift.end) state = 'off_duty';
      else state = 'available';
      return { member, state, shift, rawHours };
    });
  }, [activeMembers, occupiedNowIds, todayWeekday, nowMinutes]);

  const morningScheduledCount = useMemo(
    () =>
      activeMembers.filter(m => {
        if (!m.specialist_id) return false;
        const shift = parseShift(m.hours?.[todayWeekday]);
        return shift !== null && shift !== 'closed';
      }).length,
    [activeMembers, todayWeekday],
  );

  const tomorrowCoverage = useMemo(() => {
    return activeMembers.map(member => {
      const rawHours = member.hours?.[tomorrowWeekday];
      const shift = parseShift(rawHours);
      const state: AvailabilityState =
        !member.specialist_id || shift === null ? 'unknown' : shift === 'closed' ? 'off_duty' : 'available';
      return { member, state, shift, rawHours };
    });
  }, [activeMembers, tomorrowWeekday]);

  const tomorrowScheduledCount = useMemo(
    () => tomorrowCoverage.filter(r => r.state === 'available').length,
    [tomorrowCoverage],
  );

  const availableNow = useMemo(() => todayStaffStatus.filter(s => s.state === 'available'), [todayStaffStatus]);
  const offOrUnknownCount = useMemo(
    () => todayStaffStatus.filter(s => s.state === 'off_duty' || s.state === 'unknown').length,
    [todayStaffStatus],
  );

  // Authoritative daily collections (FinanceAnalyticsService::collections on backend)
  const dailyCollections = useMemo(() => {
    type DailyTxRow = {
      type?: string;
      status?: string;
      currency?: string;
      gross_amount?: string | number;
      paid_at?: string | null;
      payment_method?: { display_name?: string } | null;
      paymentMethod?: { display_name?: string } | null;
    };
    type DailyPayload = {
      from?: string;
      to?: string;
      zone?: string;
      rows?: DailyTxRow[];
      collections?: Record<string, { total_received?: number; total_refunds?: number }>;
    };
    const payload = dailyTxQuery.data as DailyPayload | undefined;
    if (!payload || dailyTxQuery.isError) return null;

    const collections = payload.collections ?? {};
    const currencies = Object.keys(collections);
    const currency = currencies.length === 1 ? currencies[0] : ops?.financials?.currency ?? null;
    const received =
      currencies.length === 1 ? (collections[currencies[0]]?.total_received ?? 0) : currencies.length === 0 ? 0 : null;
    const refunds =
      currencies.length === 1 ? (collections[currencies[0]]?.total_refunds ?? 0) : currencies.length === 0 ? 0 : null;

    const methodTotals = new Map<string, number>();
    if (currencies.length === 1) {
      for (const row of payload.rows ?? []) {
        if (row.type !== 'payment' || row.status !== 'completed' || !row.paid_at) continue;
        const label = row.payment_method?.display_name || row.paymentMethod?.display_name;
        if (!label) continue;
        const amount = Number(row.gross_amount ?? 0);
        if (!Number.isFinite(amount)) continue;
        methodTotals.set(label, (methodTotals.get(label) ?? 0) + amount);
      }
    }

    return {
      date: payload.from ?? today,
      currency,
      received,
      refunds,
      multipleCurrencies: currencies.length > 1,
      byCurrency: collections,
      methods: Array.from(methodTotals.entries())
        .map(([label, amount]) => ({ label, amount }))
        .sort((a, b) => b.amount - a.amount),
    };
  }, [dailyTxQuery.data, dailyTxQuery.isError, ops?.financials?.currency, today]);

  // Team service summary for Closing
  const teamServiceCounts = useMemo(() => {
    const counts = new Map<string, { name: string; count: number }>();
    for (const b of completedToday) {
      const id = b.specialist?.id || b.staff?.id || b.staff_id;
      const name = b.specialist?.name || b.staff?.name;
      if (!id || !name) continue;
      const prev = counts.get(id);
      counts.set(id, { name, count: (prev?.count ?? 0) + 1 });
    }
    return Array.from(counts.values()).sort((a, b) => b.count - a.count);
  }, [completedToday]);

  // Planning 2-hour buckets spanning ACTUAL operating hours (with fallback 08:00–18:00)
  const tomorrowBuckets = useMemo(() => {
    const openMin = parseMinutes(ops?.status.open_time) ?? 8 * 60;
    const closeMin = parseMinutes(ops?.status.close_time) ?? 18 * 60;
    const startH = Math.floor(openMin / 60);
    const endH = Math.ceil(closeMin / 60);
    const buckets: { label: string; from: number; to: number; count: number }[] = [];
    for (let h = startH; h < endH; h += 2) {
      const toH = Math.min(h + 2, endH);
      buckets.push({
        label: `${h}–${toH}`,
        from: h * 60,
        to: toH * 60,
        count: 0,
      });
    }
    if (!buckets.length) {
      buckets.push({ label: '8–18', from: 8 * 60, to: 18 * 60, count: 0 });
    }
    for (const b of liveTomorrow) {
      const m = parseMinutes(b.time);
      if (m === null) continue;
      const bucket = buckets.find(bk => m >= bk.from && m < bk.to);
      if (bucket) bucket.count += 1;
    }
    return buckets;
  }, [liveTomorrow, ops?.status.open_time, ops?.status.close_time]);

  // Accurately handle equally busy booking windows (ties)
  const busiestSummary = useMemo(() => {
    const max = Math.max(...tomorrowBuckets.map(b => b.count), 0);
    if (max === 0) return null;
    const winners = tomorrowBuckets.filter(b => b.count === max);
    const labels = winners.map(w => `${formatHour(w.from)} – ${formatHour(w.to)}`);
    return {
      count: max,
      label: winners.length === 1 ? `Busiest window: ${labels[0]}` : `Busiest windows: ${labels.join(', ')}`,
    };
  }, [tomorrowBuckets]);

  // Detect overlapping bookings for tomorrow
  const tomorrowConflicts = useMemo(() => {
    let conflicts = 0;
    const byStaff = new Map<string, ApiBooking[]>();
    for (const b of liveTomorrow) {
      const key = b.specialist?.id || b.staff?.id || b.staff_id;
      if (!key) continue;
      byStaff.set(key, [...(byStaff.get(key) ?? []), b]);
    }
    for (const rows of byStaff.values()) {
      for (let i = 0; i < rows.length; i++) {
        const aStart = parseMinutes(rows[i].time);
        const aEnd = aStart !== null ? aStart + (rows[i].service?.duration ?? 30) : null;
        for (let j = i + 1; j < rows.length; j++) {
          const bStart = parseMinutes(rows[j].time);
          if (aStart !== null && aEnd !== null && bStart !== null && bStart < aEnd) {
            conflicts += 1;
          }
        }
      }
    }
    return conflicts;
  }, [liveTomorrow]);

  const earlyBookings = useMemo(
    () =>
      liveToday.filter(b => {
        const m = parseMinutes(b.time);
        return m !== null && m < 10 * 60;
      }),
    [liveToday],
  );

  // Continuous team schedule window (6-hour rolling window centered around now)
  const timelineWindow = useMemo(() => {
    const startH = Math.max(7, Math.min(17, nowHour - 1));
    const endH = startH + 6;
    const startMin = startH * 60;
    const endMin = endH * 60;
    const ticks = Array.from({ length: 6 }, (_, i) => startH + i);
    const nowPct = nowMinutes >= startMin && nowMinutes <= endMin ? ((nowMinutes - startMin) / (endMin - startMin)) * 100 : null;
    return { startMin, endMin, span: endMin - startMin, ticks, nowPct };
  }, [nowHour, nowMinutes]);

  // Authorized Floating Control Centre actions
  const canCreateBooking = capabilities?.manage_bookings ?? true;
  const controlActions: ControlCentreAction[] = useMemo(() => {
    const list: ControlCentreAction[] = [];
    if (canCreateBooking) {
      list.push({
        id: 'walk-in',
        label: 'Walk-in',
        description: locationId ? 'Receive a customer now' : 'Select a location first',
        icon: <UserPlus size={16} />,
        disabled: !locationId,
        onSelect: () => setWalkInOpen(true),
      });
      list.push({
        id: 'new-booking',
        label: 'New booking',
        description: 'Schedule an appointment',
        icon: <CalendarPlus size={16} />,
        onSelect: () => router.push(`/${providerSlug}/booking?date=${today}`),
      });
    }
    if (canViewPayments) {
      list.push({
        id: 'payment',
        label: 'Payment',
        description: 'Record a collection',
        icon: <CreditCard size={16} />,
        onSelect: () => router.push(routes.payments),
      });
    }
    return list;
  }, [canCreateBooking, canViewPayments, locationId, providerSlug, today, router, routes.payments]);

  const contextSubtitle: Record<ContextKey, string> = {
    morning: "Let's prepare for today's customers.",
    active: 'Keep the floor running smoothly.',
    closing: 'Resolve remaining matters before closing.',
    planning: 'Anticipate demand and organize your team.',
  };

  const card = 'min-w-0 rounded-[22px] bg-panel p-4 sm:p-5';
  const nextAppt = upcomingToday[0];
  const nextMinutesAway = nextAppt
    ? (() => {
        const m = parseMinutes(nextAppt.time);
        return m !== null ? m - nowMinutes : null;
      })()
    : null;
  const financials = ops?.financials;
  const completedRatio = liveToday.length > 0 ? Math.round((completedToday.length / liveToday.length) * 100) : 0;
  const attentionCount = pendingToday.length + unassignedToday.length;
  const outstandingScopeLabel = locationId ? 'Current balance · this location' : 'Current balance · all locations';

  return (
    <div className="mx-auto max-w-6xl min-w-0 space-y-4 px-1.5 py-2 pb-28 text-ink tabular-nums sm:p-4 lg:pb-10">
      <DelayIntelligencePanel />
      {/* Top context bar: manual view switcher distinct from actual operating state */}
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div className="flex flex-wrap items-center gap-2">
          <div role="tablist" aria-label="Operational context" className="inline-flex rounded-full bg-panel p-1">
            {CONTEXTS.map(ctx => {
              const active = activeContext === ctx.key;
              return (
                <button
                  key={ctx.key}
                  type="button"
                  role="tab"
                  aria-selected={active}
                  onClick={() => setManualContext(ctx.key)}
                  className={`rounded-full px-3 py-1.5 text-xs font-medium transition-colors ${
                    active ? 'bg-brand text-on-brand' : 'text-ink-soft hover:text-ink'
                  }`}
                >
                  {ctx.label}
                </button>
              );
            })}
          </div>
          {manualContext !== null && manualContext !== suggested && (
            <button
              type="button"
              onClick={() => setManualContext(null)}
              className="text-[11px] font-medium text-brand-ink hover:underline"
            >
              Return to {CONTEXTS.find(c => c.key === suggested)?.label}
            </button>
          )}
        </div>

        <span className={`inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-[11px] font-medium ${operatingBadge.cls}`}>
          {ops?.status.hours === 'open' && <span className="size-1.5 rounded-full bg-ok" />}
          {operatingBadge.label}
        </span>
      </div>

      {/* Personalized Header */}
      <header className="flex items-start justify-between gap-4 pt-0.5 pb-1">
        <div className="min-w-0">
          <p className="text-[11px] font-semibold uppercase tracking-[0.12em] text-ink-soft">
            {activeContext === 'planning' ? `Looking ahead · ${tomorrowFormatted}` : formattedDate}
          </p>
          <h1 className="mt-0.5 break-words text-2xl font-semibold tracking-tight sm:text-[30px] sm:leading-tight">
            {greeting}
          </h1>
          <p className="mt-0.5 text-sm text-ink-soft">{contextSubtitle[activeContext]}</p>
          {contextLine && <p className="mt-0.5 text-xs text-ink-soft">{contextLine}</p>}
        </div>
        <span
          aria-hidden="true"
          className="grid size-10 shrink-0 place-items-center rounded-full bg-brand/15 text-sm font-semibold text-brand-ink"
        >
          {operatorInitial}
        </span>
      </header>

      {/* ── MORNING — PREPARATION ───────────────────────────────────────── */}
      {activeContext === 'morning' && (
        <div className="space-y-4">
          <div className="grid gap-4 lg:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)]">
            <section className={card}>
              <h2 className="text-sm font-semibold">Morning briefing</h2>
              <div className="mt-3 flex items-baseline gap-2">
                <strong className="text-3xl font-semibold tracking-tight">{liveToday.length}</strong>
                <span className="text-sm text-ink-soft">
                  {liveToday.length === 1 ? 'booking today' : 'bookings today'}
                </span>
              </div>
              <p className="mt-1 text-xs text-ink-soft">
                {liveToday[0] ? `First appointment at ${liveToday[0].time.slice(0, 5)}` : 'No appointments scheduled yet'}
              </p>

              <div className="mt-4 grid grid-cols-3 gap-3 border-t border-edge-soft pt-3.5 text-sm">
                <div>
                  <strong className="block text-xl font-semibold">{morningScheduledCount}</strong>
                  <span className="text-xs text-ink-soft">Scheduled</span>
                </div>
                <div>
                  <strong className="block text-xl font-semibold">{earlyBookings.length}</strong>
                  <span className="text-xs text-ink-soft">Before 10:00</span>
                </div>
                <div>
                  <strong className="block text-xl font-semibold">{ops?.status.open_time || '—'}</strong>
                  <span className="text-xs text-ink-soft">Opening</span>
                </div>
              </div>
            </section>

            <section className={card + ' flex flex-col'}>
              <h2 className="text-sm font-semibold">Business readiness</h2>
              <ul className="mt-3 space-y-2.5 text-sm">
                <li className="flex items-center gap-2.5">
                  <Check size={15} className={ops?.status.open_time ? 'text-ok' : 'text-ink-soft'} />
                  <span>
                    {ops?.status.open_time
                      ? `Operating hours set (${ops.status.open_time} – ${ops.status.close_time})`
                      : 'Operating hours not set'}
                  </span>
                </li>
                <li className="flex items-center gap-2.5">
                  <Check size={15} className={ops?.status.public_booking_enabled ? 'text-ok' : 'text-ink-soft'} />
                  <span>
                    {ops?.status.public_booking_enabled === true
                      ? 'Online booking enabled'
                      : ops?.status.public_booking_enabled === false
                        ? 'Online booking paused'
                        : 'Online booking status unavailable'}
                  </span>
                </li>
                <li className="flex items-center gap-2.5">
                  {attentionCount > 0 ? (
                    <AlertCircle size={15} className="text-warn" />
                  ) : (
                    <CheckCircle2 size={15} className="text-ok" />
                  )}
                  <span>
                    {attentionCount > 0
                      ? `${pendingToday.length} pending · ${unassignedToday.length} unassigned`
                      : 'All caught up'}
                  </span>
                </li>
              </ul>
              <Link href={routes.pulse} className="mt-auto inline-flex items-center gap-1 pt-4 text-xs font-semibold text-brand-ink">
                Review in Pulse <ArrowUpRight size={13} />
              </Link>
            </section>
          </div>

          <div className="grid gap-4 lg:grid-cols-2">
            <section className={card + ' flex flex-col'}>
              <h2 className="text-sm font-semibold">Who’s scheduled today?</h2>
              {!todayStaffStatus.length ? (
                <p className="mt-3 text-sm text-ink-soft">No team members in this location.</p>
              ) : (
                <div className="mt-3 divide-y divide-edge-soft">
                  {todayStaffStatus.slice(0, 5).map(({ member, state, rawHours }, i) => {
                    const badge = availabilityBadge(state);
                    return (
                      <div key={member.id} className="flex items-center gap-3 py-2.5 text-sm first:pt-0 last:pb-0">
                        <StaffAvatar member={member} toneIndex={i} />
                        <div className="min-w-0 flex-1">
                          <strong className="block truncate">{member.name}</strong>
                          <span className="block truncate text-xs text-ink-soft">
                            {rawHours || member.job_title || member.profession || 'No shift set'}
                          </span>
                        </div>
                        <span className={`shrink-0 rounded-full px-2.5 py-0.5 text-[11px] font-medium ${badge.cls}`}>
                          {badge.label}
                        </span>
                      </div>
                    );
                  })}
                </div>
              )}
              <Link href={routes.staff} className="mt-auto inline-flex items-center gap-1 pt-3.5 text-xs font-semibold text-brand-ink">
                View full roster <ArrowUpRight size={13} />
              </Link>
            </section>

            <section className={card + ' flex flex-col'}>
              <h2 className="text-sm font-semibold">First appointments</h2>
              {!liveToday.length ? (
                <p className="mt-3 text-sm text-ink-soft">No appointments scheduled today.</p>
              ) : (
                <div className="mt-3 divide-y divide-edge-soft">
                  {liveToday.slice(0, 4).map(b => (
                    <Link
                      key={b.id}
                      href={`${routes.bookings}?appointment=${encodeURIComponent(b.id)}`}
                      className="flex items-center gap-3 py-2.5 first:pt-0 last:pb-0 hover:opacity-80"
                    >
                      <time className="w-12 shrink-0 text-sm font-semibold">{b.time.slice(0, 5)}</time>
                      <div className="min-w-0 flex-1">
                        <strong className="block truncate text-sm">{b.customer?.name || 'Guest'}</strong>
                        <p className="truncate text-xs text-ink-soft">
                          {[b.service?.name, b.specialist?.name || b.staff?.name || 'Unassigned'].filter(Boolean).join(' · ')}
                        </p>
                      </div>
                    </Link>
                  ))}
                </div>
              )}
              <Link href={routes.bookings} className="mt-auto inline-flex items-center gap-1 pt-3.5 text-xs font-semibold text-brand-ink">
                Open agenda <ArrowUpRight size={13} />
              </Link>
            </section>
          </div>
        </div>
      )}

      {/* ── ACTIVE OPERATIONS — COORDINATION ────────────────────────────── */}
      {activeContext === 'active' && (
        <div className="space-y-4">
          <div className="grid gap-4 lg:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)]">
            {/* Live Floor */}
            <section className={card + ' flex flex-col'}>
              <div className="flex items-center justify-between gap-2">
                <h2 className="flex items-center gap-2 text-sm font-semibold">
                  <span className="size-2 rounded-full bg-ok" />
                  Live Floor
                </h2>
                <Link href={routes.pulse} className="inline-flex items-center gap-1 text-xs font-semibold text-brand-ink">
                  Pulse <ArrowUpRight size={13} />
                </Link>
              </div>

              <div className="mt-3 grid grid-cols-3 gap-3">
                <div>
                  <strong className="block text-2xl font-semibold text-brand-ink">{inServiceRows.length}</strong>
                  <span className="text-xs text-ink-soft">In service</span>
                </div>
                <div>
                  <strong className="block text-2xl font-semibold text-ok">{availableNow.length}</strong>
                  <span className="text-xs text-ink-soft">Available</span>
                </div>
                <div>
                  <strong className="block text-2xl font-semibold text-warn">{waitingRows.length}</strong>
                  <span className="text-xs text-ink-soft">Waiting</span>
                </div>
              </div>

              {inServiceRows.length > 0 ? (
                <div className="mt-4 space-y-2">
                  {inServiceRows.slice(0, 4).map((b, i) => {
                    const startedAt = (b as { started_at?: string | null }).started_at ?? null;
                    const elapsed = elapsedMinutesFrom(startedAt, now.getTime());
                    return (
                      <Link
                        key={b.id}
                        href={`${routes.bookings}?appointment=${encodeURIComponent(b.id)}`}
                        className="flex items-center gap-3 rounded-2xl bg-panel-2 p-2.5 transition hover:opacity-90"
                      >
                        <span
                          className={`grid size-8 shrink-0 place-items-center rounded-full text-[11px] font-semibold ${
                            AVATAR_TONES[i % AVATAR_TONES.length]
                          }`}
                        >
                          {getInitials(b.specialist?.name || b.staff?.name || b.customer?.name)}
                        </span>
                        <div className="min-w-0 flex-1">
                          <strong className="block truncate text-sm">
                            {b.specialist?.name || b.staff?.name || 'Assigned team'}
                          </strong>
                          <span className="block truncate text-xs text-ink-soft">
                            {[b.customer?.name || 'Guest', b.service?.name].filter(Boolean).join(' · ')}
                          </span>
                        </div>
                        <span className="shrink-0 text-xs font-medium text-ink-soft">
                          {elapsed !== null ? `${elapsed} min elapsed` : 'In progress'}
                        </span>
                      </Link>
                    );
                  })}
                </div>
              ) : (
                <p className="mt-4 rounded-xl bg-panel-2 px-3.5 py-2.5 text-xs text-ink-soft">
                  No services currently in progress.
                </p>
              )}

              {availableNow.length > 0 ? (
                <div className="mt-auto flex flex-wrap items-center gap-1.5 border-t border-edge-soft pt-3">
                  <span className="mr-1 text-xs text-ink-soft">Available now</span>
                  {availableNow.slice(0, 4).map(({ member }) => (
                    <span
                      key={member.id}
                      className="inline-flex items-center gap-1.5 rounded-full bg-ok/10 px-2.5 py-0.5 text-xs font-medium text-ok"
                    >
                      <span className="size-1.5 rounded-full bg-ok" />
                      {member.name.split(/\s+/)[0]}
                    </span>
                  ))}
                </div>
              ) : offOrUnknownCount > 0 ? (
                <p className="mt-auto border-t border-edge-soft pt-3 text-xs text-ink-soft">
                  {offOrUnknownCount} off duty or without an active shift schedule.
                </p>
              ) : null}
            </section>

            {/* Coming up next */}
            <section className={card + ' flex flex-col'}>
              <div className="flex items-center justify-between gap-2">
                <h2 className="text-sm font-semibold">Coming up next</h2>
                <Link href={routes.bookings} className="inline-flex items-center gap-1 text-xs font-semibold text-brand-ink">
                  Agenda <ArrowUpRight size={13} />
                </Link>
              </div>

              {nextAppt ? (
                <Link
                  href={`${routes.bookings}?appointment=${encodeURIComponent(nextAppt.id)}`}
                  className="mt-3 block rounded-2xl bg-brand/10 p-3.5 transition hover:bg-brand/15"
                >
                  <p className="text-[11px] font-semibold uppercase tracking-wider text-brand-ink">
                    {nextMinutesAway !== null && nextMinutesAway > 0
                      ? `In ${nextMinutesAway} min`
                      : 'Up next'}
                  </p>
                  <p className="mt-0.5 text-2xl font-semibold tracking-tight">{nextAppt.time.slice(0, 5)}</p>
                  <p className="mt-0.5 text-sm font-semibold">{nextAppt.customer?.name || 'Guest'}</p>
                  <p className="text-xs text-ink-soft">
                    {[nextAppt.service?.name, nextAppt.specialist?.name || nextAppt.staff?.name || 'Unassigned']
                      .filter(Boolean)
                      .join(' · ')}
                  </p>
                </Link>
              ) : (
                <p className="mt-3 rounded-xl bg-panel-2 px-3.5 py-2.5 text-xs text-ink-soft">
                  No more appointments scheduled today.
                </p>
              )}

              {upcomingToday.length > 1 && (
                <div className="mt-2 divide-y divide-edge-soft">
                  {upcomingToday.slice(1, 4).map(b => (
                    <Link
                      key={b.id}
                      href={`${routes.bookings}?appointment=${encodeURIComponent(b.id)}`}
                      className="flex items-center gap-3 py-2 text-sm hover:opacity-80"
                    >
                      <time className="w-12 shrink-0 font-semibold">{b.time.slice(0, 5)}</time>
                      <div className="min-w-0 flex-1">
                        <strong className="block truncate">{b.customer?.name || 'Guest'}</strong>
                        <p className="truncate text-xs text-ink-soft">
                          {[b.service?.name, b.specialist?.name || b.staff?.name || 'Unassigned'].filter(Boolean).join(' · ')}
                        </p>
                      </div>
                    </Link>
                  ))}
                </div>
              )}

              <div className="mt-auto flex items-center justify-between border-t border-edge-soft pt-3 text-xs">
                <span className="text-ink-soft">Remaining today</span>
                <strong className="text-sm font-semibold">{upcomingToday.length}</strong>
              </div>
            </section>
          </div>

          {/* Continuous Team Schedule Timeline */}
          <section className={card}>
            <div className="mb-3 flex items-center justify-between gap-2">
              <h2 className="text-sm font-semibold">Team schedule</h2>
              <Link href={routes.bookings} className="inline-flex items-center gap-1 text-xs font-semibold text-brand-ink">
                Full agenda <ArrowUpRight size={13} />
              </Link>
            </div>
            {!todayStaffStatus.length ? (
              <p className="text-xs text-ink-soft">No team members in this location.</p>
            ) : (
              <div className="overflow-x-auto">
                <div className="min-w-[560px] space-y-2.5">
                  {/* Time ticks */}
                  <div className="grid grid-cols-[136px_minmax(0,1fr)] items-center gap-3">
                    <span />
                    <div className="grid grid-cols-6 text-[11px] text-ink-soft">
                      {timelineWindow.ticks.map(h => (
                        <span key={h}>{String(h).padStart(2, '0')}:00</span>
                      ))}
                    </div>
                  </div>

                  {/* Continuous tracks per professional */}
                  <div className="relative space-y-2.5">
                    {todayStaffStatus.slice(0, 5).map(({ member, shift }, i) => {
                      const memberBookings = liveToday.filter(b => bookingBelongsTo(b, member));
                      const hasShift = shift !== null && shift !== 'closed';
                      const shiftLeftPct =
                        hasShift
                          ? Math.max(0, Math.min(100, ((shift.start - timelineWindow.startMin) / timelineWindow.span) * 100))
                          : 0;
                      const shiftRightPct =
                        hasShift
                          ? Math.max(0, Math.min(100, ((shift.end - timelineWindow.startMin) / timelineWindow.span) * 100))
                          : 0;
                      const shiftWidthPct = Math.max(0, shiftRightPct - shiftLeftPct);

                      return (
                        <div key={member.id} className="grid grid-cols-[136px_minmax(0,1fr)] items-center gap-3">
                          <div className="flex min-w-0 items-center gap-2.5">
                            <StaffAvatar member={member} toneIndex={i} size={32} />
                            <span className="truncate text-sm font-medium">{member.name}</span>
                          </div>

                          <div
                            className={`relative h-9 overflow-hidden rounded-xl ${
                              shift === null ? 'bg-panel-2/60 ring-1 ring-inset ring-edge-soft' : 'bg-panel-2'
                            }`}
                          >
                            {/* Shift availability band */}
                            {hasShift && shiftWidthPct > 0 && (
                              <div
                                className="absolute inset-y-0 bg-ok/12"
                                style={{ left: `${shiftLeftPct}%`, width: `${shiftWidthPct}%` }}
                              />
                            )}

                            {/* Rounded booking blocks */}
                            {memberBookings.map(b => {
                              const start = parseMinutes(b.time);
                              if (start === null) return null;
                              const end = start + (b.service?.duration ?? 30);
                              if (end <= timelineWindow.startMin || start >= timelineWindow.endMin) return null;
                              const leftPct = Math.max(0, ((start - timelineWindow.startMin) / timelineWindow.span) * 100);
                              const rightPct = Math.min(100, ((end - timelineWindow.startMin) / timelineWindow.span) * 100);
                              const widthPct = Math.max(4, rightPct - leftPct);
                              return (
                                <Link
                                  key={b.id}
                                  href={`${routes.bookings}?appointment=${encodeURIComponent(b.id)}`}
                                  title={`${b.time.slice(0, 5)} · ${b.service?.name || 'Booking'} (${b.customer?.name || 'Guest'})`}
                                  style={{ left: `${leftPct}%`, width: `${widthPct}%` }}
                                  className="absolute inset-y-1 flex items-center justify-center truncate rounded-lg bg-brand px-2 text-[11px] font-medium text-on-brand transition hover:brightness-110"
                                >
                                  <span className="truncate">{b.service?.name || 'Booked'}</span>
                                </Link>
                              );
                            })}

                            {/* Current-time vertical indicator */}
                            {timelineWindow.nowPct !== null && (
                              <div
                                aria-hidden="true"
                                className="pointer-events-none absolute inset-y-0 z-10 w-px border-l-2 border-dashed border-warn/80"
                                style={{ left: `${timelineWindow.nowPct}%` }}
                              />
                            )}
                          </div>
                        </div>
                      );
                    })}
                  </div>

                  {/* Legend */}
                  <div className="flex flex-wrap items-center gap-4 pt-1 text-[11px] text-ink-soft">
                    <span className="inline-flex items-center gap-1.5">
                      <span className="size-2 rounded-full bg-brand" /> Booked
                    </span>
                    <span className="inline-flex items-center gap-1.5">
                      <span className="size-2 rounded-full bg-ok/40" /> Available
                    </span>
                    <span className="inline-flex items-center gap-1.5">
                      <span className="size-2 rounded-full bg-panel-2 ring-1 ring-edge" /> Off duty / Unknown
                    </span>
                  </div>
                </div>
              </div>
            )}
          </section>

          {/* Exceptions + Today's progress (daily collections, never MTD) */}
          <div className="grid gap-4 lg:grid-cols-2">
            <section className={card + ' flex flex-col'}>
              <div className="flex items-center justify-between">
                <h2 className="text-sm font-semibold">Needs attention</h2>
                <Link href={routes.pulse} className="inline-flex items-center gap-1 text-xs font-semibold text-brand-ink">
                  Pulse <ArrowUpRight size={13} />
                </Link>
              </div>
              <div
                className={`mt-3 rounded-2xl p-3.5 text-sm ${
                  attentionCount > 0 ? 'bg-warn/10' : 'bg-ok/10'
                }`}
              >
                <strong className="flex items-center gap-2">
                  {attentionCount === 0 ? (
                    <>
                      <CheckCircle2 size={16} className="text-ok" />
                      All caught up
                    </>
                  ) : (
                    <>
                      <AlertCircle size={16} className="text-warn" />
                      {attentionCount} operational matter{attentionCount === 1 ? '' : 's'}
                    </>
                  )}
                </strong>
                <p className="mt-1 text-xs text-ink-soft">
                  {attentionCount === 0
                    ? 'No pending confirmations or unassigned bookings.'
                    : `${pendingToday.length} pending confirmation · ${unassignedToday.length} unassigned`}
                </p>
              </div>
            </section>

            <section className={card + ' flex flex-col'}>
              <h2 className="text-sm font-semibold">Today’s progress</h2>
              <div className="mt-3 flex items-baseline justify-between">
                <strong className="text-2xl font-semibold">
                  {completedToday.length} / {liveToday.length}
                </strong>
                <span className="text-xs text-ink-soft">Completed</span>
              </div>
              <div className="mt-2.5 h-2 overflow-hidden rounded-full bg-panel-2">
                <div className="h-full rounded-full bg-brand transition-all" style={{ width: `${completedRatio}%` }} />
              </div>
              {canViewPayments && (
                <div className="mt-3 flex items-center justify-between text-sm">
                  <span className="text-ink-soft">Payments received today</span>
                  <strong>
                    {dailyTxQuery.isPending
                      ? 'Loading…'
                      : dailyCollections && !dailyCollections.multipleCurrencies
                        ? formatMoney(dailyCollections.received, dailyCollections.currency)
                        : dailyCollections?.multipleCurrencies
                          ? 'Multiple currencies'
                          : 'Unavailable'}
                  </strong>
                </div>
              )}
            </section>
          </div>
        </div>
      )}

      {/* ── CLOSING — RECONCILIATION ────────────────────────────────────── */}
      {activeContext === 'closing' && (
        <div className="space-y-4">
          <div className="grid gap-4 lg:grid-cols-[minmax(0,1.35fr)_minmax(0,1fr)]">
            <section className={card}>
              <h2 className="text-sm font-semibold">Today’s service summary</h2>
              <div className="mt-3 flex items-baseline gap-2">
                <strong className="text-3xl font-semibold">{completedToday.length}</strong>
                <span className="text-sm text-ink-soft">completed appointments</span>
              </div>
              <div className="mt-3.5 flex h-2.5 gap-1 overflow-hidden rounded-full bg-panel-2">
                {completedToday.length > 0 && (
                  <div className="h-full rounded-full bg-ok" style={{ flex: completedToday.length }} />
                )}
                {cancelledToday.length > 0 && (
                  <div className="h-full rounded-full bg-warn" style={{ flex: cancelledToday.length }} />
                )}
                {unresolvedToday.length > 0 && (
                  <div className="h-full rounded-full bg-brand" style={{ flex: unresolvedToday.length }} />
                )}
              </div>
              <div className="mt-3 flex flex-wrap justify-between gap-2 text-xs text-ink-soft">
                <span>{completedToday.length} completed</span>
                <span>{cancelledToday.length} cancelled / inactive</span>
                <span>{unresolvedToday.length} unresolved</span>
              </div>
            </section>

            <section className={card + ' flex flex-col'}>
              <h2 className="text-sm font-semibold">Today’s collections</h2>
              {!canViewPayments ? (
                <p className="mt-3 text-sm text-ink-soft">You don’t have permission to view payments.</p>
              ) : dailyTxQuery.isPending ? (
                <p className="mt-3 text-sm text-ink-soft">Loading today’s collections…</p>
              ) : dailyCollections?.multipleCurrencies ? (
                <div className="mt-3 space-y-1.5 text-sm">
                  {Object.entries(dailyCollections.byCurrency).map(([code, entry]) => (
                    <div key={code} className="flex items-center justify-between">
                      <span className="text-ink-soft">{code}</span>
                      <strong>{formatMoney(entry.total_received ?? 0, code)}</strong>
                    </div>
                  ))}
                  <p className="pt-1 text-xs text-ink-soft">Multiple currencies today</p>
                </div>
              ) : dailyCollections ? (
                <>
                  <p className="mt-2.5 text-3xl font-semibold tracking-tight">
                    {formatMoney(dailyCollections.received, dailyCollections.currency)}
                  </p>
                  <p className="mt-1 text-xs text-ink-soft">Payments received · {dailyCollections.date}</p>
                  {dailyCollections.methods.length > 0 && (
                    <div className="mt-3 space-y-1.5 border-t border-edge-soft pt-3 text-sm">
                      {dailyCollections.methods.map(m => (
                        <div key={m.label} className="flex items-center justify-between gap-2">
                          <span className="truncate text-ink-soft">{m.label}</span>
                          <strong className="shrink-0 tabular-nums">
                            {formatMoney(m.amount, dailyCollections.currency)}
                          </strong>
                        </div>
                      ))}
                    </div>
                  )}
                  {(dailyCollections.refunds ?? 0) > 0 && (
                    <div className="mt-2 flex items-center justify-between text-xs text-ink-soft">
                      <span>Refunds today</span>
                      <span className="font-medium text-ink">
                        {formatMoney(dailyCollections.refunds, dailyCollections.currency)}
                      </span>
                    </div>
                  )}
                </>
              ) : (
                <p className="mt-3 text-sm text-ink-soft">Today’s collections unavailable.</p>
              )}
              <div className="mt-3.5 border-t border-edge-soft pt-3 text-sm">
                <div className="flex items-center justify-between">
                  <span className="text-ink-soft">Outstanding due</span>
                  <strong>
                    {financials ? formatMoney(financials.outstanding, financials.currency) : 'Unavailable'}
                  </strong>
                </div>
                <p className="mt-0.5 text-[11px] text-ink-soft">{outstandingScopeLabel}</p>
              </div>
              <Link href={routes.payments} className="mt-auto inline-flex items-center gap-1 pt-3.5 text-xs font-semibold text-brand-ink">
                Open payments <ArrowUpRight size={13} />
              </Link>
            </section>
          </div>

          <div className="grid gap-4 lg:grid-cols-2">
            <section className={card + ' flex flex-col'}>
              <h2 className="text-sm font-semibold">Before you finish</h2>
              <ul className="mt-3 divide-y divide-edge-soft text-sm">
                <li className="flex items-center gap-2.5 py-2.5 first:pt-0">
                  {unresolvedToday.length > 0 ? (
                    <AlertCircle size={15} className="text-warn" />
                  ) : (
                    <CheckCircle2 size={15} className="text-ok" />
                  )}
                  <span>
                    {unresolvedToday.length > 0
                      ? `Resolve ${unresolvedToday.length} unfinished appointment${unresolvedToday.length === 1 ? '' : 's'}`
                      : 'All today’s appointments resolved'}
                  </span>
                </li>
                <li className="flex items-center gap-2.5 py-2.5">
                  {(financials?.outstanding ?? 0) > 0 ? (
                    <AlertCircle size={15} className="text-warn" />
                  ) : (
                    <CheckCircle2 size={15} className="text-ok" />
                  )}
                  <span>
                    {(financials?.outstanding ?? 0) > 0
                      ? 'Review outstanding payments'
                      : 'No outstanding payments due'}
                  </span>
                </li>
                <li className="flex items-center gap-2.5 py-2.5 last:pb-0">
                  <CheckCircle2 size={15} className="text-ok" />
                  <span>{liveTomorrow.length} booking{liveTomorrow.length === 1 ? '' : 's'} scheduled for tomorrow</span>
                </li>
              </ul>
              <Link href={routes.pulse} className="mt-auto inline-flex items-center gap-1 pt-3.5 text-xs font-semibold text-brand-ink">
                Review operational matters <ArrowUpRight size={13} />
              </Link>
            </section>

            <section className={card}>
              <h2 className="text-sm font-semibold">Team service summary</h2>
              {!teamServiceCounts.length ? (
                <p className="mt-3 text-xs text-ink-soft">No completed services recorded today.</p>
              ) : (
                <div className="mt-3 divide-y divide-edge-soft">
                  {teamServiceCounts.map((item, i) => (
                    <div key={item.name} className="flex items-center gap-3 py-2.5 text-sm first:pt-0 last:pb-0">
                      <span
                        className={`grid size-8 shrink-0 place-items-center rounded-full text-[11px] font-semibold ${
                          AVATAR_TONES[i % AVATAR_TONES.length]
                        }`}
                      >
                        {getInitials(item.name)}
                      </span>
                      <span className="min-w-0 flex-1 truncate font-medium">{item.name}</span>
                      <strong className="shrink-0 text-sm">
                        {item.count} {item.count === 1 ? 'service' : 'services'}
                      </strong>
                    </div>
                  ))}
                </div>
              )}
            </section>
          </div>
        </div>
      )}

      {/* ── PLANNING — PREPARATION FOR TOMORROW ─────────────────────────── */}
      {activeContext === 'planning' && (
        <div className="space-y-4">
          <div className="grid gap-4 lg:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)]">
            <section className={card}>
              <h2 className="text-sm font-semibold">Tomorrow’s workload</h2>
              <div className="mt-3 flex items-baseline gap-2">
                <strong className="text-3xl font-semibold">{liveTomorrow.length}</strong>
                <span className="text-sm text-ink-soft">
                  {liveTomorrow.length === 1 ? 'booking' : 'bookings'}
                </span>
              </div>

              <div
                className="mt-4 grid items-end gap-2"
                style={{ gridTemplateColumns: `repeat(${tomorrowBuckets.length}, minmax(0, 1fr))` }}
              >
                {tomorrowBuckets.map(bucket => {
                  const max = Math.max(...tomorrowBuckets.map(b => b.count), 1);
                  const pct = bucket.count > 0 ? Math.max(20, Math.round((bucket.count / max) * 100)) : 8;
                  return (
                    <div key={bucket.label} className="flex flex-col items-center gap-1.5">
                      <div className="flex h-20 w-full items-end">
                        <div
                          title={`${bucket.count} booking${bucket.count === 1 ? '' : 's'}`}
                          style={{ height: `${pct}%` }}
                          className={`w-full rounded-xl ${bucket.count > 0 ? 'bg-brand/75' : 'bg-panel-2'}`}
                        />
                      </div>
                      <span className="text-[11px] text-ink-soft">{bucket.label}</span>
                    </div>
                  );
                })}
              </div>

              <p className="mt-3 text-xs text-ink-soft">
                {busiestSummary ? busiestSummary.label : 'No bookings scheduled for tomorrow yet.'}
              </p>
            </section>

            <section className={card + ' flex flex-col'}>
              <h2 className="text-sm font-semibold">Team coverage</h2>
              <div className="mt-3 flex items-baseline gap-2">
                <strong className="text-3xl font-semibold">{tomorrowScheduledCount}</strong>
                <span className="text-xs text-ink-soft">scheduled professionals</span>
              </div>
              {!tomorrowCoverage.length ? (
                <p className="mt-3 text-xs text-ink-soft">No team members in this location.</p>
              ) : (
                <div className="mt-3 divide-y divide-edge-soft">
                  {tomorrowCoverage.slice(0, 5).map(({ member, state, rawHours }, i) => {
                    const badge =
                      state === 'available'
                        ? { label: 'Scheduled', cls: 'bg-ok/10 text-ok' }
                        : availabilityBadge(state);
                    return (
                      <div key={member.id} className="flex items-center gap-3 py-2.5 text-sm first:pt-0 last:pb-0">
                        <StaffAvatar member={member} toneIndex={i} size={32} />
                        <div className="min-w-0 flex-1">
                          <strong className="block truncate">{member.name}</strong>
                          <span className="block truncate text-xs text-ink-soft">
                            {rawHours || 'No shift set'}
                          </span>
                        </div>
                        <span className={`shrink-0 rounded-full px-2.5 py-0.5 text-[11px] font-medium ${badge.cls}`}>
                          {badge.label}
                        </span>
                      </div>
                    );
                  })}
                </div>
              )}
              <Link href={routes.staff} className="mt-auto inline-flex items-center gap-1 pt-3.5 text-xs font-semibold text-brand-ink">
                Review full roster <ArrowUpRight size={13} />
              </Link>
            </section>
          </div>

          <section className={card}>
            <div className="flex items-center justify-between gap-2">
              <h2 className="flex items-center gap-2 text-sm font-semibold">
                Upcoming appointments
                {tomorrowConflicts > 0 && (
                  <span className="rounded-full bg-bad/10 px-2.5 py-0.5 text-[11px] font-medium text-bad">
                    {tomorrowConflicts} potential conflict{tomorrowConflicts === 1 ? '' : 's'}
                  </span>
                )}
              </h2>
              <Link href={routes.bookings} className="inline-flex items-center gap-1 text-xs font-semibold text-brand-ink">
                Tomorrow’s agenda <ArrowUpRight size={13} />
              </Link>
            </div>
            {!tomorrowBookings.length ? (
              <p className="mt-3 text-xs text-ink-soft">No appointments scheduled for tomorrow.</p>
            ) : (
              <div className="mt-3 divide-y divide-edge-soft">
                {tomorrowBookings.slice(0, 6).map(b => (
                  <Link
                    key={b.id}
                    href={`${routes.bookings}?appointment=${encodeURIComponent(b.id)}`}
                    className="flex items-center gap-3 py-2.5 text-sm first:pt-0 last:pb-0 hover:opacity-80"
                  >
                    <time className="w-12 shrink-0 font-semibold">{b.time.slice(0, 5)}</time>
                    <div className="min-w-0 flex-1">
                      <strong className="block truncate">{b.customer?.name || 'Guest'}</strong>
                      <p className="truncate text-xs text-ink-soft">
                        {[b.service?.name, b.specialist?.name || b.staff?.name || 'Unassigned'].filter(Boolean).join(' · ')}
                      </p>
                    </div>
                    <span
                      className={`shrink-0 rounded-full px-2.5 py-0.5 text-[11px] font-medium capitalize ${
                        b.status === 'confirmed'
                          ? 'bg-ok/10 text-ok'
                          : ATTENTION_STATUSES.has(b.status)
                            ? 'bg-warn/10 text-warn'
                            : 'bg-panel-2 text-ink-soft'
                      }`}
                    >
                      {b.status.replaceAll('_', ' ')}
                    </span>
                  </Link>
                ))}
              </div>
            )}
          </section>
        </div>
      )}

      {/* Workspace shortcuts footer */}
      <footer className={card + ' flex flex-wrap items-center justify-between gap-3 py-3.5'}>
        <div>
          <p className="text-sm font-semibold">Business workspace</p>
          <p className="text-xs text-ink-soft">Everything you need to manage operations.</p>
        </div>
        <div className="flex flex-wrap items-center gap-4 text-xs font-semibold text-brand-ink">
          <Link href={routes.bookings} className="inline-flex items-center gap-1 hover:underline">
            {terminology.appointmentPlural} <ArrowUpRight size={12} />
          </Link>
          <Link href={routes.customers} className="inline-flex items-center gap-1 hover:underline">
            {terminology.customerPlural} <ArrowUpRight size={12} />
          </Link>
          <Link href={routes.staff} className="inline-flex items-center gap-1 hover:underline">
            Team <ArrowUpRight size={12} />
          </Link>
          <Link href={routes.services} className="inline-flex items-center gap-1 hover:underline">
            Services <ArrowUpRight size={12} />
          </Link>
          <Link href={routes.settings} className="inline-flex items-center gap-1 hover:underline">
            Settings <ArrowUpRight size={12} />
          </Link>
        </div>
      </footer>

      {/* Reusable Floating Control Centre (Manager Workspace only) */}
      <FloatingControlCentre actions={controlActions} />

      {/* Existing Walk-in dialog */}
      <WalkInModal
        key={locationId}
        isOpen={!!locationId && walkInOpen}
        onClose={() => setWalkInOpen(false)}
        onSuccess={() => {
          void summary.refetch();
          void floorQuery.refetch();
          void dailyTxQuery.refetch();
        }}
      />
    </div>
  );
}
