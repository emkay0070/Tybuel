'use client';

import { use, useEffect, useRef, useState, type ReactNode } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { motion, useScroll, useTransform } from 'framer-motion';
import { ArrowDownWideNarrow, CalendarPlus, ChevronRight, Copy, Download, Ellipsis, Mail, MessageCircle, Pencil, Phone, Plus, Search, Share2, SlidersHorizontal, UserPlus, X } from 'lucide-react';
import { useRouter } from 'next/navigation';
import { isAxiosError } from 'axios';
import { WorkspaceSkeleton } from '@/components/ui/LoadingSkeleton';
import DashboardLayout from '@/components/DashboardLayout';
import CustomerIdentity from '@/components/booking/CustomerIdentity';
import { useRole } from '@/contexts/RoleContext';
import { apiClient } from '@/lib/api-client';

type Client = {id:string; name:string; phone:string|null; email:string|null; since:string|null; completed:number; last_visit:string|null; portal:string; editable:boolean; is_guest:boolean};
type Directory = {clients:Client[]; wide:boolean; invite:boolean};
type Visit = {id:string; date:string|null; time:string; start:string|null; zone:string; service:string|null; staff:string|null; location:string|null; status:string};
type Receipt = {id:number; type:string; gross_amount:string; currency:string; paid_at:string|null};
type Note = {id:string; note:string; note_type:string; author:string|null; created_at:string; customer_visible:boolean};
type Profile = {history:Visit[]; finance:null|{currency:string|null; balance:number|null; transactions:Receipt[]}; notes:Note[]};
type Panel = 'New client'|'Edit client'|'Filters'|'More actions'|'Invite to Customer Portal';
const action='inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border border-edge bg-panel px-3 text-sm font-medium text-ink hover:bg-brand/10 focus-visible:ring-2 focus-visible:ring-brand disabled:opacity-50';
const primary=action+' !border-transparent !bg-brand !text-white hover:brightness-95';
const field='w-full min-w-0 rounded-xl border border-edge bg-panel px-3 py-2.5 text-base text-ink focus:ring-2 focus:ring-brand';
const muted='text-sm text-ink-soft';
const row='border-b border-edge py-4 last:border-0';
const heading='mt-6 mb-2 font-display font-semibold text-ink';
function date(value:string|null){
  if(!value) return 'Unavailable';
  return new Date(value.slice(0,10)+'T12:00:00').toLocaleDateString('en-GB',{day:'numeric',month:'short',year:'numeric'});
}
function money(value:number|null, currency:string|null){
  return value===null || !currency || !Number.isFinite(value) ? 'Unavailable' : currency+' '+value.toLocaleString('en-GB',{maximumFractionDigits:2});
}
function identity(c:Client){
  return {id:c.id,name:c.name,identity:c.portal==='Connected'?'registered' as const:'guest' as const};
}
function Modal({name,close,children,full=false}:{name:string;close:()=>void;children:ReactNode;full?:boolean}){
  const ref=useRef<HTMLDialogElement>(null);
  useEffect(()=>{
    const dialog=ref.current!;
    const previous=document.body.style.overflow;
    document.body.style.overflow='hidden';
    dialog.showModal();
    return ()=>{dialog.close();document.body.style.overflow=previous};
  },[]);
  return <dialog ref={ref} aria-label={name} onCancel={e=>{e.preventDefault();close()}} onClick={e=>{if(e.target===ref.current)close()}}
    className={'bg-panel text-ink backdrop:bg-black/45 '+(full?'fixed inset-y-0 right-0 left-auto m-0 h-dvh max-h-dvh w-full max-w-none overflow-hidden border-0 p-0 shadow-2xl md:w-[464px] motion-safe:animate-in motion-safe:slide-in-from-right motion-safe:duration-200':'m-auto max-h-[90dvh] w-[calc(100%-1.5rem)] max-w-md rounded-2xl p-0')}>
    <div className={full?'h-full pt-[env(safe-area-inset-top)]':'p-5'}>
      {!full&&<header className="mb-4 flex items-center justify-between gap-2"><h2 className="font-display text-lg font-semibold">{name}</h2><button aria-label="Close" className={action} onClick={close}><X size={18}/></button></header>}
      {children}
    </div>
  </dialog>
}

function Details({data,slug,tab}:{data:Profile;slug:string;tab:string}){
  const [now,setNow]=useState(()=>Date.now());
  useEffect(()=>{const timer=setInterval(()=>setNow(Date.now()),30000);return ()=>clearInterval(timer)},[]);
  const {history,finance,notes}=data;
  const past=history.filter(v=>v.status==='completed');
  const cancelled=history.filter(v=>['cancelled','canceled','rejected','expired','no_show','missed'].includes(v.status));
  const active=history.filter(v=>!past.includes(v)&&!cancelled.includes(v));
  const upcoming=active.filter(v=>v.start&&Date.parse(v.start)>now).sort((a,b)=>Date.parse(a.start!)-Date.parse(b.start!));
  const tx=finance?.transactions??[];
  const unit=tx[0]?.currency;
  const net=tx.length&&tx.every(t=>t.currency===unit&&t.gross_amount!=null)&&tx.some(t=>t.type==='payment')
    ? tx.reduce((sum,t)=>sum+(t.type==='refund'?-Math.abs(Number(t.gross_amount)):Number(t.gross_amount)),0):null;
  const visit=(v:Visit)=><a key={v.id} href={'/'+slug+'/bookings?appointment='+encodeURIComponent(v.id)} className={row+' flex items-center justify-between gap-2 hover:text-brand-ink'}>
    <div className="min-w-0"><strong>{v.service||'Appointment'}</strong>
      <p className="mt-1 text-sm">{date(v.date)} · {v.time||'Time unavailable'} {v.zone}</p>
      <p className={muted}>{[v.staff,v.location,v.status.replaceAll('_',' ')].filter(Boolean).join(' · ')}</p></div><ChevronRight className="shrink-0" size={16}/></a>;
  const note=(n:Note)=><div key={n.id} className={row}><p className="whitespace-pre-wrap">{n.note}</p><p className={muted}>{[n.author,date(n.created_at),n.customer_visible?'Client visible':'Internal'].filter(Boolean).join(' · ')}</p></div>;
  const metric=(name:string,value:ReactNode)=><div className="flex flex-wrap justify-between gap-2 border-b border-edge py-3"><dt className={muted}>{name}</dt><dd className="font-medium">{value}</dd></div>;
  if(tab==='Appointments')return history.length?<>
    {Object.entries({'Upcoming':upcoming,'Other appointments':active.filter(v=>!upcoming.includes(v)),'Completed':past,'Cancelled & missed':cancelled}).map(([name,list])=>list.length?<section key={name}><h3 className={heading}>{name}</h3>{list.map(visit)}</section>:null)}
  </>:<p>No appointments recorded here.</p>;
  if(tab==='Payments')return finance?<><dl>{metric('Net payments',money(net,unit))}{metric('Outstanding through today',money(finance.balance,finance.currency))}</dl>
    <p className={muted+' mt-3'}>Completed payments less refunds. Missing amounts and mixed currencies are left unavailable.</p>
    <h3 className={heading}>Payment history</h3>{tx.length?tx.map(t=><div key={t.id} className={row+' flex flex-wrap justify-between gap-2'}><span>{t.type==='refund'?'Refund':'Payment'} · {date(t.paid_at)}</span><strong>{money(t.gross_amount==null?null:Math.abs(Number(t.gross_amount)),t.currency)}</strong></div>):<p>No completed transactions recorded here.</p>}</>:<p>Payment information is unavailable.</p>;
  if(tab==='Notes')return <><p className={muted}>Shared specialist notes for this business. Private notes stay with their author.</p>{notes.length?notes.map(note):<p className={row}>No shared notes here.</p>}</>;
  if(tab==='Preferences'){
    const explicit=notes.filter(n=>n.note_type==='preference');
    const counts=new Map<string,number>();
    for(const v of past)if(v.service)counts.set(v.service,(counts.get(v.service)??0)+1);
    return <><h3 className={heading}>Recorded preferences</h3>{explicit.length?explicit.map(note):<p>No preferences shared here.</p>}
      <h3 className={heading}>From completed visits</h3><p className={muted}>Service history only. These are not stated preferences.</p>
      {[...counts].map(([service,count])=><div className={row} key={service}>{service} · {count}</div>)}{!counts.size&&<p className={row}>No service history available.</p>}</>;
  }
  return <><h3 className={heading}>Relationship</h3><dl>{metric('Completed visits',past.length)}{metric('Last visit',date(past[0]?.date))}{finance&&metric('Net payments',money(net,unit))}</dl>
    <h3 className={heading}>Next appointment</h3>{upcoming.length?visit(upcoming[0]):<p className={muted}>No upcoming appointments recorded.</p>}
    <h3 className={heading}>Recent activity</h3>{history.filter(v=>v.start&&Date.parse(v.start)<=now).slice(0,3).map(visit)}
    {!history.some(v=>v.start&&Date.parse(v.start)<=now)&&<p className={muted}>No past appointments here.</p>}</>;
}

function Relationship({client,provider,slug,scope,close,open,invite,scopeName}:{client:Client;provider:string;slug:string;scope:string;close:()=>void;open:(panel:Panel)=>void;invite:boolean;scopeName:string}){
  const [tab,setTab]=useState('Overview');
  const scrollRef=useRef<HTMLDivElement>(null);
  const {scrollY}=useScroll({container:scrollRef});
  const full=useTransform(scrollY,[28,98],[1,0]);
  const compact=useTransform(scrollY,[65,115],[0,1]);
  const profile=useQuery<Profile>({retry:false,refetchOnWindowFocus:false,queryKey:['client-profile',provider,scope,client.id],queryFn:()=>apiClient.clientDirectory(provider,scope,client.id)});
  const denied=isAxiosError(profile.error)&&[403,404].includes(profile.error.response?.status??0);
  const phone=client.phone?.replace(/[^+0-9]/g,'');
  const tabs=['Overview','Appointments',...(profile.data?.finance?['Payments']:[]),'Preferences','Notes'];
  return <section aria-label="Client profile" className="flex h-full min-h-0 flex-col bg-panel text-ink">
    <header className="flex min-h-14 items-center gap-2 border-b border-edge px-4">
      <div className="relative min-w-0 flex-1"><motion.span style={{opacity:full}} className={muted}>Client profile</motion.span>
        <motion.div style={{opacity:compact}} className="absolute inset-0 truncate font-display font-semibold">{client.name}</motion.div></div>
      {client.editable&&<button className={action} onClick={()=>open('Edit client')}><Pencil size={15}/> Edit</button>}
      <button aria-label="Close profile" className={action} onClick={close}><X size={18}/></button>
    </header>
    <div ref={scrollRef} className="min-h-0 flex-1 overflow-y-auto overscroll-contain pb-[calc(2rem+env(safe-area-inset-bottom))]">
      <motion.div style={{opacity:full}} className="px-4 pt-6 sm:px-6">
        <CustomerIdentity client={identity(client)} displayName={client.name} caption={'Customer Portal · '+client.portal}/>
        <p className={muted+' mt-3'}>{client.since?'Client since '+date(client.since):'Joining date unavailable'} · {scopeName}</p>
      </motion.div>
      <div className="flex flex-wrap gap-2 px-4 py-4 sm:px-6">
        <a className={primary} href={'/'+slug+'/booking?client='+encodeURIComponent(client.id)}><CalendarPlus size={16}/>Book appointment</a>
        {phone&&<><a href={'tel:'+phone} className={action}><Phone size={16}/>Call</a><a href={'sms:'+phone} className={action}><MessageCircle size={16}/>Message</a></>}
        {client.email&&<a href={'mailto:'+encodeURIComponent(client.email).replace('%40','@')} className={action}><Mail size={16}/>Email</a>}
        {invite&&client.portal!=='Connected'&&!client.is_guest&&<button className={action} onClick={()=>open('Invite to Customer Portal')}><UserPlus size={16}/>{client.portal==='Invited'?'New invitation':'Invite to portal'}</button>}
      </div>
      <nav aria-label="Profile sections" className="profile-tabs sticky top-0 z-10 flex gap-3 overflow-x-auto border-b border-edge bg-panel px-4 sm:justify-between">
        {tabs.map(t=><button key={t} aria-pressed={tab===t} onClick={e=>{setTab(t);const el=scrollRef.current!;if(el.scrollTop>110)el.scrollTop+=e.currentTarget.parentElement!.getBoundingClientRect().top-el.getBoundingClientRect().top}}
          className={'min-h-12 shrink-0 border-b-2 text-sm font-medium '+(t===tab?'border-brand text-brand-ink':'border-transparent text-ink-soft')}>{t}</button>)}
      </nav>
      <div className="min-h-full break-words px-4 pt-4 text-sm sm:px-6">
        {tab==='Overview'&&<div className="space-y-1 break-all">{client.phone&&<p>{client.phone}</p>}{client.email&&<p>{client.email}</p>}</div>}
        {denied?<p role="alert">This profile isn’t accessible in the current business or location.</p>:profile.isError?<button className={action} onClick={()=>profile.refetch()}>Profile unavailable · Retry</button>:profile.data?<Details data={profile.data} tab={tab} slug={slug}/>:<WorkspaceSkeleton variant="profile"/>}
      </div>
    </div>
  </section>
}

export default function ProviderCustomersPage({params}:{params:Promise<{slug:string}>}){
  const {slug}=use(params);
  const {providerId,activeProvider,user,isLoading,providerAccessError,locationId}=useRole();
  const router=useRouter();
  useEffect(()=>{if(!isLoading&&!user)router.push('/login?returnTo=/'+slug+'/customers')},[isLoading,user,slug,router]);
  if(isLoading||!user)return <WorkspaceSkeleton/>;
  if(!providerId||providerAccessError||activeProvider?.slug?.toLowerCase()!==slug.toLowerCase())return <p role="alert">This business is unavailable.</p>;
  return <DashboardLayout><Clients key={providerId+locationId+user.id} provider={providerId} slug={slug} initial={locationId||'all'} locations={activeProvider.locations||[]}/></DashboardLayout>;
}

function Clients({provider,slug,initial,locations}:{provider:string;slug:string;initial:string;locations:{id:string;name:string}[]}){
  const cache=useQueryClient();
  const [scope,setScope]=useState(initial);
  const [filter,setFilter]=useState('Everyone');
  const [sort,setSort]=useState('Name');
  const [search,setSearch]=useState('');
  const [id,setId]=useState('');
  const [page,setPage]=useState(0);
  const [panel,setPanel]=useState<Panel>();
  const [busy,setBusy]=useState(false);
  const [link,setLink]=useState('');
  const [message,setMessage]=useState('');
  const [notice,setNotice]=useState('');
  const [target,setTarget]=useState<Client>();
  const directory=useQuery<Directory>({queryKey:['client-directory',provider,scope],queryFn:()=>apiClient.clientDirectory(provider,scope)});
  const clients=directory.data?.clients??[];
  useEffect(()=>{
    const requested=window.location.hash.slice(1);
    if(requested&&directory.isFetchedAfterMount&&directory.isSuccess){
      if(directory.data.clients.some(c=>c.id===requested))setId(requested);
      else setNotice('This client is unavailable in the selected location.');
      window.history.replaceState(window.history.state,'',window.location.pathname+window.location.search);
    }
  },[directory.data,directory.isSuccess,directory.isFetchedAfterMount]);
  const selected=clients.find(c=>c.id===id);
  const scopes=[...(directory.data?.wide?[{id:'all',name:'All business clients'},{id:'unassigned',name:'Location not recorded'}]:[]),...locations];
  const scopeName=scopes.find(l=>l.id===scope)?.name||'Current location';
  const term=search.toLowerCase().trim();
  const list=clients.filter(c=>(!term||[c.name,c.phone,c.email].some(v=>v?.toLowerCase().includes(term))||
    (/^[+\d ()-]+$/.test(term)&&/\d/.test(term)&&c.phone?.replace(/\D/g,'').includes(term.replace(/\D/g,''))))&&
    (filter==='Everyone'||(filter==='Returning'?c.completed>1:filter==='No completed visits'?c.completed===0:c.portal===filter)))
    .sort((a,b)=>(sort==='Last visit'?(b.last_visit||'').localeCompare(a.last_visit||''):sort==='Newest'?(b.since||'').localeCompare(a.since||''):0)||a.name.localeCompare(b.name));
  const current=Math.min(page,Math.max(0,Math.ceil(list.length/20)-1));
  const open=(name:Panel,client?:Client)=>{setPanel(name);setMessage('');setLink('');setTarget(client)};
  const close=()=>{if(!busy){setPanel(undefined);setLink('');setTarget(undefined)}};
  const dismiss=()=>setId('');
  const refresh=()=>Promise.all(['client-directory','customers','client-profile','bookings'].map(key=>cache.invalidateQueries({queryKey:[key,provider]})));
  async function save(form:FormData){
    const value=(key:string)=>String(form.get(key)||'').trim();
    if(panel==='Filters'){
      const next=value('scope');
      if(next!==scope)dismiss();
      setScope(next);setFilter(value('filter'));setPage(0);setNotice('');close();return;
    }
    setBusy(true);setMessage('');
    try{
      if(panel==='Invite to Customer Portal'){
        const response=await apiClient.createInvitation({role:'customer',target_id:target?.id,email:target?.email||undefined});
        if(!response.join_url)throw Error();
        setLink(response.join_url);
      }else{
        const values={name:value('name'),phone:value('phone'),email:value('email')||null};
        if(!values.name||!values.phone){setMessage('Enter a name and phone number.');return}
        if(target)await apiClient.updateCustomer(target.id,values);
        else await apiClient.createCustomer({...values,provider_id:provider});
        setNotice(target?'Client updated.':'Client added to the business. Location lists reflect appointment history.');
        setPanel(undefined);
      }
      await refresh();
    }catch{setMessage('Could not complete this request. Check the details and your access, then try again.')}
    finally{setBusy(false)}
  }
  function download(){
    const cell=(s:string|null)=>'"'+(s||'').replace(/^([\s]*[=+@-])/,"'$1").replaceAll('"','""')+'"';
    const csv=['Name,Phone,Email,Last visit',...list.map(c=>[c.name,c.phone,c.email,c.last_visit].map(cell).join(','))].join('\r\n');
    const a=document.createElement('a');a.href=URL.createObjectURL(new Blob([csv],{type:'text/csv;charset=utf-8'}));a.download='clients.csv';a.click();setTimeout(()=>URL.revokeObjectURL(a.href),1000);close();
  }
  const profile=selected&&<Relationship key={selected.id+scope} provider={provider} scope={scope} scopeName={scopeName} slug={slug} client={selected} invite={!!directory.data?.invite} open={name=>open(name,selected)} close={dismiss}/>;

  return <main className="mx-auto max-w-[1600px] pb-24 text-ink lg:pb-5">
    <header className="mb-4 flex flex-wrap items-center justify-between gap-2">
      <h1 className="font-display text-2xl font-semibold tracking-tight">Clients <span className="ml-1 text-base font-normal text-ink-soft">{directory.isSuccess?clients.length:''}</span></h1>
      <button className={primary} onClick={()=>open('New client')}><Plus size={17}/>New client</button>
    </header>
    <div className="overflow-hidden rounded-2xl border border-edge bg-panel">
      <section aria-label="Client directory" className="min-w-0">
        <div className="flex flex-wrap items-center gap-2 border-b border-edge p-3">
          <label className="relative min-w-0 basis-full sm:flex-1 sm:!basis-auto xl:min-w-[190px]"><Search size={17} className="absolute left-3 top-3.5 text-ink-soft"/>
            <input type="search" aria-label="Find clients" placeholder="Find a client" value={search} className={field+' !pl-9'} onChange={e=>{setSearch(e.target.value);setPage(0)}}/></label>
          <button className={action+(filter!=='Everyone'||scope!=='all'?' !bg-brand/10':'')} onClick={()=>open('Filters')}><SlidersHorizontal size={16}/>Filters</button>
          <label className={action+' relative min-w-0 flex-1 sm:flex-none'}><ArrowDownWideNarrow size={16}/>{sort}
            <select aria-label="Sort clients" className="absolute inset-0 w-full cursor-pointer opacity-0" value={sort} onChange={e=>{setSort(e.target.value);setPage(0)}}>{['Name','Last visit','Newest'].map(s=><option key={s}>{s}</option>)}</select></label>
          <button aria-label="More actions" className={action} onClick={()=>open('More actions')}><Ellipsis size={18}/></button>
        </div>
        <div className="flex flex-wrap justify-between gap-1 px-4 py-3 text-xs font-medium text-ink-soft"><span>{scopeName}{filter!=='Everyone'?' · '+filter:''}</span>{directory.isSuccess&&<span>{list.length} {list.length===1?'client':'clients'}</span>}</div>
        {notice&&<p role="status" className="px-4 py-2 text-sm">{notice}</p>}
        <div>
          {directory.isError?<p role="alert" className="p-5">Clients unavailable. <button onClick={()=>directory.refetch()} className={action}>Retry</button></p>:directory.isLoading?<WorkspaceSkeleton variant="directory"/>:!list.length?<div className="p-6 text-center">
            <h2 className="mb-3 font-medium">{term||filter!=='Everyone'?'No matching clients':scope==='all'?'Your client directory is empty':'No clients with appointments in this scope'}</h2>
            <button className={action} onClick={()=>{setSearch('');setFilter('Everyone');setScope(directory.data?.wide?'all':initial);setPage(0)}}>Reset filters</button></div>:
            list.slice(current*20,current*20+20).map(c=><button key={c.id} onClick={()=>setId(c.id)} aria-pressed={c.id===id}
              className={'flex min-h-[74px] w-full items-center gap-3 border-t border-edge px-4 py-3 text-left hover:bg-brand/5 '+(id===c.id?'bg-brand/10':'')}>
              <CustomerIdentity avatarOnly client={identity(c)} displayName={c.name}/>
              <span className="min-w-0 flex-1"><strong className="block truncate font-medium">{c.name||'Anonymous client'}</strong>
                <span className="block truncate text-xs text-ink-soft">{c.last_visit?'Last visit · '+date(c.last_visit):'No completed visits'}</span></span>
              <span className="hidden min-w-0 flex-1 truncate text-sm text-ink-soft md:block">{c.phone||c.email||'Contact unavailable'}</span>
              <span className="hidden w-40 text-sm text-ink-soft lg:block">{c.portal==='Connected'?'Portal connected':c.portal==='Invited'?'Portal invited':'Not connected'}</span>
              <ChevronRight size={17} className="shrink-0 text-ink-soft"/>
            </button>)}
        </div>
        {list.length>20&&<footer className="flex items-center justify-between border-t border-edge p-2 text-sm">
          <button className={action} disabled={!current} onClick={()=>setPage(current-1)}>Previous</button>
          {current+1} / {Math.ceil(list.length/20)}
          <button className={action} disabled={(current+1)*20>=list.length} onClick={()=>setPage(current+1)}>Next</button></footer>}
      </section>
    </div>
    {profile&&<Modal name="Client profile" full close={dismiss}>{profile}</Modal>}
    {panel&&<Modal name={panel} close={close}><form className="grid gap-4 text-sm" onSubmit={e=>{e.preventDefault();void save(new FormData(e.currentTarget))}}>
      {panel==='Filters'?<>
        <label>Location<select name="scope" className={field} defaultValue={scope}>{scopes.map(l=><option key={l.id} value={l.id}>{l.name}</option>)}</select></label>
        <p className={muted}>Location lists use appointment records. A client can visit several locations. Clients without appointments appear only in the business directory.</p>
        <label>Relationship<select className={field} name="filter" defaultValue={filter}>{['Everyone','Returning','No completed visits','Connected',...(directory.data?.invite?['Invited']:[]),'Not connected'].map(f=><option key={f}>{f}</option>)}</select></label>
        <button className={primary}>Apply filters</button>
      </>:panel==='More actions'?<>
        <button disabled={!list.length} type="button" className={action} onClick={download}><Download size={16}/>Export filtered clients</button>
        {directory.data?.invite&&<button type="button" className={action} onClick={()=>open('Invite to Customer Portal')}><UserPlus size={16}/>Create general invitation</button>}
      </>:panel==='Invite to Customer Portal'?<>
        {target&&<CustomerIdentity client={identity(target)} displayName={target.name} caption={target.email||'No email on file'}/>}
        <p>{target?'Share privately with this client so they can access their appointments in the Customer Portal.':'This general link is not tied to a client. Share it with the intended recipient only.'} The link expires in seven days.</p>
        {link?<><button type="button" className={primary} onClick={async()=>{try{await navigator.clipboard.writeText(link);setMessage('Invitation copied')}catch{setMessage('Use Show link to copy manually.')}}}><Copy size={16}/>Copy invitation</button>
          {typeof navigator.share==='function'&&<button type="button" className={action} onClick={()=>navigator.share({url:link}).catch(()=>setMessage('Sharing cancelled or unavailable.'))}><Share2 size={16}/>Share</button>}
          <details><summary className="cursor-pointer py-2">Show link</summary><input aria-label="Invitation link" readOnly className={field} value={link} onFocus={e=>e.target.select()}/></details></>:<button disabled={busy} className={primary}>Create private link</button>}
      </>:<>
        <label>Full name<input required autoComplete="off" name="name" className={field} defaultValue={target?.name}/></label>
        <label>Phone<input required name="phone" type="tel" className={field} defaultValue={target?.phone||''}/></label>
        <label>Email (optional)<input type="email" name="email" className={field} defaultValue={target?.email||''}/></label>
        <button disabled={busy} className={primary}>{busy?'Saving…':target?'Save changes':'Add client'}</button>
      </>}
      {message&&<p role="status">{message}</p>}
    </form></Modal>}
  </main>
}
