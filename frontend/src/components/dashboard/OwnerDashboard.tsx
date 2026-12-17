'use client';

import { useEffect, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import Link from 'next/link';
import { Calendar, Clock, Users, ArrowRight, Brain, Copy, Check } from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { useRole } from '@/contexts/RoleContext';
import { useBusinessCapabilities } from '@/hooks/useBusinessCapabilities';
import { useCategory } from '@/contexts/CategoryContext';
import { providerRoutes } from '@/lib/routes';
import { Button } from '@/components/ui/button';
import OnboardingChecklist from '@/components/dashboard/OnboardingChecklist';
import WalkInModal from '@/components/booking/WalkInModal';
import type { ApiBooking } from '@/app/[slug]/(business)/dashboard/page';

interface OwnerDashboardProps {
  userName: string;
  bookings?: ApiBooking[];
  staff?: { id: string; name: string }[];
}

function money(value: number | null | undefined, currency?: string | null) {
  if (value === null || value === undefined) return 'Unavailable';
  return `${currency ? `${currency} ` : ''}${value.toLocaleString(undefined, { maximumFractionDigits: 2 })}`;
}

export default function OwnerDashboard({ userName, bookings = [], staff = [] }: OwnerDashboardProps) {
  const { organizationId, providerId, locationId, activeProvider, providerSlug, activeLocation } = useRole();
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
    queryFn: () => apiClient.getIntelligence(),
    enabled: !!providerId && hasCapability('INTELLIGENCE_AI'),
  });
  // A failed refresh must never present cached financial values as current facts.
  const data = summary.isError ? undefined : summary.data;
  const timezone = data?.timezone || activeLocation?.timezone || activeProvider?.timezone || 'Africa/Kampala';
  const dateParts = new Intl.DateTimeFormat('en-CA', { timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(currentTime);
  const part = (type: string) => dateParts.find(p => p.type === type)?.value;
  const today = data?.date || `${part('year')}-${part('month')}-${part('day')}`;
  const hour = Number(new Intl.DateTimeFormat('en-GB', { timeZone: timezone, hour: '2-digit', hour12: false }).format(currentTime));
  const greeting = hour < 12 ? 'Good morning' : hour < 17 ? 'Good afternoon' : 'Good evening';
  const todayBookings = bookings.filter(b => b.date.slice(0, 10) === today);
  const liveBookings = todayBookings.filter(b => !['cancelled', 'canceled', 'rejected', 'expired', 'no_show'].includes(b.status));
  const pending = liveBookings.filter(b => ['pending', 'pending_approval', 'pending_payment', 'awaiting_approval'].includes(b.status));
  const inProgress = liveBookings.filter(b => ['in-progress', 'in_progress'].includes(b.status) || b.operational_state === 'in_service');
  const waiting = liveBookings.filter(b => ['arrived', 'waiting', 'checked_in'].includes(b.operational_state || ''));
  const customers = new Set(liveBookings.map(b => b.customer?.phone || b.customer?.name).filter(Boolean)).size;
  const financials = data?.financials;
  const publicBookingUrl = providerSlug ? `/providers/${providerSlug}` : '';
  const handleCopyLink = async () => {
    try {
      await navigator.clipboard.writeText(`${window.location.origin}${publicBookingUrl}`);
      setCopied(true);
      setCopyError(false);
      setTimeout(() => setCopied(false), 2000);
    } catch { setCopyError(true); }
  };
  const metrics = [
    { label: 'Booking value', value: financials?.booking_value_today, detail: 'Today · booked price, not payments' },
    { label: 'Recognized revenue', value: financials?.recognized_revenue, detail: 'Month to date · posted ledger' },
    { label: 'Payments received', value: financials?.received, detail: 'Month to date · before refunds' },
    { label: 'Refunds', value: financials?.refunds, detail: 'Month to date · completed refunds' },
    { label: 'Outstanding', value: financials?.outstanding, detail: 'Non-cancelled bookings through today' },
  ];
  const online = data?.status.public_booking_enabled;
  const hours = data?.status.hours;

  return (
    <div className="p-0 sm:p-2 space-y-5 max-w-7xl mx-auto min-w-0">
      <header className="flex flex-wrap justify-between items-center gap-3">
        <div className="min-w-0">
          <h1 className="font-display text-xl sm:text-3xl font-bold text-ink tracking-tight">{greeting}, {userName.split(' ')[0]}.</h1>
          <p className="text-ink-soft text-xs sm:text-sm mt-0.5">{currentTime.toLocaleDateString('en-US', { timeZone: timezone, weekday: 'long', month: 'long', day: 'numeric' })}</p>
          <p className="text-xs text-ink-mute mt-1">{activeProvider?.display_name} · {data?.scope.label || activeLocation?.name || 'All business locations'}</p>
        </div>
        <Button size="sm" onClick={() => setIsWalkInModalOpen(true)} className="shrink-0 shadow-sm" disabled={!locationId}>
          <Users className="w-4 h-4" />New Walk-in
        </Button>
      </header>
      {!locationId && <p className="text-xs text-ink-soft">Select a location to create a walk-in. This overview covers all business locations.</p>}
      <WalkInModal key={locationId} isOpen={!!locationId && isWalkInModalOpen} onClose={() => setIsWalkInModalOpen(false)} onSuccess={() => void summary.refetch()} />
      <OnboardingChecklist variant="banner" />

      <nav aria-label="Daily operations" className="flex flex-wrap gap-2">
        {[[routes.bookings, 'Bookings & calendar'], [routes.customers, terminology.customerPlural], [routes.payments, 'Record payment'], [routes.staff, 'Team & availability']].map(([href, label]) =>
          <Link key={href} href={href} className="inline-flex items-center gap-2 rounded-xl border border-edge bg-panel px-3.5 py-2.5 text-sm font-medium text-ink hover:bg-panel-2">{label}<ArrowRight className="w-3.5 h-3.5 shrink-0" /></Link>
        )}
      </nav>
      <section aria-label="Today at a glance" className="grid grid-cols-2 lg:grid-cols-4 gap-3">
        {[{ label: 'Appointments today', value: liveBookings.length, Icon: Calendar }, { label: terminology.customerPlural, value: customers, Icon: Users }, { label: 'In progress', value: inProgress.length, Icon: Clock }, { label: 'Waiting', value: waiting.length, Icon: Users }].map(({ label, value, Icon }) =>
          <div key={label} className="bg-panel border border-edge-soft rounded-2xl p-4 min-w-0"><div className="flex items-start gap-2 text-sm text-ink-soft"><Icon className="w-4 h-4 shrink-0 mt-0.5" />{label}</div><p className="text-2xl font-bold text-ink mt-2">{value}</p></div>
        )}
      </section>

      <section aria-label="Financial overview" className="space-y-3">
        <h2 className="text-sm font-semibold text-ink">Business finances</h2>
        {summary.isError && <div role="alert" className="text-sm text-bad">Financial and booking-status data could not be loaded. <button className="underline cursor-pointer" onClick={() => void summary.refetch()}>Retry</button></div>}
        <div className="grid grid-cols-1 min-[380px]:grid-cols-2 xl:grid-cols-5 gap-3">
          {metrics.map(metric => <div key={metric.label} className="bg-panel border border-edge-soft rounded-2xl p-4 min-w-0">
            <h3 className="text-xs font-medium text-ink-soft">{metric.label}</h3>
            <p className="text-lg sm:text-xl font-bold text-ink mt-2 break-words tabular-nums">{summary.isPending ? 'Loading…' : money(metric.value, financials?.currency)}</p>
            <p className="text-xs text-ink-mute mt-1">{metric.detail}</p>
          </div>)}
        </div>
        <p className="text-xs text-ink-mute">{data?.financial_notice || 'Financial figures are unavailable until the authoritative records load.'}</p>
      </section>

      <div className="grid grid-cols-1 lg:grid-cols-3 gap-4">
        <section className="lg:col-span-2 bg-panel border border-edge-soft rounded-2xl p-4 sm:p-5 min-w-0">
          <div className="flex justify-between items-center gap-3 mb-4"><h2 className="font-semibold text-ink">Today</h2><Link href={routes.bookings} className="text-xs text-brand">Open calendar</Link></div>
          {todayBookings.length === 0 ? <p className="py-8 text-sm text-ink-soft">No {terminology.appointmentPlural.toLowerCase()} scheduled. Add a booking or walk-in to get started.</p> :
            <div className="space-y-2 max-h-[420px] overflow-y-auto">{[...todayBookings].sort((a, b) => a.time.localeCompare(b.time)).map(booking =>
              <Link key={booking.id} href={routes.bookings} className="flex flex-wrap sm:flex-nowrap items-start gap-3 rounded-xl border border-edge-soft bg-panel-2/60 p-3 hover:border-brand/40">
                <span className="font-mono text-sm text-ink-soft shrink-0">{booking.time.slice(0, 5)}</span>
                <div className="min-w-0 flex-1"><p className="text-sm font-medium text-ink break-words">{booking.customer?.name || 'Walk-in Guest'}</p><p className="text-xs text-ink-soft break-words">{booking.service?.name || 'Service'} · {booking.specialist?.name || booking.staff?.name || 'Unassigned'}</p>{!locationId && booking.location?.name && <p className="text-xs text-ink-mute">{booking.location.name}</p>}</div>
                <span className="text-xs text-ink-soft capitalize shrink-0">{booking.status.replaceAll('_', ' ').replaceAll('-', ' ')}</span>
              </Link>
            )}</div>}
        </section>
        <div className="space-y-4 min-w-0">
          <section className="bg-panel border border-edge-soft rounded-2xl p-4 sm:p-5">
            <h2 className="font-semibold text-ink mb-3">Needs attention</h2>
            <Link href={routes.bookings} className="flex justify-between gap-3 text-sm text-ink-soft py-2">Pending bookings <span className="font-semibold text-ink">{pending.length}</span></Link>
            <Link href={routes.bookings} className="flex justify-between gap-3 text-sm text-ink-soft py-2">Unassigned today <span className="font-semibold text-ink">{liveBookings.filter(b => !b.specialist && !b.staff).length}</span></Link>
            <Link href={routes.payments} className="text-xs text-brand inline-flex gap-1 items-center mt-3">Review payments & balances<ArrowRight className="w-3 h-3" /></Link>
          </section>
          <section className="bg-panel border border-edge-soft rounded-2xl p-4 sm:p-5">
            <h2 className="font-semibold text-ink mb-3">Booking availability</h2>
            <p className="text-sm text-ink">{online === true ? 'Public booking enabled' : online === false ? 'Public booking paused' : 'Public booking status unavailable'}</p>
            <p className="text-xs text-ink-soft mt-2">{hours === 'open' ? 'Within scheduled opening hours' : hours === 'closed' ? 'Currently closed' : 'Current opening hours unavailable'}{data?.status.open_time && ` · ${data.status.open_time}–${data.status.close_time}`}</p>
            <p className="text-xs text-ink-mute mt-2">{locationId ? 'Bookable slots also depend on service rules and team availability.' : 'Select a location to check public booking and opening hours.'}</p>
            <Link href={routes.settings} className="text-xs text-brand inline-block mt-3">View booking settings & hours</Link>
            {publicBookingUrl && <div className="flex items-center gap-2 mt-3 border-t border-edge-soft pt-3"><Link href={publicBookingUrl} className="text-xs text-ink-soft truncate flex-1">Public booking page</Link><button type="button" onClick={() => void handleCopyLink()} aria-label="Copy booking link" className="p-2 rounded-lg hover:bg-panel-2 text-ink-soft">{copied ? <Check className="w-4 h-4" /> : <Copy className="w-4 h-4" />}</button></div>}
            {copyError && <p role="alert" className="text-xs text-bad">Could not copy the link. Open the public booking page to copy its address.</p>}
          </section>
          <section className="bg-panel border border-edge-soft rounded-2xl p-4 sm:p-5">
            <h2 className="font-semibold text-ink mb-3">Assigned team</h2>
            {staff.length ? <p className="text-sm text-ink-soft">{staff.slice(0, 4).map(s => s.name).join(', ')}{staff.length > 4 ? ` and ${staff.length - 4} more` : ''}</p> : <p className="text-sm text-ink-soft">No assignable specialists in this scope.</p>}
            <Link href={routes.staff} className="text-xs text-brand inline-block mt-3">View team & availability</Link>
          </section>
        </div>
      </div>
      {hasCapability('INTELLIGENCE_AI') && <section className="bg-panel border border-brand/25 rounded-2xl p-4 sm:p-5"><h2 className="flex items-center gap-2 font-semibold text-brand mb-2"><Brain className="w-4 h-4" />Intelligence</h2><p className="text-sm text-ink-soft">{intelligence?.briefing?.narrative || 'Insights will appear as operational data builds up.'}</p><Link href={routes.analytics} className="text-xs text-brand inline-block mt-3">Explore Intelligence</Link></section>}
    </div>
  );
}
