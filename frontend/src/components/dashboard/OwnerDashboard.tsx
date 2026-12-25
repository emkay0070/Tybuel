'use client';

import { useEffect, useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import Link from 'next/link';
import Image from 'next/image';
import {
  CalendarDays,
  CalendarPlus,
  Clock,
  Users,
  ArrowRight,
  ArrowUpRight,
  Brain,
  Copy,
  Check,
  Store,
  Share2,
  Wallet,
  UserPlus,
  SlidersHorizontal,
  ChevronRight,
  CircleCheck,
  CircleAlert,
  CreditCard,
  CalendarCog,
  Scissors,
} from 'lucide-react';
import { ResponsiveContainer, AreaChart, Area } from 'recharts';
import { apiClient } from '@/lib/api-client';
import { useRole } from '@/contexts/RoleContext';
import { useBusinessCapabilities } from '@/hooks/useBusinessCapabilities';
import { useCategory } from '@/contexts/CategoryContext';
import { providerRoutes } from '@/lib/routes';
import { WorkspaceSheet } from '@/components/ui/WorkspaceSheets';
import { useOrganizationConsole } from '@/hooks/useOrganizationConsole';
import {
  isOrganizationAdmin,
  ORGANIZATION_CONSOLE_ROUTE,
  ORGANIZATION_LOCATIONS_ROUTE,
  ORGANIZATION_PEOPLE_ROUTE,
  ORGANIZATION_SUBSCRIPTION_ROUTE,
} from '@/lib/organization';
import OnboardingChecklist from '@/components/dashboard/OnboardingChecklist';
import WalkInModal from '@/components/booking/WalkInModal';
import type { ApiBooking } from '@/app/[slug]/(business)/dashboard/page';

interface OwnerDashboardProps {
  userName: string;
  bookings?: ApiBooking[];
  staff?: {
    id: string;
    name: string;
    photo_url?: string | null;
    job_title?: string | null;
    profession?: string | null;
    specialist_id?: string | null;
    hours?: Record<string, string>;
    active?: boolean;
  }[];
}

function money(value: number | null | undefined, currency?: string | null) {
  if (value === null || value === undefined) return 'Unavailable';
  const formatted = value.toLocaleString(undefined, { maximumFractionDigits: 2 });
  return currency ? `${currency} ${formatted}` : formatted;
}

function compactMoney(value: number | null | undefined) {
  if (value === null || value === undefined) return '—';
  return new Intl.NumberFormat(undefined, { notation: 'compact', maximumFractionDigits: 2 }).format(value);
}

const AVATAR_TONES = [
  'bg-[#e8defc] text-[#4c1d95]',
  'bg-[#f5e6d8] text-[#7c3d12]',
  'bg-[#dff2e6] text-[#14532d]',
  'bg-[#e4ecfb] text-[#1e3a8a]',
];

const WEEK_LABELS = ['M', 'T', 'W', 'T', 'F', 'S', 'S'];
const INACTIVE_STATUSES = ['cancelled', 'canceled', 'rejected', 'expired', 'no_show'];

function weekDayIndex(dateStr: string): number {
  const d = new Date(dateStr.slice(0, 10) + 'T12:00:00Z');
  return (d.getUTCDay() + 6) % 7; // Mon=0 .. Sun=6
}

function startOfWeekISO(todayISO: string): string {
  const d = new Date(todayISO + 'T12:00:00Z');
  const offset = (d.getUTCDay() + 6) % 7;
  d.setUTCDate(d.getUTCDate() - offset);
  return d.toISOString().slice(0, 10);
}

function addDaysISO(iso: string, days: number): string {
  const d = new Date(iso + 'T12:00:00Z');
  d.setUTCDate(d.getUTCDate() + days);
  return d.toISOString().slice(0, 10);
}

function WeeklyBars({
  counts,
  todayIndex,
  dark = false,
}: {
  counts: number[];
  todayIndex: number;
  dark?: boolean;
}) {
  const max = Math.max(...counts, 1);
  return (
    <div className="grid grid-cols-7 items-end gap-2 sm:gap-3" role="img" aria-label="Booking activity this week">
      {WEEK_LABELS.map((label, i) => {
        const count = counts[i] ?? 0;
        const pct = count > 0 ? Math.max(22, Math.round((count / max) * 100)) : 20;
        const isToday = i === todayIndex;
        return (
          <div key={i} className="flex flex-col items-center gap-2">
            <div className="flex h-28 w-full items-end justify-center sm:h-32">
              <div
                title={`${count} booking${count === 1 ? '' : 's'}`}
                style={{
                  height: `${pct}%`,
                  backgroundImage:
                    dark && !isToday
                      ? 'repeating-linear-gradient(135deg, rgba(216,180,254,0.38) 0px, rgba(216,180,254,0.38) 3px, rgba(167,112,235,0.22) 3px, rgba(167,112,235,0.22) 6px)'
                      : undefined,
                }}
                className={
                  dark
                    ? `w-full max-w-[34px] rounded-xl transition-all ${
                        isToday
                          ? 'bg-[linear-gradient(180deg,#f3e8ff_0%,#c084fc_100%)] shadow-[0_0_24px_rgba(216,180,254,0.45)]'
                          : 'bg-[#7e4cb8]/60 hover:bg-[#9362cc]/70'
                      }`
                    : `w-full max-w-[34px] rounded-xl transition-all ${
                        isToday
                          ? 'bg-[#7c1cf0] shadow-sm'
                          : count > 0
                            ? 'bg-[#d9c1f7] hover:bg-[#c8a6f3]'
                            : 'bg-[#ebe1fa] dark:bg-white/10'
                      }`
                }
              />
            </div>
            <span
              className={`text-[11px] font-medium ${
                dark
                  ? isToday
                    ? 'text-white'
                    : 'text-white/60'
                  : isToday
                    ? 'text-ink'
                    : 'text-ink-soft'
              }`}
            >
              {label}
            </span>
          </div>
        );
      })}
    </div>
  );
}

export default function OwnerDashboard({ userName, bookings = [], staff = [] }: OwnerDashboardProps) {
  const {
    organizationContext,
    role,
    user,
    organizationId,
    providerId,
    locationId,
    activeProvider,
    providerSlug,
    activeLocation,
  } = useRole();
  const consoleQuery = useOrganizationConsole(
    isOrganizationAdmin(organizationContext) && organizationContext?.organization_id === organizationId
  );
  const admin =
    !consoleQuery.isError &&
    consoleQuery.data?.context.organization_id === organizationId &&
    isOrganizationAdmin(consoleQuery.data?.context);
  const [details, setDetails] = useState(false);
  const { terminology } = useCategory();
  const { hasCapability } = useBusinessCapabilities();
  const routes = providerRoutes(providerSlug);
  const [currentTime, setCurrentTime] = useState(() => new Date());
  const [copied, setCopied] = useState(false);
  const [copyError, setCopyError] = useState(false);
  const [isWalkInModalOpen, setIsWalkInModalOpen] = useState(false);

  useEffect(() => {
    const timer = setInterval(() => setCurrentTime(new Date()), 60000);
    return () => clearInterval(timer);
  }, []);

  const summary = useQuery({
    queryKey: ['operational-dashboard', organizationId, providerId, locationId],
    queryFn: () => apiClient.getOperationalDashboard(organizationId!, providerId!, locationId),
    enabled: !!organizationId && !!providerId,
    staleTime: 0,
    refetchInterval: 60000,
    retry: false,
  });

  const { data: intelligence } = useQuery({
    queryKey: ['intelligence', organizationId, providerId, locationId],
    queryFn: () => apiClient.getIntelligence({ providerId, locationId }),
    enabled: !!providerId && hasCapability('INTELLIGENCE_AI'),
  });

  const data = summary.isError ? undefined : summary.data;
  const timezone = data?.timezone || activeLocation?.timezone || activeProvider?.timezone || undefined;
  const dateParts = new Intl.DateTimeFormat('en-CA', {
    timeZone: timezone,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).formatToParts(currentTime);
  const part = (type: string) => dateParts.find(p => p.type === type)?.value;
  const today = data?.date || `${part('year')}-${part('month')}-${part('day')}`;

  const todayBookings = useMemo(
    () => bookings.filter(b => b.date.slice(0, 10) === today).sort((a, b) => a.time.localeCompare(b.time)),
    [bookings, today]
  );
  const liveBookings = useMemo(
    () => todayBookings.filter(b => !INACTIVE_STATUSES.includes(b.status)),
    [todayBookings]
  );
  const allLiveBookings = useMemo(
    () => bookings.filter(b => !INACTIVE_STATUSES.includes(b.status)),
    [bookings]
  );
  const completedCount = useMemo(
    () => allLiveBookings.filter(b => b.status === 'completed').length,
    [allLiveBookings]
  );
  const pending = liveBookings.filter(b =>
    ['pending', 'pending_approval', 'pending_payment', 'awaiting_approval'].includes(b.status)
  );
  const unassigned = liveBookings.filter(
    b => !b.specialist?.id && !b.staff?.id && !b.staff_id && b.status !== 'completed'
  ).length;
  const attention = pending.length > 0 || unassigned > 0;

  const customerStats = useMemo(() => {
    const counts = new Map<string, number>();
    for (const b of allLiveBookings) {
      const id = b.customer?.id || b.customer_id;
      if (id) counts.set(id, (counts.get(id) ?? 0) + 1);
    }
    const total = counts.size;
    let returning = 0;
    for (const n of counts.values()) {
      if (n > 1) returning += 1;
    }
    const fresh = Math.max(0, total - returning);
    const pct = total > 0 ? Math.round((returning / total) * 100) : 0;
    return { total, returning, fresh, pct };
  }, [allLiveBookings]);
  const customers = customerStats.total;

  // Real Mon–Sun weekly booking counts for the bar chart
  const weekStart = startOfWeekISO(today);
  const weekEnd = addDaysISO(weekStart, 6);
  const todayIdx = weekDayIndex(today);
  const weekCounts = useMemo(() => {
    const counts = [0, 0, 0, 0, 0, 0, 0];
    for (const b of allLiveBookings) {
      const ds = b.date.slice(0, 10);
      if (ds >= weekStart && ds <= weekEnd) {
        counts[weekDayIndex(ds)] += 1;
      }
    }
    return counts;
  }, [allLiveBookings, weekStart, weekEnd]);

  // Real popular services derived from bookings
  const popularServices = useMemo(() => {
    const map = new Map<string, number>();
    for (const b of allLiveBookings) {
      const name = b.service?.name;
      if (name) map.set(name, (map.get(name) ?? 0) + 1);
    }
    return Array.from(map.entries())
      .map(([name, count]) => ({ name, count }))
      .sort((a, b) => b.count - a.count)
      .slice(0, 4);
  }, [allLiveBookings]);

  const topService = popularServices[0];
  const financials = data?.financials;
  const online = data?.status.public_booking_enabled;
  const hours = data?.status.hours;
  const publicBookingUrl = providerSlug ? `/providers/${providerSlug}` : '';
  const value = (n?: number | null) => (summary.isPending ? 'Loading…' : money(n, financials?.currency));
  const firstName = (user?.name || userName || '').trim().split(/\s+/)[0];
  const formattedDate = currentTime.toLocaleDateString('en-US', {
    timeZone: timezone,
    weekday: 'long',
    month: 'long',
    day: 'numeric',
  });

  const handleCopyLink = async () => {
    try {
      await navigator.clipboard.writeText(`${window.location.origin}${publicBookingUrl}`);
      setCopied(true);
      setCopyError(false);
      setTimeout(() => setCopied(false), 2000);
    } catch {
      setCopyError(true);
    }
  };

  async function share() {
    if (!navigator.share) return handleCopyLink();
    try {
      await navigator.share({ title: activeProvider?.display_name, url: window.location.origin + publicBookingUrl });
    } catch (e) {
      if (!(e instanceof Error && e.name === 'AbortError')) await handleCopyLink();
    }
  }

  const metrics = [
    { label: 'Booking value', value: financials?.booking_value_today, detail: 'Today · booked price, not payments' },
    { label: 'Recognized revenue', value: financials?.recognized_revenue, detail: 'Month to date · posted ledger' },
    { label: 'Payments received', value: financials?.received, detail: 'Month to date · before refunds' },
    { label: 'Refunds', value: financials?.refunds, detail: 'Month to date · completed refunds' },
    { label: 'Outstanding', value: financials?.outstanding, detail: 'Due advances and completed services' },
  ];

  const tools = [
    ...(admin
      ? [{ title: 'People & access', desc: 'Roles, permissions and invitations', Icon: Users, href: ORGANIZATION_PEOPLE_ROUTE }]
      : []),
    {
      title: 'Business & locations',
      desc: 'Profile, locations and hours',
      Icon: Store,
      href: admin ? ORGANIZATION_CONSOLE_ROUTE + '/businesses' : routes.settings + '?tab=salon-profile',
    },
    { title: 'Booking settings', desc: 'Rules and availability', Icon: CalendarCog, href: routes.settings + '?tab=booking-rules' },
    {
      title: 'Membership',
      desc: 'Plan, billing and capacity',
      Icon: CreditCard,
      href: admin ? ORGANIZATION_SUBSCRIPTION_ROUTE : routes.settings + '/membership',
    },
  ];

  const trendData = useMemo(() => {
    const raw = data?.payment_activity ?? [];
    if (!raw.length) return [];
    return raw.map(x => ({
      label: new Date(x.date + 'T12:00:00Z').toLocaleDateString('en-GB', {
        day: 'numeric',
        month: 'short',
        timeZone: 'UTC',
      }),
      amount: x.amount,
    }));
  }, [data?.payment_activity]);

  const hasTrendSignal = trendData.some(x => x.amount > 0);
  const heroGradient = 'bg-[linear-gradient(135deg,#421869_0%,#331251_55%,#270d3e_100%)] text-white';
  const card = 'min-w-0 rounded-[26px] bg-panel p-5 sm:p-6';
  const actionBtn =
    'flex min-w-0 flex-col items-center gap-2 rounded-2xl bg-panel py-3 text-center text-xs font-semibold transition hover:bg-panel-2 disabled:opacity-50';
  const iconChip = 'grid size-10 shrink-0 place-items-center rounded-2xl bg-brand/10 text-brand-ink';

  return (
    <div className="mx-auto max-w-7xl min-w-0 space-y-5 rounded-[24px] bg-canvas px-1.5 py-3 pb-24 text-ink tabular-nums sm:rounded-[28px] sm:p-6 lg:pb-8">
      {/* Header — distinct compact layout on mobile, greeting + period chip on desktop */}
      <header className="space-y-1">
        <div className="flex items-start justify-between gap-4">
          <div className="min-w-0">
            <p className="hidden text-[11px] font-semibold uppercase tracking-[0.12em] text-ink-soft lg:block">
              {[activeProvider?.display_name, data?.scope.label || activeLocation?.name || 'Business space']
                .filter(Boolean)
                .join(' · ')}
            </p>
            <h1 className="break-words text-2xl font-semibold tracking-tight sm:text-[32px] sm:leading-tight">
              Business overview
            </h1>
            <p className="mt-1 text-sm text-ink-soft">{formattedDate}</p>
          </div>
          <div className="flex shrink-0 items-center gap-2">
            <button
              type="button"
              onClick={() => setDetails(true)}
              className="hidden items-center gap-2 rounded-full bg-panel px-4 py-2 text-xs font-semibold text-ink transition hover:bg-panel-2 lg:inline-flex"
            >
              <CalendarDays size={14} className="text-ink-soft" />
              This month
            </button>
            <span className="grid size-10 place-items-center rounded-full bg-[#e8defc] text-sm font-semibold text-[#4c1d95] lg:hidden">
              {firstName.slice(0, 1).toUpperCase() || 'G'}
            </span>
          </div>
        </div>
      </header>

      <OnboardingChecklist variant="banner" />
      {summary.isError && (
        <p role="alert" className="rounded-2xl bg-bad/10 px-4 py-3 text-sm text-bad">
          Financial and booking status unavailable.{' '}
          <button className="font-semibold underline" onClick={() => void summary.refetch()}>
            Retry
          </button>
        </p>
      )}

      {/* ── MOBILE LAYOUT (matches mobile mockup) ───────────────────────── */}
      <div className="space-y-4 lg:hidden">
        {/* Plum Cash received hero card */}
        <section className={`rounded-[28px] p-5 ${heroGradient}`}>
          <div className="flex items-center justify-between gap-2 text-xs text-white/75">
            <span>Cash received</span>
            <button
              type="button"
              onClick={() => setDetails(true)}
              className="inline-flex items-center gap-1 font-medium text-white/85"
            >
              This month
            </button>
          </div>

          <div className="mt-3 flex items-center justify-between gap-3">
            <div className="min-w-0">
              <p className="break-words text-2xl font-semibold tracking-tight">{value(financials?.received)}</p>
              <p className="mt-1 text-xs text-white/70">
                Revenue · {compactMoney(financials?.recognized_revenue)}
              </p>
            </div>
            {hasTrendSignal && (
              <div className="h-14 w-28 shrink-0">
                <ResponsiveContainer width="100%" height="100%">
                  <AreaChart data={trendData} margin={{ top: 4, right: 2, bottom: 2, left: 2 }}>
                    <defs>
                      <linearGradient id="heroSparkMob" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%" stopColor="#d8b4fe" stopOpacity={0.55} />
                        <stop offset="100%" stopColor="#d8b4fe" stopOpacity={0} />
                      </linearGradient>
                    </defs>
                    <Area
                      type="monotone"
                      dataKey="amount"
                      stroke="#e9d5ff"
                      strokeWidth={2.5}
                      fill="url(#heroSparkMob)"
                      isAnimationActive={false}
                    />
                  </AreaChart>
                </ResponsiveContainer>
              </div>
            )}
          </div>

          <button
            type="button"
            onClick={() => setDetails(true)}
            className="mt-4 flex w-full items-center justify-between border-t border-white/15 pt-3.5 text-sm"
          >
            <span className="text-white/75">Outstanding payments</span>
            <span className="inline-flex items-center gap-1 font-semibold">
              {value(financials?.outstanding)}
              <ArrowUpRight size={15} className="text-white/80" />
            </span>
          </button>
        </section>

        {/* Booking activity card */}
        <section className={card}>
          <div className="mb-4 flex items-center justify-between gap-2">
            <h2 className="text-base font-semibold">Booking activity</h2>
            <span className="text-xs text-ink-soft">This week</span>
          </div>
          <WeeklyBars counts={weekCounts} todayIndex={todayIdx} />
          <div className="mt-5 grid grid-cols-3 gap-2 pt-1">
            <div>
              <strong className="block text-xl font-semibold">{allLiveBookings.length}</strong>
              <span className="text-xs text-ink-soft">Bookings</span>
            </div>
            <div>
              <strong className="block text-xl font-semibold">{completedCount}</strong>
              <span className="text-xs text-ink-soft">Completed</span>
            </div>
            <div>
              <strong className="block text-xl font-semibold">{customers}</strong>
              <span className="text-xs text-ink-soft">{terminology.customerPlural}</span>
            </div>
          </div>
        </section>

        {/* Coming up today */}
        <section className="space-y-2.5">
          <div className="flex items-center justify-between px-1">
            <h2 className="text-base font-semibold">Coming up today</h2>
            <Link href={routes.bookings} className="text-xs font-semibold text-brand-ink">
              View all
            </Link>
          </div>
          {!todayBookings.length ? (
            <p className="rounded-[22px] bg-panel p-4 text-sm text-ink-soft">
              No {terminology.appointmentPlural.toLowerCase()} scheduled today.
            </p>
          ) : (
            <div className="space-y-2.5">
              {todayBookings.slice(0, 4).map((b, i) => (
                <Link
                  key={b.id}
                  href={routes.bookings + '?appointment=' + encodeURIComponent(b.id)}
                  className="flex items-center gap-3 rounded-[22px] bg-panel p-3.5 transition hover:bg-panel-2"
                >
                  <span
                    className={`grid size-10 shrink-0 place-items-center rounded-full text-sm font-semibold ${
                      AVATAR_TONES[i % AVATAR_TONES.length]
                    }`}
                  >
                    {b.customer?.name?.slice(0, 1).toUpperCase() || <Users size={16} />}
                  </span>
                  <div className="min-w-0 flex-1">
                    <strong className="block truncate text-sm font-semibold">
                      {b.customer?.name || 'Guest'}
                    </strong>
                    <p className="truncate text-xs text-ink-soft">
                      {[b.service?.name, b.specialist?.name || b.staff?.name || 'Unassigned']
                        .filter(Boolean)
                        .join(' · ')}
                    </p>
                  </div>
                  <time className="shrink-0 text-sm font-medium text-ink">{b.time.slice(0, 5)}</time>
                </Link>
              ))}
            </div>
          )}
        </section>

        {/* Bottom 2-column bento: Your team + Top service */}
        <div className="grid grid-cols-2 gap-3">
          <Link
            href={routes.staff}
            className="flex min-h-[150px] flex-col justify-between rounded-[26px] bg-[#ede6fc] p-4 text-[#1e1038] dark:bg-brand/15 dark:text-ink"
          >
            <Users size={19} className="text-[#6d28d9] dark:text-brand-ink" />
            <div>
              <h3 className="text-base font-semibold">Your team</h3>
              <div className="mt-2.5 flex items-center -space-x-2">
                {staff.slice(0, 3).map((person, i) => (
                  <span
                    key={person.id}
                    className={`grid size-7 place-items-center overflow-hidden rounded-full text-[11px] font-semibold ring-2 ring-[#ede6fc] dark:ring-canvas ${
                      AVATAR_TONES[i % AVATAR_TONES.length]
                    }`}
                  >
                    {person.photo_url ? (
                      <Image unoptimized src={person.photo_url} alt="" width={28} height={28} className="size-full object-cover" />
                    ) : (
                      person.name?.slice(0, 1).toUpperCase()
                    )}
                  </span>
                ))}
              </div>
              <p className="mt-2 text-xs opacity-75">
                {staff.length} member{staff.length === 1 ? '' : 's'}
              </p>
            </div>
          </Link>

          <Link
            href={routes.services}
            className="flex min-h-[150px] flex-col justify-between rounded-[26px] bg-[#7c1cf0] p-4 text-white"
          >
            <Scissors size={19} className="text-white/90" />
            <div>
              <p className="text-xs font-medium text-white/80">Top service</p>
              <h3 className="mt-1 line-clamp-2 text-lg font-semibold leading-snug">
                {topService ? topService.name : 'No data yet'}
              </h3>
              <p className="mt-2 text-xs text-white/80">
                {topService
                  ? `${topService.count} booking${topService.count === 1 ? '' : 's'}`
                  : 'Add services'}
              </p>
            </div>
          </Link>
        </div>
      </div>

      {/* ── DESKTOP LAYOUT (compact bento composition) ──────────────────── */}
      <div className="hidden space-y-4 lg:block">
        {/* Top row: Business performance (left) + Today's bookings (right) */}
        <div className="grid grid-cols-[minmax(0,1.55fr)_minmax(0,1fr)] gap-4">
          <section className={card + ' flex flex-col justify-between'}>
            <div className="mb-4 flex items-center justify-between gap-2">
              <h2 className="text-base font-semibold">Business performance</h2>
              <button
                type="button"
                onClick={() => setDetails(true)}
                className="text-ink-soft transition hover:text-ink"
                aria-label="Open financial details"
              >
                <ArrowUpRight size={17} />
              </button>
            </div>

            <div className="grid grid-cols-[minmax(0,1.45fr)_minmax(0,1fr)] items-center gap-6">
              <div className="rounded-[22px] bg-[linear-gradient(135deg,#3d1661_0%,#2d0f49_100%)] p-5 text-white">
                <WeeklyBars counts={weekCounts} todayIndex={todayIdx} dark />
              </div>

              <div className="min-w-0 space-y-5">
                <div>
                  <p className="text-sm text-ink-soft">Cash received</p>
                  <p className="mt-1 break-words text-[28px] font-semibold leading-tight tracking-tight text-[#7c1cf0] dark:text-[#c084fc]">
                    {summary.isPending
                      ? 'Loading…'
                      : financials?.received === null || financials?.received === undefined
                        ? 'Unavailable'
                        : financials.received.toLocaleString(undefined, { maximumFractionDigits: 2 })}
                  </p>
                  {financials?.currency && (
                    <p className="mt-0.5 text-xs font-medium text-ink-soft">{financials.currency}</p>
                  )}
                </div>

                <div className="space-y-1.5 text-sm">
                  <div className="flex items-center justify-between gap-3">
                    <span className="text-ink-soft">Revenue</span>
                    <strong className="font-semibold tabular-nums">
                      {compactMoney(financials?.recognized_revenue)}
                    </strong>
                  </div>
                  <div className="flex items-center justify-between gap-3">
                    <span className="text-ink-soft">Outstanding</span>
                    <strong className="font-semibold tabular-nums">
                      {compactMoney(financials?.outstanding)}
                    </strong>
                  </div>
                </div>
              </div>
            </div>

            <div className="mt-6 grid grid-cols-3 gap-4 pt-2">
              <div>
                <strong className="block text-2xl font-semibold tabular-nums">{allLiveBookings.length}</strong>
                <span className="text-xs text-ink-soft">{terminology.appointmentPlural}</span>
              </div>
              <div>
                <strong className="block text-2xl font-semibold tabular-nums">{customers}</strong>
                <span className="text-xs text-ink-soft">{terminology.customerPlural}</span>
              </div>
              <div>
                <strong className="block text-2xl font-semibold tabular-nums">{completedCount}</strong>
                <span className="text-xs text-ink-soft">Completed</span>
              </div>
            </div>
          </section>

          <section className={card + ' flex flex-col'}>
            <div className="mb-4 flex items-center justify-between gap-2">
              <h2 className="text-base font-semibold">Today’s bookings</h2>
              <Link href={routes.bookings} className="text-ink-soft transition hover:text-ink" aria-label="View all bookings">
                <ArrowUpRight size={17} />
              </Link>
            </div>
            {!todayBookings.length ? (
              <p className="my-auto py-8 text-center text-sm text-ink-soft">
                No {terminology.appointmentPlural.toLowerCase()} scheduled today.
              </p>
            ) : (
              <div className="divide-y divide-edge-soft overflow-y-auto">
                {todayBookings.slice(0, 4).map((b, i) => (
                  <Link
                    key={b.id}
                    href={routes.bookings + '?appointment=' + encodeURIComponent(b.id)}
                    className="flex items-center gap-3 py-3 transition hover:opacity-80 first:pt-1"
                  >
                    <span
                      className={`grid size-9 shrink-0 place-items-center rounded-full text-xs font-semibold ${
                        AVATAR_TONES[i % AVATAR_TONES.length]
                      }`}
                    >
                      {b.customer?.name?.slice(0, 1).toUpperCase() || <Users size={15} />}
                    </span>
                    <div className="min-w-0 flex-1">
                      <strong className="block truncate text-sm font-semibold">
                        {b.customer?.name || 'Guest'}
                      </strong>
                      <p className="truncate text-xs text-ink-soft">{b.service?.name || 'Appointment'}</p>
                    </div>
                    <time className="shrink-0 text-sm font-medium tabular-nums">{b.time.slice(0, 5)}</time>
                  </Link>
                ))}
              </div>
            )}
          </section>
        </div>

        {/* Bottom row: Your team · Customer activity · Popular services */}
        <div className="grid grid-cols-3 gap-4">
          <section className={card + ' flex flex-col'}>
            <div className="mb-4 flex items-center justify-between gap-2">
              <h3 className="text-base font-semibold">Your team</h3>
              <Link href={routes.staff} className="text-ink-soft transition hover:text-ink" aria-label="View team">
                <ArrowUpRight size={17} />
              </Link>
            </div>
            {!staff.length ? (
              <p className="py-6 text-sm text-ink-soft">No team members in this scope.</p>
            ) : (
              <div className="space-y-3">
                {staff.slice(0, 3).map((person, i) => (
                  <Link key={person.id} href={routes.staff} className="flex items-center gap-3 text-sm">
                    <span
                      className={`grid size-9 shrink-0 place-items-center overflow-hidden rounded-full text-xs font-semibold ${
                        AVATAR_TONES[i % AVATAR_TONES.length]
                      }`}
                    >
                      {person.photo_url ? (
                        <Image
                          unoptimized
                          src={person.photo_url}
                          alt=""
                          width={36}
                          height={36}
                          className="size-full object-cover"
                        />
                      ) : (
                        person.name?.slice(0, 1).toUpperCase()
                      )}
                    </span>
                    <span className="min-w-0 flex-1">
                      <strong className="block truncate">{person.name}</strong>
                      <span className="block truncate text-xs text-ink-soft">
                        {person.job_title || person.profession || 'Team member'}
                      </span>
                    </span>
                  </Link>
                ))}
              </div>
            )}
            <Link href={routes.staff} className="mt-auto pt-4 text-xs text-ink-soft hover:text-brand-ink">
              {staff.length} team member{staff.length === 1 ? '' : 's'}
            </Link>
          </section>

          <section className={card + ' flex flex-col'}>
            <h3 className="mb-4 text-base font-semibold">Customer activity</h3>
            <div className="flex items-center gap-5">
              <div
                className="relative grid size-[88px] shrink-0 place-items-center rounded-full"
                style={{
                  background: `conic-gradient(#7c1cf0 ${customerStats.pct * 3.6}deg, rgba(124,28,240,0.12) 0deg)`,
                }}
              >
                <div className="grid size-[70px] place-items-center rounded-full bg-panel text-base font-semibold tabular-nums">
                  {customerStats.pct}%
                </div>
              </div>
              <div className="min-w-0 space-y-1 text-sm">
                <p className="font-semibold">Returning</p>
                <p className="text-xs text-ink-soft">
                  {customerStats.returning} {terminology.customerPlural.toLowerCase()}
                </p>
                <p className="text-xs text-ink-soft">{customerStats.fresh} new</p>
              </div>
            </div>
            <Link
              href={routes.customers}
              className="mt-auto inline-flex items-center gap-1 border-t border-edge-soft pt-4 text-xs font-semibold text-[#7c1cf0] dark:text-[#c084fc]"
            >
              View {terminology.customerPlural.toLowerCase()} <ArrowUpRight size={13} />
            </Link>
          </section>

          <section className="flex flex-col rounded-[26px] bg-[#7c1cf0] p-5 text-white sm:p-6">
            <h3 className="mb-4 text-base font-semibold">Popular services</h3>
            {!popularServices.length ? (
              <p className="my-auto py-4 text-sm text-white/80">
                Popular services will appear here as bookings come in.
              </p>
            ) : (
              <div className="space-y-2.5">
                {popularServices.map(s => (
                  <div
                    key={s.name}
                    className="flex items-center justify-between gap-2 rounded-xl bg-white/15 px-3 py-2.5 text-sm"
                  >
                    <span className="flex min-w-0 items-center gap-2">
                      <Scissors size={14} className="shrink-0 text-white/85" />
                      <span className="truncate font-medium">{s.name}</span>
                    </span>
                    <strong className="shrink-0 tabular-nums">{s.count}</strong>
                  </div>
                ))}
              </div>
            )}
          </section>
        </div>

        {/* Business Pulse strip */}
        <Link
          href={routes.analytics}
          className="flex items-center justify-between gap-4 rounded-[22px] bg-panel px-5 py-4 transition hover:bg-panel-2"
        >
          <div className="flex min-w-0 items-center gap-3">
            <span className="grid size-9 shrink-0 place-items-center rounded-xl bg-[#7c1cf0]/10 text-[#7c1cf0] dark:text-[#c084fc]">
              {attention ? <CircleAlert size={18} /> : <CircleCheck size={18} />}
            </span>
            <div className="min-w-0">
              <strong className="block text-sm font-semibold">Business Pulse</strong>
              <span className="block truncate text-xs text-ink-soft">
                {attention
                  ? `${pending.length} pending · ${unassigned} unassigned today`
                  : 'All bookings are caught up'}
              </span>
            </div>
          </div>
          <ArrowUpRight size={17} className="shrink-0 text-ink-soft" />
        </Link>
      </div>

      {/* ── Quick actions (both mobile & desktop) ───────────────────────── */}
      <nav aria-label="Quick actions" className="grid grid-cols-4 gap-2.5">
        <button className={actionBtn} disabled={!locationId} onClick={() => setIsWalkInModalOpen(true)}>
          <span className={iconChip}>
            <UserPlus size={18} />
          </span>
          Walk-in
        </button>
        <Link className={actionBtn} href={'/' + providerSlug + '/booking?date=' + today}>
          <span className={iconChip}>
            <CalendarPlus size={18} />
          </span>
          New booking
        </Link>
        <Link className={actionBtn} href={routes.payments}>
          <span className={iconChip}>
            <Wallet size={18} />
          </span>
          Payment
        </Link>
        <a className={actionBtn} href="#management">
          <span className={iconChip}>
            <SlidersHorizontal size={18} />
          </span>
          Manage
        </a>
        {!locationId && (
          <p className="col-span-4 text-xs text-ink-soft">Select a location to create a walk-in.</p>
        )}
      </nav>

      {/* ── Online booking + Manage your business ───────────────────────── */}
      <section id="management" className="scroll-mt-24 space-y-3">
        <h2 className="text-lg font-semibold">Manage your business</h2>
        <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
          {tools.map(({ title, desc, Icon, href }) => (
            <Link
              key={title}
              href={href}
              className="flex flex-col items-start gap-2 rounded-[22px] bg-panel p-4 text-sm transition hover:bg-panel-2"
            >
              <span className={iconChip}>
                <Icon size={18} />
              </span>
              <strong>{title}</strong>
              <span className="text-xs text-ink-soft">{desc}</span>
              <ArrowRight className="mt-auto text-brand-ink" size={15} />
            </Link>
          ))}
        </div>
        {admin && (
          <div className="flex flex-wrap gap-x-5 text-sm text-brand-ink">
            <Link className="py-2" href={ORGANIZATION_LOCATIONS_ROUTE}>
              Manage locations →
            </Link>
            <Link className="py-2" href={ORGANIZATION_CONSOLE_ROUTE}>
              Organization & capacity →
            </Link>
          </div>
        )}
      </section>

      <section className={card}>
        <div className="flex items-center justify-between gap-3">
          <h2 className="text-base font-semibold">Online booking</h2>
          <span className="rounded-full bg-panel-2 px-3 py-1 text-xs font-medium">
            {online === true ? 'Enabled' : online === false ? 'Paused' : 'Unavailable'}
          </span>
        </div>
        <div className="mt-4 flex flex-wrap items-center justify-between gap-4">
          <Link href={routes.settings + '?tab=operating-hours'} className="flex items-center gap-3 text-sm">
            <Clock className="text-brand-ink" size={18} />
            <div>
              <strong>
                {data?.status.open_time && data.status.close_time
                  ? data.status.open_time + ' – ' + data.status.close_time
                  : hours === 'closed'
                    ? 'Closed'
                    : 'Hours unavailable'}
              </strong>
              <p className="text-xs text-ink-soft">
                {!locationId
                  ? 'Select a location to check availability'
                  : hours === 'open'
                    ? 'Within scheduled hours'
                    : hours === 'closed'
                      ? 'Currently closed'
                      : 'Today’s opening hours'}
              </p>
            </div>
          </Link>
          {publicBookingUrl && (
            <div className="flex items-center gap-2 text-sm">
              <Link href={publicBookingUrl} className="mr-1 font-semibold text-brand-ink">
                Your booking page
              </Link>
              <button aria-label="Copy booking link" className={iconChip} onClick={handleCopyLink}>
                {copied ? <Check size={16} /> : <Copy size={16} />}
              </button>
              <button aria-label="Share booking page" className={iconChip} onClick={share}>
                <Share2 size={16} />
              </button>
            </div>
          )}
        </div>
        {copyError && <p role="alert" className="mt-2 text-xs text-bad">Open the booking page to copy its address.</p>}
        <Link className="mt-3 inline-flex items-center gap-1 text-xs font-semibold text-brand-ink" href={routes.settings + '?tab=booking-rules'}>
          Manage booking availability <ChevronRight size={14} />
        </Link>
      </section>

      {hasCapability('INTELLIGENCE_AI') && (
        <section className="rounded-[24px] border border-brand/25 bg-panel p-5">
          <h2 className="mb-2 flex items-center gap-2 font-semibold text-brand-ink">
            <Brain className="h-4 w-4" />
            Intelligence
          </h2>
          <p className="text-sm text-ink-soft">
            {intelligence?.briefing?.narrative || 'Insights will appear as operational data builds up.'}
          </p>
          <Link href={routes.analytics} className="mt-3 inline-block text-xs font-semibold text-brand-ink">
            Explore Intelligence
          </Link>
        </section>
      )}

      {details && (
        <WorkspaceSheet
          title="Financial overview"
          close={() => setDetails(false)}
          footer={
            <Link
              className="spatial-cta block rounded-2xl py-3.5 text-center text-sm font-semibold"
              href={routes.payments}
            >
              View payments
            </Link>
          }
        >
          <p className="mb-4 text-xs text-ink-soft">
            {data?.scope.label} · {data?.period.from} – {data?.period.to}
          </p>
          <div className="spatial-recessed mb-4 rounded-2xl p-4">
            <p className="text-xs text-ink-soft">Payments received · Month to date</p>
            <p className="mt-1.5 text-2xl font-semibold tracking-tight tabular-nums text-ink">
              {value(financials?.received)}
            </p>
            <p className="mt-1 text-xs text-ink-soft">Before refunds</p>
          </div>
          <div className="divide-y divide-[var(--spatial-divider)] text-sm">
            {metrics
              .filter(m => m.label !== 'Payments received')
              .map(metric => (
                <div key={metric.label} className="py-3">
                  <div className="flex items-center justify-between gap-3">
                    <span className="text-ink-soft">{metric.label}</span>
                    <strong className="font-semibold tabular-nums text-ink">{value(metric.value)}</strong>
                  </div>
                  {metric.label === 'Recognized revenue' && data?.revenue_notice && (
                    <p role="status" className="mt-1.5 text-xs text-ink-soft">
                      {data.revenue_notice}
                    </p>
                  )}
                </div>
              ))}
          </div>
          <p className="mt-3 text-xs leading-relaxed text-ink-soft">{data?.financial_notice}</p>
        </WorkspaceSheet>
      )}

      <WalkInModal
        key={locationId}
        isOpen={!!locationId && isWalkInModalOpen}
        onClose={() => setIsWalkInModalOpen(false)}
        onSuccess={() => void summary.refetch()}
      />
    </div>
  );
}
