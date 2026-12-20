'use client';

import './schedule-card.css';
import { useQueries } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';
import { civil, dates, temporalLabel, forDay, hhmm, layout, minuteOf, type Appointment, type Mode, type Person } from './schedule';

export function tone(b: Appointment) {
  if (b.attention || ['cancelled','no_show','rejected'].includes(b.status)) return 'border-l-bad bg-bad/10';
  if (b.active) return 'border-l-brand bg-brand/10';
  if (b.status === 'confirmed') return 'border-l-emerald-500 bg-emerald-500/10';
  if (b.status === 'completed') return 'border-l-edge bg-panel-2';
  return 'border-l-warn bg-warn/10';
}
export const stateLabel = (b: Appointment) => ((b.upcoming ? '' : temporalLabel(b)) || b.status.replaceAll('_',' '));
export const summary = (b: Appointment) => [b.date, b.time, b.endTime, b.customerName, b.service, b.staffName, stateLabel(b)].filter(Boolean).join(' · ');

export function Agenda({ rows, open }: { rows: Appointment[]; open: (b: Appointment) => void }) {
  if (!rows.length) return <p className="rounded-2xl border border-dashed border-edge p-7 text-center text-sm text-ink-soft">No matching appointments on this day.</p>;
  return <div className="divide-y divide-edge-soft">
    {rows.map(b => <button key={b.id} onClick={() => open(b)} className="grid w-full grid-cols-[3rem_minmax(0,1fr)] gap-2 py-2 text-left sm:grid-cols-[4rem_minmax(0,1fr)]">
      <span className="pt-3 text-sm font-semibold tabular-nums">{hhmm(b.start)}</span>
      <span className={'min-w-0 rounded-xl border border-edge-soft border-l-[3px] p-3 hover:border-brand ' + tone(b)}>
        <span className="flex flex-wrap items-center justify-between gap-1"><strong className="break-words text-sm">{b.customerName}</strong><span className="rounded-full bg-panel px-2 py-1 text-xs capitalize">{stateLabel(b)}</span></span>
        <span className="mt-1 block break-words text-sm">{b.service} · {b.staffName}</span>
        {b.balance && b.balance.remaining!==null && <span className="mt-1 block text-xs text-ink-soft">
          {b.balance.payment.replace('_',' ')} / {b.balance.currency} {b.balance.remaining.toLocaleString()} remaining / {b.balance.status.replace('_',' ')}
        </span>}
        <span className="mt-1 block text-xs text-ink-soft">{b.time}{b.endTime && ' – '+b.endTime} {b.location?.name && ' · '+b.location.name}</span>
      </span>
    </button>)}
  </div>;
}

interface Props {
  mode: Mode; day: string; today: string; now: number; rows: Appointment[]; team: Person[];
  provider: string; location: string | null; staff: string;
  select: (date: string) => void; open: (b: Appointment) => void;
  create: (date: string) => void; move: (b: Appointment, date: string, time: string) => void;
}
type Hours = {open_time?: string; close_time?: string; is_closed?: boolean; break_start?:string; break_end?:string};
export default function ScheduleGrid({mode, day, today, now, rows, team, provider, location, staff, select, open, create, move}: Props) {
  const keys = dates(day,mode);
  const timeline = mode !== 'month' && mode !== 'agenda';
  const queries = useQueries({queries: (timeline ? keys : []).map(date => ({
    queryKey: ['schedule-hours',provider,location,date,staff],
    queryFn: (): Promise<Hours> => apiClient.get('/v1/bookings/schedule-hours', {date, location_id: location || undefined,
      specialist_id: team.find(p => p.id === staff)?.specialist_id}),
    staleTime: 60000, retry: false,
  }))});
  const selected = forDay(rows,day);
  const drag = (b: Appointment) => ({draggable:true, onDragStart:(e: React.DragEvent) => e.dataTransfer.setData('text/plain',b.id)});
  function drop(e: React.DragEvent, date: string, time?: string) {
    e.preventDefault();
    const b = rows.find(row => row.id === e.dataTransfer.getData('text/plain'));
    if (b) move(b,date,time || hhmm(b.start));
  }
  if (mode === 'agenda') return <Agenda rows={selected} open={open}/>;
  if (mode === 'month') return <>
    <div className="grid grid-cols-7 overflow-hidden rounded-2xl border border-edge bg-edge-soft gap-px">
      {'SMTWTFS'.split('').map((d,i) => <span key={i} className="bg-panel-2 py-2 text-center text-xs font-medium text-ink-soft">{d}</span>)}
      {keys.map(key => {
        const items = forDay(rows,key);
        return <div key={key} className={'min-w-0 p-0.5 md:p-1 md:min-h-24 '+(key===day?'bg-brand/10':key.slice(0,7)===day.slice(0,7)?'bg-panel':'bg-panel-2')}
          onDragOver={e=>e.preventDefault()} onDrop={e=>drop(e,key)}>
          <button aria-pressed={key===day} aria-label={key+', '+items.length+' appointments'} onClick={()=>select(key)}
            className="flex min-h-11 w-full flex-col items-center justify-center gap-0.5 md:min-h-8 md:flex-row md:justify-between">
            <span className={'grid size-7 place-items-center rounded-full text-xs font-semibold '+(key===day?'bg-brand text-on-brand':key===today?'ring-1 ring-brand':'')}>{Number(key.slice(-2))}</span>
            <span className="h-3 text-[10px] font-semibold leading-3">{items.length || ''}</span>
          </button>
          {items.slice(0,2).map(b=><button key={b.id} {...drag(b)} title={summary(b)} onClick={()=>open(b)} className={'mt-1 hidden w-full truncate rounded border-l-2 p-1 text-left text-xs md:block '+tone(b)}>{hhmm(b.start)} {b.customerName}</button>)}
        </div>;
      })}
    </div>
    <h3 className="mt-4 text-sm font-semibold">{civil(day).toLocaleDateString('en-US',{weekday:'long',month:'short',day:'numeric'})} · {selected.length}</h3>
    <Agenda rows={selected} open={open}/>
  </>;
  const columns = mode === 'day' ? team.map(p=>({key:p.id,date:day,title:p.name,items:selected.filter(b=>b.staffId===p.id),hours:queries[0]?.data}))
    : keys.map((date,i)=>({key:date,date,title:civil(date).toLocaleDateString('en-US',{weekday:'short',day:'numeric'}),items:forDay(rows,date),hours:queries[i]?.data}));
  const items = columns.flatMap(c=>c.items);
  const first = Math.floor(Math.min(...columns.map(c=>minuteOf(c.hours?.open_time) ?? 8), ...items.map(b=>b.start), keys.includes(today)?now:1440)/60)*60;
  const last = Math.ceil(Math.max(...columns.map(c=>minuteOf(c.hours?.close_time) ?? 1200), ...items.map(b=>b.start+(b.duration||15)),keys.includes(today)?now+1:0)/60)*60;
  const ticks = Array.from({length:(last-first)/30},(_,i)=>first+i*30);
  const scale = 2;
  return <div className="overflow-x-auto rounded-2xl border border-edge bg-panel">
    <div className="grid" style={{gridTemplateColumns:'50px repeat('+columns.length+', minmax(146px,1fr))'}}>
      <div className="sticky left-0 z-10 bg-panel">
        <div className="grid h-16 place-items-center border-b border-edge text-[11px] text-ink-soft">Time</div>
        {ticks.map(t=><div key={t} style={{height:30*scale}} className="pr-1 pt-1 text-right text-[11px] tabular-nums text-ink-soft">{t%60===0 && hhmm(t)}</div>)}
      </div>
      {columns.map(c=>{
        const start = minuteOf(c.hours?.open_time), end = minuteOf(c.hours?.close_time);
        const closed = c.hours?.is_closed;
        const pause = minuteOf(c.hours?.break_start), resume = minuteOf(c.hours?.break_end);
        return <div key={c.key} className="min-w-0 border-l border-edge-soft">
          <button onClick={()=>select(c.date)} className={'flex h-16 w-full flex-col justify-center border-b border-edge px-2 text-left '+(c.date===day?'bg-brand/5':'')}>
            <span className="w-full truncate text-sm font-semibold" title={c.title}>{c.title}</span>
            <span className="text-[11px] text-ink-soft">{closed?'Closed':start!==null && end!==null ? hhmm(start)+' – '+hhmm(end):'Hours unavailable'}</span>
          </button>
          <div className="relative" style={{height:(last-first)*scale}}>
            {ticks.map(t=>{
              const outside = closed || (pause!==null && resume!==null && t>=pause && t<resume) || t>=1440 || (start!==null && end!==null && (start<end ? t<start || t>=end : t<start && t>=end));
              return <button key={t} type="button" tabIndex={-1} aria-label={'New booking '+c.date+' '+hhmm(t)} disabled={!!outside}
                onClick={()=>create(c.date)} onDragOver={e=>e.preventDefault()} onDrop={e=>drop(e,c.date,hhmm(t))}
                style={{height:30*scale}} className={'block w-full border-b border-edge-soft '+(t%60?'':'border-dashed ')+(outside?'bg-panel-2':'hover:bg-brand/10')}/>;
            })}
            {layout(c.items).map(({booking:b,lane,lanes})=><button key={b.id} {...drag(b)} onClick={()=>open(b)} title={summary(b)} aria-label={summary(b)}
              style={{top:(b.start-first)*scale,height:(b.duration||15)*scale,left:(lane*100/lanes)+'%',width:(100/lanes)+'%'}}
              className="absolute overflow-hidden rounded-md bg-panel text-left text-xs shadow-sm focus-visible:z-10 focus-visible:ring-2 focus-visible:ring-brand hover:ring-1 hover:ring-brand [container-type:size]">
              <span className={'schedule-card block h-full overflow-hidden rounded-md border-l-[3px] '+tone(b)}>
                <strong className="block truncate">{hhmm(b.start)} · {b.customerName}</strong>
                <span className="block truncate">{b.service}</span>
                <span className="block truncate text-ink-soft">{b.staffName} · {b.duration || '—'} min</span>
                <span className="block truncate capitalize">{stateLabel(b)}</span>
              </span>
            </button>)}
            {c.date===today && <div aria-label="Current time" className="pointer-events-none absolute inset-x-0 border-t-2 border-brand" style={{top:(now-first)*scale}}/>}
          </div>
        </div>;
      })}
    </div>
  </div>;
}
