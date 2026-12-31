'use client';

import { useEffect, useRef } from 'react';
import { ArrowLeft, CalendarDays, ChevronRight, MapPin, Phone, Scissors } from 'lucide-react';
import { motion, useMotionValue, useTransform } from 'framer-motion';
import {money} from '@/components/payments/records';
import CustomerIdentity from './CustomerIdentity';
import { civil, temporalLabel, type ClientIdentity } from './schedule';

interface Props {
  isOpen: boolean;
  onClose: () => void;
  booking: {
    customerName: string; customer?: ClientIdentity; date?: string; originalDate?: string;
    time: string; endTime: string; duration?: number; timezone?: string;
    service_sessions?: import('./schedule').RawBooking['service_sessions'];
    sessions?: import('./schedule').RawBooking['sessions'];
    service: string; staffName: string; phone: string; status: string; notes?: string;
    id?: string; serviceId?: string; balance?: import('./schedule').RawBooking['balance'];
    booked_price?: number | null; booked_currency?: string | null; location?: {name?: string};
    attention?: boolean; upcoming?: boolean; operational_state?: string;
    resolution?: { outcome?: string; reason_code?: string; notes?: string; follow_up_required?: boolean; follow_up_status?: string } | null;
  };
  onCheckIn?: () => void;
  onStartService?: () => void;
  onCompleteService?: () => void;
  onEndServiceEarly?: () => void;
  onReschedule?: () => void;
  onCancel?: () => void;
  onAssignStaff?: () => void;
  onResolve?: () => void;
  onNoShow?: () => void;
  /** Opens the permanent, authorized booking record (Records experience). */
  onViewRecord?: () => void;
  profileBase?: string;
  paymentsBase?: string;
  currentUserRole?: string;
  capabilities?: Record<string,boolean> | null;
}

export default function BookingDetailsDrawer(props: Props) {
  const { booking: b, isOpen, onClose, currentUserRole: role = '', capabilities } = props;
  const offset = useMotionValue(0);
  const expanded = useTransform(offset,[0,50],[1,0]);
  const compact = useTransform(offset,[44,102],[0,1]);
  const hero = useTransform(offset,[24,96],[1,0]);
  const dialog = useRef<HTMLDialogElement>(null);
  useEffect(()=>{
    const node = dialog.current;
    if (!isOpen || !node) return;
    const trigger = document.activeElement;
    const html = document.documentElement;
    const previous = [html.style.overflow, document.body.style.overflow];
    const y = window.scrollY;
    offset.set(0);
    node.showModal();
    html.style.overflow = document.body.style.overflow = 'hidden';
    return ()=>{
      node.close();
      [html.style.overflow, document.body.style.overflow] = previous;
      if (trigger instanceof HTMLElement && trigger.isConnected) trigger.focus({preventScroll:true});
      window.scrollTo({top:y,behavior:'instant'});
    };
  },[isOpen,offset]);
  if (!isOpen) return null;

  const status = b.status;
  const timing = temporalLabel(b);
  const unattended = ['reserved','pending','pending_payment','confirmed'].includes(status);
  const arrived = ['arrived','waiting','checked_in'].includes(status);
  const serving = ['in_progress','in_service'].includes(status);
  const manage = capabilities?.manage_bookings ?? ['manager','owner','receptionist'].includes(role);
  const floor = capabilities?.operate_floor ?? ['manager','owner','receptionist','staff','employee'].includes(role);
  const decision = b.operational_state === 'needs_resolution' && !b.resolution?.outcome;
  const serviceLines = b.sessions?.length ? b.sessions : b.service_sessions ?? [];
  const multi = serviceLines.length > 1;
  const current = serviceLines.find(s => s.status === 'in_progress');
  const next = serviceLines.find(s => s.status === 'scheduled');
  const actions = [
    {label:'Resolve appointment', show:manage && decision, run:props.onResolve},
    {label:'Check in', show:floor && !decision && status==='confirmed', run:props.onCheckIn},
    {label:multi ? 'Start next service' : 'Start service', show:floor && !decision && (multi ? (arrived || serving) && next && !current : arrived && next && !current), run:props.onStartService},
    {label:'Complete service', show:floor && serving && !!current, run:props.onCompleteService},
    {label:'End service early', show:floor && serving && !!current, run:props.onEndServiceEarly, destructive:true},
    {label:b.staffName && b.staffName !== 'Unassigned' ? 'Change professional' : 'Assign professional', show:(capabilities?.assign_professional ?? ['owner','manager','receptionist'].includes(role)) && !decision && (unattended || arrived), run:props.onAssignStaff},
    {label:'Reschedule', show:manage && !decision && unattended, run:props.onReschedule},
    {label:'Mark no-show', show:manage && !decision && b.attention && status==='confirmed', run:props.onNoShow, destructive:true},
    {label:'Cancel appointment', show:manage && !decision && (unattended || arrived), run:props.onCancel, destructive:true},
  ].filter(action=>action.show && action.run);
  const price = b.booked_price;
  const amount = price != null && Number.isFinite(price) && price >= 0 && b.booked_currency
    ? b.booked_currency+' '+price.toLocaleString('en-UG',{maximumFractionDigits:2}) : 'Unavailable';
  const phone = b.phone?.replace(/[^+0-9]/g,'');
  const date = b.originalDate ? civil(b.originalDate.slice(0,10)).toLocaleDateString('en-GB',{weekday:'long',day:'numeric',month:'long',year:'numeric'}) : b.date;
  const primaryActions = actions.filter(action=>!action.destructive);
  const destructiveActions = actions.filter(action=>action.destructive);
  const surface = 'rounded-[22px] bg-panel p-4 sm:p-5';
  return <dialog ref={dialog} aria-labelledby="appointment-title" onCancel={e=>{e.preventDefault();onClose();}}
    onClick={e=>{if(e.target===e.currentTarget)onClose();}}
    className="fixed inset-y-0 right-0 left-auto m-0 h-dvh max-h-dvh w-full max-w-none overflow-hidden border-0 bg-canvas p-0 text-ink shadow-2xl backdrop:bg-black/45 md:w-[464px]">
    <div className="relative h-full">
      <header className="absolute inset-x-0 top-0 z-10 flex h-[calc(60px+env(safe-area-inset-top))] items-center gap-2 bg-brand px-3 pt-[env(safe-area-inset-top)] text-on-brand">
        <button type="button" aria-label="Close appointment details" className="grid size-11 shrink-0 place-items-center rounded-full hover:bg-on-brand/10" onClick={onClose}><ArrowLeft size={19}/></button>
        <div className="relative min-w-0 flex-1">
          <motion.h2 style={{opacity:expanded}} id="appointment-title" className="font-display text-base font-semibold">Appointment</motion.h2>
          <motion.div aria-hidden="true" style={{opacity:compact}} className="absolute inset-0 flex items-center justify-end gap-2 text-right">
            <strong className="truncate font-display">{b.customer?.name || b.customerName || 'Anonymous customer'}</strong>
            <span className="shrink-0 rounded-full bg-panel-2"><CustomerIdentity avatarOnly client={b.customer} displayName={b.customerName}/></span>
          </motion.div>
        </div>
      </header>
      <div tabIndex={0} aria-label="Appointment information" onScroll={e=>offset.set(e.currentTarget.scrollTop)}
        className="h-full overflow-y-auto overscroll-contain scroll-pt-[calc(60px+env(safe-area-inset-top))] pb-[max(1rem,env(safe-area-inset-bottom))]">
        <div className="rounded-b-[30px] bg-brand px-5 pb-4 pt-[calc(64px+env(safe-area-inset-top))] text-on-brand">
          <motion.div style={{opacity:hero}}>
        <div className="[&_h3]:text-xl [&_h3]:text-on-brand [&_p]:text-sm [&_p]:text-on-brand/90 [&_a]:text-on-brand [&_a]:decoration-on-brand/50 [&_div[aria-hidden=true]]:size-16 [&_div[aria-hidden=true]]:border-0 [&_div[aria-hidden=true]]:bg-panel-2 [&_div[aria-hidden=true]]:text-xl [&_div[aria-hidden=true]]:text-brand-ink">
          <CustomerIdentity client={b.customer} displayName={b.customerName} profileBase={props.profileBase}/>
        </div>
        <div className="mt-3 flex flex-wrap items-center gap-2 text-sm">
          <span className="rounded-full bg-panel px-2.5 py-1 text-xs font-medium capitalize text-ink">{status.replaceAll('_',' ')}</span>
          {timing && <span>· {timing}</span>}
        </div>
          </motion.div>
        </div>
        <div className="min-h-[calc(100dvh-60px-env(safe-area-inset-top))] space-y-3 break-words px-3.5 pt-4 text-sm sm:px-4">
        <section className={surface}>
          <h3 className="mb-4 font-display text-base font-semibold">Appointment schedule</h3>
          <div className="flex items-start gap-3">
            <CalendarDays size={17} className="mt-1 shrink-0 text-brand-ink"/>
            <div className="min-w-0">
              <p className="text-base font-medium">{date || 'Date unavailable'}</p>
              <p className="mt-1 text-ink-soft">{b.time}{b.endTime && ' – '+b.endTime}{b.duration ? ' · '+b.duration+' min' : ''}</p>
              {b.timezone && <p className="mt-1 text-xs text-ink-soft">{b.timezone}</p>}
            </div>
          </div>
          <p className="mt-4 flex items-center gap-3"><MapPin size={17} className="shrink-0 text-brand-ink"/>{b.location?.name || 'Location not recorded'}</p>
        </section>
        <section aria-label="Service and pricing" className={surface}>
          <div className="flex items-center gap-3">
            <span className="grid size-11 shrink-0 place-items-center rounded-2xl bg-brand/10 text-brand-ink"><Scissors size={19}/></span>
            <div className="min-w-0">
              <h3 className="font-display text-base font-semibold">{multi ? 'Services' : b.service}</h3>
              {b.service_sessions?.map(line => <div key={line.id} className="mt-2 text-sm">
                {line.name} <span className="text-ink-soft">{line.start} – {line.end} · {line.status.replaceAll('_',' ')}</span>
              </div>)}
              <p className="mt-1 text-ink-soft">{b.staffName}</p>
            </div>
          </div>
          <div className="mt-4 flex flex-wrap items-center justify-between gap-2 border-t border-edge-soft pt-4">
            <span className="text-ink-soft">Booked price</span><strong className="text-lg font-semibold tabular-nums">{amount}</strong>
          </div>
          {b.balance && b.balance.status!=='void' && <div className="mt-2 space-y-1 text-sm">
            {b.balance.remaining===null ? <p>Payment needs review</p> : <>
              <p>Paid {b.balance.currency} {b.balance.paid?.toLocaleString()} / Remaining {b.balance.currency} {b.balance.remaining.toLocaleString()}</p>
              <p className="text-ink-soft">{b.balance.status.replace('_',' ')} {!!b.balance.due && money(b.balance.due,b.balance.currency)}</p>
            </>}
            {props.paymentsBase && b.id && <a className="inline-block py-2 text-brand-ink" href={props.paymentsBase+'?collect='+encodeURIComponent(b.id)}>Review payments</a>}
          </div>}
        </section>
        <section aria-label="Customer contact" className={surface}>
          {phone && /^\+?\d{7,15}$/.test(phone) && !/^0+$/.test(phone) ?
            <a className="flex min-h-11 items-center gap-3 font-medium" href={'tel:'+phone}>
              <Phone size={17} className="shrink-0 text-brand-ink"/>
              <span>Call customer<span className="block text-xs font-normal text-ink-soft">{b.phone}</span></span>
              <ChevronRight size={17} className="ml-auto text-brand-ink"/>
            </a> : <p className="flex items-center gap-3 text-ink-soft"><Phone size={17}/>Phone unavailable</p>}
          <p className="mt-3 flex flex-wrap justify-between gap-2 border-t border-edge-soft pt-4"><span className="text-ink-soft">Booking source</span>Not recorded</p>
        </section>
        {b.notes && <section className={surface}><h3 className="mb-2 font-semibold">Notes</h3><p className="whitespace-pre-wrap text-ink-soft">{b.notes}</p></section>}
        {b.resolution?.outcome && <section className={surface}><h3 className="mb-2 font-semibold">Resolution</h3><p>{b.resolution.outcome.replaceAll('_',' ')} · {b.resolution.reason_code?.replaceAll('_',' ')}</p>
          <p className="whitespace-pre-wrap text-ink-soft">{b.resolution.notes}</p>{b.resolution.follow_up_required && <p>Follow-up · {b.resolution.follow_up_status || 'Required'}</p>}</section>}
        {props.onViewRecord && <button type="button" onClick={props.onViewRecord} className="min-h-12 w-full rounded-[22px] bg-panel px-4 text-sm font-semibold text-brand-ink hover:bg-panel-2">View full record</button>}
        {actions.length>0&&<footer className="rounded-[22px] bg-panel p-3">
        <div className="flex flex-wrap gap-2">
          {primaryActions.map((a,i)=><button key={a.label} onClick={a.run} className={'min-h-12 flex-1 basis-[42%] rounded-2xl px-2 py-2 text-sm font-semibold transition hover:brightness-95 '+(i===0?'bg-brand text-on-brand':'bg-brand/10 text-ink')}>{a.label}</button>)}
        </div>
        {destructiveActions.length>0&&<div className="flex flex-wrap justify-center gap-x-4">
          {destructiveActions.map(a=><button key={a.label} onClick={a.run} className="min-h-11 px-1 text-[13px] font-medium text-bad hover:underline">{a.label}</button>)}
        </div>}
        </footer>}
        </div>
      </div>
    </div>
  </dialog>;
}
