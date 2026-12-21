'use client';

import { KpiWatermark } from '@/components/ui/KpiWatermark';
import { useEffect, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import Link from 'next/link';
import { CalendarDays, CalendarPlus, Clock, Users, ArrowRight, Brain, Copy, Check, Store, Share2, Wallet, UserPlus, SlidersHorizontal, ChevronRight, CircleCheck, CircleAlert, CreditCard, CalendarCog } from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { useRole } from '@/contexts/RoleContext';
import { useBusinessCapabilities } from '@/hooks/useBusinessCapabilities';
import { useCategory } from '@/contexts/CategoryContext';
import { providerRoutes } from '@/lib/routes';
import { WorkspaceSheet } from '@/components/ui/WorkspaceSheets';
import { TrendChart } from '@/components/analytics/TrendChart';
import { PieChart, Pie, Cell } from 'recharts';
import { useOrganizationConsole } from '@/hooks/useOrganizationConsole';
import { isOrganizationAdmin, ORGANIZATION_CONSOLE_ROUTE, ORGANIZATION_LOCATIONS_ROUTE, ORGANIZATION_PEOPLE_ROUTE, ORGANIZATION_SUBSCRIPTION_ROUTE } from '@/lib/organization';
import { appointmentGroups } from './activity';
import OnboardingChecklist from '@/components/dashboard/OnboardingChecklist';
import WalkInModal from '@/components/booking/WalkInModal';
import type { ApiBooking } from '@/app/[slug]/(business)/dashboard/page';

interface OwnerDashboardProps {
  userName: string;
  bookings?: ApiBooking[];
  staff?: { id: string; name: string }[];
}

function money(value: number | null | undefined, currency?: string | null) {
  if (!currency || value === null || value === undefined) return 'Unavailable';
  return `${currency ? `${currency} ` : ''}${value.toLocaleString(undefined, { maximumFractionDigits: 2 })}`;
}

export default function OwnerDashboard({ userName, bookings = [], staff = [] }: OwnerDashboardProps) {
  const { organizationContext, role, user, organizationId, providerId, locationId, activeProvider, providerSlug, activeLocation } = useRole();
  const consoleQuery = useOrganizationConsole(isOrganizationAdmin(organizationContext) && organizationContext?.organization_id === organizationId);
  const admin = !consoleQuery.isError && consoleQuery.data?.context.organization_id === organizationId && isOrganizationAdmin(consoleQuery.data?.context);
  const [details,setDetails]=useState(false);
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
    queryFn: () => apiClient.getIntelligence({providerId,locationId}),
    enabled: !!providerId && hasCapability('INTELLIGENCE_AI'),
  });
  // A failed refresh must never present cached financial values as current facts.
  const data = summary.isError ? undefined : summary.data;
  const timezone = data?.timezone || activeLocation?.timezone || activeProvider?.timezone || undefined;
  const dateParts = new Intl.DateTimeFormat('en-CA', { timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(currentTime);
  const part = (type: string) => dateParts.find(p => p.type === type)?.value;
  const today = data?.date || `${part('year')}-${part('month')}-${part('day')}`;
  const hour = Number(new Intl.DateTimeFormat('en-GB', { timeZone: timezone, hour: '2-digit', hour12: false }).format(currentTime));
  const greeting = hour < 12 ? 'Good morning' : hour < 17 ? 'Good afternoon' : 'Good evening';
  const todayBookings = bookings.filter(b => b.date.slice(0, 10) === today);
  const liveBookings = todayBookings.filter(b => !['cancelled', 'canceled', 'rejected', 'expired', 'no_show'].includes(b.status));
  const pending = liveBookings.filter(b => ['pending', 'pending_approval', 'pending_payment', 'awaiting_approval'].includes(b.status));
  const groups = appointmentGroups(liveBookings);
  const tones=['var(--brand)','var(--warn)','var(--brand-2)','var(--ink-soft)','var(--ok)','var(--ink-mute)'];
  const slices=Object.entries(groups).map(([name,value],i)=>({name,value,color:tones[i]})).filter((item,i)=>i<3 || item.value);
  const unassigned=liveBookings.filter(b=>!b.specialist?.id && !b.staff?.id && !b.staff_id && b.status!=='completed').length;
  const attention=pending.length>0 || unassigned>0;
  const customers=new Set(liveBookings.map(b=>b.customer?.id || b.customer_id).filter(Boolean)).size;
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
    { label: 'Outstanding', value: financials?.outstanding, detail: 'Due advances and completed services' },
  ];
  const online = data?.status.public_booking_enabled;
  const hours = data?.status.hours;

  const value=(n?:number|null)=>summary.isPending?'Loading…':money(n,financials?.currency);
  const firstName=(user?.name || userName || '').trim().split(/\s+/)[0];
  const card='min-w-0 rounded-3xl bg-panel p-4 sm:p-5';
  const heading='flex items-center justify-between gap-3 font-semibold';
  const icon='grid size-11 shrink-0 place-items-center rounded-2xl bg-brand/10 text-brand-ink';
  const action='flex min-w-0 flex-col items-center gap-2 rounded-2xl py-3 text-center text-xs font-semibold hover:bg-panel-2 disabled:opacity-50 lg:bg-panel lg:text-sm';
  const tools=[
    ...(admin?[{title:'People & access',desc:'Roles, permissions and invitations',Icon:Users,href:ORGANIZATION_PEOPLE_ROUTE}]:[]),
    {title:'Business & locations',desc:'Profile, locations and hours',Icon:Store,href:admin?ORGANIZATION_CONSOLE_ROUTE+'/businesses':routes.settings+'?tab=salon-profile'},
    {title:'Booking settings',desc:'Rules and availability',Icon:CalendarCog,href:routes.settings+'?tab=booking-rules'},
    {title:'Membership',desc:'Plan, billing and capacity',Icon:CreditCard,href:admin?ORGANIZATION_SUBSCRIPTION_ROUTE:routes.settings+'/membership'},
  ];
  async function share(){
    if(!navigator.share) return handleCopyLink();
    try {await navigator.share({title:activeProvider?.display_name,url:window.location.origin+publicBookingUrl})}
    catch(e){if(!(e instanceof Error && e.name==='AbortError')) await handleCopyLink()}
  }
  const trend=data?.payment_activity?.map(x=>({label:new Date(x.date+'T12:00:00Z').toLocaleDateString('en-GB',{day:'numeric',month:'short',timeZone:'UTC'}),amount:x.amount}));
  return (
    <div className="mx-auto max-w-7xl min-w-0 space-y-4 pb-24 text-ink tabular-nums">
      <header className="space-y-5 pb-1">
        <div className="flex items-center gap-3"><span className={icon}><Store size={21}/></span>
          <div className="min-w-0 flex-1"><p className="break-words font-semibold">{activeProvider?.display_name}</p>
            <p className="text-xs text-ink-soft">{role==='owner'?'Business Owner':role} · {data?.scope.label || activeLocation?.name || 'All business locations'}</p></div>
          <span className={icon+' rounded-full font-semibold'}>{firstName.slice(0,1).toUpperCase()}</span>
        </div>
        <div><h1 className="break-words text-2xl font-semibold tracking-tight sm:text-3xl">{greeting}{firstName && !firstName.includes('@')?', '+firstName:''}.</h1>
          <p className="mt-1 text-sm text-ink-soft">{currentTime.toLocaleDateString('en-US',{timeZone:timezone,weekday:'long',month:'long',day:'numeric'})}</p></div>
      </header>
      <OnboardingChecklist variant="banner"/>
      {summary.isError && <p role="alert" className="text-bad">Financial and booking status unavailable. <button className="underline" onClick={()=>void summary.refetch()}>Retry</button></p>}
      <div className="grid min-w-0 gap-4 lg:grid-cols-2">
        <section className="kpi-hero flex min-w-0 flex-col rounded-3xl bg-brand p-5 text-on-brand sm:p-6">
          <div className={heading}><h2>Payments received</h2><span className="rounded-full bg-on-brand/10 px-3 py-2 text-xs">Month to date</span></div>
          <p className="relative isolate mt-4 break-words text-3xl font-semibold tracking-tight sm:text-4xl">{value(financials?.received)}</p>
          {trend?.length && trend.some(x=>x.amount!==0) ? <TrendChart hero data={trend} dataKey="amount" xAxisKey="label" height={155} formatTooltip={value}/> :
            <p className="my-5 text-sm">{financials?.received===0?'No payments received this month':data?.financial_notice}</p>}
          <div className="mt-auto grid grid-cols-2 gap-3 border-t border-on-brand/25 pt-4 text-sm">
            <div className="min-w-0">Outstanding · due now<strong className="mt-2 block break-words text-lg">{value(financials?.outstanding)}</strong></div>
            <div className="min-w-0">Refunds · this month<strong className="mt-2 block break-words text-lg">{value(financials?.refunds)}</strong></div>
          </div>
          <button className={heading+' mt-4 min-h-11 text-left text-sm'} onClick={()=>setDetails(true)}>View financial details <ArrowRight size={17}/></button>
        </section>
        <nav aria-label="Quick actions" className="grid grid-cols-4 gap-2 lg:col-span-2 lg:row-start-2">
          <button className={action} disabled={!locationId} onClick={()=>setIsWalkInModalOpen(true)}><span className={icon}><UserPlus size={20}/></span>Walk-in</button>
          <Link className={action} href={'/'+providerSlug+'/booking?date='+today}><span className={icon}><CalendarPlus size={20}/></span>New booking</Link>
          <Link className={action} href={routes.payments}><span className={icon}><Wallet size={20}/></span>Payment</Link>
          <a className={action} href="#management"><span className={icon}><SlidersHorizontal size={20}/></span>Manage</a>
          {!locationId && <p className="col-span-4 text-xs text-ink-soft">Select a location to create a walk-in.</p>}
        </nav>
        <section className={card+' flex flex-col lg:col-start-2 lg:row-start-1'}>
          <h2 className={heading}>Today’s business <span className="text-xs font-normal text-ink-soft">{today}</span></h2>
          <div className="my-6 flex flex-wrap items-center gap-4">
            <div className="relative grid size-28 place-items-center">
              {!!liveBookings.length && <div aria-hidden className="absolute inset-0"><PieChart width={112} height={112}><Pie data={slices.filter(x=>x.value)} dataKey="value" innerRadius={45} outerRadius={55} stroke="none" isAnimationActive={false}>
                {slices.filter(x=>x.value).map(x=><Cell key={x.name} fill={x.color}/>)}</Pie></PieChart></div>}
              <div className="text-center text-[10px]"><strong className="block text-2xl">{liveBookings.length}</strong>Appointments</div>
            </div>
            <div className="min-w-32 flex-1 space-y-3 text-sm">{slices.map(x=><div key={x.name} className="flex items-center gap-2"><span className="size-2 rounded-full" style={{background:x.color}}/>{x.name}<strong className="ml-auto">{x.value}</strong></div>)}</div>
          </div>
          <div className="grid grid-cols-2 gap-2 border-t border-edge-soft py-5 text-sm text-ink-soft">
            <div data-kpi="primary" className="relative isolate rounded-2xl p-3"><KpiWatermark icon={CalendarDays}/>Booking value today<strong className="mt-2 block break-words text-lg text-ink">{value(financials?.booking_value_today)}</strong></div>
            <Link className="relative isolate" href={routes.customers}><KpiWatermark icon={Users}/>{terminology.customerPlural}<strong className="mt-2 block text-lg text-ink">{customers}</strong></Link>
          </div>
          <Link className="mt-auto py-3 text-sm text-brand-ink" href={routes.bookings}>View appointments →</Link>
        </section>
      </div>
      <div className="grid gap-4 lg:grid-cols-[3fr_2fr]">
        <section className={card}>
          <div className={heading}><h2>Today’s schedule</h2><Link href={routes.bookings} className="text-sm font-normal text-brand-ink">Calendar →</Link></div>
          {!todayBookings.length && <p className="py-6 text-sm text-ink-soft">No {terminology.appointmentPlural.toLowerCase()} scheduled today.</p>}
          <div className="mt-2 max-h-96 divide-y divide-edge-soft overflow-y-auto">
            {[...todayBookings].sort((a,b)=>a.time.localeCompare(b.time)).map(b=>
              <Link key={b.id} href={routes.bookings+'?appointment='+encodeURIComponent(b.id)} className="flex items-center gap-3 py-4 text-sm hover:bg-panel-2">
                <time className="font-semibold">{b.time.slice(0,5)}</time>
                <span className={icon+' rounded-full'}>{b.customer?.name?.slice(0,1).toUpperCase() || <Users size={17}/>}</span>
                <div className="min-w-0 flex-1 break-words"><strong>{b.customer?.name || 'Guest'}</strong>
                  <p className="text-ink-soft">{b.service?.name} · {b.specialist?.name || b.staff?.name || 'Unassigned'}</p>
                  {!locationId && <p>{b.location?.name}</p>}
                  <p className="text-xs capitalize text-brand-ink">{b.status.replace(/[_-]/g,' ')}</p>
                </div><ChevronRight size={16} className="shrink-0 text-ink-mute"/>
              </Link>)}
          </div>
        </section>
        <section className={card+' space-y-4 text-sm'}>
          <h2 className="flex items-center gap-3 text-base font-semibold">{attention?<CircleAlert className="text-warn"/>:<CircleCheck className="text-ok"/>}{attention?'Needs attention':'Bookings are caught up'}</h2>
          <Link href={routes.bookings} className="flex justify-between py-1">Pending bookings today<strong>{pending.length}</strong></Link>
          <Link href={routes.bookings} className="flex justify-between py-1">Unassigned today<strong>{unassigned}</strong></Link>
          {(Object.keys(data?.outstanding_by_currency ?? {}).length>0 || !!data?.needs_review) && <div className="border-t border-edge-soft pt-4">
            {Object.entries(data?.outstanding_by_currency ?? {}).map(([code,due])=><p key={code}>Outstanding now <strong>{money(due,code)}</strong></p>)}
            {!!data?.needs_review && <p>{data.needs_review} needing review</p>}
            <Link className="mt-2 inline-block py-2 text-brand-ink" href={routes.payments+'?collect=1'}>Review outstanding payments →</Link>
          </div>}
        </section>
      </div>
      <section id="management" className="scroll-mt-24">
        <h2 className="mb-3 text-lg font-semibold">Manage your business</h2>
        <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
          {tools.map(({title,desc,Icon,href})=><Link key={title} href={href} className="flex flex-col items-start gap-2 rounded-2xl bg-panel p-4 text-sm hover:bg-panel-2">
            <span className={icon}><Icon size={19}/></span><strong>{title}</strong><span className="text-ink-soft">{desc}</span>
            <ArrowRight className="mt-auto text-brand-ink" size={16}/>
          </Link>)}
        </div>
        {admin && <div className="mt-2 flex flex-wrap gap-x-5 text-sm text-brand-ink">
          <Link className="py-3" href={ORGANIZATION_LOCATIONS_ROUTE}>Manage locations →</Link>
          <Link className="py-3" href={ORGANIZATION_CONSOLE_ROUTE}>Organization & capacity →</Link>
        </div>}
      </section>
      <div className="grid gap-4 lg:grid-cols-2">
        <section className={card}>
          <div className={heading}><h2>Online booking</h2><span className="rounded-full bg-panel-2 px-3 py-1 text-xs">{online===true?'Enabled':online===false?'Paused':'Unavailable'}</span></div>
          <Link href={routes.settings+'?tab=operating-hours'} className="my-4 flex items-center gap-3 text-sm"><Clock className="text-brand-ink" size={19}/>
            <div><strong>{data?.status.open_time && data.status.close_time ? data.status.open_time+' – '+data.status.close_time : hours==='closed'?'Closed':'Hours unavailable'}</strong>
              <p className="text-ink-soft">{!locationId?'Select a location to check availability':hours==='open'?'Within scheduled hours':hours==='closed'?'Currently closed':'Today’s opening hours'}</p></div>
          </Link>
          {publicBookingUrl && <div className="flex items-center gap-2 border-t border-edge-soft pt-4 text-sm">
            <Link href={publicBookingUrl} className="flex-1 font-semibold">Your booking page</Link>
            <button aria-label="Copy booking link" className={icon} onClick={handleCopyLink}>{copied?<Check size={17}/>:<Copy size={17}/>}</button>
            <button aria-label="Share booking page" className={icon} onClick={share}><Share2 size={17}/></button>
          </div>}
          {copyError && <p role="alert" className="text-sm text-bad">Open the booking page to copy its address.</p>}
          <Link className="mt-3 inline-block py-2 text-sm text-brand-ink" href={routes.settings+'?tab=booking-rules'}>Manage booking availability →</Link>
        </section>
        <section className={card}>
          <div className={heading}><h2>Assigned team</h2><Link className="text-sm font-normal text-brand-ink" href={routes.staff}>View team →</Link></div>
          {!staff.length && <p className="mt-4 text-sm text-ink-soft">No assigned specialists in this scope.</p>}
          {staff.slice(0,4).map(person=><Link key={person.id} href={routes.staff} className="mt-4 flex items-center gap-3 text-sm">
            <span className={icon+' rounded-full'}>{person.name?.slice(0,1).toUpperCase()}</span>
            <span className="min-w-0 flex-1 break-words"><strong>{person.name}</strong><span className="block text-ink-soft">Assigned specialist</span></span><ChevronRight size={16}/>
          </Link>)}
        </section>
      </div>
      {details && <WorkspaceSheet title="Financial details" close={()=>setDetails(false)} footer={<Link className="block rounded-2xl bg-brand p-4 text-center font-semibold text-on-brand" href={routes.payments}>View payments</Link>}>
        <p className="text-sm text-ink-soft">{data?.scope.label} · {data?.period.from} – {data?.period.to}</p>
        {metrics.map(metric=><div key={metric.label} className="border-b border-edge-soft py-4 text-sm">
          <div className={heading}><span>{metric.label}</span><span>{value(metric.value)}</span></div>
          <p className="mt-1 text-ink-soft">{metric.detail}</p>
          {metric.label==='Recognized revenue' && data?.revenue_notice && <p role="status" className="mt-2 text-ink">{data.revenue_notice}</p>}
        </div>)}
        <p className="mt-4 text-xs text-ink-soft">{data?.financial_notice}</p>
      </WorkspaceSheet>}
      <WalkInModal key={locationId} isOpen={!!locationId && isWalkInModalOpen} onClose={()=>setIsWalkInModalOpen(false)} onSuccess={()=>void summary.refetch()}/>
      {hasCapability('INTELLIGENCE_AI') && <section className="bg-panel border border-brand/25 rounded-2xl p-4 sm:p-5"><h2 className="flex items-center gap-2 font-semibold text-brand-ink mb-2"><Brain className="w-4 h-4" />Intelligence</h2><p className="text-sm text-ink-soft">{intelligence?.briefing?.narrative || 'Insights will appear as operational data builds up.'}</p><Link href={routes.analytics} className="text-xs text-brand-ink inline-block mt-3">Explore Intelligence</Link></section>}
    </div>
  );
}
