'use client';

import { useEffect, useRef } from 'react';
import { CalendarDays, Clock, MapPin, Phone, Scissors, UserRound, X } from 'lucide-react';
import CustomerIdentity from './CustomerIdentity';
import { civil, temporalLabel, type ClientIdentity } from './schedule';

interface Props {
  isOpen: boolean;
  onClose: () => void;
  booking: {
    customerName: string; customer?: ClientIdentity; date?: string; originalDate?: string;
    time: string; endTime: string; duration?: number; timezone?: string;
    service: string; staffName: string; phone: string; status: string; notes?: string;
    booked_price?: number | null; booked_currency?: string | null; location?: {name?: string};
    attention?: boolean; upcoming?: boolean; operational_state?: string;
    resolution?: { outcome?: string; reason_code?: string; notes?: string; follow_up_required?: boolean; follow_up_status?: string } | null;
  };
  onCheckIn?: () => void;
  onStartService?: () => void;
  onCompleteService?: () => void;
  onReschedule?: () => void;
  onCancel?: () => void;
  onAssignStaff?: () => void;
  onResolve?: () => void;
  onNoShow?: () => void;
  profileBase?: string;
  currentUserRole?: string;
  capabilities?: Record<string,boolean> | null;
}

export default function BookingDetailsDrawer(props: Props) {
  const { booking: b, isOpen, onClose, currentUserRole: role = '', capabilities } = props;
  const dialog = useRef<HTMLDialogElement>(null);
  useEffect(()=>{
    const node = dialog.current;
    if (!isOpen || !node) return;
    const trigger = document.activeElement;
    const html = document.documentElement;
    const previous = [html.style.overflow, document.body.style.overflow];
    const y = window.scrollY;
    node.showModal();
    html.style.overflow = document.body.style.overflow = 'hidden';
    return ()=>{
      node.close();
      [html.style.overflow, document.body.style.overflow] = previous;
      if (trigger instanceof HTMLElement && trigger.isConnected) trigger.focus({preventScroll:true});
      window.scrollTo({top:y,behavior:'instant'});
    };
  },[isOpen]);
  if (!isOpen) return null;

  const status = b.status;
  const timing = temporalLabel(b);
  const unattended = ['reserved','pending','pending_payment','confirmed'].includes(status);
  const arrived = ['arrived','waiting','checked_in'].includes(status);
  const serving = ['in_progress','in_service'].includes(status);
  const manage = capabilities?.manage_bookings ?? ['manager','owner','receptionist'].includes(role);
  const floor = capabilities?.operate_floor ?? ['manager','owner','receptionist','staff','employee'].includes(role);
  const decision = b.operational_state === 'needs_resolution' && !b.resolution?.outcome;
  const actions = [
    {label:'Resolve appointment', show:manage && decision, run:props.onResolve},
    {label:'Check in', show:floor && !decision && status==='confirmed', run:props.onCheckIn},
    {label:'Start service', show:floor && !decision && arrived, run:props.onStartService},
    {label:'Complete appointment', show:floor && serving, run:props.onCompleteService},
    {label:'Assign staff', show:manage && ['owner','manager'].includes(role) && (unattended || arrived) && b.staffName==='Unassigned', run:props.onAssignStaff},
    {label:'Reschedule', show:manage && !decision && unattended, run:props.onReschedule},
    {label:'Mark no-show', show:manage && !decision && b.attention && status==='confirmed', run:props.onNoShow, destructive:true},
    {label:'Cancel appointment', show:manage && !decision && (unattended || arrived), run:props.onCancel, destructive:true},
  ].filter(action=>action.show && action.run);
  const price = b.booked_price;
  const amount = price != null && Number.isFinite(price) && price >= 0 && b.booked_currency
    ? b.booked_currency+' '+price.toLocaleString('en-UG',{maximumFractionDigits:2}) : 'Unavailable';
  const phone = b.phone?.replace(/[^+0-9]/g,'');
  const date = b.originalDate ? civil(b.originalDate.slice(0,10)).toLocaleDateString('en-GB',{weekday:'long',day:'numeric',month:'long',year:'numeric'}) : b.date;
  const badge = status==='confirmed' ? 'bg-emerald-500/15' : ['cancelled','no_show'].includes(status) ? 'bg-bad/15' : status.startsWith('pending') ? 'bg-warn/15' : 'bg-brand/10';
  return <dialog ref={dialog} aria-labelledby="appointment-title" onCancel={e=>{e.preventDefault();onClose();}}
    onClick={e=>{if(e.target===e.currentTarget)onClose();}}
    className="fixed inset-y-0 right-0 left-auto m-0 h-dvh max-h-dvh w-full max-w-none overflow-hidden border-0 bg-panel p-0 text-ink shadow-2xl backdrop:bg-black/45 md:w-[464px]">
    <div className="flex h-full min-h-0 flex-col">
      <header className="shrink-0 border-b border-edge-soft bg-brand/5 px-4 pb-3 pt-[max(0.25rem,env(safe-area-inset-top))] sm:px-5">
        <div className="flex items-center justify-between">
          <h2 id="appointment-title" className="text-sm font-semibold">Appointment details</h2>
          <button type="button" aria-label="Close appointment details" className="grid size-11 place-items-center rounded-xl hover:bg-brand/10" onClick={onClose}><X size={19}/></button>
        </div>
        <CustomerIdentity client={b.customer} displayName={b.customerName} profileBase={props.profileBase}/>
        <div className="mt-2 flex flex-wrap gap-2 text-xs font-medium">
          <span className={'rounded-full px-2.5 py-1 capitalize '+badge}>{status.replaceAll('_',' ')}</span>
          {timing && <span className={'rounded-full px-2.5 py-1 '+(timing==='Past due'?'bg-bad/15':'bg-panel')}>{timing}</span>}
        </div>
      </header>
      <div tabIndex={0} aria-label="Appointment information" className="min-h-0 flex-1 space-y-4 overflow-y-auto overscroll-contain px-4 py-4 text-sm sm:px-5">
        <div className="space-y-3">
          <p className="flex items-center gap-3"><CalendarDays size={17}/>{date || 'Date unavailable'}</p>
          <p className="flex items-center gap-3"><Clock size={17}/>{b.time}{b.endTime && ' – '+b.endTime}{b.duration ? ' · '+b.duration+' min' : ''}</p>
          {b.timezone && <p className="pl-7 text-xs text-ink-soft">{b.timezone}</p>}
          <p className="flex items-center gap-3"><MapPin size={17}/>{b.location?.name || 'Location not recorded'}</p>
        </div>
        <div className="space-y-3 rounded-xl border border-edge-soft bg-panel-2 p-3">
          <p className="flex items-center gap-3 font-semibold"><Scissors size={17}/>{b.service}</p>
          <p className="flex items-center gap-3"><UserRound size={17}/>{b.staffName}</p>
          <p className="flex justify-between gap-2 border-t border-edge-soft pt-3">Booked price <strong>{amount}</strong></p>
        </div>
        <p className="flex justify-between gap-2">Booking source <span className="text-ink-soft">Not recorded</span></p>
        {phone && /^\+?\d{7,15}$/.test(phone) && !/^0+$/.test(phone) ?
          <a className="flex min-h-11 items-center gap-3 rounded-xl border border-edge px-3 font-medium" href={'tel:'+phone}><Phone size={16}/>Call {b.phone}</a> :
          <p className="text-ink-soft">Phone unavailable</p>}
        {b.notes && <section><h3 className="mb-1 font-semibold">Notes</h3><p className="whitespace-pre-wrap break-words text-ink-soft">{b.notes}</p></section>}
        {b.resolution?.outcome && <section><h3 className="font-semibold">Resolution</h3><p>{b.resolution.outcome.replaceAll('_',' ')} · {b.resolution.reason_code?.replaceAll('_',' ')}</p>
          <p className="break-words">{b.resolution.notes}</p>{b.resolution.follow_up_required && <p>Follow-up · {b.resolution.follow_up_status || 'Required'}</p>}</section>}
      </div>
      <footer className="grid max-h-[32dvh] shrink-0 grid-cols-2 gap-2 overflow-y-auto overscroll-contain border-t border-edge-soft px-4 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] empty:border-0 empty:pt-0">
        {actions.map((a,i)=><button key={a.label} onClick={a.run} className={'min-h-11 rounded-xl px-2 py-2 text-sm font-semibold only:col-span-2 '+(a.destructive?'border border-bad/30 bg-bad/5':i===0?'bg-brand text-on-brand':'border border-edge bg-panel')}>{a.label}</button>)}
      </footer>
    </div>
  </dialog>;
}
