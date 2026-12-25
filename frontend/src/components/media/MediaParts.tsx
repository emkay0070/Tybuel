'use client';
import {useEffect,useRef,useState,type ReactNode} from 'react';
import {createPortal} from 'react-dom';
import {X,Upload,ImageOff} from 'lucide-react';
import {MediaImage} from '@/components/ui/MediaImage';
import {Button} from '@/components/ui/button';
import {request,title,button,primary,message,type Actor,type Asset,type Destination} from './media';

export function Sheet({label,close,children,wide=false}:{label:string;close:()=>void;children:ReactNode;wide?:boolean}){
  const ref=useRef<HTMLDialogElement>(null);
  useEffect(()=>{
    const node=ref.current!;
    const last=document.activeElement;
    node.showModal();
    const previous=document.body.style.overflow;
    document.body.style.overflow='hidden';
    return ()=>{node.close();document.body.style.overflow=previous;if(last instanceof HTMLElement)last.focus()};
  },[]);
  return createPortal(<dialog ref={ref} aria-label={label} onCancel={e=>{e.preventDefault();close()}}
    className={'fixed inset-y-0 ml-auto mr-0 my-0 h-dvh max-h-dvh w-full overflow-y-auto overscroll-contain bg-canvas p-0 text-ink backdrop:bg-ink/35 '+(wide?'max-w-4xl':'max-w-lg')}>
    <div className="sticky top-0 z-10 flex items-center justify-between border-b border-edge bg-panel px-5 py-3">
      <h2 className="font-heading text-lg font-semibold">{label}</h2><button type="button" aria-label="Close" onClick={close} className={button}><X size={17}/></button>
    </div>
    <div className="p-4 pb-[calc(2rem+env(safe-area-inset-bottom))] sm:p-6">{children}</div>
  </dialog>,document.body);
}

/**
 * Confirmation built on the same modal dialog primitive as `Sheet`, so it stacks
 * above an already-open sheet instead of rendering behind it. Replaces every
 * native confirm() in the media flows.
 */
export function ConfirmSheet({title,description,confirmLabel,cancelLabel='Cancel',destructive=false,busy=false,onConfirm,close}:{title:string;description?:ReactNode;confirmLabel:string;cancelLabel?:string;destructive?:boolean;busy?:boolean;onConfirm:()=>void;close:()=>void}){
  return <Sheet label={title} close={close}>
    <div className="space-y-5">
      {description&&<div className="text-sm text-ink-soft">{description}</div>}
      <div className="flex flex-wrap justify-end gap-2">
        <Button type="button" variant="secondary" size="sm" onClick={close} disabled={busy}>{cancelLabel}</Button>
        <Button type="button" variant={destructive?'danger':'primary'} size="sm" onClick={onConfirm} disabled={busy}>{busy?'Working…':confirmLabel}</Button>
      </div>
    </div>
  </Sheet>;
}
function BlobPhoto({blob,alt,style}:{blob:Blob;alt:string;style:string}){
  const [url,set]=useState('');
  useEffect(()=>{
    const src=URL.createObjectURL(blob);
    const image=new Image();
    image.onload=()=>set(src);
    image.onerror=()=>set('');
    image.src=src;
    return ()=>{image.onload=image.onerror=null;URL.revokeObjectURL(src)};
  },[blob]);
  return <MediaImage src={url} alt={alt} className={style}/>;
}
export function Photo({asset,actor,style}:{asset:Asset;actor:Actor;style:string}){
  const ref=useRef<HTMLSpanElement>(null);
  const [blob,set]=useState<Blob|null>();
  const [publicRefused,setPublicRefused]=useState(false);
  const signedInPath=!asset.url||publicRefused;
  useEffect(()=>{setPublicRefused(false)},[asset.url]);
  useEffect(()=>{
    if(!signedInPath||!ref.current)return;
    const ctrl=new AbortController();
    const observer=new IntersectionObserver(([entry])=>{
      if(!entry.isIntersecting)return;
      observer.disconnect();
      request<Blob>(actor,'/media/'+asset.id+'/file',{responseType:'blob',signal:ctrl.signal})
        .then(b=>{if(!ctrl.signal.aborted)set(b)}).catch(()=>{if(!ctrl.signal.aborted)set(null)});
    });
    observer.observe(ref.current);
    return ()=>{observer.disconnect();ctrl.abort()};
  },[asset.id,signedInPath,actor]);
  if(asset.url&&!publicRefused)return <MediaImage src={asset.url} alt={title(asset)} loading="lazy" className={style} onFail={()=>setPublicRefused(true)}/>;
  if(blob)return <BlobPhoto blob={blob} alt={title(asset)} style={style}/>;
  return <span ref={ref} className={style+' grid place-items-center bg-panel-2'}>{blob===null?<ImageOff aria-label="Photo unavailable"/>:<span className="text-xs">Loading…</span>}</span>;
}
type Transfer={file:File;progress?:number;error?:string;done?:boolean};
export function Uploader({actor,destination,done,close}:{actor:Actor;destination?:Destination;done:(ids:string[])=>void;close:()=>void}){
  const [files,set]=useState<Transfer[]>([]);
  const [busy,working]=useState(false);
  const [publish,approve]=useState(false);
  const ctrl=useRef<AbortController|null>(null);
  useEffect(()=>()=>ctrl.current?.abort(),[]);
  const timeline=destination?.target==='timeline';
  const multiple=!destination||destination.target==='portfolio';
  function choose(list:FileList|null){
    if(!list||busy)return;
    set(Array.from(list).slice(0,multiple?20:1).map(file=>({file,error:!/^image\/(jpeg|png|gif|webp)$/.test(file.type)||file.size>10485760?'Choose a JPEG, PNG, GIF or WebP up to 10 MB.':undefined})));
  }
  async function upload(){
    working(true);
    const controller=new AbortController();
    ctrl.current=controller;
    const ids:string[]=[];let successes=0;
    for(const item of files){
      if(item.done||item.error||controller.signal.aborted)continue;
      const patch=(p:Partial<Transfer>)=>set(prev=>prev.map(x=>x.file===item.file?{...x,...p}:x));
      const data=new FormData();
      data.append(timeline?'photo':'file',item.file);
      if(timeline)data.append('type',destination?.slot||'before');
      else {data.append('directory','uploads');data.append('visibility','private');data.append('alt_text',item.file.name.slice(0,150))}
      try{
        const result=await request<{id:string}>(actor,timeline?'/portal/timeline/'+destination?.entity+'/photos':'/media/upload',{
          method:'POST',data,signal:controller.signal,onUploadProgress:e=>patch({progress:e.progress})
        });
        if(!timeline && destination){
          await request(actor,'/media/'+result.id+'/publication',{method:'PUT',data:{publish:true},signal:controller.signal});
        }
        if(!timeline)ids.push(result.id);
        successes++;patch({done:true});
      }catch(e){patch({error:message(e)})}
    }
    working(false);
    if(successes&&!controller.signal.aborted)done(ids);
  }

  return <Sheet label="Upload photos" close={()=>{ctrl.current?.abort();close()}}>
    <label className="flex cursor-pointer flex-col items-center gap-3 rounded-3xl border border-dashed border-edge bg-panel px-4 py-10 text-center focus-within:ring-2 focus-within:ring-brand" onDragOver={e=>e.preventDefault()} onDrop={e=>{e.preventDefault();choose(e.dataTransfer.files)}}>
      <Upload className="text-brand"/><strong>Choose {multiple?'photos':'a photo'} or drop here</strong>
      <span className="text-sm text-ink-soft">JPEG, PNG, GIF or WebP · 10 MB · 20 MP{multiple?' · up to 20 files':''}</span>
      <input type="file" className="sr-only" disabled={busy} accept="image/jpeg,image/png,image/gif,image/webp" multiple={multiple} onChange={e=>{choose(e.target.files);e.target.value=''}}/>
    </label>
    <div aria-live="polite">{files.map(({file,progress,error,done},i)=><div key={i+file.name+file.lastModified} className="mt-4 flex items-center gap-3">
      {!error&&<BlobPhoto blob={file} alt="" style="size-16 rounded-xl object-cover"/>}
      <div className="min-w-0 flex-1 text-sm"><div className="truncate">{file.name}</div>
        {error?<p role="alert">{error}</p>:done?'Uploaded':busy?<progress className="w-full accent-brand" aria-label="Transfer" value={progress} max={1}/>:null}
      </div>
    </div>)}</div>
    <div className="mt-6 text-sm text-ink-soft">{timeline?'This will replace the selected timeline photo privately.':destination?
      <label><input type="checkbox" checked={publish} onChange={e=>approve(e.target.checked)}/> Publish these photos before selection. I have permission to make them public. Cancelling selection keeps them published.</label>
      :'Uploads stay private until you choose to publish or share them.'}</div>
    <div className="mt-5 flex flex-wrap gap-2">
      {busy?<button type="button" className={button} onClick={()=>ctrl.current?.abort()}>Cancel transfer</button>:<>
        <button type="button" className={primary} disabled={!files.some(x=>!x.error&&!x.done)||!!(destination&&!timeline&&!publish)} onClick={upload}>{timeline?'Upload and replace':destination?'Upload and publish':'Upload'}</button>
        <button type="button" className={button} onClick={close}>Done</button></>}
    </div>
  </Sheet>;
}
