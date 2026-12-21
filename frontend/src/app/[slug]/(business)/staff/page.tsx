'use client';

import { useEffect, useState, useMemo, use, useRef } from 'react';
import { useRouter } from 'next/navigation';
import { Camera, Pencil, ArrowLeft, ChevronDown, Clock, SlidersHorizontal, Users, Search, Plus, X, CalendarDays, ChevronRight, Mail, MessageSquare, Phone, Scissors } from 'lucide-react';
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
  const known=!!rows && (!!member.specialist_id||linked.length>0);
  const status = !member.active?'Inactive':!known?'Schedule unavailable':
    open.some(b=>[b.status,b.operational_state].some(v=>['in_progress','in-progress','in_service'].includes(v||'')))?'In service':
    open.some(b=>b.active)?'Checked in':
    open.some(b=>b.start<=local.minute&&local.minute<b.start+b.duration)?'Booked now':
    next?'Upcoming':'No remaining bookings';
  return {...member,role:member.job_title||'Team member',status,schedule,next,known,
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

function ProfileDrawer({member,onClose,slug,edit}:{edit?:()=>void;member:StaffMember;onClose:()=>void;slug:string}){
  const dialog=useRef<HTMLDialogElement>(null);
  const container=useRef<HTMLDivElement>(null);
  const {scrollY}=useScroll({container});
  const fade=useTransform(scrollY,[24,168],[1,0]);
  const compact=useTransform(scrollY,[142,208],[0,1]);
  const spacer=useTransform(scrollY,[142,208],[1,0]);
  useEffect(()=>{
    const node=dialog.current!;
    const overflow=document.body.style.overflow;
    document.body.style.overflow='hidden';
    node.showModal();
    return ()=>{node.close();document.body.style.overflow=overflow};
  },[]);
  const phone=member.phone?.replace(/[^+0-9]/g,'');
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
        {member.email&&<a aria-label="Email" className={contact} href={'mailto:'+encodeURIComponent(member.email).replace('%40','@')}><Mail size={17}/></a>}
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
              <span className="ml-auto text-ink-soft">{member.skills.length||''}</span><ChevronDown size={17} className="transition-transform group-open:rotate-180"/></summary>
            <div className="space-y-2 px-4 pb-4 text-ink-soft">{member.skills.length?member.skills.map(skill=><p key={skill}>{skill}</p>):'No linked services recorded.'}</div>
          </details>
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
          <p className="text-center text-xs text-ink-soft">{[member.location,member.created_at?'Since '+member.created_at.slice(0,4):null].filter(Boolean).join(' · ')}</p>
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
    setStaffForm({name:member?.name??'',jobTitle:member?.job_title??'',email:member?.email??'',phone:member?.phone??'',professionId:''});
    setIsAddModalOpen(true);
  }
  const [photo,setPhoto]=useState<File>();
  const staffPhotoPreview=useMemo(()=>photo?URL.createObjectURL(photo):undefined,[photo]);
  useEffect(()=>()=>{if(staffPhotoPreview)URL.revokeObjectURL(staffPhotoPreview)},[staffPhotoPreview]);
  const [inviteRole, setInviteRole] = useState<'staff' | 'specialist' | 'manager' | 'receptionist'>('staff');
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
  // staff.job_title), and access role (never collected here — it lives in
  // ProviderUser.role). The generated invitation always carries the canonical
  // 'staff' access role.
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
      // Auto-generate invitation link if email provided
      if (!editing && canInvite && staffForm.email) {
        try {
          const result = await apiClient.createInvitation({
            role: 'staff',
            email: staffForm.email,
            target_id: String(newMember.id),
          });
          setInvitationLink(result.join_url);
          setSharingTitle('Invite '+staffForm.name);
        } catch {
          setInviteError('Specialist added. The invitation could not be created.');
        }
      }
    } catch (err) {
      const message = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setAddError(message || `Failed to save ${terminology.specialist.toLowerCase()}. Please try again.`);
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
              <h1 className="font-display text-xl font-semibold tracking-tight sm:text-2xl">{terminology.specialistPlural} <span className="text-base font-normal text-ink-soft">{data?.length}</span></h1>
              <div className="flex items-center gap-2">
                {canInvite&&<Button variant="secondary" size="icon" className="!size-11" aria-label="Invite team member" onClick={()=>{setInviteError('');setInviteOpen(true)}}><Mail size={18}/></Button>}
                {canManage&&<Button className="!min-h-11" aria-label="Add specialist" onClick={()=>openForm()}><Plus size={18}/><span className="hidden sm:inline">Add {terminology.specialist}</span></Button>}
              </div>
            </div>
            {inviteError&&!inviteOpen&&<p role="alert" className="text-sm text-bad">{inviteError}</p>}
            <div className="flex items-center gap-2 rounded-[18px] bg-panel py-1 pl-4 pr-1 focus-within:ring-2 focus-within:ring-brand/50">
              <Search size={18} className="shrink-0 text-ink-soft"/>
              <input type="search" aria-label="Search team" placeholder="Search specialists" value={searchTerm} onChange={e=>setSearchTerm(e.target.value)}
                className="min-h-11 min-w-0 flex-1 bg-transparent text-sm text-ink outline-none placeholder:text-ink-soft"/>
              <ResponsiveChoice title="Availability" filterTitle="Filter specialists" value={activeFilter} change={setActiveFilter}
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
                {searchTerm || activeFilter !== 'All' ? 'No staff match your filters.' : 'No staff members yet.'}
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
                  slug={slug} member={selectedStaff} edit={canManage?()=>openForm(selectedStaff):undefined}
                  onClose={() => setSelectedStaff(null)}
                />
              )}
            </AnimatePresence>
            {isAddModalOpen&&canManage&&<WorkspaceSheet full title={editing?'Edit specialist':'Add specialist'}
              close={()=>{if(!isSubmitting)setIsAddModalOpen(false)}}
              footer={<div>{addError&&<p role="alert" className="mb-2 text-sm text-bad">{addError}</p>}
                <Button form="specialist-form" type="submit" size="lg" className="w-full" disabled={isSubmitting}>
                  {isSubmitting?'Saving…':editing?'Save changes':'Add specialist'}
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
                  {!editing&&<div className="space-y-1.5"><p className="text-sm text-ink-soft">Profession</p>
                    <ResponsiveChoice title="Profession" value={staffForm.professionId} change={professionId=>setStaffForm({...staffForm,professionId})}
                      options={[{value:'',label:'Select profession'},...professions.map(p=>({value:p.id,label:p.name}))]}/>
                  </div>}
                  <RoundedInput label="Job title (optional)" maxLength={80} placeholder="e.g. Senior stylist" value={staffForm.jobTitle} onChange={e=>setStaffForm({...staffForm,jobTitle:e.target.value})}/>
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
                <ResponsiveChoice title="Invitation role" value={inviteRole} change={value=>setInviteRole(value as typeof inviteRole)}
                  options={['staff','specialist','manager','receptionist'].map(value=>({value,label:value[0].toUpperCase()+value.slice(1)}))}/>
                {inviteError&&<p role="alert" className="text-sm text-bad">{inviteError}</p>}
                <Button size="lg" disabled={isSubmitting} onClick={async()=>{
                  setIsSubmitting(true);
                  try{
                    const result=await apiClient.createInvitation({role:inviteRole});
                    if(!result.join_url)throw Error();
                    setSharingTitle('Invite '+inviteRole);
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
