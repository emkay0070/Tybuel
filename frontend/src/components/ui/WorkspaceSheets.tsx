'use client';

import { useId, useLayoutEffect, useRef, useState, type ComponentProps, type ReactNode, type RefObject } from 'react';
import { ArrowLeft, CheckCircle2, ChevronDown, Circle, Copy, Link2, Share2, X } from 'lucide-react';
import { Input } from './input';
import { Button } from './button';

const field='min-h-12 w-full rounded-2xl bg-canvas px-4 text-base text-ink focus-visible:ring-2 focus-visible:ring-brand';
export function RoundedInput({label,...props}:ComponentProps<typeof Input>){
  const id=useId();
  return <div className="space-y-1.5">
    <label className="block text-xs font-medium text-ink-soft" htmlFor={id}>{label}</label>
    <Input {...props} id={id} className="spatial-recessed !rounded-2xl !shadow-none placeholder:text-ink-soft/70 focus-visible:!ring-2 focus-visible:!ring-brand/40"/>
  </div>;
}

type SheetProps={
  title:string; children:ReactNode; close:()=>void; footer?:ReactNode; full?:boolean;
  anchor?:RefObject<HTMLButtonElement|null>; extra?:ReactNode;
};

export function WorkspaceSheet({title,children,close,footer,full,anchor,extra}:SheetProps){
  const ref=useRef<HTMLDialogElement>(null);
  const box=useRef<HTMLDivElement>(null);
  const id=useId();
  useLayoutEffect(()=>{
    const dialog=ref.current!;
    const panel=box.current!;
    const old=document.body.style.overflow;
    document.body.style.overflow='hidden';
    dialog.showModal();
    const viewport=window.visualViewport;
    const fit=()=>{
      const h=viewport?.height??innerHeight;
      const y=viewport?.offsetTop??0;
      dialog.style.height=h+'px';
      dialog.style.top=y+'px';
      const trigger=anchor?.current;
      if(trigger&&innerWidth>=768){
        const rect=trigger.getBoundingClientRect();
        const width=Math.min(Math.max(300,rect.width),innerWidth-24);
        const below=h-rect.bottom+y-8;
        const above=rect.top-y-8;
        const up=above>below&&below<320;
        Object.assign(panel.style,{position:'absolute',width:width+'px',maxHeight:Math.min(h-24,Math.max(140,up?above:below))+'px',
          left:Math.max(12,Math.min(rect.left,innerWidth-width-12))+'px',
          top:up?'auto':Math.max(12,Math.min(h-152,rect.bottom-y+4))+'px',
          bottom:up?Math.max(12,Math.min(h-152,h-rect.top+y+4))+'px':'auto'});
      }else panel.removeAttribute('style');
      const current=document.activeElement;
      if(current instanceof HTMLInputElement&&dialog.contains(current))current.scrollIntoView({block:'nearest'});
    };
    fit();
    window.addEventListener('resize',fit);
    viewport?.addEventListener('resize',fit);
    viewport?.addEventListener('scroll',fit);
    return ()=>{
      viewport?.removeEventListener('scroll',fit);
      viewport?.removeEventListener('resize',fit);
      window.removeEventListener('resize',fit);
      document.body.style.overflow=old;
      dialog.close();
    };
  },[anchor]);
  return <dialog ref={ref} aria-labelledby={id} onCancel={e=>{e.preventDefault();close()}}
    onClick={e=>{if(e.target===e.currentTarget)close()}}
    className={'spatial-native-dialog fixed inset-x-0 bottom-auto m-0 w-full max-w-none max-h-none overflow-hidden border-0 bg-transparent p-0 text-ink open:flex open:justify-center md:open:items-center md:p-4 '+(full?'items-stretch ':'items-end ')+(anchor?'md:backdrop:bg-transparent md:backdrop:backdrop-blur-none':'')}>
    <div ref={box} className={'spatial-dialog flex w-full min-h-0 flex-col overflow-hidden md:rounded-[26px] '+(full?'h-full md:h-auto md:max-h-[88dvh] md:max-w-lg':'max-h-[88dvh] rounded-t-[28px] md:max-w-md')}>
      {!full&&<span className="mx-auto mt-2.5 h-1 w-10 shrink-0 rounded-full bg-ink-soft/20 md:hidden"/>}
      <header className={'flex shrink-0 items-center gap-2.5 px-5 py-3.5 '+(full?'pt-[max(.875rem,env(safe-area-inset-top))] border-b border-[var(--spatial-divider)]':'')}>
        {full&&<button type="button" aria-label="Back" onClick={close} className="grid size-9 place-items-center rounded-full text-ink-soft transition-colors hover:bg-[var(--spatial-surface-hover)] hover:text-ink"><ArrowLeft size={18}/></button>}
        <h2 id={id} className="flex-1 font-display text-lg font-semibold tracking-tight text-ink">{title}</h2>
        {extra}
        {!full&&<button type="button" aria-label="Close" className="grid size-9 place-items-center rounded-full text-ink-soft transition-colors hover:bg-[var(--spatial-surface-hover)] hover:text-ink" onClick={close}><X size={18}/></button>}
      </header>
      <div className={'min-h-0 overflow-y-auto overscroll-contain px-5 '+(full?'flex-1 py-4':'pb-[max(1.25rem,env(safe-area-inset-bottom))]')}>{children}</div>
      {footer&&<footer className="shrink-0 border-t border-[var(--spatial-divider)] px-5 pt-3.5 pb-[max(1rem,env(safe-area-inset-bottom))]">{footer}</footer>}
    </div>
  </dialog>;
}

type Choice={value:string;label:string;count?:number};
type ChoiceProps={title:string;value:string;options:Choice[];change:(value:string)=>void};
function Choices({title,value,options,change}:ChoiceProps){
  const group=useId();
  return <fieldset className="space-y-1">
    <legend className="mb-2 text-sm text-ink-soft">{title}</legend>
    {options.map(o=><label key={o.value} className={'flex min-h-12 cursor-pointer items-center gap-3 rounded-2xl px-3.5 py-2 text-sm transition-colors focus-within:ring-2 focus-within:ring-brand '+(value===o.value?'spatial-option-selected font-semibold':'hover:bg-[var(--spatial-surface-hover)]')}>
      <input className="sr-only" type="radio" name={group} checked={value===o.value} onChange={()=>change(o.value)}/>
      <span className="min-w-0 flex-1 break-words">{o.label}</span>{o.count}
      {value===o.value?<CheckCircle2 size={17} className="text-brand-ink"/>:<Circle size={17} className="text-ink-soft/40"/>}
    </label>)}
  </fieldset>;
}

export function ResponsiveChoice({title,value,options,change,filterTitle,children}:ChoiceProps&{filterTitle?:string;children?:ReactNode}){
  const [draft,setDraft]=useState<string|null>(null);
  const anchor=useRef<HTMLButtonElement>(null);
  const selected=options.find(o=>o.value===value)?.label;
  return <>
    <button ref={anchor} type="button" aria-haspopup="dialog" aria-expanded={draft!==null} aria-label={(filterTitle||title)+', '+selected}
      className={children?'grid size-11 shrink-0 place-items-center rounded-2xl text-brand-ink':field+' flex items-center justify-between gap-2 text-left'}
      onClick={()=>setDraft(value)}>{children||<><span className="truncate">{selected}</span><ChevronDown size={16}/></>}</button>
    {draft!==null&&<WorkspaceSheet title={filterTitle||title} anchor={anchor} close={()=>setDraft(null)}
      extra={filterTitle&&<button type="button" className="min-h-11 text-sm text-brand-ink" onClick={()=>setDraft(options[0].value)}>Reset</button>}
      footer={<Button size="lg" type="button" className="w-full" onClick={()=>{change(draft);setDraft(null)}}>{filterTitle?'Show results':'Done'}</Button>}>
      <Choices title={filterTitle?title:'Choose one'} options={options} value={draft} change={setDraft}/>
    </WorkspaceSheet>}
  </>;
}

export function ShareSheet({title,url,close}:{title:string;url:string;close:()=>void}){
  const [message,setMessage]=useState('');
  const link=useRef<HTMLInputElement>(null);
  async function copy(){
    try{await navigator.clipboard.writeText(url);setMessage('Link copied')}
    catch{link.current?.select();setMessage('Link selected. Use your device’s copy command.')}
  }
  async function share(){
    if(!navigator.share)return copy();
    try{await navigator.share({title,url})}
    catch(error){if(!(error instanceof Error&&error.name==='AbortError'))await copy()}
  }
  return <WorkspaceSheet title={title} close={close}>
    <div className="grid gap-3 text-center">
      <span className="mx-auto grid size-14 place-items-center rounded-full bg-brand/10 text-brand-ink"><Link2/></span>
      <p className="text-sm text-ink-soft">Share only with the intended recipient.</p>
      <div className="flex items-center rounded-2xl bg-canvas pl-3">
        <input ref={link} readOnly aria-label="Invitation link" value={url} onFocus={e=>e.target.select()} className="min-w-0 flex-1 truncate bg-transparent text-sm"/>
        <button type="button" className="grid size-12 place-items-center text-brand-ink" aria-label="Copy link" onClick={copy}><Copy size={17}/></button>
      </div>
      {message&&<p role="status" className="text-sm">{message}</p>}
      <Button size="lg" onClick={share}><Share2 size={17}/>{typeof navigator.share==='function'?'Share invitation':'Copy invitation link'}</Button>
      <Button variant="ghost" onClick={close}>Done</Button>
    </div>
  </WorkspaceSheet>;
}
