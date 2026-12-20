'use client';

import { useState } from 'react';
import { BarChart, Bar, CartesianGrid, Cell, Line, LineChart, ResponsiveContainer, Tooltip, XAxis } from 'recharts';
import { CalendarDays } from 'lucide-react';
import { ResponsiveChoice } from '@/components/ui/WorkspaceSheets';

export type Point = {label:string; value:number; net?:number};
export const money = (value:number|null|undefined,currency?:string|null) =>
  value == null || !currency || !Number.isFinite(Number(value)) ? '—' :
    currency+' '+Number(value).toLocaleString(undefined,{maximumFractionDigits:2});
export function Empty({children = 'No activity recorded'}: {children?:React.ReactNode}) {
  return <p className="grid min-h-28 place-items-center text-center text-sm opacity-80">{children}</p>
}

export function Plot({points, currency, financial=false, lines=false, hero=false}: {
  points:Point[]; currency?:string|null; financial?:boolean; lines?:boolean; hero?:boolean;
}) {
  const ink = hero ? 'var(--kpi-chart, var(--on-brand))' : 'var(--kpi-chart, var(--brand))';
  const peak = Math.max(...points.map(p=>p.value));
  const axes = <>
    <CartesianGrid vertical={false} stroke={hero ? ink : 'var(--edge)'} strokeOpacity={hero ? .2 : .8} strokeDasharray="4 5"/>
    <XAxis dataKey="label" axisLine={false} tickLine={false} tickMargin={10} minTickGap={22}
      tick={{fill:hero ? ink : 'var(--ink-soft)',fontSize:11}} interval="preserveStartEnd"/>
    <Tooltip cursor={{fill:ink,fillOpacity:.08,stroke:ink,strokeOpacity:.3}}
      contentStyle={{background:'var(--panel)',color:'var(--ink)',border:'1px solid var(--edge)',borderRadius:14,fontSize:13}}
      itemStyle={{color:'var(--ink)'}} formatter={v=>financial ? money(Number(v),currency) : String(v)}/>
  </>;
  if (!points.some(p=>p.value || p.net)) return <Empty/>;
  return <div className="mt-4 h-40 min-w-0 md:h-52">
    <ResponsiveContainer width="100%" height="100%" minWidth={0}>
      {lines ? <LineChart data={points} margin={{top:8,left:15,right:15}}>
        {axes}
        <Line name="Gross" dataKey="value" stroke={ink} strokeDasharray="5 4" strokeWidth={2} dot={false}/>
        <Line name="Net" dataKey="net" stroke={ink} strokeWidth={3} dot={false}/>
      </LineChart> : <BarChart data={points} margin={{top:6}}>
        {axes}
        <Bar name={financial?'Gross':'Appointments'} dataKey="value" fill={ink} maxBarSize={40} radius={[5,5,5,5]}>
          {points.map((p,i)=><Cell key={i} fillOpacity={(hero ? i===points.length-1 : p.value===peak) ? 1 : .42}/>)}
        </Bar>
      </BarChart>}
    </ResponsiveContainer>
  </div>
}

export function Trend({rows,lines,currency}: {currency:string|null;rows:{date:string; revenue:number; net_revenue:number}[];lines:boolean}) {
  const [days,setDays]=useState('30');
  const points=rows.slice(-Number(days)).map(row=>({
    label:new Date(row.date+'T12:00:00').toLocaleDateString('en-GB',{day:'numeric',month:'short'}),
    value:row.revenue, net:row.net_revenue
  }));
  return <>
    <div className="mb-5 flex flex-wrap items-center justify-between gap-2 text-sm">
      <div className="relative flex min-h-11 items-center gap-3 rounded-2xl bg-on-brand/15 px-3 [&>button]:absolute [&>button]:inset-0 [&>button]:w-full [&>button]:justify-items-end [&>button]:pr-3 [&>button]:text-on-brand">
        <span className="pr-7" aria-hidden="true">Trend · {days} days</span>
        <ResponsiveChoice title="Revenue trend" value={days} change={setDays}
          options={['7','14','30'].map(value=>({value,label:'Last '+value+' days'}))}><CalendarDays size={18}/></ResponsiveChoice>
      </div>
      {points.length>0 && <span>{points[0].label} – {points[points.length-1].label}</span>}
    </div>
    <Plot points={points} currency={currency} financial lines={lines} hero/>
    {lines && <div className="flex gap-4 text-xs"><span>━ Net</span><span>┄ Gross</span></div>}
  </>
}

export type Entry = {name:string; amount:number; count:number};
export function Breakdown({entries,currency}: {entries:Entry[];currency:string|null}) {
  const total=entries.reduce((sum,e)=>sum+e.amount,0);
  if (!entries.length) return <Empty>No revenue breakdown available</Empty>;
  const ring=total>0 && entries.every(e=>e.amount>=0);
  const segments=entries.reduce<(Entry & {start:number;end:number;color:string})[]>((result,e,i)=>{
    const start=result[i-1]?.end ?? 0;
    const end=start+(ring ? e.amount/total*100 : 0);
    const color='color-mix(in srgb, var(--brand) '+(100-65*i/entries.length)+'%, var(--panel))';
    result.push({...e,color,start,end});
    return result;
  },[]);
  return <div className="flex flex-wrap items-center gap-5">
    {ring && <div aria-hidden className="grid aspect-square w-[36%] min-w-24 max-w-44 place-items-center rounded-full"
      style={{background:'conic-gradient('+segments.map(s=>s.color+' '+s.start+'% '+s.end+'%').join(',')+')'}}>
      <div className="grid aspect-square w-[74%] place-content-center rounded-full bg-panel text-center text-sm font-semibold md:text-xl">
        {Intl.NumberFormat('en',{notation:'compact'}).format(total)}<span className="text-xs font-normal text-ink-soft">{currency}</span>
      </div>
    </div>}
    <ul className="min-w-32 flex-1 space-y-3 text-sm">{segments.map((s,i)=><li key={i} className="flex items-center gap-2">
      {ring && <span className="size-2 shrink-0 rounded-full" style={{background:s.color}}/>}
      <span className="flex-1 break-words">{s.name}</span><strong>{ring ? (s.end-s.start).toFixed(1)+'%' : money(s.amount,currency)}</strong>
    </li>)}</ul>
  </div>
}
