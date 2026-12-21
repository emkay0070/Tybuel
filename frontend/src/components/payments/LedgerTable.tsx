import { useState } from 'react';
import { csv, details, matching, methodKey, methodName, money, type Transaction } from './records';
export type { Transaction } from './records';
import { Download, ReceiptText, Search, SlidersHorizontal } from 'lucide-react';
import { ResponsiveChoice } from '@/components/ui/WorkspaceSheets';

type Props={transactions:Transaction[];method?:string;loading?:boolean;error?:boolean;
  zone?:string; selection?:string; select?:(key:string)=>void; options?:{label:string;value:string}[];
  period?:string; range?:(dates?:{from:string;to:string})=>void};
export default function LedgerTable({transactions,method,loading,error,zone,selection='',select,options,period,range}:Props) {
  const [search,setSearch]=useState('');
  const [status,setStatus]=useState('');
  const [page,setPage]=useState(0);
  const statuses=Array.from(new Set(transactions.map(tx=>tx.status)));
  const methods=new Map(options?.map(x=>[x.value,x.label]));
  for(const tx of transactions) if(!methods.has(methodKey(tx))) methods.set(methodKey(tx),methodName(tx));
  if(selection && !methods.has(selection)) methods.set(selection,'Previous method');
  const matches=matching(transactions,selection,status,search);
  const last=Math.max(0,Math.ceil(matches.length/25)-1);
  const current=Math.min(last,page);
  const visible=matches.slice(current*25,current*25+25);
  const filtered=!!(search.trim() || status || selection);
  function download(){
    const url=URL.createObjectURL(new Blob([csv(matches)],{type:'text/csv;charset=utf-8'}));
    const link=document.createElement('a');
    link.href=url;
    link.download='transactions-'+(period || 'export')+'.csv';
    link.click();
    setTimeout(()=>URL.revokeObjectURL(url),1000);
  }
  return <section className="min-w-0 md:rounded-3xl md:bg-panel md:p-5">
    <div className="mb-3 flex flex-wrap items-center gap-2">
      <div className="mr-auto"><h2 className="text-lg font-semibold">Transactions</h2>
        {method && <p className="text-sm text-ink-soft">{method} · Today</p>}</div>
      <button type="button" disabled={loading || error || !matches.length} onClick={download} aria-label="Export all matching transactions as CSV" title="Export CSV" className="grid size-11 place-items-center text-ink-soft"><Download size={18}/></button>
      <div className="flex w-full gap-2 md:order-last md:w-auto">
        <label className="flex min-h-12 min-w-0 flex-1 items-center gap-2 rounded-2xl bg-panel px-4 focus-within:ring-2 focus-within:ring-brand md:bg-canvas">
          <Search size={17}/><input type="search" aria-label="Search transactions" placeholder="Search transactions" value={search} onChange={e=>{setSearch(e.target.value);setPage(0)}} className="min-w-0 flex-1 bg-transparent text-base outline-none"/>
        </label>
        <div className="grid place-items-center rounded-2xl bg-panel md:bg-canvas">
          <ResponsiveChoice title="Status" filterTitle="Filter transactions" value={status} change={v=>{setStatus(v);setPage(0)}}
            options={[{value:'',label:'All statuses'},...Array.from(new Set([...statuses,...(status?[status]:[])])).map(value=>({value,label:value.replaceAll('_',' ')}))]}>
            <SlidersHorizontal size={18}/></ResponsiveChoice>
        </div>
      </div>
    </div>
    {select && range && <div className="mb-3 space-y-2 text-sm">
      <div className="flex flex-wrap items-center gap-3">
        <ResponsiveChoice title="Payment method" value={selection} change={v=>{select(v);setPage(0)}} options={[{value:'',label:'All methods'},...Array.from(methods,([value,label])=>({value,label}))]}/>
        <details className="min-w-0">
          <summary className="cursor-pointer py-3 font-medium text-brand-ink">{period || 'Date range'}</summary>
          <form className="flex flex-wrap items-end gap-2" onSubmit={e=>{
            e.preventDefault();
            const data=new FormData(e.currentTarget);
            const from=String(data.get('from')),to=String(data.get('to'));
            if(from>to){e.currentTarget.querySelector('input[name=to]')?.setAttribute('min',from);e.currentTarget.reportValidity();return}
            range({from,to});setPage(0);
          }}>
            <label>From<input required type="date" name="from" onChange={e=>e.target.form?.querySelector('input[name=to]')?.setAttribute('min',e.target.value)} className="block rounded-xl bg-panel-2 p-2"/></label>
            <label>To<input required type="date" name="to" className="block rounded-xl bg-panel-2 p-2"/></label>
            <button className="min-h-11 rounded-xl bg-brand px-4 text-on-brand">Apply</button>
            <button type="reset" className="min-h-11 px-2" onClick={e=>{e.currentTarget.form?.querySelector('input[name=to]')?.removeAttribute('min');range();setPage(0)}}>Today</button>
          </form>
        </details>
      </div>
      {zone && <p className="text-xs text-ink-soft">{matches.length} records · {zone} · Paid date, otherwise created date</p>}
    </div>}
    {status && <button onClick={()=>setStatus('')} className="mb-2 rounded-full bg-brand/10 px-4 py-2 text-sm text-ink">{status} ×</button>}
    {loading || error || !visible.length ? <div role="status" className="grid justify-items-center gap-2 rounded-3xl bg-panel px-4 py-10 text-center">
      <ReceiptText className="text-brand-ink" size={24}/>
      <strong>{loading?'Loading transactions…':error?'Transactions unavailable':filtered?'No matching transactions':'No transactions yet'}</strong>
      {!loading && !error && (filtered?<button className="min-h-11 text-brand-ink" onClick={()=>{setSearch('');setStatus('');select?.('');setPage(0)}}>Clear filters</button>:<p className="text-sm text-ink-soft">Recorded payments will appear here.</p>)}
    </div> : <>
      <div className="divide-y divide-edge-soft rounded-3xl bg-panel px-4 md:hidden">
        {visible.map(tx=>{
          const row=details(tx,zone);
          return <details key={tx.id} className="py-4 text-sm">
            <summary className="flex cursor-pointer justify-between gap-2">
              <span className="min-w-0 break-words font-semibold">{row.customer}<span className="mt-1 block text-xs font-normal text-ink-soft">{row.date} · {tx.type}</span></span>
              <span className="text-right font-semibold">{row.gross}<span className="mt-1 block text-xs font-normal capitalize text-ink-soft">{tx.status} ▾</span></span>
            </summary>
            <div className="mt-3 space-y-1 break-words rounded-xl bg-canvas p-3 text-xs">
              <p>{tx.internal_reference} · {row.method}</p><p>Fees &amp; tax {row.fees} · Net {row.net}</p><p>{tx.notes}</p>
            </div>
          </details>
        })}
      </div>
      <div className="hidden overflow-x-auto md:block">
        <table className="w-full text-left text-sm">
          <thead className="text-ink-soft"><tr>{['Date / Ref','Customer / Details','Gross','Fees & tax','Net','Status'].map((label,i)=><th key={label} className={'p-3 font-medium '+(i>=2?'text-right':'')}>{label}</th>)}</tr></thead>
          <tbody>{visible.map(tx=>{
            const row=details(tx,zone);
            return <tr key={tx.id} className="border-t border-edge-soft align-top hover:bg-panel-2">
              <td className="p-3">{row.date}<div className="text-xs text-ink-soft">{tx.internal_reference}</div></td>
              <td className="p-3">{row.customer}<div className="text-xs text-ink-soft">{row.method} · {tx.type} {tx.notes}</div></td>
              <td className="p-3 text-right">{row.gross}</td>
              <td className="p-3 text-right">{row.fees}<div className="text-xs text-ink-soft">Gateway {money(tx.gateway_fee,tx.currency)} · Platform {money(tx.platform_fee,tx.currency)}</div></td>
              <td className="p-3 text-right font-semibold">{row.net}</td>
              <td className="p-3 text-right capitalize">{tx.status}</td>
            </tr>
          })}</tbody>
        </table>
      </div>
      {last>0 && <nav aria-label="Ledger pages" className="flex items-center justify-between py-3 text-sm">
        <button className="min-h-11 disabled:opacity-50" disabled={!current} onClick={()=>setPage(current-1)}>Previous</button>
        {current+1} / {last+1}
        <button className="min-h-11 disabled:opacity-50" disabled={current===last} onClick={()=>setPage(current+1)}>Next</button>
      </nav>}
    </>}
  </section>
}
