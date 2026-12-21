'use client';

import { KpiWatermark, type KpiTone } from '@/components/ui/KpiWatermark';
import { type LucideIcon, Users, Scissors, CalendarDays, CalendarCheck, CalendarPlus, CalendarX, Wallet, Receipt, UserCheck, UserMinus } from 'lucide-react';
import { ResponsiveChoice } from '@/components/ui/WorkspaceSheets';
import { useState, useEffect, type ReactNode } from 'react';
import { useParams, usePathname, useRouter } from 'next/navigation';
import Link from 'next/link';
import { ArrowUpRight } from 'lucide-react';
import { useQuery } from '@tanstack/react-query';
import { useRole } from '@/contexts/RoleContext';
import { apiClient } from '@/lib/api-client';
import { providerRoutes } from '@/lib/routes';
import { Breakdown, Empty, money, Plot, Trend, type Entry } from './ReportCharts';
import Loading from './loading';

type Attribution = {attributed:number;unattributed:number;items:{id:string;name:string;kind:string;revenue:number;sources:number}[]};
function breakdownRows(group?:Attribution):Entry[]{
  if(!group) return [];
  const rows=group.items.map(item=>({name:item.name+(item.kind==='service'?'':' ('+item.kind+')'),amount:item.revenue,count:item.sources}));
  if(group.unattributed!==0) rows.push({name:'Unattributed',amount:group.unattributed,count:0});
  return rows;
}
type Finance = {
  attribution?:{services:Attribution;performers:Attribution}|null;
  currency:string|null; availability:string; total_gross_revenue:number|null;total_net_revenue:number|null;
  today_gross_revenue:number|null;today_net_revenue:number|null;
  revenue_trend:{date:string;revenue:number;net_revenue:number}[];
};
type Data = {
  finance:Finance & {by_currency:Record<string,Finance>};
  total_bookings:number; total_revenue:number; total_gross_revenue:number; total_net_revenue:number;
  today_gross_revenue:number; today_net_revenue:number; today_bookings:number;
  status_counts:Record<string,number>;
  revenue_trend:{date:string;revenue:number;net_revenue:number}[];
  weekly_bookings:{day:string;bookings:number}[];
  bookings?:{customer_id?:string; time?:string}[];
  service_stats:{service_name:string;revenue:number;count:number}[];
  staff_stats:{staff_name:string;revenue:number;count:number}[];
  executive_summary?:string; insights?:{title:string;description:string;action_text?:string}[];
};
type Kind = 'overview'|'bookings'|'customers'|'staff'|'services'|'revenue';
const panel='min-w-0 rounded-3xl bg-panel p-5 md:p-6';
const hero='kpi-hero min-w-0 rounded-b-3xl bg-brand p-5 text-on-brand md:rounded-3xl md:p-7';
const pair='grid gap-4 lg:grid-cols-2';

function Section({title,href,children}:{title:string;href?:string;children:ReactNode}) {
  return <section className={panel}>
    <h2 className="mb-5 font-semibold md:text-lg">{href ?
      <Link className="flex items-center justify-between gap-2 hover:text-brand-ink" href={href}>{title}<ArrowUpRight size={18} className="text-brand-ink"/></Link> : title}</h2>
    {children}
  </section>
}
function Metric({label,value,icon,tone}:{label:string;value:ReactNode;icon?:LucideIcon;tone?:KpiTone}) {
  return <div data-kpi={tone} className={tone?"relative isolate min-w-0 rounded-2xl p-3":"relative isolate min-w-0"}>{icon && <KpiWatermark icon={icon}/>}<p className="text-sm opacity-85">{label}</p>
    <p className="mt-2 text-2xl font-semibold tracking-tight [overflow-wrap:anywhere] md:text-3xl">{value ?? '—'}</p></div>
}
function Rows({items}:{items:[string,ReactNode][]}) {
  return items.length ? <dl className="divide-y divide-edge-soft">{items.map(([name,value])=>
    <div key={name} className="flex flex-wrap justify-between gap-2 py-3 text-sm first:pt-0 last:pb-0">
      <dt className="capitalize text-ink-soft">{name.replaceAll('_',' ')}</dt><dd className="font-semibold">{value ?? '—'}</dd>
    </div>)}</dl> : <Empty/>
}
function Ranking({entries,currency}:{entries:Entry[];currency:string|null}) {
  const max=Math.max(...entries.map(e=>e.amount));
  if (!entries.length) return <Empty>No revenue breakdown available</Empty>;
  return <div className="space-y-4">{entries.map(({name,count,amount},i)=>
    <div key={i}>
      <div className="flex flex-wrap justify-between gap-2 text-sm"><span>{name}{count>0 && ` · ${count} ${count===1?'sale or booking':'sales or bookings'}`}</span><strong>{money(amount,currency)}</strong></div>
      {max>0 && amount>=0 && <div className="mt-2 h-2 rounded-full bg-brand/10"><div className="h-full rounded-full bg-brand" style={{width:amount/max*100+'%'}}/></div>}
    </div>)}</div>
}
function Clients({data}:{data:Data}) {
  const visits=new Map<string,number>();
  for (const {customer_id:id} of data.bookings ?? []) if(id) visits.set(id,(visits.get(id) ?? 0)+1);
  const counts=[...visits.values()];
  const vip=counts.filter(n=>n>=10).length;
  return <>
    <section className={hero}><Metric icon={Users} label="Unique clients" value={visits.size || '—'}/></section>
    {visits.size ? <div className={pair}>
      <Section title="Client summary"><Rows items={[
        ['Average spend',money(data.total_revenue==null ? null : data.total_revenue/visits.size,data.finance.currency)],['VIP members',vip]
      ]}/></Section>
      <Section title="Visits per client"><Rows items={[
        ['First visit',counts.filter(n=>n===1).length],['Second visit',counts.filter(n=>n===2).length],
        ['3–9 visits',counts.filter(n=>n>=3 && n<10).length],['10+ visits',vip]
      ]}/></Section>
    </div> : <Section title="Visits and retention"><Empty>Client visit data unavailable</Empty></Section>}
  </>
}

export default function Report({kind}:{kind:Kind}) {
  const [code,setCode]=useState('');
  const {slug}=useParams<{slug?:string}>();
  const pathname=usePathname();
  const router=useRouter();
  const {providerId,user,organizationId,activeProvider,providerSlug,locationId,activeLocation,providerAccessError,isLoading:pending}=useRole();
  const base=slug ? providerRoutes(providerSlug).analytics : '/analytics';
  const ready=!pending && !!user && !!providerId && !providerAccessError && (!slug || activeProvider?.slug?.toLowerCase()===slug.toLowerCase());
  useEffect(()=>{
    if (!pending && !user) router.push('/login?returnTo='+pathname);
  },[pending,user,router,pathname]);
  const {data,isLoading,refetch}=useQuery<Data>({
    queryKey:['analytics',organizationId,providerId,locationId,user?.id],
    queryFn:()=>apiClient.getAnalytics({provider_id:providerId,...(locationId ? {location_id:locationId} : {})}),
    enabled:ready,
  });
  if (isLoading || pending) return <Loading/>;
  if (!ready || !data) return <div className={panel}><Empty>Report unavailable</Empty>
    {ready && <button className="min-h-11 text-brand-ink" onClick={()=>refetch()}>Retry</button>}</div>;

  const groups=data.finance.by_currency;
  const codes=Object.keys(groups);
  const financial=groups[code] ?? groups[codes[0]] ?? data.finance;
  const currency=financial.currency;
  const services=breakdownRows(financial.attribution?.services);
  const selector=codes.length>1 && <ResponsiveChoice title="Currency" value={currency ?? ''} change={setCode}
    options={codes.map(value=>({value,label:value}))}><span>{currency} ▾</span></ResponsiveChoice>;
  const weekly=(data.weekly_bookings ?? []).map(b=>({label:b.day.slice(0,3),value:b.bookings}));
  const activity=activeLocation?.name ?? (locationId ? 'Selected location' : 'All locations');
  if (kind==='customers') return <Clients data={data}/>;
  if (kind==='services' || kind==='staff') {
    const team=kind==='staff';
    const group=team?financial.attribution?.performers:financial.attribution?.services;
    const entries=breakdownRows(group);
    return <>
      <section className={hero}>
        {selector}
        <Metric icon={team?Users:Scissors} label={team?'Revenue by performer':'Revenue by service'} value={money(financial.total_gross_revenue,currency)}/>
        <p className="mt-2 text-sm opacity-85">{activity} · All time</p>
        {group ? <div className="mt-4 grid grid-cols-2 gap-3 border-t border-current/20 pt-4">
          <Metric tone="primary" icon={UserCheck} label="Attributed" value={money(group.attributed,currency)}/>
          <Metric tone="neutral" icon={UserMinus} label="Unattributed" value={money(group.unattributed,currency)}/>
        </div> : <p role="status">Attribution unavailable</p>}
        {financial.availability==='unreconciled' && <p role="status">Receipts need reconciliation. Only posted revenue is included.</p>}
      </section>
      {group && <div className={pair}>
        <Section title={team?'Service performers':'Service totals'}><Ranking currency={currency} entries={entries}/></Section>
        <Section title="Revenue breakdown"><Breakdown currency={currency} entries={entries}/></Section>
      </div>}
    </>
  }
  const total=data.total_bookings;
  const cancelled=data.status_counts?.cancelled ?? 0;
  if (kind==='bookings') {
    const hours=new Map<number,number>();
    for (const {time} of data.bookings ?? []) {
      const hour=Number(time?.split(':')[0]);
      if (Number.isInteger(hour) && hour>=0 && hour<24) hours.set(hour,(hours.get(hour) ?? 0)+1);
    }
    return <>
      <section className={hero}><Metric label={'Appointments · '+activity+' · All time'} value={total}/>
        <Plot hero points={weekly}/></section>
      <div className={pair}>
        <Section title="Appointment performance"><Rows items={[
          ['New today',data.today_bookings],['Cancellation rate',total ? (cancelled/total*100).toFixed(1)+'%' : '—'],
          ...Object.entries(data.status_counts ?? {})
        ]}/></Section>
        <Section title="Bookings by hour">{hours.size ? <Plot points={[...hours].sort(([a],[b])=>a-b).map(([h,value])=>({label:h+':00',value}))}/> : <Empty>Hourly data unavailable</Empty>}</Section>
      </div>
    </>
  }
  const detail=kind==='revenue';
  return <>
    <div className="grid gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
      <section className={hero+(detail?'':' max-md:rounded-b-none')}>
        <p className="text-sm opacity-90">{detail?'Net':'Gross'} revenue · {activity} · All time</p>
        <h2 className="relative isolate mb-5 mt-2 text-on-brand text-[clamp(1.75rem,6vw,3.5rem)] font-semibold leading-tight tracking-tight [overflow-wrap:anywhere]">
          {money(detail ? financial.total_net_revenue : financial.total_gross_revenue,currency)}
        </h2>
        {selector}
        {financial.availability!=='available' && <p role="status" className="my-3 text-sm">
          {financial.availability==='unreconciled'?'Receipts need reconciliation. Only posted revenue is included.':
            financial.availability==='missing_account'?'Revenue account unavailable':'Revenue unavailable. Check journal integrity.'}</p>}
        <Trend currency={currency} rows={financial.revenue_trend ?? []} lines={detail}/>
      </section>
      {detail ? <Section title="Financial summary"><Rows items={[
        ['Gross revenue',money(financial.total_gross_revenue,currency)],['Net revenue',money(financial.total_net_revenue,currency)],
        ['Gross today',money(financial.today_gross_revenue,currency)],['Net today',money(financial.today_net_revenue,currency)]
      ]}/></Section> : <Link href={base+'/revenue'} className={panel+' grid grid-cols-2 items-center gap-y-5 divide-x divide-current/20 [&>*:first-child]:pr-4 [&>*:last-child]:pl-4 lg:divide-x-0 lg:divide-y lg:[&>*:first-child]:pr-0 lg:[&>*:first-child]:pb-4 lg:[&>*:last-child]:pl-0 max-md:-mt-4 max-md:rounded-t-none max-md:bg-brand max-md:text-on-brand max-md:border-t max-md:border-on-brand/20 lg:grid-cols-1 lg:content-center lg:gap-4'}>
        <Metric icon={Wallet} label="Net revenue · All time" value={money(financial.total_net_revenue,currency)}/>
        <Metric icon={Receipt} label="Gross today" value={money(financial.today_gross_revenue,currency)}/>
      </Link>}
    </div>
    {!detail && <Section title={'Business activity · '+activity} href={base+'/bookings'}>
      <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
        <Metric tone="primary" icon={CalendarDays} label="Appointments" value={total}/><Metric tone="success" icon={CalendarCheck} label="Completed" value={data.status_counts?.completed ?? 0}/>
        <Metric tone="information" icon={CalendarPlus} label="New today" value={data.today_bookings}/><Metric tone="negative" icon={CalendarX} label="Cancelled" value={cancelled}/>
      </div>
    </Section>}
    <div className={detail && !services.length ? "" : pair}>
      <Section title="Revenue by service" href={base+'/services'}>{financial.attribution?<Breakdown currency={currency} entries={services}/>:<Empty>Attribution unavailable</Empty>}</Section>
      {detail && !services.length ? null : detail ? <Section title="Service totals"><Ranking currency={currency} entries={services}/></Section> :
        <Section title="Appointment activity" href={base+'/bookings'}><Plot points={weekly}/></Section>}
    </div>
    {(data.executive_summary || !!data.insights?.length) && <details className={panel}>
      <summary className="cursor-pointer font-semibold">Business insights</summary>
      {data.executive_summary && <p className="mt-4 text-sm text-ink-soft">{data.executive_summary}</p>}
      {data.insights?.map((item,i)=><article className="mt-4 border-t border-edge-soft pt-4 text-sm" key={i}>
        <strong>{item.title}</strong><p className="mt-1 text-ink-soft">{item.description}</p>{item.action_text}
      </article>)}
    </details>}
  </>
}
