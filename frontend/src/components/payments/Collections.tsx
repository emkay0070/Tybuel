'use client';

import Link from 'next/link';
import {useState, useRef} from 'react';
import {useSearchParams, useRouter} from 'next/navigation';
import {useQuery, useQueryClient} from '@tanstack/react-query';
import {Check, ChevronRight, Receipt} from 'lucide-react';
import {apiClient} from '@/lib/api-client';
import {WorkspaceSheet, RoundedInput, ResponsiveChoice} from '@/components/ui/WorkspaceSheets';
import type {Method} from './channels';
import {money} from './records';

type Row = {
  id:string; date:string; time:string; name:string; service:string; location:string;
  total:number|null; paid:number|null; remaining:number|null; due:number|null; advance:number|null;
  currency:string; payment:string; status:string;
  history:{id:number;type:string;status:string;gross_amount:string;currency:string;paid_at:string|null}[];
};
type Props = {scopeKey:string;provider:string;location:string|null;slug:string;methods:Method[]};
type Result = {rows:Row[];totals:Record<string,number>};

export default function Collections(props:Props) {
  const router=useRouter();
  const target=useSearchParams().get('collect');
  const [selected,select]=useState<string>();
  const id=selected ?? (target && target!=='1'?target:undefined);
  const {provider,location,slug}=props;
  const [notice,setNotice]=useState('');
  const query=useQuery<Result>({
    queryKey:['transactions',provider,location,slug,props.scopeKey,'obligations',id],
    queryFn:()=>apiClient.bookingObligations(provider,location,id),
    enabled:!!target && !!provider,
  });
  const current=query.data?.rows.find(row=>row.id===id);
  const base='/'+slug+'/payments';
  const close=()=>{select(undefined);setNotice('');router.replace(base,{scroll:false})};
  return <>
    <button className="flex min-h-14 w-full items-center gap-3 rounded-2xl px-4 text-sm font-medium hover:bg-panel-2"
      onClick={()=>router.push(base+'?collect=1',{scroll:false})}>
      <Receipt size={18} className="text-brand-ink"/>Outstanding payments<ChevronRight size={17} className="ml-auto"/>
    </button>
    {target && <WorkspaceSheet title="Outstanding payments" close={close} footer={
      !id && !query.isPending && !query.isError && !query.data?.rows.length
        ? <button type="button" onClick={close} className="spatial-cta block w-full rounded-2xl py-3.5 text-center text-sm font-semibold">Back to payments</button>
        : undefined
    }>
      {notice && <p role="status" className="mb-3 text-sm text-ink">{notice}</p>}
      {query.isPending ? <p className="py-6 text-center text-sm text-ink-soft">Loading payments…</p> : query.isError ? <button className="py-6 text-sm text-bad underline" onClick={()=>query.refetch()}>Payments unavailable. Retry</button> :
      id ? <>
        <button className="mb-3 text-sm font-medium text-brand-ink" onClick={()=>{select(undefined);setNotice('');router.replace(base+'?collect=1',{scroll:false})}}>All obligations</button>
        {current ? <Payment key={id} {...props} row={current} notify={setNotice}/> : <p className="py-4 text-sm text-ink-soft">Booking unavailable in this location.</p>}
      </> : !query.data.rows.length ? (
        <div className="space-y-4 py-3 text-center">
          <div className="spatial-chip mx-auto grid size-14 place-items-center rounded-full">
            <Check size={24} className="text-brand-ink"/>
          </div>
          <div>
            <h3 className="text-lg font-semibold tracking-tight text-ink">You’re all caught up.</h3>
            <p className="mt-1 text-xs text-ink-soft">No outstanding payments to collect right now.</p>
          </div>
          <div className="spatial-recessed rounded-2xl p-4 text-left">
            <p className="text-xs text-ink-soft">Total outstanding</p>
            <p className="mt-1 text-2xl font-semibold tracking-tight tabular-nums text-ink">
              {Object.entries(query.data.totals).length
                ? Object.entries(query.data.totals).map(([code,value])=>money(value,code)).join(' · ')
                : '0'}
            </p>
          </div>
        </div>
      ) : <>
        <div className="spatial-recessed mb-3 rounded-2xl p-4">
          <p className="text-xs text-ink-soft">Total outstanding</p>
          {Object.entries(query.data.totals).map(([code,value])=><p key={code} className="mt-1 text-xl font-semibold tabular-nums text-ink">{money(value,code)}</p>)}
        </div>
        <div className="divide-y divide-[var(--spatial-divider)]">
          {query.data.rows.map(row=><button key={row.id} onClick={()=>select(row.id)} className="flex w-full items-center justify-between gap-2 py-3.5 text-left text-sm transition-colors hover:opacity-80">
            <span><strong className="font-medium text-ink">{row.name || 'Unnamed customer'}</strong><small className="block text-ink-soft">{row.date} {row.time} / {row.service} / {row.location}</small></span>
            <span className="text-right tabular-nums text-ink">{row.status==='review'?'Needs review':money(row.due,row.currency)}
              <small className="block text-brand-ink">{row.advance?'Advance ':''}{row.status.replace('_',' ')}</small></span>
          </button>)}
        </div>
      </>}
    </WorkspaceSheet>}
  </>;
}

function Payment({row,methods,provider,location,slug,notify}:Props & {row:Row;notify:(s:string)=>void}) {
  const client=useQueryClient();
  const options=methods.filter(m=>m.currency===row.currency && m.supports_in_person_payment);
  const [choice,setChoice]=useState('');
  const method=options.find(m=>String(m.id)===choice) ?? options[0];
  const [amount,setAmount]=useState(String(row.due ?? ''));
  const [busy,setBusy]=useState(false);
  const [message,setMessage]=useState('');
  const attempt=useRef({signature:'',key:''});
  const formatted=(n:number|null)=>money(n,row.currency);
  async function submit(request:boolean) {
    if (!method || busy) return;
    const signature=JSON.stringify([request,amount,method.id,row.due]);
    if (signature!==attempt.current.signature) attempt.current={signature,key:crypto.randomUUID()};
    setBusy(true);
    notify('');
    try {
      const result=await apiClient.collectBooking(provider,location,request,{booking_id:row.id,
        amount,currency:row.currency,payment_method_id:String(method.id),idempotency_key:attempt.current.key});
      if (request) {
        setMessage('Please pay '+money(result.amount,row.currency)+' in person via '+method.display_name+' for '+row.date+'. Reference '+result.provider_reference);
        notify('Request ready to share. No payment recorded.');
      } else {
        setMessage('');
        setAmount('');
        notify('Payment recorded.');
        await Promise.all(['transactions','operational-dashboard','bookings','analytics','intelligence'].map(key=>
          client.invalidateQueries({queryKey:[key]})));
      }
    } catch(error) {
      const problem=error as {response?:{data?:{message?:string}}};
      notify(problem.response?.data?.message || 'Could not confirm. Review payment history before retrying.');
      await client.invalidateQueries({queryKey:['transactions',provider]});
    } finally {setBusy(false)}
  }
  async function share(){
    try {
      if(navigator.share) await navigator.share({text:message});
      else {await navigator.clipboard.writeText(message);notify('Request copied.')}
    } catch {notify('You can copy the request below.')}
  }
  return <div className="space-y-3 text-sm">
    <section className="space-y-2 rounded-2xl bg-panel p-4">
      <h3 className="text-lg font-semibold">{row.name || 'Unnamed customer'}</h3>
      <Link className="block text-brand-ink" href={'/'+slug+'/bookings?appointment='+encodeURIComponent(row.id)}>{row.date} {row.time} / {row.service} / {row.location} &rarr;</Link>
      <p>{row.payment.replace('_',' ')} / {row.status.replace('_',' ')}</p>
      {Object.entries({Total:row.total,Paid:row.paid,Remaining:row.remaining,[row.advance?'Advance due now':'Due now']:row.due}).map(([label,value])=>
        <div className="flex justify-between" key={label}>{label}<strong>{formatted(value)}</strong></div>)}
    </section>
    {!!row.due && (method ? <form className="space-y-3 rounded-2xl bg-panel p-4" onSubmit={e=>{e.preventDefault();void submit(false)}}>
      <ResponsiveChoice title="In-person method" value={String(method.id)} options={options.map(m=>({label:m.display_name,value:String(m.id)}))} change={value=>{setChoice(value);setMessage('')}}/>
      <RoundedInput label={'Amount ('+row.currency+')'} required type="number" min="0.01" max={row.due} step="0.01" inputMode="decimal" value={amount} onChange={e=>{setAmount(e.target.value);setMessage('')}}/>
      <button disabled={busy} className="min-h-12 w-full rounded-2xl bg-brand font-semibold text-on-brand">Record received payment</button>
      <button disabled={busy} type="button" onClick={()=>submit(true)} className="min-h-11 w-full font-semibold text-brand-ink">Request in-person payment</button>
      {message && <><p>{message}</p><button type="button" className="text-brand-ink" onClick={share}>Share or copy request</button></>}
    </form> : <p>No matching in-person method configured.</p>)}
    <section className="space-y-2 rounded-2xl bg-panel p-4">
      <h3 className="font-semibold">Payment history</h3>
      {!row.history.length && <p>No recorded payments</p>}
      {row.history.map(t=><p key={t.id}>{t.paid_at?.slice(0,10)} {t.type} / {t.status} / {money(t.gross_amount,t.currency)}</p>)}
    </section>
  </div>;
}
