'use client';

import { use, useEffect, useState, useSyncExternalStore } from 'react';
import { useRouter } from 'next/navigation';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { ChevronLeft, ChevronRight, Plus, Search, SlidersHorizontal } from 'lucide-react';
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
import { advance, civil, clock, dates, forDay, matches, normalize, type Appointment, type Mode, type Person, type RawBooking } from '@/components/booking/schedule';

const modes: [Mode,string][] = [['agenda','Agenda'],['day','Day'],['work-week','5-Day'],['week','Week'],['month','Month']];
const compact = () => window.matchMedia('(max-width: 767px)').matches;
function subscribe(fn: () => void) {
  const media = window.matchMedia('(max-width: 767px)');
  media.addEventListener('change',fn);
  return () => media.removeEventListener('change',fn);
}
const control = 'min-h-11 min-w-0 rounded-xl border border-edge bg-panel px-3 text-sm text-ink focus-visible:outline-brand';
const icon = 'grid size-11 shrink-0 place-items-center rounded-xl hover:bg-panel-2 focus-visible:outline-brand';

export default function ProviderBookingsPage({params}: {params: Promise<{slug:string}>}) {
  const {slug} = use(params);
  const {organizationId, providerId, locationId} = useRole();
  return <DashboardLayout><Workspace key={[organizationId,providerId,locationId].join('/')} slug={slug}/></DashboardLayout>;
}

function Workspace({slug}: {slug:string}) {
  const router = useRouter();
  const queryClient = useQueryClient();
  const {role,capabilities,providerId,locationId,user,activeProvider,activeLocation,providerAccessError,isLoading:loadingRole} = useRole();
  const [selectedBooking,setSelectedBooking] = useState<Appointment|null>(null);
  const [isDrawerOpen,setIsDrawerOpen] = useState(false);
  const [isWalkInModalOpen,setIsWalkInModalOpen] = useState(false);
  const [isRescheduleModalOpen,setIsRescheduleModalOpen] = useState(false);
  const [isResolutionModalOpen,setIsResolutionModalOpen] = useState(false);
  const [isAssignStaffModalOpen,setIsAssignStaffModalOpen] = useState(false);
  const [search,setSearch] = useState('');
  const [staff,setStaff] = useState('everyone');
  const [status,setStatus] = useState('all');
  const [filters,setFilters] = useState(false);
  const [chosen,setChosen] = useState<string>();
  const [view,setView] = useState<Mode>();
  const [now,setNow] = useState(()=>new Date());
  const mobile = useSyncExternalStore(subscribe,compact,()=>false);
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
    queryFn:()=>apiClient.getAssignableSpecialists(slug,locationId || undefined),enabled:ready,
  });
  const open = (b: Appointment) => { setSelectedBooking(b); setIsDrawerOpen(true); };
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
      return await apiClient.updateBooking(id, data);
    },
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['bookings', providerId, locationId] });
    },
    onError: (error) => {
      console.error('Failed to update booking:', error);
      alert('Failed to update booking. Please try again.');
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


  useEffect(() => {
    const id = new URLSearchParams(window.location.search).get('appointment');
    if (!ready || !id || !bookings.isFetchedAfterMount) return;
    const raw = bookings.data?.find(item => item.id === id);
    const match = raw && normalize(raw, timezone, now);
    if (match) {
      setChosen(match.originalDate);
      setSelectedBooking(match);
      setIsDrawerOpen(true);
      window.history.replaceState(window.history.state, '', window.location.pathname);
    }
  }, [ready, bookings.data, bookings.isFetchedAfterMount, timezone, now]);

  if (loadingRole || !user) return <p role="status">Loading workspace…</p>;
  if (!ready || !providerId) return <p role="alert">This business schedule is unavailable. <button className="underline" onClick={()=>router.push('/'+slug+'/dashboard')}>Dashboard</button></p>;
  const all = (bookings.data || []).map(b=>normalize(b,timezone,now)).filter((b): b is Appointment => !!b);
  const people = new Map<string,Person>();
  for (const p of specialists.data || []) {
    const id = p.specialist_id || p.id;
    people.set(id,{id,name:p.name,specialist_id:id});
  }
  for (const b of all) if (!people.has(b.staffId)) people.set(b.staffId,{id:b.staffId,name:b.staffName,specialist_id:b.specialist?.id});
  people.set('unassigned',{id:'unassigned',name:'Unassigned'});
  const rows = all.filter(b=>matches(b,staff,status,search));
  const selected = forDay(rows,day);
  const team = [...people.values()].filter(p=>staff==='everyone' ? (p.id!=='unassigned' && !!p.specialist_id) || selected.some(b=>b.staffId===p.id) : p.id===staff);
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
  return <div className="schedule-workspace min-w-0 space-y-3 pb-[calc(1rem+env(safe-area-inset-bottom))] text-ink">
    <header className="flex flex-wrap items-center justify-between gap-2">
      <h1 className="font-display text-xl font-bold tracking-tight md:text-2xl">Appointments</h1>
      <span className="min-w-0 truncate text-xs text-ink-soft">{activeLocation?.name || 'All locations'} · {timezone}</span>
      <div className="hidden gap-2 md:ml-auto md:flex">
        <Button variant="secondary" onClick={()=>setIsWalkInModalOpen(true)} disabled={!locationId}>Walk-in</Button>
        <Button onClick={()=>create(day)}><Plus size={16}/>New Booking</Button>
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
        <button className="min-h-11 rounded-lg px-2 text-xs font-semibold hover:bg-panel-2" onClick={()=>setChosen(undefined)}>Today</button>
      </div>
      <div className="hidden rounded-xl bg-panel-2 p-1 md:flex">{modes.map(([id,name])=><button key={id} aria-pressed={mode===id} onClick={()=>setView(id)} className={'min-h-9 rounded-lg px-3 text-xs font-semibold '+(mode===id?'bg-brand text-on-brand shadow-sm':'text-ink-soft hover:bg-panel')}>{name}</button>)}</div>
    </div>
    {mode!=='month' && <div className="grid grid-cols-7 gap-0.5 md:hidden">{dates(day,'week').map(key=>
      <button key={key} aria-pressed={day===key} aria-label={key} onClick={()=>setChosen(key)}
        className={'flex min-h-14 flex-col items-center justify-center gap-0.5 rounded-xl text-sm font-semibold '+(day===key?'bg-brand text-on-brand':key===business.date?'bg-brand/10':'bg-panel')}>
        <span className="text-[11px] font-normal">{civil(key).toLocaleDateString('en-US',{weekday:'narrow'})}</span>{Number(key.slice(-2))}
        <span className={'size-1 rounded-full '+(rows.some(b=>b.originalDate===key)?'bg-current':'')}/>
      </button>)}</div>}
    <div className="grid grid-cols-2 gap-2 md:hidden">
      <Button size="sm" className="min-h-11" onClick={()=>create(day)}><Plus size={16}/>New Booking</Button>
      <Button size="sm" className="min-h-11" variant="secondary" onClick={()=>setIsWalkInModalOpen(true)} disabled={!locationId}>Walk-in</Button>
    </div>
    {!locationId && <p className="text-xs text-ink-soft">Choose a location to start a walk-in.</p>}
    <div className="flex flex-wrap items-center gap-2">
      <select aria-label="Calendar view" className={control+' w-[34%] md:hidden'} value={mode} onChange={e=>setView(e.target.value as Mode)}>{modes.map(([id,name])=><option key={id} value={id}>{name}</option>)}</select>
      <select aria-label="Staff" className={control+' flex-1 md:max-w-56'} value={staff} onChange={e=>setStaff(e.target.value)}>
        <option value="everyone">Everyone</option>{[...people.values()].map(p=><option key={p.id} value={p.id}>{p.name}</option>)}
      </select>
      <button aria-label="Search and filters" aria-expanded={filters} className={icon+' md:hidden '+(filters || status!=='all' || search?'bg-brand/15':'bg-panel')} onClick={()=>setFilters(!filters)}><SlidersHorizontal size={18}/></button>
      <div className={(filters?'flex':'hidden')+' w-full flex-wrap gap-2 md:flex md:w-auto md:flex-1'}>
        <label className="relative min-w-0 flex-1"><Search size={16} className="absolute left-3 top-3.5 text-ink-soft"/><input type="search" aria-label="Search appointments" placeholder="Search appointments" className={control+' w-full pl-9'} value={search} onChange={e=>setSearch(e.target.value)}/></label>
        <select aria-label="Status" className={control+' w-full sm:w-auto'} value={status} onChange={e=>setStatus(e.target.value)}>
          <option value="all">All statuses</option><option value="upcoming">Upcoming</option><option value="active">Active</option><option value="needs-attention">Needs attention</option>
        </select>
      </div>
      {(search || staff!=='everyone' || status!=='all') && <button className="min-h-11 px-2 text-xs underline" onClick={()=>{setSearch('');setStatus('all');setStaff('everyone');}}>Clear filters</button>}
    </div>
    {bookings.isError ? <p role="alert">Appointments unavailable. <button className="underline" onClick={()=>bookings.refetch()}>Retry</button></p> : bookings.isLoading ? <p role="status">Loading appointments…</p> :
    <div className="grid min-w-0 gap-4 xl:grid-cols-[minmax(0,1fr)_15rem]">
      <section className="min-w-0">
        {mode==='agenda' && <h2 className="mb-1 text-sm font-semibold">{day===business.date?'Today’s schedule':heading} · {selected.length}</h2>}
        {specialists.isError && <p role="alert" className="mb-2 text-xs">Staff directory unavailable. Showing staff from appointments.</p>}
        <ScheduleGrid mode={mode} day={day} today={business.date} now={business.minute} rows={rows} provider={providerId} location={locationId} staff={staff}
          team={team.length?team:[{id:'unassigned',name:'Unassigned'}]} select={setChosen} open={open} create={create}
          move={(b,date,time)=>updateBookingMutation.mutate({id:b.id,data:{date,time}})}/>
      </section>
      <aside className="space-y-3 max-xl:row-start-1">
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
            onCancel={handleCancel}
            onReschedule={handleReschedule}
            onAssignStaff={handleAssignStaff}
            onResolve={handleResolve}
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

  </div>;
}
