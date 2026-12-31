'use client';

import { useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useRouter } from 'next/navigation';
import {
  AlertCircle,
  ArrowRight,
  CalendarDays,
  CalendarPlus,
  Check,
  CheckCheck,
  Clock3,
  CreditCard,
  DoorOpen,
  MapPin,
  Search,
  Scissors,
  UserRound,
  UserRoundCheck,
  UsersRound,
} from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { providerRoutes } from '@/lib/routes';
import { useRole } from '@/contexts/RoleContext';
import WalkInModal from '@/components/booking/WalkInModal';
import { ExpressiveSurface } from '@/components/ui/expressive';

type FrontDeskBooking = {
  id: string;
  date?: string;
  time?: string;
  end_time?: string | null;
  status: string;
  operational_state?: string | null;
  specialist_id?: string | null;
  specialist?: { id?: string; name?: string } | null;
  staff?: { id?: string; name?: string } | null;
  service?: { id?: string; name?: string; duration?: number } | null;
  customer?: { id?: string; name?: string; phone?: string | null } | null;
  location?: { name?: string } | null;
  arrived_at?: string | null;
  service_sessions?: Array<{ id: string; name?: string; status: string; start?: string | null; end?: string | null }>;
  sessions?: Array<{ id: string; status: string; started_at?: string | null; expected_end_at?: string | null }>;
  balance?: { status?: string; remaining?: number | null; due?: number | null; currency?: string } | null;
};

type TeamMember = { id: string; name: string; role?: string; profession?: string; specialist_id?: string | null; availability?: string; state?: string };
type Customer = { id: string; name?: string; phone?: string; email?: string };
type FloorSnapshot = {
  snapshot?: { confirmed?: FrontDeskBooking[]; arrived?: FrontDeskBooking[]; waiting?: FrontDeskBooking[]; in_progress?: FrontDeskBooking[] };
  specialists?: Array<{ id: string; name: string; state?: string; status?: string; current_booking?: string | null; floor_state?: { state?: string; status?: string } | null }>;
};

const closed = new Set(['cancelled', 'canceled', 'completed', 'no_show', 'rejected', 'expired']);
const arriving = new Set(['confirmed', 'reserved']);

function localDate(zone: string, date = new Date()) {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: zone,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).formatToParts(date);
  const part = (type: string) => parts.find(item => item.type === type)?.value ?? '';
  return `${part('year')}-${part('month')}-${part('day')}`;
}

function localMinute(zone: string, date = new Date()) {
  const parts = new Intl.DateTimeFormat('en-GB', {
    timeZone: zone,
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
  }).formatToParts(date);
  return Number(parts.find(item => item.type === 'hour')?.value ?? 0) * 60
    + Number(parts.find(item => item.type === 'minute')?.value ?? 0);
}

function minuteOf(value?: string | null) {
  const match = value?.match(/^(\d{1,2}):(\d{2})/);
  return match ? Number(match[1]) * 60 + Number(match[2]) : null;
}

function timeLabel(value?: string | null) {
  const minute = minuteOf(value);
  if (minute === null) return 'Time not set';
  return new Intl.DateTimeFormat('en', { hour: 'numeric', minute: '2-digit' }).format(
    new Date(2000, 0, 1, Math.floor(minute / 60), minute % 60),
  );
}

function displayName(booking: FrontDeskBooking) {
  return booking.customer?.name || 'Walk-in customer';
}

function professionalName(booking: FrontDeskBooking) {
  return booking.specialist?.name || booking.staff?.name || 'Professional unassigned';
}

function serviceName(booking: FrontDeskBooking) {
  return booking.service?.name || booking.service_sessions?.map(line => line.name).filter(Boolean).join(' · ') || 'Service details unavailable';
}

function appointmentDay(booking: FrontDeskBooking) {
  return (booking.date ?? '').slice(0, 10);
}

function ServiceEntry({
  booking,
  onOpen,
  onCheckIn,
  onAssign,
  onPayment,
  checkingIn,
}: {
  booking: FrontDeskBooking;
  onOpen: (booking: FrontDeskBooking) => void;
  onCheckIn: (booking: FrontDeskBooking) => void;
  onAssign: (booking: FrontDeskBooking) => void;
  onPayment: (booking: FrontDeskBooking) => void;
  checkingIn?: boolean;
}) {
  const isExpected = arriving.has(booking.status);
  const hasSession = (booking.sessions ?? booking.service_sessions ?? []).some(line => line.status === 'in_progress');
  const isActive = booking.status === 'in_progress' || hasSession;
  const currentSession = (booking.sessions ?? booking.service_sessions ?? []).find(line => line.status === 'in_progress');
  const needsPayment = booking.status === 'completed' && booking.balance
    && booking.balance.status !== 'paid' && booking.balance.status !== 'void'
    && (booking.balance.remaining === null || Number(booking.balance.remaining ?? booking.balance.due ?? 0) > 0);
  const status = needsPayment ? 'Ready for checkout'
    : isActive ? 'In service'
      : booking.status === 'waiting' ? 'Waiting'
        : booking.status === 'arrived' ? 'Arrived'
          : booking.operational_state?.replaceAll('_', ' ') || booking.status.replaceAll('_', ' ');

  return (
    <article className="group rounded-2xl border border-edge-soft bg-panel/80 p-3 transition hover:border-brand/35 sm:p-3.5">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <button type="button" onClick={() => onOpen(booking)} className="min-w-0 flex-1 text-left focus-visible:outline focus-visible:outline-2 focus-visible:outline-brand">
          <span className="flex items-center gap-2 text-xs text-ink-soft">
            <Clock3 size={14} />
            <span className="font-semibold tabular-nums text-ink">{timeLabel(booking.time)}</span>
            {booking.end_time && <span>· to {timeLabel(booking.end_time)}</span>}
          </span>
          <span className="mt-2 block truncate font-display text-base font-semibold text-ink">{displayName(booking)}</span>
          <span className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-ink-soft">
            <span className="inline-flex min-w-0 items-center gap-1.5"><Scissors size={14} className="shrink-0 text-brand-ink" /><span className="truncate">{serviceName(booking)}</span></span>
            <span className="inline-flex min-w-0 items-center gap-1.5"><UserRound size={14} className="shrink-0" /><span className="truncate">{professionalName(booking)}</span></span>
          </span>
          {isActive && currentSession && <span className="mt-1 block text-xs text-ink-soft">Expected finish {timeLabel((currentSession as { expected_end_at?: string | null; end?: string | null }).expected_end_at ?? (currentSession as { end?: string | null }).end ?? booking.end_time)}</span>}
        </button>
        <span className="rounded-full bg-brand/10 px-2.5 py-1 text-xs font-medium capitalize text-brand-ink">{status}</span>
      </div>
      <div className="mt-2.5 flex flex-wrap items-center justify-between gap-2 border-t border-edge-soft pt-2.5">
        <span className="text-xs text-ink-soft">{booking.customer?.phone || 'Customer contact unavailable'}</span>
        <div className="flex flex-wrap gap-2">
          {isExpected && <button type="button" disabled={checkingIn} onClick={() => onCheckIn(booking)} className="inline-flex min-h-9 items-center gap-1.5 rounded-xl bg-brand px-3 text-xs font-semibold text-on-brand disabled:opacity-60"><Check size={14}/>{checkingIn ? 'Checking in…' : 'Check in'}</button>}
          {isExpected && !booking.specialist_id && !booking.specialist?.id && <button type="button" onClick={() => onAssign(booking)} className="inline-flex min-h-9 items-center gap-1.5 rounded-xl border border-edge px-3 text-xs font-medium text-ink hover:border-brand/40"><UserRoundCheck size={14}/>Assign professional</button>}
          {needsPayment && <button type="button" onClick={() => onPayment(booking)} className="inline-flex min-h-9 items-center gap-1.5 rounded-xl border border-edge px-3 text-xs font-medium text-ink hover:border-brand/40"><CreditCard size={14}/>Record payment</button>}
          <button type="button" onClick={() => onOpen(booking)} className="inline-flex min-h-9 items-center gap-1.5 rounded-xl px-2 text-xs font-medium text-brand-ink hover:bg-brand/5">Details <ArrowRight size={14}/></button>
        </div>
      </div>
    </article>
  );
}

function JourneySection({
  title,
  hint,
  bookings,
  onOpen,
  onCheckIn,
  onAssign,
  onPayment,
  checkingId,
  empty,
}: {
  title: string;
  hint: string;
  bookings: FrontDeskBooking[];
  onOpen: (booking: FrontDeskBooking) => void;
  onCheckIn: (booking: FrontDeskBooking) => void;
  onAssign: (booking: FrontDeskBooking) => void;
  onPayment: (booking: FrontDeskBooking) => void;
  checkingId?: string;
  empty: string;
}) {
  const Icon = title === 'Expected' ? CalendarDays
    : title === 'Waiting' ? DoorOpen
      : title === 'In service' ? Scissors
        : title === 'Checkout' ? CreditCard : AlertCircle;
  const material = title === 'Expected' ? 'frosted-light'
    : title === 'Waiting' ? 'soft-atmosphere'
      : title === 'In service' ? 'ocean-silk'
        : title === 'Checkout' ? 'solid-teal' : 'titanium';
  const rich = material === 'ocean-silk' || material === 'solid-teal';
  return (
    <section aria-label={title} className="min-w-0 rounded-[20px] border border-edge-soft bg-panel/70 p-3 sm:p-3.5">
      <header className="mb-2.5 flex items-center gap-2.5">
        <ExpressiveSurface material={material} pattern="none" className="grid size-9 shrink-0 place-items-center rounded-xl">
          <Icon size={16} className={rich ? 'text-white' : 'text-brand-ink'} aria-hidden="true"/>
        </ExpressiveSurface>
        <div className="min-w-0"><h2 className="font-display text-base font-semibold text-ink">{title}</h2><p className="text-xs text-ink-soft">{hint}</p></div>
      </header>
      {bookings.length ? <div className="space-y-2">{bookings.map(booking => <ServiceEntry key={booking.id} booking={booking} onOpen={onOpen} onCheckIn={onCheckIn} onAssign={onAssign} onPayment={onPayment} checkingIn={checkingId === booking.id}/>)}</div>
        : <p className="rounded-xl border border-dashed border-edge-soft px-3 py-3 text-sm text-ink-soft">{empty}</p>}
    </section>
  );
}

export default function ReceptionistDashboard({
  userName,
  bookings = [],
  staff = [],
}: {
  userName: string;
  bookings?: FrontDeskBooking[];
  staff?: TeamMember[];
}) {
  const router = useRouter();
  const queryClient = useQueryClient();
  const { providerId, locationId, activeLocation, activeProvider, organizationId } = useRole();
  const [walkInOpen, setWalkInOpen] = useState(false);
  const [searchOpen, setSearchOpen] = useState(false);
  const [search, setSearch] = useState('');
  const [checkingId, setCheckingId] = useState<string>();
  const [actionError, setActionError] = useState<string | null>(null);
  const timezone = activeLocation?.timezone || activeProvider?.timezone || 'Africa/Kampala';
  const now = new Date();
  const today = localDate(timezone, now);
  const minuteNow = localMinute(timezone, now);
  const routes = providerRoutes(activeProvider?.slug);

  const floor = useQuery<FloorSnapshot>({
    queryKey: ['floor-snapshot', providerId, locationId],
    queryFn: () => apiClient.getFloorSnapshot(),
    enabled: !!providerId,
    refetchInterval: 20_000,
    refetchIntervalInBackground: false,
  });
  const customers = useQuery<Customer[]>({
    queryKey: ['customers', providerId, locationId],
    queryFn: () => apiClient.getCustomers({ provider_id: providerId, location_id: locationId || undefined }),
    enabled: searchOpen && !!providerId && search.trim().length > 1,
  });

  const todayBookings = useMemo(() => bookings.filter(booking => appointmentDay(booking) === today && !closed.has(booking.status)), [bookings, today]);
  const expected = todayBookings.filter(booking => arriving.has(booking.status) && (minuteOf(booking.time) ?? 0) >= minuteNow).sort((a, b) => (minuteOf(a.time) ?? 0) - (minuteOf(b.time) ?? 0));
  const waiting = todayBookings.filter(booking => ['arrived', 'waiting', 'checked_in'].includes(booking.status));
  const inService = todayBookings.filter(booking => booking.status === 'in_progress' || (booking.sessions ?? booking.service_sessions ?? []).some(line => line.status === 'in_progress'));
  const checkout = todayBookings.filter(booking => booking.status === 'completed' && booking.balance && booking.balance.status !== 'paid' && booking.balance.status !== 'void'
    && (booking.balance.remaining === null || Number(booking.balance.remaining ?? booking.balance.due ?? 0) > 0));
  const needsAttention = todayBookings.filter(booking => booking.operational_state === 'needs_resolution'
    || (arriving.has(booking.status) && !booking.specialist_id && !booking.specialist?.id)
    || (booking.status === 'confirmed' && (minuteOf(booking.time) ?? minuteNow) < minuteNow));
  const floorSpecialists = floor.data?.specialists ?? [];
  const activeProfessionalCount = floorSpecialists.filter(person => ['busy', 'in_service', 'in_progress'].includes((person.state || person.status || person.floor_state?.state || person.floor_state?.status || '').toLowerCase())).length;
  const unavailable = floor.isError;
  const dayLabel = new Intl.DateTimeFormat('en', { weekday: 'long', day: 'numeric', month: 'long', timeZone: timezone }).format(now);
  const context = activeLocation?.name || activeProvider?.display_name || 'Your business';
  const state = minuteNow < 9 * 60 && expected.length
    ? 'Preparation'
    : minuteNow >= 17 * 60 ? 'Closing'
      : waiting.length || inService.length ? 'Operations in motion'
        : expected.length ? 'Appointments ahead'
          : 'A quieter moment';

  const checkIn = useMutation({
    mutationFn: (booking: FrontDeskBooking) => apiClient.bookingArrive(booking.id),
    onMutate: booking => { setCheckingId(booking.id); setActionError(null); },
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ['bookings', providerId, locationId] });
      void queryClient.invalidateQueries({ queryKey: ['floor-snapshot', providerId, locationId] });
      void queryClient.invalidateQueries({ queryKey: ['pulse', providerId] });
      void queryClient.invalidateQueries({ queryKey: ['operational-dashboard', organizationId, providerId] });
    },
    onError: (error: unknown) => {
      const message = (error as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setActionError(message || 'Could not check in this appointment. Refresh the list and try again.');
    },
    onSettled: () => setCheckingId(undefined),
  });

  const openBooking = (booking: FrontDeskBooking, action?: 'assign') => {
    const query = new URLSearchParams({ booking: booking.id });
    if (action) query.set('action', action);
    router.push(`${routes.bookings}?${query.toString()}`);
  };
  const openPayment = (booking: FrontDeskBooking) => router.push(`${routes.payments}?collect=${encodeURIComponent(booking.id)}`);

  const searchResults = useMemo(() => {
    const list = Array.isArray(customers.data) ? customers.data : [];
    const term = search.trim().toLowerCase();
    return list.filter(customer => [customer.name, customer.phone, customer.email].some(value => value?.toLowerCase().includes(term))).slice(0, 6);
  }, [customers.data, search]);

  const newBooking = () => router.push(activeProvider?.slug ? `/${activeProvider.slug}/booking` : '/booking');
  const actions = [
    { icon: Search, label: 'Find customer', onClick: () => { setSearchOpen(true); window.setTimeout(() => document.getElementById('front-desk-customer-search')?.focus(), 0); } },
    { icon: CheckCheck, label: 'Check-in', onClick: () => document.getElementById('front-desk-expected')?.scrollIntoView({ behavior: 'smooth', block: 'start' }) },
    { icon: UserRoundCheck, label: 'Assign professional', onClick: () => {
      const unassigned = needsAttention.find(booking => arriving.has(booking.status) && !booking.specialist_id && !booking.specialist?.id);
      if (unassigned) openBooking(unassigned, 'assign');
      else router.push(routes.bookings);
    } },
    { icon: CreditCard, label: 'Record payment', onClick: () => router.push(`${routes.payments}?collect=1`) },
  ];
  const greeting = minuteNow < 12 * 60 ? 'morning' : minuteNow < 17 * 60 ? 'afternoon' : 'evening';
  const support = state === 'Preparation'
    ? 'A little time to prepare before the first arrivals.'
    : state === 'Operations in motion'
      ? 'Keep the day flowing as customers arrive and services unfold.'
      : state === 'Appointments ahead'
        ? 'Your next visits are on the way. Make each arrival feel easy.'
        : state === 'Closing'
          ? 'Bring today’s visits to a calm, considered close.'
          : `A quieter ${greeting} to prepare for the next visit.`;

  return (
    <main className="mx-auto w-full max-w-[1500px] space-y-4 pb-8">
      <ExpressiveSurface material="soft-atmosphere" pattern="orbits" className="rounded-[24px] border border-edge-soft px-5 py-4 sm:px-6 sm:py-5">
        <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
          <div className="min-w-0">
            <p className="inline-flex items-center gap-2 text-[11px] font-semibold uppercase tracking-[0.16em] text-brand-ink"><span className="size-1.5 rounded-full bg-brand"/>Front Desk <span className="text-ink-mute">·</span> {state}</p>
            <h1 className="mt-1 font-display text-2xl font-semibold tracking-tight text-ink sm:text-[1.75rem]">Good {greeting}, {userName.trim()}.</h1>
            <p className="mt-1 text-sm text-ink-soft">{support}</p>
          </div>
          <p className="shrink-0 text-xs text-ink-soft sm:text-right">{dayLabel}<span className="px-1.5 text-ink-mute">·</span><MapPin size={13} className="mr-1 inline-block align-[-2px]"/>{context}</p>
        </div>
      </ExpressiveSurface>

      <section aria-label="Start a customer visit" className="grid gap-3 sm:grid-cols-2">
        <ExpressiveSurface material="frosted-light" pattern="rings" className="rounded-[20px] border border-edge-soft p-3.5 sm:p-4">
          <div className="flex items-center gap-3">
            <span className="grid size-11 shrink-0 place-items-center rounded-2xl bg-brand/10 text-brand-ink"><UserRoundCheck size={20}/></span>
            <div className="min-w-0 flex-1"><h2 className="font-display text-base font-semibold text-ink">Receive customer</h2><p className="text-xs text-ink-soft">Walk-in or arrival</p></div>
            <button type="button" onClick={() => setWalkInOpen(true)} className="min-h-10 rounded-xl bg-brand px-3.5 text-xs font-semibold text-on-brand transition hover:opacity-90 focus-visible:outline focus-visible:outline-2 focus-visible:outline-brand">Walk-in</button>
          </div>
          <button type="button" onClick={() => document.getElementById('front-desk-expected')?.scrollIntoView({ behavior: 'smooth', block: 'start' })} className="mt-2.5 inline-flex min-h-8 items-center gap-1.5 pl-1 text-xs font-medium text-brand-ink hover:underline">Check in an appointment <ArrowRight size={13}/></button>
        </ExpressiveSurface>
        <ExpressiveSurface material="soft-atmosphere" pattern="curves" className="rounded-[20px] border border-edge-soft p-3.5 sm:p-4">
          <div className="flex items-center gap-3">
            <span className="grid size-11 shrink-0 place-items-center rounded-2xl bg-brand/10 text-brand-ink"><CalendarPlus size={20}/></span>
            <div className="min-w-0 flex-1"><h2 className="font-display text-base font-semibold text-ink">New appointment</h2><p className="text-xs text-ink-soft">Plan a future visit</p></div>
            <button type="button" onClick={newBooking} className="min-h-10 rounded-xl border border-edge-soft bg-panel/70 px-3.5 text-xs font-semibold text-ink shadow-sm transition hover:border-brand/40 hover:text-brand-ink focus-visible:outline focus-visible:outline-2 focus-visible:outline-brand">Plan visit</button>
          </div>
        </ExpressiveSurface>
      </section>

      <nav aria-label="Front Desk quick actions" className="fixed right-[max(0.5rem,env(safe-area-inset-right))] top-1/2 z-30 flex -translate-y-1/2 flex-col gap-2">
        {actions.map(({ icon: Icon, label, onClick }) => <div className="group relative" key={label}>
          <button type="button" aria-label={label} title={label} onClick={onClick} className="fluid-frost grid size-10 place-items-center rounded-full border border-edge-soft bg-panel/75 text-ink shadow-lg shadow-black/10 backdrop-blur-xl transition hover:-translate-x-0.5 hover:border-brand/45 hover:text-brand-ink focus-visible:outline focus-visible:outline-2 focus-visible:outline-brand sm:size-11">
            <Icon size={18} aria-hidden="true"/>
          </button>
          <span role="tooltip" className="pointer-events-none absolute right-full top-1/2 mr-2 -translate-y-1/2 whitespace-nowrap rounded-lg border border-edge-soft bg-panel px-2.5 py-1.5 text-xs font-medium text-ink opacity-0 shadow-lg transition-opacity group-hover:opacity-100 group-focus-within:opacity-100">{label}</span>
        </div>)}
      </nav>

      {actionError && <p role="alert" className="flex items-start gap-2 rounded-xl border border-red-500/25 bg-red-500/5 px-4 py-3 text-sm text-red-700 dark:text-red-300"><AlertCircle size={17} className="mt-0.5 shrink-0"/>{actionError}</p>}

      {searchOpen && <section className="rounded-[24px] border border-edge-soft bg-panel p-4 sm:p-5" aria-labelledby="find-customer-heading">
        <div className="mb-3 flex items-center justify-between gap-3"><div><h2 id="find-customer-heading" className="font-display text-base font-semibold">Find a customer</h2><p className="text-xs text-ink-soft">Search the authorized customer directory by name, phone or email.</p></div><button type="button" onClick={() => { setSearchOpen(false); setSearch(''); }} className="min-h-10 rounded-lg px-3 text-sm text-ink-soft hover:bg-panel-2">Close</button></div>
        <label className="flex min-h-12 items-center gap-3 rounded-xl border border-edge bg-panel-2 px-3 focus-within:border-brand/50"><Search size={17} className="text-ink-soft"/><span className="sr-only">Search customers</span><input id="front-desk-customer-search" value={search} onChange={event => setSearch(event.target.value)} placeholder="Name, phone or email" className="min-w-0 flex-1 bg-transparent text-sm text-ink outline-none placeholder:text-ink-mute" /></label>
        {search.length > 1 && <div className="mt-2 space-y-1" aria-live="polite">{customers.isLoading ? <p className="px-3 py-3 text-sm text-ink-soft">Searching customers…</p> : customers.isError ? <p role="alert" className="px-3 py-3 text-sm text-ink-soft">Customer search is unavailable. Try again in a moment.</p> : searchResults.length ? searchResults.map(customer => <button type="button" key={customer.id} onClick={() => router.push(`${routes.customers}?search=${encodeURIComponent(customer.name || customer.phone || search)}`)} className="flex min-h-12 w-full items-center justify-between gap-3 rounded-xl px-3 text-left text-sm hover:bg-panel-2"><span className="min-w-0 truncate font-medium">{customer.name || 'Customer'}</span><span className="truncate text-xs text-ink-soft">{customer.phone || customer.email}</span><ArrowRight size={15} className="shrink-0 text-brand-ink"/></button>) : <p className="px-3 py-3 text-sm text-ink-soft">No matching customers.</p>}</div>}
      </section>}

      <div className="grid min-w-0 gap-7 xl:grid-cols-[minmax(0,1.4fr)_minmax(17rem,.75fr)]">
        <div className="min-w-0 space-y-7">
          <div id="front-desk-expected"><JourneySection title="Expected" hint="Upcoming appointments for today" bookings={expected} onOpen={booking => openBooking(booking)} onCheckIn={booking => checkIn.mutate(booking)} onAssign={booking => openBooking(booking, 'assign')} onPayment={openPayment} checkingId={checkingId} empty="No upcoming arrivals right now."/></div>
          <JourneySection title="Waiting" hint="Customers who have arrived or checked in" bookings={waiting} onOpen={booking => openBooking(booking)} onCheckIn={booking => checkIn.mutate(booking)} onAssign={booking => openBooking(booking, 'assign')} onPayment={openPayment} checkingId={checkingId} empty="No customers are waiting."/>
          <JourneySection title="In service" hint="Active service sessions on the floor" bookings={inService} onOpen={booking => openBooking(booking)} onCheckIn={booking => checkIn.mutate(booking)} onAssign={booking => openBooking(booking, 'assign')} onPayment={openPayment} checkingId={checkingId} empty="The service floor is clear."/>
          <JourneySection title="Checkout" hint="Completed services with an outstanding balance" bookings={checkout} onOpen={booking => openBooking(booking)} onCheckIn={booking => checkIn.mutate(booking)} onAssign={booking => openBooking(booking, 'assign')} onPayment={openPayment} checkingId={checkingId} empty="No completed appointments are waiting for payment."/>
          <JourneySection title="Needs attention" hint="Unassigned arrivals and appointments with an operational exception" bookings={needsAttention} onOpen={booking => openBooking(booking)} onCheckIn={booking => checkIn.mutate(booking)} onAssign={booking => openBooking(booking, 'assign')} onPayment={openPayment} checkingId={checkingId} empty="No operational exceptions need attention."/>
        </div>

        <aside className="min-w-0 space-y-5">
          <section className="rounded-[20px] border border-edge-soft bg-panel p-3.5 sm:p-4" aria-labelledby="floor-overview-heading">
            <div className="flex items-start justify-between gap-3"><div><h2 id="floor-overview-heading" className="font-display text-base font-semibold">Live floor</h2><p className="mt-1 text-xs text-ink-soft">Current service occupancy and team availability</p></div><span className="inline-flex items-center gap-1.5 text-[11px] text-ink-soft"><span className={`size-1.5 rounded-full ${floor.isFetching ? 'bg-brand animate-pulse' : 'bg-emerald-500'}`}/>{floor.isFetching ? 'Refreshing' : 'Live'}</span></div>
            {floor.isLoading ? <div role="status" className="mt-4 space-y-2"><div className="h-10 animate-pulse rounded-xl bg-panel-2"/><div className="h-10 animate-pulse rounded-xl bg-panel-2"/></div>
              : unavailable ? <div className="mt-4 rounded-xl bg-panel-2 p-3 text-sm text-ink-soft"><p>Live floor details are unavailable.</p><button type="button" onClick={() => void floor.refetch()} className="mt-2 font-medium text-brand-ink">Retry</button></div>
                : <div className="mt-4 space-y-3"><div className="flex items-center justify-between border-b border-edge-soft pb-3 text-sm"><span className="text-ink-soft">Active services</span><strong className="tabular-nums">{floor.data?.snapshot?.in_progress?.length ?? inService.length}</strong></div><div className="flex items-center justify-between border-b border-edge-soft pb-3 text-sm"><span className="text-ink-soft">Waiting customers</span><strong className="tabular-nums">{(floor.data?.snapshot?.arrived?.length ?? 0) + (floor.data?.snapshot?.waiting?.length ?? 0)}</strong></div><div className="flex items-center justify-between text-sm"><span className="text-ink-soft">Professionals in service</span><strong className="tabular-nums">{activeProfessionalCount}</strong></div></div>}
            <button type="button" onClick={() => router.push(routes.bookings)} className="mt-4 inline-flex min-h-10 items-center gap-2 text-xs font-semibold text-brand-ink">Open appointments <ArrowRight size={14}/></button>
          </section>

          <section className="rounded-[20px] border border-edge-soft bg-panel p-3.5 sm:p-4" aria-labelledby="team-availability-heading">
            <div className="flex items-start justify-between gap-3"><div><h2 id="team-availability-heading" className="font-display text-base font-semibold">Team availability</h2><p className="mt-1 text-xs text-ink-soft">Operational roster for this location</p></div><UsersRound size={18} className="text-brand-ink"/></div>
            {!staff.length ? <p className="mt-4 text-sm text-ink-soft">No team roster is available.</p> : <div className="mt-3 space-y-1.5">{staff.slice(0, 5).map(member => {
              const live = floorSpecialists.find(person => person.id === member.specialist_id || person.name === member.name);
              const status = (live?.state || live?.status || live?.floor_state?.state || live?.floor_state?.status || member.availability || member.state || 'Availability not reported').replaceAll('_', ' ').toLowerCase();
              return <div key={member.id} className="flex min-h-11 items-center gap-2.5 rounded-xl px-2"><span className={`size-2 shrink-0 rounded-full ${/busy|service|progress/.test(status) ? 'bg-brand' : /available|ready/.test(status) ? 'bg-emerald-500' : 'bg-ink-mute/40'}`}/><span className="min-w-0 flex-1 truncate text-sm font-medium">{member.name}</span><span className="max-w-28 truncate text-right text-[11px] capitalize text-ink-soft">{status}</span></div>;
            })}{staff.length > 5 && <p className="px-2 pt-1 text-xs text-ink-soft">+{staff.length - 5} more team members</p>}</div>}
            <button type="button" onClick={() => router.push(routes.staff)} className="mt-3 inline-flex min-h-10 items-center gap-2 text-xs font-semibold text-brand-ink">View team <ArrowRight size={14}/></button>
          </section>

          <section className="rounded-[20px] border border-edge-soft bg-panel p-3.5 sm:p-4" aria-label="Operational context">
            <div className="flex items-center gap-2 text-sm font-semibold"><CalendarDays size={16} className="text-brand-ink"/>Today at the front desk</div>
            <p className="mt-2 text-sm leading-6 text-ink-soft">{todayBookings.length ? 'Today’s visits are reflected across the customer journey.' : 'There are no active appointments on today’s schedule.'}</p>
            <p className="mt-2 text-xs text-ink-mute">Expected finish times update with service activity when the operational snapshot is available.</p>
          </section>
        </aside>
      </div>

      <WalkInModal isOpen={walkInOpen} onClose={() => setWalkInOpen(false)} onSuccess={() => {
        void queryClient.invalidateQueries({ queryKey: ['bookings', providerId, locationId] });
        void queryClient.invalidateQueries({ queryKey: ['floor-snapshot', providerId, locationId] });
      }}/>
    </main>
  );
}
