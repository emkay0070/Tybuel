'use client';

import { use, useEffect, useRef, useState, useSyncExternalStore } from 'react';
import { useRouter } from 'next/navigation';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { CalendarDays, CalendarCheck, CalendarPlus, ChevronDown, Clock, UserPlus, Users, X, ChevronLeft, ChevronRight, Plus, Search, SlidersHorizontal } from 'lucide-react';
import DashboardLayout from '@/components/DashboardLayout';
import { Button } from '@/components/ui/button';
import { useRole } from '@/contexts/RoleContext';
import { apiClient } from '@/lib/api-client';
import BookingDetailsDrawer from '@/components/booking/BookingDetailsDrawer';
import WalkInModal from '@/components/booking/WalkInModal';
import ResolutionModal from '@/components/booking/ResolutionModal';
import AssignStaffModal from '@/components/booking/AssignStaffModal';
import RescheduleModal from '@/components/booking/RescheduleModal';
import ScheduleGrid, { tone } from '@/components/booking/ScheduleGrid';
import { RecordExplorer } from '@/components/records/RecordExplorer';
import { RecordDetailDrawer, type DetailKind } from '@/components/records/RecordDetailDrawer';
import type { RecordKind } from '@/components/records/types';
import { advance, civil, clock, dates, forDay, matches, normalize, type Appointment, type Mode, type Person, type RawBooking } from '@/components/booking/schedule';

const modes: [Mode,string][] = [['agenda','Agenda'],['day','Day'],['work-week','5-Day'],['week','Week'],['month','Month']];
const compact = () => window.matchMedia('(max-width: 767px)').matches;
function subscribe(fn: () => void) {
  const media = window.matchMedia('(max-width: 767px)');
  media.addEventListener('change',fn);
  return () => media.removeEventListener('change',fn);
}
const control = 'optical-clear min-h-11 min-w-0 rounded-xl border border-edge px-3 text-sm text-ink focus-visible:outline-brand';
const icon = 'optical-clear grid size-11 shrink-0 place-items-center rounded-xl focus-visible:outline-brand';

export default function ProviderBookingsPage({params}: {params: Promise<{slug:string}>}) {
  const {slug} = use(params);
  const {organizationId, providerId, locationId} = useRole();
  return <DashboardLayout><Workspace key={[organizationId,providerId,locationId].join('/')} slug={slug}/></DashboardLayout>;
}

function Workspace({slug}: {slug:string}) {
  const router = useRouter();
  const queryClient = useQueryClient();
  const {role,capabilities,providerId,locationId,user,userName,activeProvider,activeLocation,providerAccessError,isLoading:loadingRole} = useRole();
  // Ordinary employees (any role outside owner/manager/receptionist, unknown
  // roles fail closed) view their OWN schedule and cannot create bookings —
  // the backend enforces the same rules independently.
  const isOrdinaryEmployee = !['owner','manager','receptionist'].includes(role ?? '');
  const [selectedBooking,setSelectedBooking] = useState<Appointment|null>(null);
  const [isDrawerOpen,setIsDrawerOpen] = useState(false);
  const [isWalkInModalOpen,setIsWalkInModalOpen] = useState(false);
  const [isRescheduleModalOpen,setIsRescheduleModalOpen] = useState(false);
  const [isResolutionModalOpen,setIsResolutionModalOpen] = useState(false);
  const [isAssignStaffModalOpen,setIsAssignStaffModalOpen] = useState(false);
  const [search,setSearch] = useState('');
  const [staff,setStaff] = useState('everyone');
  const [status,setStatus] = useState('all');
  const [sheet,setSheet] = useState<'create'|'filters'|'attention'|null>(null);
  const panel=useRef<HTMLDialogElement>(null);
  const [chosen,setChosen] = useState<string>();
  const [view,setView] = useState<Mode>();
  // Records view lives inside Bookings so historical bookings are permanently
  // accessible without leaving the workspace (BRX §2). Read-only.
  const [showRecords,setShowRecords] = useState(false);
  const [recordDetail,setRecordDetail] = useState<{kind:DetailKind;id:string}|null>(null);
  const openedDeepLink = useRef<string | null>(null);
  const [now,setNow] = useState(()=>new Date());
  const mobile = useSyncExternalStore(subscribe,compact,()=>false);
  useEffect(()=>{
    const node=panel.current;
    if(!mobile || !sheet || !node)return;
    const previous=document.body.style.overflow;
    node.showModal();
    document.body.style.overflow='hidden';
    return ()=>{node.close();document.body.style.overflow=previous};
  },[mobile,sheet]);
  const mode = view || (mobile?'agenda':'day');
  const timezone = activeLocation?.timezone || activeProvider?.timezone || 'Africa/Kampala';
  const business = clock(now,timezone);
  const day = chosen || business.date;
  const ready = !loadingRole && !!user && !!providerId && !providerAccessError && activeProvider?.slug?.toLowerCase()===slug.toLowerCase();
  useEffect(()=>{
    if (!loadingRole && !user) router.push('/login?returnTo=/'+slug+'/bookings');
  },[loadingRole,user,router,slug]);
  useEffect(()=>{
    const timer = setInterval(()=>setNow(new Date()),30000);
    return ()=>clearInterval(timer);
  },[]);
  const bookings = useQuery<RawBooking[]>({
    queryKey:['bookings',providerId,locationId],
    queryFn:()=>apiClient.getBookings({provider_id:providerId,location_id:locationId || undefined}),
    enabled:ready,refetchInterval:15000,
  });
  const specialists = useQuery<Person[]>({
    queryKey:['specialists',providerId,slug,locationId],
    queryFn:()=>apiClient.getAssignableSpecialists(slug,locationId || undefined),enabled:ready&&!isOrdinaryEmployee,
  });
  const open = (b: Appointment) => { setSheet(null); setSelectedBooking(b); setIsDrawerOpen(true); };
  const create = (key: string) => router.push('/'+slug+'/booking?date='+key);
  const handleReschedule = () => {
    if (!selectedBooking) return;
    setIsRescheduleModalOpen(true);
  };

  const handleCancel = () => {
    if (!selectedBooking) return;
    if (confirm('Are you sure you want to cancel this booking?')) {
      updateBookingMutation.mutate({
        id: selectedBooking.id,
        data: { status: 'cancelled' },
      });
      setIsDrawerOpen(false);
    }
  };

  const handleAssignStaff = () => {
    if (!selectedBooking) return;
    setIsAssignStaffModalOpen(true);
  };

  const handleResolve = () => {
    if (!selectedBooking) return;
    setIsResolutionModalOpen(true);
  };

  const updateBookingMutation = useMutation({
    mutationFn: async ({ id, data }: { id: string; data: Record<string, unknown> }) => {
      const booking = bookings.data?.find(row => row.id === id);
      const sessions = booking?.sessions?.length ? booking.sessions : booking?.service_sessions ?? [];
      if (data.status === 'in_progress') {
        const line = sessions.find(item => item.status === 'scheduled');
        if (!line) throw new Error('No scheduled service is available to start. Refresh the appointment and try again.');
        return apiClient.floorStartSession(id,line.id);
      }
      if (data.status === 'completed') {
        const line = sessions.find(item => item.status === 'in_progress');
        if (!line) throw new Error('No active service is available to complete. Refresh the appointment and try again.');
        return apiClient.floorCompleteSession(id,line.id);
      }
      if (data.status === 'end_early') {
        const line = sessions.find(item => item.status === 'in_progress');
        const reason = typeof data.reason === 'string' ? data.reason.trim() : '';
        if (!line) throw new Error('No active service is available to end. Refresh the appointment and try again.');
        if (reason.length < 3) throw new Error('Enter a reason of at least 3 characters.');
        return apiClient.floorEndSessionEarly(id,line.id,reason);
      }
      return await apiClient.updateBooking(id, data);
    },
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['bookings', providerId, locationId] });
    },
    onError: (error) => {
      const response = (error as {response?: {data?: {message?: string; errors?: Record<string, string[]>}}})?.response?.data;
      const validationMessage = response?.errors ? Object.values(response.errors).flat()[0] : undefined;
      const message = validationMessage || response?.message || (error instanceof Error ? error.message : 'Please try again.');
      console.error('Failed to update booking:', response ?? error);
      alert(message);
    },
  });

  const handleCheckIn = () => {
    if (!selectedBooking) return;
    updateBookingMutation.mutate({
      id: selectedBooking.id,
      data: { status: 'arrived' },
    });
    setIsDrawerOpen(false);
  };

  const handleStartService = () => {
    if (!selectedBooking) return;
    updateBookingMutation.mutate({
      id: selectedBooking.id,
      data: { status: 'in_progress' },
    });
    setIsDrawerOpen(false);
  };

  const handleCompleteService = () => {
    if (!selectedBooking) return;
    updateBookingMutation.mutate({
      id: selectedBooking.id,
      data: { status: 'completed' },
    });
    setIsDrawerOpen(false);
  };

  const handleEndServiceEarly = () => {
    if (!selectedBooking) return;
    const reason = window.prompt('Reason for ending the service early:');
    if (reason === null) return;
    updateBookingMutation.mutate({
      id: selectedBooking.id,
      data: { status: 'end_early', reason },
    });
  };


  useEffect(() => {
    const id = new URLSearchParams(window.location.search).get('appointment');
    if (!ready || !id || !bookings.isFetchedAfterMount) return;
    const raw = bookings.data?.find(item => item.id === id);
    const match = raw && normalize(raw, timezone, now);
    if (match) {
      // Let the calendar mount before opening a profile deep link and moving focus.
      const frame = requestAnimationFrame(() => {
        setChosen(match.originalDate);
        setSelectedBooking(match);
        setIsDrawerOpen(true);
        const url = new URL(window.location.href);
        url.searchParams.delete('appointment');
        window.history.replaceState(window.history.state, '', url);
      });
      return () => cancelAnimationFrame(frame);
    }
  }, [ready, bookings.data, bookings.isFetchedAfterMount, timezone, now]);

  // Deep link from the dashboard's weekly date strip → select that civil day in
  // this same authorized schedule (reuses the existing day selection).
  useEffect(() => {
    const key = new URLSearchParams(window.location.search).get('date');
    if (!ready || !key || !/^\d{4}-\d{2}-\d{2}$/.test(key)) return;
    const frame = requestAnimationFrame(() => {
      setChosen(key);
      const url = new URL(window.location.href);
      url.searchParams.delete('date');
      window.history.replaceState(window.history.state, '', url);
    });
    return () => cancelAnimationFrame(frame);
  }, [ready]);

  if (loadingRole || !user) return <p role="status">Loading workspace…</p>;
  if (!ready || !providerId) return <p role="alert">This business schedule is unavailable. <button className="underline" onClick={()=>router.push('/'+slug+'/dashboard')}>Dashboard</button></p>;
  const all = (bookings.data || []).map(b=>normalize(b,timezone,now)).filter((b): b is Appointment => !!b);
  useEffect(()=>{
    if (bookings.isLoading || !all.length) return;
    const params = new URLSearchParams(window.location.search);
    const bookingId = params.get('booking');
    if (!bookingId) return;
    const action = params.get('action') === 'assign' ? 'assign' : 'open';
    const key = `${bookingId}:${action}`;
    if (openedDeepLink.current === key) return;
    const target = all.find(item => item.id === bookingId);
    if (!target) return;
    openedDeepLink.current = key;
    setSelectedBooking(target);
    if (action === 'assign') setIsAssignStaffModalOpen(true);
    else setIsDrawerOpen(true);
    params.delete('booking');
    params.delete('action');
    const query = params.toString();
    window.history.replaceState(window.history.state, '', `${window.location.pathname}${query ? `?${query}` : ''}${window.location.hash}`);
  },[all,bookings.isLoading]);
  const people = new Map<string,Person>();
  for (const p of specialists.data || []) {
    const id = p.specialist_id || p.id;
    people.set(id,{id,name:p.name,specialist_id:id});
  }
  for (const b of all) if (!people.has(b.staffId)) people.set(b.staffId,{id:b.staffId,name:b.staffName,specialist_id:b.specialist?.id});
  people.set('unassigned',{id:'unassigned',name:'Unassigned'});
  const rows = all.filter(b=>matches(b,staff,status,search));
  const selected = forDay(rows,day);
  // Ordinary employees see ONLY rows derived from their own bookings (the
  // backend already restricts the booking set to their own staff row).
  const team = [...people.values()].filter(p=>isOrdinaryEmployee
    ? p.id!=='unassigned' && all.some(b=>b.staffId===p.id)
    : staff==='everyone' ? (p.id!=='unassigned' && !!p.specialist_id) || selected.some(b=>b.staffId===p.id) : p.id===staff);
  // Calendar columns. An ordinary employee only ever sees their OWN schedule:
  // their bookings are already backend-scoped to their staff row, so an empty
  // team simply means "no assigned work yet". Never fall back to the shared
  // "Unassigned" pool column, which they cannot read and which misrepresents
  // their personal calendar — use their own identity instead.
  const columns: Person[] = team.length
    ? team
    : isOrdinaryEmployee
      ? [{
          id: all[0]?.staffId ?? 'self',
          name: (all[0] && all[0].staffId!=='unassigned' ? all[0].staffName : '') || userName || 'My schedule',
          specialist_id: all[0]?.specialist?.id,
        }]
      : [{id:'unassigned',name:'Unassigned'}];
  const ordered = [...rows].sort((a,b)=>a.instant-b.instant || a.originalDate.localeCompare(b.originalDate) || a.start-b.start);
  const next = ordered.filter(b=>b.upcoming);
  const overdue = ordered.filter(b=>b.attention).reverse();
  const span = dates(day,mode);
  const heading = mode==='month' ? civil(day).toLocaleDateString('en-US',{month:'long',year:'numeric'}) :
    span.length>1 ? [span[0],span[span.length-1]].map(k=>civil(k).toLocaleDateString('en-US',{month:'short',day:'numeric'})).join(' – ') :
    civil(day).toLocaleDateString('en-US',{weekday:'short',month:'short',day:'numeric'});
  const queue = (title:string, list:Appointment[]) => <section className="min-w-0 rounded-2xl border border-edge-soft bg-panel p-3">
    <h3 className="mb-2 flex justify-between text-sm font-semibold">{title}<span className="text-ink-soft">{list.length}</span></h3>
    {!list.length && <p className="py-2 text-xs text-ink-soft">No upcoming appointments</p>}
    {list.slice(0,5).map(b=><button key={b.id} onClick={()=>open(b)} className={'mb-2 block w-full rounded-lg border-l-[3px] px-3 py-2 text-left hover:ring-1 hover:ring-brand '+tone(b)}>
      <span className="block text-xs">{b.date} · {b.time}</span>
      <strong className="block truncate text-sm">{b.customerName}</strong>
      <span className="block truncate text-xs text-ink-soft">{b.service} · {b.staffName}</span>
    </button>)}
    {list.length>5 && <details><summary className="cursor-pointer py-2 text-sm">Show {list.length-5} more</summary>{list.slice(5).map(b=><button key={b.id} className="block min-h-11 text-left text-xs" onClick={()=>open(b)}>{b.date} · {b.time} · {b.customerName}</button>)}</details>}
  </section>;
  const filtered=!!search || status!=='all' || staff!=='everyone';
  const staffSelect=(
      <select aria-label="Staff" className={mobile?'absolute inset-0 size-full cursor-pointer bg-panel text-ink opacity-0':control+' flex-1 md:max-w-56'} value={staff} onChange={e=>setStaff(e.target.value)}>
        <option value="everyone">Everyone</option>{[...people.values()].map(p=><option key={p.id} value={p.id}>{p.name}</option>)}
      </select>
  );
  const filterFields=<>
        <label className="relative min-w-0 flex-1"><Search size={16} className="absolute left-3 top-3.5 text-ink-soft"/><input type="search" aria-label="Search appointments" placeholder="Search appointments" className={control+' w-full pl-9'} value={search} onChange={e=>setSearch(e.target.value)}/></label>
        <select aria-label="Status" className={control+' w-full md:w-auto'} value={status} onChange={e=>setStatus(e.target.value)}>
          <option value="all">All statuses</option><option value="upcoming">Upcoming</option><option value="active">Active</option><option value="needs-attention">Needs attention</option>
        </select>
  </>;
  const month=civil(day).toLocaleDateString('en-GB',{month:'long',year:'numeric'});
  return <div className="schedule-workspace min-w-0 space-y-3 pb-[calc(6rem+env(safe-area-inset-bottom))] text-ink md:pb-4">
    <div className="flex items-center gap-2">
      <div className="optical-segment rounded-xl p-1" role="tablist" aria-label="Appointments view">
        <button role="tab" aria-selected={!showRecords} onClick={()=>setShowRecords(false)} className={'min-h-9 rounded-lg px-3 text-xs font-semibold '+(showRecords?'text-ink-soft hover:text-ink':'')}>Schedule</button>
        <button role="tab" aria-selected={showRecords} onClick={()=>setShowRecords(true)} className={'min-h-9 rounded-lg px-3 text-xs font-semibold '+(showRecords?'':'text-ink-soft hover:text-ink')}>Records</button>
      </div>
    </div>
    {showRecords ? <section className="min-w-0">
      <RecordExplorer kind="booking" enabled={ready} onOpen={(kind:RecordKind,id:string)=>setRecordDetail({kind:kind as DetailKind,id})}/>
    </section> : mobile ? <>
      <header className="flex items-center gap-2">
        <h1 className="mr-auto font-display text-[clamp(1.375rem,6.9vw,1.875rem)] font-bold tracking-tight">Appointments</h1>
        <label className={icon+' fluid-lens relative text-brand-ink focus-within:ring-2'}>
          <CalendarDays size={19}/>
          <input aria-label="Go to date" type="date" value={day} className="absolute inset-0 size-full cursor-pointer opacity-0"
            onClick={e=>e.currentTarget.showPicker?.()} onChange={e=>e.target.value&&setChosen(e.target.value)}/>
        </label>
        <button aria-label="Search and filters" aria-haspopup="dialog" className={icon+' fluid-lens text-brand-ink '+(filtered?'bg-brand/10':'')} onClick={()=>setSheet('filters')}><SlidersHorizontal size={19}/></button>
      </header>
      <div className="sticky top-0 z-20 flex items-center gap-1 bg-canvas">
        <h2 className="mr-auto min-w-0 font-display text-base font-semibold">{month}</h2>
        <button className="fluid-lens min-h-11 px-3 text-sm font-semibold text-brand-ink" onClick={()=>setChosen(undefined)}>Today</button>
        {([-1,1] as const).map(step=><button key={step} aria-label={step===1?'Next period':'Previous period'} className={icon+" fluid-lens"}
          onClick={()=>setChosen(advance(day,mode,step))}>{step===1?<ChevronRight size={18}/>:<ChevronLeft size={18}/>}</button>)}
      </div>
      {mode!=='month'&&<div className="!mt-1 grid grid-cols-7 gap-0.5">{dates(day,'week').map(key=>
        <button key={key} aria-pressed={day===key} aria-label={key} aria-current={key===business.date?'date':undefined} onClick={()=>setChosen(key)}
          className={'fluid-press flex min-h-16 flex-col items-center justify-center gap-1 rounded-2xl font-semibold '+(day===key?'relative fluid-selection bg-brand text-on-brand':key===business.date?'text-brand-ink':'text-ink')}>
          <span className="text-xs font-normal">{civil(key).toLocaleDateString('en-US',{weekday:'narrow'})}</span>{Number(key.slice(-2))}
          <span className={'size-1 rounded-full '+(rows.some(b=>b.originalDate===key)?'bg-current':'')}/>
        </button>)}</div>}
      {/* Compact right-aligned control rail: view, staff, attention. */}
      <div className="!mt-1 flex items-center justify-end gap-1.5">
        <label className="fluid-lens relative flex min-h-10 min-w-0 flex-1 items-center justify-between px-3 text-xs font-semibold focus-within:ring-2 sm:max-w-[9rem]">
          {modes.find(([id])=>id===mode)?.[1]}<ChevronDown size={14}/>
          <select aria-label="Calendar view" className="absolute inset-0 size-full bg-transparent text-ink opacity-0" value={mode} onChange={e=>setView(e.target.value as Mode)}>
            {modes.map(([id,name])=><option key={id} value={id}>{name}</option>)}
          </select>
        </label>
        {!isOrdinaryEmployee&&<label className="fluid-lens relative flex min-h-10 min-w-0 max-w-[9.5rem] items-center gap-1.5 px-3 text-xs font-medium focus-within:ring-2">
          <Users size={14} className="shrink-0 text-brand-ink"/><span className="flex-1 truncate">{staff==='everyone'?'Everyone':people.get(staff)?.name||'Staff'}</span><ChevronDown size={14} className="shrink-0"/>
          {staffSelect}
        </label>}
        {overdue.length>0&&<button className="fluid-lens flex min-h-10 shrink-0 items-center gap-1.5 rounded-xl px-3 text-xs font-semibold text-brand-ink" aria-label={`${overdue.length} ${overdue.length===1?'appointment needs':'appointments need'} attention`} onClick={()=>setSheet('attention')}>
          <Clock size={14}/>{overdue.length}
        </button>}
      </div>
      {!isOrdinaryEmployee&&<button aria-haspopup="dialog" onClick={()=>setSheet('create')} className="fluid-polished fixed right-4 bottom-[calc(5.5rem+env(safe-area-inset-bottom))] z-30 flex min-h-12 items-center gap-2 rounded-[18px] bg-brand px-4 font-semibold text-on-brand"><Plus size={18}/>New</button>}
      {sheet&&<dialog ref={panel} aria-labelledby="sheet-title" onCancel={()=>setSheet(null)} onClick={e=>{if(e.target===e.currentTarget)setSheet(null)}}
        className="fluid-foreground fixed inset-x-0 bottom-0 top-auto m-0 max-h-[85dvh] w-full max-w-none overflow-y-auto overscroll-contain rounded-t-[28px] bg-panel p-0 text-ink backdrop:bg-black/30">
        <div className="px-5 pt-3 pb-[calc(1.25rem+env(safe-area-inset-bottom))]">
          <div className="mx-auto mb-2 h-1 w-10 rounded-full bg-ink-soft/25"/>
          <header className="flex items-center justify-between"><h2 id="sheet-title" className="font-display text-lg font-semibold">{sheet==='create'?'Create appointment':sheet==='filters'?'Search and filters':'Appointments'}</h2>
            <button aria-label="Close" className={icon} onClick={()=>setSheet(null)}><X size={18}/></button></header>
          {sheet==='create'?<div className="divide-y divide-edge-soft">
            <button className="flex w-full items-center gap-3 py-5 text-left" onClick={()=>{setSheet(null);create(day)}}>
              <span className="grid size-12 shrink-0 place-items-center rounded-2xl bg-brand/10 text-brand-ink"><CalendarPlus size={21}/></span>
              <span><strong className="font-semibold">New booking</strong><span className="block text-sm text-ink-soft">Schedule an appointment</span></span><ChevronRight size={18} className="ml-auto"/>
            </button>
            <button disabled={!locationId} className="flex w-full items-center gap-3 py-5 text-left disabled:opacity-60" onClick={()=>{setSheet(null);setIsWalkInModalOpen(true)}}>
              <span className="grid size-12 shrink-0 place-items-center rounded-2xl bg-brand/10 text-brand-ink"><UserPlus size={21}/></span>
              <span><strong className="font-semibold">Walk-in</strong><span className="block text-sm text-ink-soft">{locationId?'Serve a customer now':'Choose a location first'}</span></span><ChevronRight size={18} className="ml-auto"/>
            </button>
          </div>:sheet==='filters'?<div className="mt-3 grid gap-3">
            <p className="text-xs text-ink-soft">{activeLocation?.name||'All locations'} · {timezone}</p>
            {filterFields}
            <Button onClick={()=>setSheet(null)}>Show appointments</Button>
            {next.length>0&&<button className="min-h-11 text-sm" onClick={()=>setSheet('attention')}>Upcoming · {next.length}</button>}
          </div>:<div className="space-y-3">{overdue.length>0&&queue('Needs attention',overdue)}{queue('Upcoming',next)}</div>}
        </div>
      </dialog>}
    </> : <>
    <header className="flex flex-wrap items-center justify-between gap-2">
      <h1 className="font-display text-xl font-bold tracking-tight md:text-2xl">Appointments</h1>
      <span className="min-w-0 truncate text-xs text-ink-soft">{activeLocation?.name || 'All locations'} · {timezone}</span>
      <div className="hidden gap-2 md:ml-auto md:flex">
        {!isOrdinaryEmployee&&<>
          <Button variant="secondary" onClick={()=>setIsWalkInModalOpen(true)} disabled={!locationId}>Walk-in</Button>
          <Button onClick={()=>create(day)}><Plus size={16}/>New Booking</Button>
        </>}
      </div>
    </header>
    <div className="sticky top-0 z-20 flex flex-wrap items-center justify-between gap-1 rounded-xl border border-edge-soft bg-panel p-1 shadow-sm">
      <div className="flex w-full items-center justify-between md:w-auto">
        <button aria-label="Previous period" className={icon} onClick={()=>setChosen(advance(day,mode,-1))}><ChevronLeft size={18}/></button>
        <label className="relative min-w-0 cursor-pointer text-center text-sm font-semibold">
          <span className="block text-[11px] font-normal text-ink-soft">{mode!=='month' && day.slice(0,4)}</span>{heading}
          <input aria-label="Go to date" type="date" className="absolute inset-0 h-full w-full cursor-pointer opacity-0" value={day} onClick={e=>e.currentTarget.showPicker?.()} onChange={e=>e.target.value && setChosen(e.target.value)}/>
        </label>
        <button aria-label="Next period" className={icon} onClick={()=>setChosen(advance(day,mode,1))}><ChevronRight size={18}/></button>
        <button className="optical-clear min-h-11 rounded-lg px-2 text-xs font-semibold" onClick={()=>setChosen(undefined)}>Today</button>
      </div>
      <div className="ml-auto flex min-w-0 items-center gap-1.5">
        {!isOrdinaryEmployee&&staffSelect}
        {overdue.length>0&&<button className="optical-clear flex min-h-10 shrink-0 items-center gap-1.5 rounded-xl px-2.5 text-xs font-semibold text-brand-ink" aria-label={`${overdue.length} ${overdue.length===1?'appointment needs':'appointments need'} attention`} onClick={()=>setSheet('attention')}>
          <Clock size={14}/>{overdue.length}
        </button>}
        <div className="optical-segment hidden rounded-xl p-1 md:flex">{modes.map(([id,name])=><button key={id} aria-pressed={mode===id} onClick={()=>setView(id)} className={'min-h-9 rounded-lg px-3 text-xs font-semibold '+(mode===id?'':'text-ink-soft hover:text-ink')}>{name}</button>)}</div>
      </div>
    </div>
    {!locationId && <p className="text-xs text-ink-soft">Choose a location to start a walk-in.</p>}
    <div className="flex flex-wrap items-center gap-2">{filterFields}</div>
    </>}
    {bookings.isError ? <p role="alert">Appointments unavailable. <button className="underline" onClick={()=>bookings.refetch()}>Retry</button></p> : bookings.isLoading ? <p role="status">Loading appointments…</p> :
    <div className="grid min-w-0 gap-4 xl:grid-cols-[minmax(0,1fr)_15rem]">
      <section className="min-w-0">
        {mode==='agenda' && <h2 className="mb-3 font-display text-lg font-semibold md:mb-1 md:text-sm">{mobile?civil(day).toLocaleDateString('en-GB',{weekday:'long',day:'numeric',month:'long'}):((day===business.date?'Today’s schedule':heading)+' · '+selected.length)}</h2>}
        {specialists.isError && <p role="alert" className="mb-2 text-xs">Staff directory unavailable. Showing staff from appointments.</p>}
        {mobile&&mode==='agenda'&&!selected.length?<div className="rounded-[22px] fluid-solid px-4 py-5 text-center">
          <CalendarCheck className="mx-auto mb-2 text-brand-ink" size={30}/>
          <strong className="font-semibold">{filtered?'No matching appointments':'No appointments'}</strong>
          <p className="mt-2 text-sm text-ink-soft">{filtered?'Try changing your filters.':'You’re all caught up for this day.'}</p>
        </div>:<ScheduleGrid mode={mode} day={day} today={business.date} now={business.minute} rows={rows} provider={providerId} location={locationId} staff={staff}
          team={columns} select={setChosen} open={open} create={create}
          move={(b,date,time)=>updateBookingMutation.mutate({id:b.id,data:{date,time}})}/>}
      </section>
      <aside className="hidden space-y-3 max-xl:row-start-1 md:block">
        <details className="rounded-xl border border-edge-soft bg-panel px-3 xl:hidden"><summary className="cursor-pointer py-3 text-sm font-medium">Next · {next.length}{overdue.length>0 && '   /   Needs attention · '+overdue.length}</summary>
          {queue('Upcoming',next)}{overdue.length>0 && queue('Needs attention',overdue)}
        </details>
        <div className="hidden space-y-3 xl:block">{queue('Next',next)}{overdue.length>0 && queue('Needs attention',overdue)}</div>
      </aside>
    </div>}
        {selectedBooking && (
          <BookingDetailsDrawer
            booking={all.find(b=>b.id===selectedBooking.id) ?? selectedBooking}
            profileBase={'/'+slug+'/customers'}
            paymentsBase={'/'+slug+'/payments'}
            capabilities={capabilities}
            onNoShow={()=>{
              if (confirm('Mark this appointment as a no-show?')) {
                updateBookingMutation.mutate({id:selectedBooking.id,data:{status:'no_show'}});
                setIsDrawerOpen(false);
              }
            }}
            isOpen={isDrawerOpen && !isRescheduleModalOpen && !isAssignStaffModalOpen && !isResolutionModalOpen}
            onClose={() => setIsDrawerOpen(false)}
            onCheckIn={handleCheckIn}
            onStartService={handleStartService}
            onCompleteService={handleCompleteService}
            onEndServiceEarly={handleEndServiceEarly}
            onCancel={handleCancel}
            onReschedule={handleReschedule}
            onAssignStaff={handleAssignStaff}
            onResolve={handleResolve}
            onViewRecord={selectedBooking.id ? ()=>{ setIsDrawerOpen(false); setRecordDetail({kind:'booking',id:selectedBooking.id!}); } : undefined}
            currentUserRole={role}
          />
        )}

        <WalkInModal
          isOpen={isWalkInModalOpen}
          onClose={() => setIsWalkInModalOpen(false)}
        />

        {selectedBooking && (
          <RescheduleModal key={selectedBooking.id + String(isRescheduleModalOpen)}
            isOpen={isRescheduleModalOpen}
            onClose={() => setIsRescheduleModalOpen(false)}
            booking={selectedBooking}
            onSuccess={() => setIsRescheduleModalOpen(false)}
          />
        )}

        {selectedBooking && (
          <AssignStaffModal
            isOpen={isAssignStaffModalOpen}
            onClose={() => setIsAssignStaffModalOpen(false)}
            booking={selectedBooking}
            onSuccess={() => setIsAssignStaffModalOpen(false)}
          />
        )}

        {selectedBooking && (
          <ResolutionModal
            isOpen={isResolutionModalOpen}
            onClose={() => setIsResolutionModalOpen(false)}
            booking={selectedBooking}
            onSuccess={() => setIsResolutionModalOpen(false)}
          />
        )}

        <RecordDetailDrawer
          kind={recordDetail?.kind ?? null}
          id={recordDetail?.id ?? null}
          onClose={()=>setRecordDetail(null)}
          onOpenRelated={(kind,id)=>setRecordDetail({kind,id})}
          restricted={isOrdinaryEmployee}
        />

  </div>;
}
