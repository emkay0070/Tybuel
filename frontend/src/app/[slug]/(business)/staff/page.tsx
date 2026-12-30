'use client';

import { MediaPicker } from '@/components/media/MediaLibrary';
import { useEffect, useState, useMemo, use, useRef } from 'react';
import { useRouter } from 'next/navigation';
import { Camera, Pencil, ArrowLeft, ChevronDown, Clock, SlidersHorizontal, Users, Search, Plus, X, CalendarDays, ChevronRight, Mail, MessageSquare, Phone, Scissors, MapPin, Star, Briefcase } from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import Image from 'next/image';
import { motion, AnimatePresence, useScroll, useTransform } from 'framer-motion';
import DashboardLayout from '@/components/DashboardLayout';
import { ResponsiveChoice, RoundedInput, ShareSheet, WorkspaceSheet } from '@/components/ui/WorkspaceSheets';
import { Button } from '@/components/ui/button';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useRole } from '@/contexts/RoleContext';
import { useCategory } from '@/contexts/CategoryContext';
import { clock, normalize, type RawBooking, type Appointment } from '@/components/booking/schedule';
import { StaffSkeleton } from '@/components/ui/DirectorySkeletons';

interface Member {
  id: string;
  name: string;
  active: boolean;
  specialist_id?: string;
  job_title?: string;
  profession?: string;
  photo_url?: string;
  created_at?: string;
  phone?: string;
  email?: string;
  skills: string[];
  hours: Record<string,string>;
  location?: string;
  timezone: string;
}
const badges = {
  'In service':'bg-ok/10 text-ok',
  'Checked in':'bg-brand/10 text-ink',
  'Booked now':'bg-brand/10 text-ink',
  'Upcoming':'bg-brand/10 text-ink',
  'No remaining bookings':'bg-panel-2 text-ink-soft',
  'Schedule unavailable':'bg-panel-2 text-ink-soft',
  'Inactive':'bg-panel-2 text-ink-soft',
};
type StaffMember = Member & {role:string; status:keyof typeof badges; schedule:Appointment[]; completed:number; next?:Appointment; known:boolean};
const days=['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'];
function describe(member:Member, rows:Appointment[]|undefined, now:Date):StaffMember {
  const local=clock(now,member.timezone);
  const linked=(rows??[]).filter(b=>{
    const direct=b.staff_id||b.staff?.id;
    return direct ? direct===member.id : !!member.specialist_id && member.specialist_id===(b.specialist_id||b.specialist?.id);
  });
  const schedule=linked.filter(b=>b.originalDate===local.date).sort((a,b)=>a.start-b.start);
  const open=schedule.filter(b=>!['cancelled','canceled','rejected','no_show','expired','completed','resolved'].includes(b.status)&&!b.resolution?.outcome);
  const next=open.find(b=>b.upcoming);
  const known=!!rows;
  const status = !member.active?'Inactive':!known?'Schedule unavailable':
    open.some(b=>[b.status,b.operational_state].some(v=>['in_progress','in-progress','in_service'].includes(v||'')))?'In service':
    open.some(b=>b.active)?'Checked in':
    open.some(b=>b.start<=local.minute&&local.minute<b.start+b.duration)?'Booked now':
    next?'Upcoming':'No remaining bookings';
  return {...member,role:member.job_title||member.profession||'Team member',status,schedule,next,known,
    completed:linked.filter(b=>b.status==='completed').length};
}
function Portrait({member,hero=false,compact=false}:{member:StaffMember;hero?:boolean;compact?:boolean}) {
  const [failed,setFailed]=useState<string>();
  const words=member.name.trim().split(/\s+/);
  const initials=[words[0],...(words.length>1?words.slice(-1):[])].map(word=>Array.from(word)[0]).join('').toUpperCase();
  const src=member.photo_url;
  return <span aria-hidden="true" className={hero
    ? 'absolute inset-0 grid place-items-center bg-brand pb-7 text-6xl font-semibold tracking-tight text-on-brand'
    : compact ? 'grid size-8 shrink-0 place-items-center overflow-hidden rounded-full bg-panel-2 text-xs font-semibold text-ink'
    : 'grid size-12 shrink-0 place-items-center overflow-hidden rounded-full bg-brand/10 font-semibold text-ink'}>
    {src&&failed!==src
      ? <Image unoptimized fill={hero} width={hero?undefined:48} height={hero?undefined:48} src={src} alt="" onError={()=>setFailed(src)} className="size-full object-cover object-[center_30%]"/>
      : initials||<Users size={22}/>}
  </span>;
}

function StaffCard({member,onClick}:{member:StaffMember;onClick:()=>void}) {
  return <button onClick={onClick} className="flex min-w-0 items-center gap-3 rounded-[20px] bg-panel px-4 py-3.5 text-left transition-colors hover:bg-panel-2 focus-visible:ring-2 focus-visible:ring-brand">
    <Portrait member={member}/>
    <span className="min-w-0 flex-1">
      <strong className="block truncate font-display text-base font-semibold">{member.name}</strong>
      <span className="block truncate text-sm text-ink-soft">{member.role}</span>
      <span className="mt-1 block text-xs text-ink-soft">
        {member.status==='Upcoming'&&member.next?'Next at '+member.next.time:member.status}
      </span>
    </span>
    <ChevronRight size={17} className="shrink-0 text-ink-soft"/>
  </button>;
}

function hoursForWeek(hours:Member['hours'], today:string){
  const groups:{days:string[];hours:string}[]=[];
  for(const day of days){
    const value=hours[day]||'Not set';
    const last=groups.at(-1);
    if(last&&last.hours===value&&day!==today&&!last.days.includes(today))last.days.push(day);
    else groups.push({days:[day],hours:value});
  }
  return groups;
}

type Workforce = {
  access_role?: string|null; provider_user_id?: string|null; invitation_pending?: boolean;
  professional?: boolean; specialist_id?: string|null; assignment_status?: string|null;
  profession_id?: string|null; profession?: string|null;
};
type DetailService = { id:string; name:string; description?:string|null; price?:number|string|null; duration?:number|null; category?:string|null; skill_level?:string|null; price_override?:number|string|null };
type DetailReview = { id:string; rating:number; comment?:string|null; author?:string|null; date?:string|null };
type StaffDetail = {
  id:string; user_id?:string|null; name:string; phone?:string|null; email?:string|null;
  photo_url?:string|null; active?:boolean; rating?:number|null; review_count?:number;
  total_bookings?:number; bio?:string|null; experience_years?:number|null;
  location?:{ id:string; name:string; address?:string|null }|null;
  services?:DetailService[]; reviews?:DetailReview[]; workforce?:Workforce;
};
type FutureBooking = { date:string; time?:string|null; status:string; customer?:string|null };

// Team member details controls — three independent dimensions:
// (1) workspace access role, (2) professional responsibilities,
// (3) profession (only while professional) + (4) assigned services.
// Server enforces authority; this section only surfaces it.
function WorkforceSection({memberId,canManage,detailData,detailLoading}:{memberId:string;canManage:boolean;detailData?:StaffDetail;detailLoading?:boolean}){
  const cache=useQueryClient();
  const [msg,setMsg]=useState('');
  const [err,setErr]=useState('');
  const [future,setFuture]=useState<FutureBooking[]|null>(null);
  const [saving,setSaving]=useState(false);
  const servicesQuery=useQuery({
    queryKey:['services','provider'],
    queryFn:()=>apiClient.getServices({}),
    enabled:canManage,
    staleTime:60_000,
  });
  const professionsQuery=useQuery({
    queryKey:['professions'],
    queryFn:()=>apiClient.getProfessions(),
    staleTime:5*60_000,
  });
  const workforce:Workforce|undefined=detailData?.workforce;
  const allocated:DetailService[]=(detailData?.services??[]) as DetailService[];
  const allServices:{id:string;name:string}[]=Array.isArray(servicesQuery.data)?servicesQuery.data:(servicesQuery.data?.data??[]);
  const professionOptions:{id:string;name:string}[]=Array.isArray(professionsQuery.data)?professionsQuery.data:(professionsQuery.data?.data??[]);
  const [selectedIds,setSelectedIds]=useState<string[]|null>(null);
  const checked=selectedIds??allocated.map(s=>s.id);
  if(!canManage)return null;

  async function save(payload:Record<string,unknown>){
    setSaving(true);setErr('');setMsg('');
    try{
      await apiClient.put('/v1/staff/'+memberId+'/workforce',payload);
      await cache.invalidateQueries({queryKey:['staff-member',memberId]});
      await cache.invalidateQueries({queryKey:['staff']});
      setFuture(null);
      setMsg('Saved.');
    }catch(e){
      const d=(e as {response?:{data?:{message?:string;code?:string;future_bookings?:FutureBooking[]}}})?.response?.data;
      if(d?.code==='FUTURE_BOOKINGS'&&d.future_bookings){setFuture(d.future_bookings);}
      else setErr(d?.message||'Could not save. Please try again.');
    }finally{setSaving(false);}
  }
  async function saveServices(){
    setSaving(true);setErr('');setMsg('');
    try{
      await apiClient.put('/v1/staff/'+memberId+'/services',{service_ids:checked});
      await cache.invalidateQueries({queryKey:['staff-member',memberId]});
      setSelectedIds(null);
      setMsg('Services updated.');
    }catch(e){
      const d=(e as {response?:{data?:{message?:string}}})?.response?.data;
      setErr(d?.message||'Could not save services. Please try again.');
    }finally{setSaving(false);}
  }

  const selectCls='min-h-11 w-full rounded-2xl bg-panel-2 px-3 text-sm text-ink outline-none focus:ring-2 focus:ring-brand';
  return <section className="rounded-[22px] bg-panel p-4" aria-label="Team management">
    <div className="flex items-center justify-between gap-2">
      <h3 className="font-display text-base font-semibold">Team management</h3>
      {workforce?.invitation_pending&&<span className="rounded-full bg-panel-2 px-2 py-0.5 text-xs text-ink-soft">Invite pending</span>}
    </div>
    {detailLoading?<p className="mt-2 text-ink-soft">Loading…</p>:<>
      {/* 1. Workspace access role */}
      <div className="mt-3 space-y-1.5">
        <label className="text-sm text-ink-soft" htmlFor={'role-'+memberId}>Workspace access</label>
        <select id={'role-'+memberId} className={selectCls} value={workforce?.access_role??''} disabled={saving||!workforce?.access_role}
          onChange={e=>save({access_role:e.target.value})}>
          {!workforce?.access_role&&<option value="">No workspace access yet</option>}
          {['owner','manager','staff','receptionist'].map(r=><option key={r} value={r}>{r[0].toUpperCase()+r.slice(1)}</option>)}
        </select>
        <p className="text-xs text-ink-soft">Access authority only — never derived from profession.</p>
      </div>
      {/* 2. Professional responsibilities */}
      <div className="mt-3 flex items-center justify-between gap-3 rounded-2xl bg-panel-2 px-3 py-2.5">
        <span className="min-w-0">
          <strong className="block text-sm font-medium">Professional responsibilities</strong>
          <span className="block text-xs text-ink-soft">{workforce?.professional?'Service delivery enabled':'Not delivering services'}</span>
        </span>
        <button type="button" role="switch" aria-checked={!!workforce?.professional} disabled={saving}
          onClick={()=>save({professional:!workforce?.professional})}
          className={'relative h-7 w-12 shrink-0 rounded-full transition-colors '+(workforce?.professional?'bg-brand':'bg-panel')}>
          <span className={'absolute top-1 size-5 rounded-full bg-white shadow transition-all '+(workforce?.professional?'left-6':'left-1')}/>
        </button>
      </div>
      {/* Future appointments must be reviewed before deactivation */}
      {future&&<div className="mt-3 rounded-2xl bg-bad/10 p-3" role="alert">
        <p className="text-sm font-medium text-bad">This professional still has future appointments:</p>
        <ul className="mt-1 max-h-28 space-y-0.5 overflow-y-auto text-xs text-ink">
          {future.map((b,i)=><li key={i}>{b.date}{b.time?' · '+b.time:''} · {b.status}{b.customer?' · '+b.customer:''}</li>)}
        </ul>
        <div className="mt-2 flex gap-2">
          <Button size="sm" variant="secondary" disabled={saving} onClick={()=>setFuture(null)}>Keep services</Button>
          <Button size="sm" variant="danger" disabled={saving} onClick={()=>save({professional:false,confirm_future:true})}>
            {saving?'Removing…':'Remove anyway'}
          </Button>
        </div>
      </div>}
      {/* 3. Profession — only while professional responsibilities are on */}
      {workforce?.professional&&<div className="mt-3 space-y-1.5">
        <label className="text-sm text-ink-soft" htmlFor={'profession-'+memberId}>Profession</label>
        <select id={'profession-'+memberId} className={selectCls} value={workforce?.profession_id??''} disabled={saving}
          onChange={e=>save({profession_id:e.target.value||null})}>
          <option value="">No profession</option>
          {professionOptions.map(p=><option key={p.id} value={p.id}>{p.name}</option>)}
        </select>
      </div>}
      {/* 4. Assigned services */}
      <div className="mt-4 border-t border-edge/60 pt-3">
        <div className="flex items-center justify-between gap-2">
          <h4 className="text-sm font-semibold">Assigned services</h4>
          <span className="text-xs text-ink-soft">{checked.length} selected</span>
        </div>
        {!workforce?.professional
          ? <p className="mt-2 text-xs text-ink-soft">Enable professional responsibilities to allocate services.</p>
          : servicesQuery.isLoading?<p className="mt-2 text-xs text-ink-soft">Loading services…</p>
          : allServices.length===0?<p className="mt-2 text-xs text-ink-soft">No services in this business yet.</p>
          :<>
            <div className="mt-2 max-h-40 space-y-1 overflow-y-auto">
              {allServices.map(s=>{
                const on=checked.includes(s.id);
                return <label key={s.id} className={'flex min-h-10 cursor-pointer items-center gap-3 rounded-xl px-2 text-sm '+(on?'bg-brand/10 font-medium':'hover:bg-panel-2')}>
                  <input type="checkbox" className="size-4 accent-brand" checked={on} disabled={saving}
                    onChange={()=>setSelectedIds(on?checked.filter(id=>id!==s.id):[...checked,s.id])}/>
                  <span className="min-w-0 truncate">{s.name}</span>
                </label>;
              })}
            </div>
            <Button size="sm" className="mt-2" disabled={saving} onClick={saveServices}>{saving?'Saving…':'Save services'}</Button>
          </>}
        {allocated.length>0&&selectedIds===null&&<p className="mt-2 text-xs text-ink-soft">Allocated: {allocated.map(s=>s.name).join(', ')}</p>}
      </div>
      {msg&&<p role="status" className="mt-3 text-xs text-ok">{msg}</p>}
      {err&&<p role="alert" className="mt-3 text-xs text-bad">{err}</p>}
    </>}
  </section>;
}

function ProfileDrawer({member,onClose,slug,edit,canManage}:{edit?:()=>void;member:StaffMember;onClose:()=>void;slug:string;canManage?:boolean}){
  const dialog=useRef<HTMLDialogElement>(null);
  const container=useRef<HTMLDivElement>(null);
  const {scrollY}=useScroll({container});
  const fade=useTransform(scrollY,[24,168],[1,0]);
  const compact=useTransform(scrollY,[142,208],[0,1]);
  const spacer=useTransform(scrollY,[142,208],[1,0]);
  const detail=useQuery<StaffDetail>({
    queryKey:['staff-member',member.id],
    queryFn:()=>apiClient.get('/v1/staff/'+member.id),
  });
  const info=detail.data;
  useEffect(()=>{
    const node=dialog.current!;
    const overflow=document.body.style.overflow;
    document.body.style.overflow='hidden';
    node.showModal();
    return ()=>{node.close();document.body.style.overflow=overflow};
  },[]);
  const displayEmail=info?.email??member.email;
  const displayPhone=info?.phone??member.phone;
  const phone=displayPhone?.replace(/[^+0-9]/g,'');
  const displayLocation=info?.location?.name??member.location;
  const locationAddress=info?.location?.address;
  const displayServices=info?.services??[];
  const reviews=info?.reviews??[];
  const isActive=info?.active??member.active;
  const professionLabel=info?.workforce?.profession??member.profession;
  const today=new Intl.DateTimeFormat('en-GB',{weekday:'long',timeZone:member.timezone}).format(new Date());
  const contact='relative grid size-11 shrink-0 place-items-center rounded-full bg-black/25 text-white backdrop-blur-md transition hover:bg-black/40';
  const summary='flex min-h-16 cursor-pointer list-none items-center gap-3 px-4 font-medium [&::-webkit-details-marker]:hidden';
  return <dialog ref={dialog} aria-label={member.name} onCancel={e=>{e.preventDefault();onClose()}}
    onClick={e=>{if(e.target===dialog.current)onClose()}}
    className="fixed inset-y-0 right-0 left-auto m-0 h-dvh max-h-dvh w-full max-w-none overflow-hidden border-0 bg-canvas p-0 text-ink backdrop:bg-black/40 md:w-[464px]">
    <motion.div initial={{x:'100%'}} animate={{x:0}} transition={{duration:0.23}} className="relative h-full">
      <header className="absolute inset-x-0 top-0 z-20 flex h-[calc(60px+env(safe-area-inset-top))] items-center gap-1 px-2 pt-[env(safe-area-inset-top)] text-on-brand">
        <motion.div style={{opacity:compact}} className="absolute inset-0 bg-brand"/>
        <button aria-label="Close profile" className={contact} onClick={onClose}><ArrowLeft size={20}/></button>
        <motion.div aria-hidden="true" style={{flexGrow:spacer}} className="basis-0"/>
        {phone&&<><a aria-label="Call" className={contact} href={'tel:'+phone}><Phone size={17}/></a><a aria-label="Message" href={'sms:'+phone} className={contact}><MessageSquare size={17}/></a></>}
        {displayEmail&&<a aria-label="Email" className={contact} href={'mailto:'+encodeURIComponent(displayEmail).replace('%40','@')}><Mail size={17}/></a>}
        <motion.div style={{opacity:compact,flexGrow:compact}} className="relative flex min-w-0 basis-0 items-center justify-end gap-2 overflow-hidden text-right">
          <strong className="min-w-0 truncate font-display text-sm">{member.name}</strong>
          <Portrait member={member} compact/>
        </motion.div>
      </header>
      <div ref={container} className="h-full overflow-y-auto overscroll-contain scroll-pt-16">
        <div className="relative flex min-h-[calc(276px+env(safe-area-inset-top))] flex-col justify-end overflow-hidden rounded-b-[30px] bg-brand px-6 pb-6 pt-[calc(180px+env(safe-area-inset-top))] text-on-brand">
          <Portrait member={member} hero/>
          <div className="absolute inset-0 bg-gradient-to-t from-brand via-brand/20 to-transparent"/>
          <motion.div style={{opacity:fade}} className="relative flex items-center gap-3">
            <span className="shrink-0 rounded-full bg-panel-2 ring-2 ring-on-brand/60"><Portrait member={member}/></span>
            <div className="min-w-0">
            <h2 className="break-words font-display text-[26px] font-semibold leading-tight tracking-tight">{member.name}</h2>
            <p className="mt-1 break-words text-sm font-medium">{member.role}</p>
            </div>
          </motion.div>
        </div>
        <div className="min-h-[calc(100dvh-60px-env(safe-area-inset-top))] space-y-4 px-4 pt-5 pb-[calc(1.5rem+env(safe-area-inset-bottom))] text-sm">
          <a href={'/'+slug+'/bookings'} className="flex min-h-14 items-center gap-3 rounded-[20px] bg-brand/10 px-4 font-semibold transition hover:bg-brand/15">
            <CalendarDays size={19} className="text-brand-ink"/>Appointments<ChevronRight size={17} className="ml-auto"/>
          </a>
          {edit&&<button type="button" className="flex min-h-12 w-full items-center gap-3 rounded-2xl bg-panel px-4 font-medium" onClick={edit}><Pencil size={17}/>Edit specialist</button>}
          <section className="rounded-[22px] bg-panel p-4" aria-label="Details">
            <div className="flex items-center justify-between gap-2">
              <h3 className="font-display text-base font-semibold">Details</h3>
              <span className={'rounded-full px-2.5 py-0.5 text-xs font-medium '+(isActive?'bg-ok/10 text-ok':'bg-panel-2 text-ink-soft')}>
                {isActive?'Active':'Inactive'}
              </span>
            </div>
            <dl className="mt-3 space-y-2.5">
              <div className="flex items-start gap-3">
                <Mail size={16} className="mt-0.5 shrink-0 text-ink-soft"/>
                <div className="min-w-0 flex-1">
                  <dt className="text-xs text-ink-soft">Email</dt>
                  <dd className="break-all font-medium">
                    {displayEmail?<a className="underline-offset-2 hover:underline" href={'mailto:'+encodeURIComponent(displayEmail).replace('%40','@')}>{displayEmail}</a>:<span className="font-normal text-ink-soft">Not provided</span>}
                  </dd>
                </div>
              </div>
              <div className="flex items-start gap-3">
                <Phone size={16} className="mt-0.5 shrink-0 text-ink-soft"/>
                <div className="min-w-0 flex-1">
                  <dt className="text-xs text-ink-soft">Phone</dt>
                  <dd className="font-medium tabular-nums">
                    {displayPhone?<a className="underline-offset-2 hover:underline" href={'tel:'+phone}>{displayPhone}</a>:<span className="font-normal text-ink-soft">Not provided</span>}
                  </dd>
                </div>
              </div>
              {displayLocation&&<div className="flex items-start gap-3">
                <MapPin size={16} className="mt-0.5 shrink-0 text-ink-soft"/>
                <div className="min-w-0 flex-1">
                  <dt className="text-xs text-ink-soft">Location</dt>
                  <dd className="font-medium">{displayLocation}{locationAddress&&<span className="block text-xs font-normal text-ink-soft">{locationAddress}</span>}</dd>
                </div>
              </div>}
              {(member.job_title||professionLabel)&&<div className="flex items-start gap-3">
                <Briefcase size={16} className="mt-0.5 shrink-0 text-ink-soft"/>
                <div className="min-w-0 flex-1">
                  <dt className="text-xs text-ink-soft">Role & profession</dt>
                  <dd className="font-medium">{[member.job_title,professionLabel&&professionLabel!==member.job_title?professionLabel:null].filter(Boolean).join(' · ')}</dd>
                </div>
              </div>}
              {info?.experience_years!=null&&<div className="flex items-start gap-3">
                <Clock size={16} className="mt-0.5 shrink-0 text-ink-soft"/>
                <div className="min-w-0 flex-1">
                  <dt className="text-xs text-ink-soft">Experience</dt>
                  <dd className="font-medium">{info.experience_years} {info.experience_years===1?'year':'years'}</dd>
                </div>
              </div>}
            </dl>
            {info?.bio&&<p className="mt-3 border-t border-edge/60 pt-3 text-sm leading-relaxed text-ink-soft">{info.bio}</p>}
            {info&&<div className="mt-3 grid grid-cols-3 gap-2 border-t border-edge/60 pt-3 text-center">
              <div className="rounded-xl bg-panel-2 px-2 py-2">
                <strong className="block text-base font-semibold tabular-nums">{info.total_bookings??0}</strong>
                <span className="text-[11px] text-ink-soft">Bookings</span>
              </div>
              <div className="rounded-xl bg-panel-2 px-2 py-2">
                <strong className="flex items-center justify-center gap-1 text-base font-semibold tabular-nums">
                  <Star size={13} className="text-brand-ink"/>{Number(info.rating??0).toFixed(1)}
                </strong>
                <span className="text-[11px] text-ink-soft">{info.review_count??0} reviews</span>
              </div>
              <div className="rounded-xl bg-panel-2 px-2 py-2">
                <strong className="block text-base font-semibold tabular-nums">{displayServices.length||member.skills.length}</strong>
                <span className="text-[11px] text-ink-soft">Services</span>
              </div>
            </div>}
          </section>
          {canManage&&<WorkforceSection memberId={member.id} canManage detailData={info} detailLoading={detail.isLoading}/>}
          <section className="rounded-[22px] bg-panel p-4">
            <div className="flex items-center justify-between gap-2"><h3 className="font-display text-base font-semibold">Today</h3>
              <span className="text-right text-xs text-ink-soft">{member.status==='Upcoming'&&member.next?'Next at '+member.next.time:member.status}</span>
            </div>
            {member.known&&!member.schedule.length&&<p className="mt-2 text-ink-soft">No appointments today</p>}
            {member.schedule.map(b=><a key={b.id} href={'/'+slug+'/bookings?appointment='+b.id} className="mt-3 flex items-center gap-3 border-t border-edge/60 pt-3">
              <span className="min-w-0 flex-1 break-words"><strong className="font-medium">{b.time}{b.endTime?' – '+b.endTime:''} · {b.service}</strong>
              <span className="mt-1 block text-xs text-ink-soft">{b.customerName} · {b.status.replaceAll('_',' ')}</span></span><ChevronRight size={15}/></a>)}
          </section>
          <details className="group rounded-[22px] bg-panel">
            <summary className={summary}><Scissors size={18} className="text-brand-ink"/>Services
              <span className="ml-auto text-ink-soft">{displayServices.length||member.skills.length||''}</span><ChevronDown size={17} className="transition-transform group-open:rotate-180"/></summary>
            <div className="space-y-2 px-4 pb-4 text-ink-soft">
              {displayServices.length
                ? displayServices.map(s=><div key={s.id} className="flex items-start justify-between gap-3 border-t border-edge/40 pt-2 first:border-t-0 first:pt-0">
                    <span className="min-w-0">
                      <strong className="block font-medium text-ink">{s.name}</strong>
                      {(s.category||s.duration||s.skill_level)&&<span className="block text-xs text-ink-soft">{[s.category,s.duration?s.duration+' min':null,s.skill_level].filter(Boolean).join(' · ')}</span>}
                    </span>
                    {(s.price_override??s.price)!=null&&<span className="shrink-0 text-xs font-medium text-ink tabular-nums">{Number(s.price_override??s.price).toFixed(2)}</span>}
                  </div>)
                : member.skills.length?member.skills.map(skill=><p key={skill}>{skill}</p>):'No linked services recorded.'}
            </div>
          </details>
          {reviews.length>0&&<details className="group rounded-[22px] bg-panel">
            <summary className={summary}><Star size={18} className="text-brand-ink"/>Reviews
              <span className="ml-auto text-ink-soft">{reviews.length}</span><ChevronDown size={17} className="transition-transform group-open:rotate-180"/></summary>
            <div className="space-y-3 px-4 pb-4">
              {reviews.map(r=><div key={r.id} className="border-t border-edge/40 pt-2 first:border-t-0 first:pt-0">
                <div className="flex items-center justify-between gap-2 text-xs">
                  <strong className="font-medium text-ink">{r.author||'Customer'}</strong>
                  <span className="flex items-center gap-1 tabular-nums text-ink-soft"><Star size={12} className="text-brand-ink"/>{r.rating}</span>
                </div>
                {r.comment&&<p className="mt-1 text-xs text-ink-soft">{r.comment}</p>}
              </div>)}
            </div>
          </details>}
          <details className="group rounded-[22px] bg-panel">
            <summary className={summary}><Clock size={18} className="text-brand-ink"/>Working hours<ChevronDown size={17} className="ml-auto transition-transform group-open:rotate-180"/></summary>
            <div className="px-4 pb-4">
              {Object.keys(member.hours).length?<><p className="mb-2 text-xs text-ink-soft">Regular week · {member.timezone}</p>
                {hoursForWeek(member.hours,today).map(group=>{
                  const first=group.days[0];
                  return <div key={first} className={'flex justify-between gap-3 py-2.5 '+(first===today?'font-semibold text-brand-ink':'text-ink')}>
                    <span className="shrink-0">{first===today?'Today · ':''}{first.slice(0,3)}{group.days.length>1?' – '+group.days.at(-1)?.slice(0,3):''}</span>
                    <span className="text-right tabular-nums">{group.hours}</span>
                  </div>;
                })}</>:<p className="text-ink-soft">Regular hours unavailable</p>}
            </div>
          </details>
          <p className="text-center text-xs text-ink-soft">{[displayLocation,member.created_at?'Since '+member.created_at.slice(0,4):null].filter(Boolean).join(' · ')}</p>
        </div>
      </div>
    </motion.div>
  </dialog>
}
export default function SalonStaffPage({ params }: { params: Promise<{ slug: string }> }) {
  const { slug } = use(params);
  const router = useRouter();
  const { providerId, user, activeProvider, role, capabilities, locationId, providerAccessError, isLoading: isRoleLoading } = useRole();
  const { terminology } = useCategory();
  const cache=useQueryClient();
  const isContextReady = !isRoleLoading && !!providerId && !providerAccessError && activeProvider?.slug?.toLowerCase() === slug.toLowerCase();
  const [searchTerm, setSearchTerm]     = useState('');
  const [activeFilter, setActiveFilter] = useState('All');
  const [selectedId,setSelectedStaff]=useState<string|null>(null);
  const [isAddModalOpen, setIsAddModalOpen] = useState(false);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [addError, setAddError] = useState('');
  const [staffForm, setStaffForm] = useState({ name: '', professionId: '', jobTitle: '', email: '', phone: '' });
  const [staffInviteRole, setStaffInviteRole] = useState<'staff' | 'receptionist'>('staff');
  const [invitationLink, setInvitationLink] = useState('');
  const [editing,setEditing]=useState<Member>();
  const [inviteOpen,setInviteOpen]=useState(false);
  const [inviteError,setInviteError]=useState('');
  const [sharingTitle,setSharingTitle]=useState('');
  const canManage=capabilities?.manage_staff??['owner','manager'].includes(role);
  const canInvite=capabilities?.manage_invitations??['owner','manager'].includes(role);
  function openForm(member?:Member){
    setEditing(member);
    setPhoto(undefined);
    setAddError('');
    setStaffInviteRole('staff');
    setStaffForm({name:member?.name??'',jobTitle:member?.job_title??'',email:member?.email??'',phone:member?.phone??'',professionId:''});
    setIsAddModalOpen(true);
  }
  const [photo,setPhoto]=useState<File>();
  const staffPhotoPreview=useMemo(()=>photo?URL.createObjectURL(photo):undefined,[photo]);
  useEffect(()=>()=>{if(staffPhotoPreview)URL.revokeObjectURL(staffPhotoPreview)},[staffPhotoPreview]);
  // Invitation configuration separates position/profession from workspace
  // access. The Receptionist position selects the matching receptionist access
  // role so the invite cannot silently become an ordinary employee invite.
  const FIXED_POSITIONS = ['Receptionist', 'Manager', 'General team member'];
  const [invitePosition, setInvitePosition] = useState('');
  const [inviteAccess, setInviteAccess] = useState<'team' | 'manager' | 'receptionist'>('team');
  const handleInvitePositionChange = (position: string) => {
    setInvitePosition(position);
    if (position === 'pos:Receptionist') setInviteAccess('receptionist');
  };
  const [inviteLocation, setInviteLocation] = useState('');
  const inviteRoleFor = (access: typeof inviteAccess, position: string): 'staff' | 'manager' | 'receptionist' | 'specialist' =>
    access === 'manager' ? 'manager'
    : access === 'receptionist' ? 'receptionist'
    : position.startsWith('pro:') ? 'specialist'
    : 'staff';
  // Verify user is authenticated
  useEffect(() => {
    if (!isRoleLoading && !user) {
      router.push(`/login?returnTo=/${slug}/staff`);
      return;
    }
  }, [user, isRoleLoading, router, slug]);
  const handlePhotoUpload = (e: React.ChangeEvent<HTMLInputElement>) => {
    const file=e.target.files?.[0];
    if(!file)return;
    e.target.value='';
    if(file.size>2*1024*1024){setAddError('Choose an image up to 2 MB.');return}
    setAddError('');
    setPhoto(file);
  };
  // The three staff concepts are independent (PR-2 D6): profession (canonical
  // registry → real Specialist + assignment), job title (free text on
  // staff.job_title), and access role (ProviderUser.role). The optional
  // invitation access is selected independently below.
  const handleAddStaff = async (e: React.FormEvent) => {
    e.preventDefault();
    if(!canManage||isSubmitting)return;
    if(!staffForm.name.trim()){setAddError('Enter a full name.');return}
    setIsSubmitting(true);
    setAddError('');
    try {
      const payload=new FormData();
      payload.set('name',staffForm.name.trim());
      if(!editing)payload.set('active','1');
      if(editing||staffForm.jobTitle.trim())payload.set('job_title',staffForm.jobTitle.trim());
      if(staffForm.professionId)payload.set('profession_id',staffForm.professionId);
      if(editing||staffForm.email)payload.set('email',staffForm.email);
      if(editing||staffForm.phone)payload.set('phone',staffForm.phone);
      if(!editing&&locationId&&locationId!=='all')payload.set('location_id',locationId);
      if(photo)payload.set('photo',photo);
      if(editing)payload.set('_method','PUT');
      const newMember=editing?await apiClient.post('/v1/staff/'+editing.id,payload):await apiClient.createStaffMember(payload);
      setPhoto(undefined);
      void cache.invalidateQueries({queryKey:['staff',providerId]});
      setIsAddModalOpen(false);
      setStaffForm({ name: '', professionId: '', jobTitle: '', email: '', phone: '' });
      setStaffInviteRole('staff');
      // Auto-generate invitation link if email provided
      if (!editing && canInvite && staffForm.email) {
        try {
          const result = await apiClient.createInvitation({
            role: staffInviteRole,
            email: staffForm.email,
            target_id: String(newMember.id),
          });
          setInvitationLink(result.join_url);
          setSharingTitle('Invite '+staffForm.name);
        } catch {
          setInviteError('Team member added. The invitation could not be created.');
        }
      }
    } catch (err) {
      const message = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setAddError(message || 'Failed to save this team member. Please try again.');
    } finally {
      setIsSubmitting(false);
    }
  };
  const {data,isLoading,isError,refetch}=useQuery<Member[]>({
    queryKey:['staff',providerId,locationId,'directory'],
    queryFn:()=>apiClient.getStaff({provider_id:providerId,location_id:locationId||undefined,directory:1}),
    enabled:isContextReady,
  });
  // Canonical professions registry for the profession select (PR-2 D6).
  const { data: professionsData } = useQuery({
    queryKey: ['professions'],
    queryFn: () => apiClient.getProfessions(),
    staleTime: 5 * 60 * 1000,
  });
  const professions: { id: string; name: string }[] = Array.isArray(professionsData)
    ? professionsData
    : (professionsData?.data ?? []);
  // Computed after the professions registry is resolved (render-order safe).
  const positionOptions = [
    { value: '', label: 'Select a position' },
    ...FIXED_POSITIONS.map((p) => ({ value: 'pos:' + p, label: p })),
    ...professions.map((p) => ({ value: 'pro:' + p.id, label: p.name })),
  ];
  const positionLabel =
    positionOptions.find((o) => o.value === invitePosition)?.label ?? 'team member';
  const [now,setNow]=useState(()=>new Date());
  useEffect(()=>{
    const timer=setInterval(()=>setNow(new Date()),30000);
    return ()=>clearInterval(timer);
  },[]);
  const bookings=useQuery<RawBooking[]>({
    queryKey:['bookings',providerId,locationId],
    queryFn:()=>apiClient.getBookings({provider_id:providerId,location_id:locationId||undefined}),
    enabled:isContextReady,refetchInterval:30000,
  });
  const staff=useMemo(()=>{
    const rows=bookings.isError?undefined:bookings.data?.map(b=>normalize(b,activeProvider?.timezone||'UTC',now))
      .filter((b):b is Appointment=>!!b);
    return (data??[]).map(member=>describe(member,rows,now));
  },[data,bookings.data,bookings.isError,activeProvider?.timezone,now]);
  const selectedStaff=staff.find(member=>member.id===selectedId);

  // ── Filtered staff ───────────────────────────────────────────────────────────
  const filteredStaff = useMemo(() => {
    let result = staff;
    if (searchTerm) {
      const lower = searchTerm.toLowerCase();
      result = result.filter(s => 
        s.name.toLowerCase().includes(lower) ||
        s.role.toLowerCase().includes(lower) ||
        s.skills.some(skill => skill.toLowerCase().includes(lower))
      );
    }
    if (activeFilter !== 'All') {
      result = result.filter(s => s.status === activeFilter);
    }
    return result;
  }, [staff, searchTerm, activeFilter]);
  if (providerAccessError) {
    return (
      <DashboardLayout>
        <div className="min-h-[60vh] flex flex-col items-center justify-center p-6 text-center">
          <div className="w-16 h-16 rounded-2xl bg-red-500/10 border border-red-500/20 flex items-center justify-center text-red-500 mb-4">
            <Users className="w-8 h-8" />
          </div>
          <h2 className="text-xl font-bold text-neutral-900 dark:text-neutral-100 mb-2">Access Denied</h2>
          <p className="text-sm text-neutral-500 dark:text-neutral-400 max-w-md mb-6">{providerAccessError}</p>
          {user?.providers?.length > 0 && (
            <div className="flex flex-col items-center gap-2">
              <span className="text-xs text-neutral-400 font-medium uppercase tracking-wider">Switch to an authorized business</span>
              <div className="flex flex-wrap gap-2 justify-center">
                {user.providers.map((p: {id:string;name:string;slug:string;display_name?:string}) => (
                  <button
                    key={p.id}
                    onClick={() => router.push(`/${p.slug}/staff`)}
                    className="px-4 py-2 text-sm font-medium rounded-lg bg-neutral-900 text-white dark:bg-white dark:text-neutral-900 hover:opacity-90 transition-opacity"
                  >
                    {p.name || p.display_name}
                  </button>
                ))}
              </div>
            </div>
          )}
        </div>
      </DashboardLayout>
    );
  }
  if (isRoleLoading||!user) return <StaffSkeleton/>;
  return (
    <DashboardLayout>
      <div className="mx-auto max-w-6xl space-y-4 rounded-[24px] bg-canvas pb-24 font-sans text-ink lg:pb-6">
        
        {/* No salon assignment state */}
        {!providerId && user && (
          <div className="flex flex-col items-center justify-center py-24 text-center">
            <div className="w-16 h-16 rounded-full bg-brand/10 flex items-center justify-center mb-4">
              <Users className="w-8 h-8 text-brand-ink" />
            </div>
            <h2 className="text-xl font-semibold text-ink mb-2">No business access</h2>
            <p className="text-ink-soft mb-6 max-w-md">
              Staff management is unavailable for this business.
            </p>
            <button
              onClick={() => router.push(`/${slug}/dashboard`)}
              className="px-6 py-2.5 bg-brand text-on-brand rounded-xl font-medium hover:bg-brand/90 transition-colors"
            >
              Dashboard
            </button>
          </div>
        )}
        {/* Staff management UI - only shown when providerId exists */}
        {providerId && (
          <>
            {/* Header */}
            <div className="flex items-center justify-between gap-2">
              <h1 className="font-display text-xl font-semibold tracking-tight sm:text-2xl">Team <span className="text-base font-normal text-ink-soft">{data?.length}</span></h1>
              <div className="flex items-center gap-2">
                {canInvite&&<Button variant="secondary" size="icon" className="!size-11" aria-label="Invite team member" onClick={()=>{setInviteError('');setInviteOpen(true)}}><Mail size={18}/></Button>}
                {canManage&&<Button className="!min-h-11" aria-label="Add team member" onClick={()=>openForm()}><Plus size={18}/><span className="hidden sm:inline">Add team member</span></Button>}
              </div>
            </div>
            {inviteError&&!inviteOpen&&<p role="alert" className="text-sm text-bad">{inviteError}</p>}
            <div className="flex items-center gap-2 rounded-[18px] bg-panel py-1 pl-4 pr-1 focus-within:ring-2 focus-within:ring-brand/50">
              <Search size={18} className="shrink-0 text-ink-soft"/>
              <input type="search" aria-label="Search team" placeholder="Search team members" value={searchTerm} onChange={e=>setSearchTerm(e.target.value)}
                className="min-h-11 min-w-0 flex-1 bg-transparent text-sm text-ink outline-none placeholder:text-ink-soft"/>
              <ResponsiveChoice title="Availability" filterTitle="Filter team members" value={activeFilter} change={setActiveFilter}
                options={[{value:'All',label:'All statuses',count:staff.length},...Object.keys(badges).map(key=>({value:key,label:key,count:staff.filter(s=>s.status===key).length}))]}>
                <SlidersHorizontal size={19}/>
              </ResponsiveChoice>
            </div>
            {activeFilter!=='All'&&<button onClick={()=>setActiveFilter('All')} className="inline-flex min-h-10 items-center gap-2 rounded-full bg-brand/10 px-3 text-sm">{activeFilter}<X size={14}/></button>}
            {/* Staff grid */}
            {isError?<p role="alert">Team unavailable. <button className="underline" onClick={()=>refetch()}>Retry</button></p>:isLoading||bookings.isLoading ? (
              <StaffSkeleton cardsOnly/>
            ) : filteredStaff.length === 0 ? (
              <div className="text-center py-12 text-ink-soft">
                {searchTerm || activeFilter !== 'All' ? 'No team members match your filters.' : 'No team members yet.'}
              </div>
            ) : (
              <div className="grid grid-cols-1 gap-2.5 md:grid-cols-2 xl:grid-cols-3">
                {filteredStaff.map((member) => (
                  <StaffCard
                    key={member.id}
                    member={member}
                    onClick={() => setSelectedStaff(member.id)}
                  />
                ))}
              </div>
            )}
            {/* Profile Drawer */}
            <AnimatePresence>
              {selectedStaff && (
                <ProfileDrawer
                  slug={slug} member={selectedStaff} edit={canManage?()=>openForm(selectedStaff):undefined} canManage={canManage}
                  onClose={() => setSelectedStaff(null)}
                />
              )}
            </AnimatePresence>
            {isAddModalOpen&&canManage&&<WorkspaceSheet full title={editing?'Edit team member':'Add team member'}
              close={()=>{if(!isSubmitting)setIsAddModalOpen(false)}}
              footer={<div>{addError&&<p role="alert" className="mb-2 text-sm text-bad">{addError}</p>}
                <Button form="specialist-form" type="submit" size="lg" className="w-full" disabled={isSubmitting}>
                  {isSubmitting?'Saving…':editing?'Save changes':'Add team member'}
                </Button></div>}>
              <form id="specialist-form" onSubmit={handleAddStaff} className="grid gap-4">
                <div className="text-center">
                  <label className="inline-flex cursor-pointer flex-col items-center gap-2 rounded-2xl text-sm font-medium text-brand-ink focus-within:ring-2">
                    <input type="file" accept="image/*" className="sr-only" onChange={handlePhotoUpload} disabled={isSubmitting}/>
                    <span className="grid size-20 place-items-center overflow-hidden rounded-full bg-brand/10">
                      {staffPhotoPreview||editing?.photo_url?<Image unoptimized src={staffPhotoPreview||editing?.photo_url||''} width={80} height={80} alt="Specialist preview" className="size-full object-cover"/>:<Camera size={25}/>}
                    </span>
                    {photo||editing?.photo_url?'Change photo':'Add photo'}
                  </label>
                  {photo&&<button type="button" className="mx-auto block min-h-11 text-sm text-ink-soft" onClick={()=>setPhoto(undefined)}>Remove selection</button>}
                </div>
                <section className="grid gap-4 rounded-[22px] bg-panel p-4">
                  <h3 className="font-display font-semibold">Personal information</h3>
                  <RoundedInput label="Full name *" required autoComplete="name" placeholder="Enter full name" value={staffForm.name} onChange={e=>setStaffForm({...staffForm,name:e.target.value})}/>
                  {editing&&<MediaPicker target="staff" entity={editing.id} after={()=>setIsAddModalOpen(false)}/>}
                  {!editing&&<div className="space-y-1.5"><p className="text-sm text-ink-soft">Profession</p>
                    <ResponsiveChoice title="Profession" value={staffForm.professionId} change={professionId=>setStaffForm({...staffForm,professionId})}
                      options={[{value:'',label:'Select profession'},...professions.map(p=>({value:p.id,label:p.name}))]}/>
                  </div>}
                  <RoundedInput label="Job title (optional)" maxLength={80} placeholder="e.g. Senior stylist" value={staffForm.jobTitle} onChange={e=>setStaffForm({...staffForm,jobTitle:e.target.value})}/>
                  {!editing && <div className="space-y-1.5">
                    <p className="text-sm text-ink-soft">Invitation workspace access</p>
                    <ResponsiveChoice title="Invitation workspace access" value={staffInviteRole} change={value=>setStaffInviteRole(value as typeof staffInviteRole)}
                      options={[{value:'staff',label:'Employee'},{value:'receptionist',label:'Receptionist'}]}/>
                  </div>}
                </section>
                <section className="grid gap-4 rounded-[22px] bg-panel p-4">
                  <h3 className="font-display font-semibold">Contact information</h3>
                  <RoundedInput label="Email" type="email" autoComplete="email" icon={<Mail size={17}/>} placeholder="Email address" value={staffForm.email} onChange={e=>setStaffForm({...staffForm,email:e.target.value})}/>
                  <RoundedInput label="Phone" type="tel" autoComplete="tel" icon={<Phone size={17}/>} placeholder="Phone number" value={staffForm.phone} onChange={e=>setStaffForm({...staffForm,phone:e.target.value})}/>
                </section>
              </form>
            </WorkspaceSheet>}
            {inviteOpen&&canInvite&&<WorkspaceSheet title="Invite team member" close={()=>{if(!isSubmitting)setInviteOpen(false)}}>
              <div className="grid gap-4">
                <div className="space-y-1.5">
                  <p className="text-sm text-ink-soft">Position or profession</p>
                  <ResponsiveChoice title="Position or profession" value={invitePosition} change={handleInvitePositionChange}
                    options={positionOptions}/>
                  {invitePosition === 'pos:Receptionist' && (
                    <p className="text-xs text-ink-mute">Receptionist workspace access is included with this position.</p>
                  )}
                </div>
                <div className="space-y-1.5">
                  <p className="text-sm text-ink-soft">Workspace access</p>
                  <ResponsiveChoice title="Workspace access" value={inviteAccess} change={value=>setInviteAccess(value as typeof inviteAccess)}
                    options={[{value:'team',label:'Team member'},{value:'manager',label:'Manager'},{value:'receptionist',label:'Receptionist'}]}/>
                </div>
                <div className="space-y-1.5">
                  <p className="text-sm text-ink-soft">Location</p>
                  <ResponsiveChoice title="Location" value={inviteLocation} change={setInviteLocation}
                    options={[{value:'',label:'All my authorized locations'},...(activeProvider?.locations??[]).map((l:{id:string;name:string})=>({value:l.id,label:l.name}))]}/>
                </div>
                {inviteError&&<p role="alert" className="text-sm text-bad">{inviteError}</p>}
                <Button size="lg" disabled={isSubmitting||!invitePosition} onClick={async()=>{
                  setIsSubmitting(true);
                  try{
                    const payload: { role: 'staff' | 'manager' | 'receptionist' | 'specialist'; location_id?: string; profession_id?: string } = { role: inviteRoleFor(inviteAccess, invitePosition) };
                    // Position/profession (identity) travels with the invite;
                    // only an explicit profession marks a service professional.
                    if (invitePosition.startsWith('pro:')) payload.profession_id = invitePosition.slice(4);
                    if (inviteLocation) payload.location_id = inviteLocation;
                    const result=await apiClient.createInvitation(payload);
                    if(!result.join_url)throw Error();
                    setSharingTitle('Invite '+positionLabel);
                    setInvitationLink(result.join_url);
                    setInviteOpen(false);
                  }catch{setInviteError('Could not create invitation. Please try again.')}
                  finally{setIsSubmitting(false)}
                }}>{isSubmitting?'Creating…':'Create invitation link'}</Button>
              </div>
            </WorkspaceSheet>}
            {invitationLink&&canInvite&&<ShareSheet title={sharingTitle} url={invitationLink} close={()=>setInvitationLink('')}/>}
          </>
        )}
      </div>
    </DashboardLayout>
  );
}
