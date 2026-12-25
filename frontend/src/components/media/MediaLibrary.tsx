'use client';

import {useEffect,useState} from 'react';
import {useQuery,useQueryClient} from '@tanstack/react-query';
import {Check,ChevronLeft,ChevronRight,Images,LayoutGrid,List,Lock,Search,Upload} from 'lucide-react';
import {useRole} from '@/contexts/RoleContext';
import {Photo,Sheet,Uploader} from './MediaParts';
import {MediaDetails} from './MediaDetails';
import {button,primary,field,request,place,title,message,type Actor,type Destination,type Page,type Asset} from './media';

type Options={actor:Actor;destination?:Destination;provider?:string;location?:string;after?:()=>void;pick?:(ids:string[])=>void};
const labels={business:'Media Library',specialist:'Media Studio',customer:'My photos',platform:'Platform media'};

function Browser({actor,destination,provider,location,after,pick}:Options){
  const cache=useQueryClient();
  const [search,type]=useState('');
  const [term,filter]=useState('');
  const [category,choose]=useState('');
  const [page,go]=useState(1);
  const [grid,layout]=useState(true);
  const [selected,select]=useState<Asset[]>([]);
  const [id,inspect]=useState('');
  const [upload,open]=useState(false);
  const [busy,start]=useState(false);
  const [notice,notify]=useState('');
  const multi=destination?.target==='portfolio';
  const params={page,category,q:term,library:destination?0:1,target:destination?.target,entity:destination?.entity};
  const query=useQuery({queryKey:['media-page',actor,provider,location,params],gcTime:0,retry:false,refetchInterval:30000,
    queryFn:({signal})=>request<Page>(actor,'/media/choices',{params,signal})});
  const data=query.error?undefined:query.data;
  const categories=actor==='business'?['branding','gallery','services','team','testimonials']:actor==='customer'?['timeline']:actor==='specialist'?['team','services']:[];
  useEffect(()=>{
    const timer=setTimeout(()=>{filter(search.trim());go(1)},300);
    return ()=>clearTimeout(timer);
  },[search]);
  function changes(){
    for(const key of ['media-page','specialist-profile','specialist-craft','services','staff','portal-timeline','timeline-photo','gallery']){
      void cache.invalidateQueries({queryKey:[key]});
    }
  }
  function toggle(item:Asset){
    if(!destination){inspect(item.id);return}
    select(old=>old.some(v=>v.id===item.id)?old.filter(v=>v.id!==item.id):multi?[...old,item].slice(0,20):[item]);
  }
  async function confirm(){
    if(!destination||!selected.length)return;
    start(true);
    try{
      const ids=selected.map(v=>v.id);
      if(pick)pick(ids);else await place(actor,destination,ids);
      changes();after?.();
    }catch(e){notify(message(e));select([]);void query.refetch()}finally{start(false)}
  }
  return <section className="min-w-0 space-y-5 text-ink">
    <header className="flex flex-wrap items-center justify-between gap-3">
      {!destination&&<div><h1 className="font-heading text-2xl font-semibold tracking-tight md:text-3xl">{labels[actor]}</h1>
        <p className="mt-1 text-sm text-ink-soft">{actor==='customer'?'Your personal photos start private.':actor==='specialist'?'Manage your professional photos and portfolio.':actor==='business'?'Manage your business photos and shared images.':'Manage platform-owned images.'}</p></div>}
      <button type="button" className={primary} onClick={()=>open(true)}><Upload size={17}/>Upload</button>
    </header>
    <div className="flex flex-wrap items-center gap-2">
      <label className={field+' flex basis-full items-center gap-2 sm:basis-48 sm:flex-1'}>
        <Search size={17}/><input className="min-w-0 flex-1 bg-transparent" type="search" placeholder="Search photos" aria-label="Search photos" value={search} onChange={e=>type(e.target.value)}/>
      </label>
      <select className={field+' min-w-0 flex-1 capitalize sm:flex-none'} aria-label="Filter media" value={category} onChange={e=>{choose(e.target.value);go(1)}}>
        <option value="">All media</option>
        {[...categories,'shared',...(!destination?['unassigned','published','private']:[])].map(c=><option key={c} value={c}>{c==='shared'?'Shared with me':c}</option>)}
      </select>
      <div className="flex items-center rounded-full border border-edge bg-panel p-1">
        {[LayoutGrid,List].map((Icon,i)=><button type="button" key={i} aria-label={i?'List view':'Grid view'} aria-pressed={grid===(i===0)} className={'rounded-full p-2.5 '+(grid===(i===0)?'bg-brand/10 text-brand-ink':'')} onClick={()=>layout(i===0)}><Icon size={18}/></button>)}
      </div>
    </div>
    <p role="status" className="text-sm text-ink-soft">{notice|| (query.isLoading?'Loading photos…':data?data.total+' '+(data.total===1?'photo':'photos'):'')}</p>
    {query.error?<div role="alert">{message(query.error)} <button type="button" className={button} onClick={()=>query.refetch()}>Retry</button></div>:null}
    {data?.data.length===0&&<div className="rounded-3xl bg-panel px-5 py-16 text-center">
      <Images className="mx-auto mb-4 text-brand" size={36}/><p className="font-semibold">{term||category?'No matching photos':'No photos here yet'}</p>
      <p className="mt-1 text-sm text-ink-soft">{term||category?'Change the search or filter.':destination?'Upload a photo or select a different source.':'Upload a photo to get started.'}</p></div>}
    <div className={grid?'grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5':'divide-y divide-edge rounded-2xl bg-panel px-2'}>
      {data?.data.map(item=>{
        const active=selected.some(v=>v.id===item.id);
        return <button type="button" key={item.id} onClick={()=>toggle(item)} aria-pressed={destination?active:undefined}
          className={'relative min-w-0 text-left '+(grid?'space-y-2':'flex w-full items-center gap-3 py-2')}>
          <div className={'relative overflow-hidden rounded-2xl bg-panel '+(grid?'aspect-square w-full':'size-16 shrink-0')+(active?' ring-2 ring-brand ring-offset-2':'')}>
            <Photo key={item.id+item.visibility} actor={actor} asset={item} style="size-full object-cover"/>
            {active&&<span className="absolute right-2 top-2 rounded-full bg-brand p-1 text-on-brand"><Check size={16}/></span>}
          </div>
          <div className="min-w-0 px-1"><p className="truncate text-sm font-medium">{title(item)}</p>
            <span className="flex items-center gap-1 text-xs text-ink-soft">{!item.url&&<Lock size={11}/>}{item.url?'Published':item.visibility==='private'?'Private':'Restricted'}{!item.managed?' · Shared':''}</span>
          </div>
        </button>
      })}
    </div>

    {data&&(data.last_page>1||page>1)&&<div className="flex items-center justify-center gap-4 text-sm">
      <button type="button" className={button} disabled={page<=1} aria-label="Previous page" onClick={()=>go(page-1)}><ChevronLeft size={18}/></button>
      {page} / {data.last_page}
      <button type="button" className={button} disabled={page>=data.last_page} aria-label="Next page" onClick={()=>go(page+1)}><ChevronRight size={18}/></button>
    </div>}
    {selected.length>0&&<div className="sticky bottom-0 flex flex-wrap items-center justify-between gap-2 rounded-2xl border border-edge bg-panel p-3">
      <button type="button" onClick={()=>inspect(selected[0].id)} className="flex items-center gap-2 text-sm">
        <Photo key={selected[0].id} asset={selected[0]} actor={actor} style="size-12 rounded-xl object-cover"/>Preview
      </button>
      <button type="button" className={primary} disabled={busy} onClick={confirm}>{busy?'Saving…':'Use '+selected.length+(multi?' selected':' photo')}</button>
    </div>}
    {id&&(destination?<Sheet label="Preview" close={()=>inspect('')}><Photo asset={selected[0]} actor={actor} style="h-[70dvh] w-full object-contain"/></Sheet>:
      <MediaDetails actor={actor} id={id} provider={provider} close={()=>inspect('')} changed={()=>{changes();after?.()}}/>)}
    {upload&&<Uploader actor={actor} destination={destination} close={()=>open(false)} done={ids=>{
      changes();filter('');type('');choose('');go(1);
      if(destination?.target==='timeline'){after?.();return}
      notify(ids.length+' uploaded.'+(destination?' Select the new photo below.':''));
    }}/>}
  </section>
}

export function MediaLibrary({actor='business'}:{actor?:Actor}){
  if(actor==='business')return <BusinessLibrary/>;
  return <Browser actor={actor}/>;
}
function BusinessLibrary(){
  const {providerId,locationId,activeProvider,activeLocation,refreshUser,providerAccessError,isLoading}=useRole();
  if(isLoading)return <p role="status">Loading business…</p>;
  if(!providerId||providerAccessError)return <p role="alert">Select an authorized business.</p>;
  return <div className="min-w-0 space-y-3 pb-28">
    {activeProvider?.locations?.length>1&&<p className="text-sm text-ink-soft">{activeLocation?.name||'All authorized locations'} · Use the workspace location switcher to change scope.</p>}
    <Browser key={providerId+locationId} actor="business" provider={providerId} location={locationId??undefined} after={()=>void refreshUser()}/>
  </div>;
}
export function MediaPicker({actor='business',label='Choose from library',after,pick,...d}:Destination & {actor?:Actor;label?:string;after?:()=>void;pick?:(ids:string[])=>void}){
  const [open,show]=useState(false);
  return <>
    <button type="button" className={button} onClick={()=>show(true)}><Images size={16}/>{label}</button>
    {open&&<Sheet wide label={d.target==='portfolio'?'Choose portfolio photos':'Choose a photo'} close={()=>show(false)}>
      <Browser actor={actor} destination={d} pick={pick} after={()=>{show(false);after?.()}}/>
    </Sheet>}
  </>;
}
export function PersonalPhotos(){
  const [open,show]=useState(false);
  return <><button type="button" className={button} onClick={()=>show(true)}><Images size={16}/>My photos</button>
    {open&&<Sheet label="Personal media" wide close={()=>show(false)}><MediaLibrary actor="customer"/></Sheet>}</>;
}
