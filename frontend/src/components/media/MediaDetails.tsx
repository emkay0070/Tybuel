'use client';
import {useState} from 'react';
import {useQuery} from '@tanstack/react-query';
import {Eye,Trash2} from 'lucide-react';
import {ConfirmSheet,Photo,Sheet} from './MediaParts';
import {request,place,message,title,field,button,type Actor,type Detail,type Choice,type Target} from './media';

type Run=(action:()=>Promise<unknown>,note:string,exit?:boolean)=>Promise<void>;
type Pending={title:string;description?:string;confirmLabel:string;destructive?:boolean;action:()=>Promise<unknown>;note:string;exit?:boolean};
type Ask=(pending:Pending)=>void;

/** Business-facing names for ownership. Never surface raw owner_kind values. */
const ownerLabel=(kind:string,actor:Actor)=>kind==='organization'?'Owned by your business'
  :kind==='specialist'?'Owned by your professional account'
  :kind==='customer'?(actor==='customer'?'Owned by you':'Owned by the customer')
  :kind==='platform'?'Owned by TYBUEL':'Ownership not resolved';

/** Target-specific wording for the "Use photo" action. */
const targetLabel:Record<string,string>={
  gallery:'gallery',logo:'business logo',cover:'business cover',service:'service photo',
  staff:'team photo',background:'business background',testimonial:'testimonial',
  portrait:'profile photo',portfolio:'portfolio photo',craft:'service photo',timeline:'timeline photo',
};

const visibilityLabel=(item:Detail,actor:Actor)=>item.url?'Published — anyone with the link can view'
  :item.visibility==='authenticated'?'Restricted — signed-in people can view'
  :actor==='customer'?'Private — only you can view':'Private — only your business can view';

function Lookup({actor,path,kind,choose}:{actor:Actor;path:string;kind:string;choose:(id:string)=>void}){
  const [q,set]=useState('');
  const [term,search]=useState('');
  const recipients=path.endsWith('recipients');
  const query=useQuery({queryKey:['media-search',path,kind,term,actor],gcTime:0,retry:false,
    enabled:!recipients||term.length>=2,
    queryFn:({signal})=>request<Choice[]>(actor,path,{params:{q:term,kind},signal})});
  return <div className="space-y-2">
    <div className="flex gap-2"><input className={field+' flex-1'} placeholder={'Find '+kind} aria-label={'Search '+kind} value={q} onChange={e=>set(e.target.value)} onKeyDown={e=>{if(e.key==='Enter'){e.preventDefault();choose('');search(q.trim())}}}/>
    <button type="button" className={button} disabled={recipients&&q.trim().length<2} onClick={()=>{choose('');search(q.trim())}}>Find</button></div>
    {query.isFetching?'Searching…':query.error?message(query.error):query.data?.length===0?'No matches':null}
    <select key={term} className={field+' w-full'} aria-label={'Choose '+kind} defaultValue="" onChange={e=>choose(e.target.value)}>
      <option value="">Choose {kind}</option>
      {query.data?.map(row=><option key={row.id} value={row.id}>{row.name} {row.slug||row.handle}</option>)}
    </select>
  </div>;
}

function Share({actor,item,run,ask}:{actor:Actor;item:Detail;run:Run;ask:Ask}){
  const [kind,setKind]=useState('specialist');
  const [id,set]=useState('');
  const [permission,permit]=useState('read');
  const path='/media/'+item.id;
  return <section className="space-y-3 border-t border-edge pt-4">
    <h3 className="font-semibold">Sharing</h3>
    {item.grants.map((g,i)=><div className="flex flex-wrap items-center justify-between gap-2" key={i}>
      <span>{g.name} · {g.permission==='assign'?'Can reuse':'Can view'}</span>
      {item.can_share&&<button type="button" className={button} onClick={()=>{
        ask({title:'Revoke access?',destructive:true,confirmLabel:'Revoke access',
          description:`${g.name} will lose access to this photo. Any placements that depend on this share are removed; the photo itself stays in your library.`,
          note:'Access revoked.',
          action:()=>request(actor,path+'/share',{method:'PUT',data:{...g,revoke:true}})});
      }}>Revoke</button>}
    </div>)}
    {!item.grants.length&&<p className="text-ink-soft">Not shared</p>}
    {item.can_share&&<details><summary className="cursor-pointer py-2 text-brand-ink">Share with someone</summary>
      <div className="space-y-3">
        <p>Sharing does not transfer ownership. Changing reuse to view removes dependent placements.</p>
        <select aria-label="Recipient type" className={field} value={kind} onChange={e=>{setKind(e.target.value);set('')}}><option value="specialist">Specialist</option><option value="provider">Business</option></select>
        <Lookup key={kind} actor={actor} path={path+'/recipients'} kind={kind} choose={set}/>
        <select className={field} aria-label="Access" value={permission} onChange={e=>permit(e.target.value)}><option value="read">View only</option>
          {item.url&&item.owner_kind!=='customer'&&<option value="assign">View and reuse</option>}</select>
        <button type="button" className={button} disabled={!id} onClick={()=>run(()=>request(actor,path+'/share',{method:'PUT',data:{recipient_kind:kind,recipient_id:id,permission}}),'Sharing updated.')}>Save access</button>
      </div>
    </details>}
  </section>
}

function Reuse({item,actor,provider,run,ask}:{item:Detail;actor:Actor;provider?:string;run:Run;ask:Ask}){
  const [target,set]=useState<Target>(actor==='specialist'?'portrait':'gallery');
  const [id,choose]=useState('');
  const lookup=['service','staff','testimonial','background'].includes(target);
  const entity=lookup?id:provider;
  const allowed=actor==='specialist'?['portrait','portfolio'].filter(k=>item.purpose==='image'||k===item.purpose):['gallery','logo','cover','service','staff','background','testimonial'];
  const effective=allowed.includes(target)?target:allowed[0] as Target;
  const check=useQuery({queryKey:['media-check',item.id,effective,entity,actor],gcTime:0,retry:false,
    enabled:!!effective&&(!lookup||!!entity),
    queryFn:({signal})=>request<{total:number}>(actor,'/media/choices',{params:{target:effective,entity,asset:item.id},signal})});
  if(!effective)return null;
  const wording=targetLabel[effective]??effective;
  const label=effective==='gallery'||effective==='portfolio'?`Add to ${wording}`:`Use as ${wording}`;
  return <details className="border-t border-edge pt-4"><summary className="cursor-pointer font-semibold">Use photo</summary>
    <div className="mt-3 space-y-3">
      <select className={field+' w-full'} aria-label="Destination" value={effective} onChange={e=>{set(e.target.value as Target);choose('')}}>
        {allowed.map(key=><option key={key} value={key}>{targetLabel[key]??key}</option>)}
      </select>
      {lookup&&<Lookup key={target} actor={actor} path="/media/targets" kind={target} choose={choose}/>}
      {check.error||check.data?.total===0?<p className="text-ink-soft">Unavailable for this destination.</p>:null}
      <button type="button" className={button} disabled={!check.data?.total} onClick={()=>{
        ask({title:label+'?',confirmLabel:label,
          description:'The photo it replaces stays in your library — nothing is deleted.',
          note:'Placement saved.',
          action:()=>place(actor,{target:effective,entity},[item.id])});
      }}>{label}</button>
    </div>
  </details>
}

export function MediaDetails({actor,id,provider,close,changed}:{actor:Actor;id:string;provider?:string;close:()=>void;changed:()=>void}){
  const [large,zoom]=useState(false);
  const [busy,start]=useState(false);
  const [notice,notify]=useState('');
  const [name,rename]=useState<string>();
  const [pending,confirm]=useState<Pending|null>(null);
  const path='/media/'+id;
  const info=useQuery({queryKey:['media-info',actor,provider,id],retry:false,gcTime:0,refetchInterval:30000,
    queryFn:({signal})=>request<Detail>(actor,path,{signal})});
  const item=info.error?undefined:info.data;
  const run:Run=async(action,note,exit)=>{
    start(true);notify('');
    try{
      await action();changed();notify(note);
      if(exit)close();else await info.refetch();
    }catch(err){notify(message(err));await info.refetch()}finally{start(false)}
  };
  const ask:Ask=p=>confirm(p);
  const accept=async()=>{
    if(!pending)return;
    const chosen=pending;confirm(null);
    await run(chosen.action,chosen.note,chosen.exit);
  };

  return <Sheet label="Photo details" close={close}>
    {!item?<p role="status">{info.error?message(info.error):'Loading photo…'}</p>:
      <fieldset disabled={busy} className="min-w-0 space-y-5 text-sm">
        <button type="button" className="relative block w-full overflow-hidden rounded-3xl bg-panel-2" aria-label="View larger" onClick={()=>zoom(true)}>
          <Photo key={item.id+item.visibility} asset={item} actor={actor} style="h-64 w-full object-contain"/>
          <Eye className="absolute bottom-3 right-3 rounded-full bg-panel p-2" size={36}/>
        </button>
        {large&&<Sheet label="Preview" wide close={()=>zoom(false)}><Photo actor={actor} asset={item} style="h-[75dvh] w-full object-contain"/></Sheet>}
        <div><h3 className="break-words text-xl font-semibold">{title(item)}</h3>
          <p className="mt-1 text-ink-soft">{[item.mime_type?.split('/')[1]?.toUpperCase(),item.width&&item.height?item.width+' × '+item.height:null,item.size?Math.ceil(item.size/1024)+' KB':null,item.created_at?new Date(item.created_at).toLocaleDateString(undefined,{year:'numeric',month:'long',day:'numeric'}):null].filter(Boolean).join(' · ')}</p>
        </div>
        {item.managed&&<div className="flex gap-2">
          <input aria-label="Photo name" className={field+' flex-1'} maxLength={150} value={name??item.alt_text??''} onChange={e=>rename(e.target.value)}/>
          <button type="button" className={button} disabled={!name?.trim()} onClick={()=>run(()=>request(actor,path,{method:'PATCH',data:{alt_text:name}}),'Name saved.')}>Rename</button>
        </div>}
        <div className="rounded-2xl bg-panel p-4 space-y-1">
          <p className="font-medium">{ownerLabel(item.owner_kind,actor)}</p>
          <p className="text-ink-soft">{item.managed?'Managed by you':'Shared with you'}{item.uploaded_by_you?' · Uploaded by you':''}</p>
          <p className="text-ink-soft">{visibilityLabel(item,actor)}{!item.managed?' · Owner controls publication':''}</p>
          {item.can_publish&&<button type="button" className={button+' mt-3'} onClick={()=>{
            const consent=item.owner_kind==='customer'&&!item.url;
            ask({
              title:item.url?'Withdraw public access?':'Publish this photo?',
              confirmLabel:item.url?'Unpublish':consent?'Consent and publish':'Publish',
              destructive:!!item.url,
              description:item.url
                ?'Anyone with the link will stop seeing it, and reuse granted to others is withdrawn. Placements that depend on it fall back until you publish again.'
                :consent
                  ?'You consent to making this personal photo publicly accessible to anyone with its link.'
                  :'Make this photo available to anyone with its link. You can withdraw this at any time.',
              note:'Publication updated.',
              action:()=>request(actor,path+'/publication',{method:'PUT',data:{publish:!item.url,...(consent?{consent:true}:{})}}),
            });
          }}>{item.url?'Unpublish':item.owner_kind==='customer'?'Consent and publish':'Publish'}</button>}
        </div>
        <section>
          <h3 className="font-semibold">{item.usages.length?`Used in ${item.usages.length} ${item.usages.length===1?'place':'places'}`:'Not currently in use'}</h3>
          {!item.usages.length&&<p className="mt-1 text-ink-soft">{item.in_use?'Used outside this view':'Nothing depends on this photo right now'}</p>}
          {item.usages.map((use,i)=><div key={i} className="flex flex-wrap items-center justify-between gap-2 border-b border-edge py-3">
            <div className="min-w-0 break-words">{use.title}<p className="text-xs text-ink-soft">{use.title===use.label?'':use.label+' · '}{use.slot?.replaceAll('_',' ')}</p></div>
            {use.target&&<button type="button" className={button} onClick={()=>{
              ask({title:'Remove this placement?',destructive:true,confirmLabel:'Remove placement',
                description:'Only the placement is removed. The photo stays in your library and keeps any other uses it has.',
                note:'Unlinked.',
                action:()=>place(actor,use,[id],true)});
            }}>Unlink</button>}
          </div>)}
        </section>
        {item.url&&['business','specialist'].includes(actor)&&item.owner_kind!=='customer'&&item.purpose!=='profile'&&<Reuse actor={actor} item={item} provider={provider} run={run} ask={ask}/>}
        <Share key={item.visibility} actor={actor} item={item} run={run} ask={ask}/>
        {item.can_delete&&<div className="space-y-2 border-t border-edge pt-4">
          <button type="button" className={button} disabled={item.in_use} onClick={()=>{
            ask({title:'Delete this photo?',destructive:true,confirmLabel:'Delete photo',
              description:'The file and any shares are removed for good. This cannot be undone.',
              note:'Deleted',exit:true,
              action:()=>request(actor,path,{method:'DELETE'})});
          }}><Trash2 size={16}/>Delete photo</button>
          {item.in_use&&<p className="text-ink-soft">This photo is still in use, so deletion is blocked. Remove the placements listed above first — nothing is deleted while it is used.</p>}
        </div>}
      </fieldset>}
    <p role="status" className="sticky bottom-0 mt-3 rounded-xl bg-panel text-sm">{busy?'Saving…':notice}</p>
    {pending&&<ConfirmSheet title={pending.title} description={pending.description} confirmLabel={pending.confirmLabel}
      destructive={pending.destructive} busy={busy} close={()=>confirm(null)} onConfirm={()=>void accept()}/>}
  </Sheet>;
}
