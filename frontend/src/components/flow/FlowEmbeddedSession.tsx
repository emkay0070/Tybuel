'use client';

import { useEffect } from 'react';
import { Clock3, Expand } from 'lucide-react';
import { deriveAtmosphere, deriveTiming, formatClock, type FlowSessionSnapshot } from './flow-state';
import { expectedDurationSeconds, useFlowSession } from './FlowSessionProvider';

export default function FlowEmbeddedSession({ value }: { value: FlowSessionSnapshot }) {
  const { session, now, bindSession, openFocus } = useFlowSession();
  useEffect(() => { bindSession(value); }, [bindSession, value]);

  const current = session?.serviceLineId === value.serviceLineId ? session : value;
  const expected = expectedDurationSeconds(current);
  const timing = deriveTiming(current.startedAt, expected / 60, now);
  const elapsed = timing.elapsedSeconds;
  const remaining = timing.remainingSeconds;
  const overtime = remaining < 0;
  const atmosphere = deriveAtmosphere('in_progress', timing);
  const accent: Record<string, string> = { harmony: '#55b9a5', approaching: '#d7a653', overtime: '#d38170' };
  const color = accent[atmosphere] || 'var(--color-brand)';
  const ratio = Math.max(0, Math.min(1, timing.progress));

  return <div className="mt-3 flex flex-wrap items-center gap-3 rounded-2xl border border-edge-soft bg-panel/75 px-3 py-2.5" style={{ '--flow-inline-accent': color } as React.CSSProperties} aria-label="Active FLOW session" data-atmosphere={atmosphere}>
    <span className="relative grid size-9 place-items-center rounded-full border border-[var(--flow-inline-accent)]/35 text-[var(--flow-inline-accent)]"><Clock3 size={16} aria-hidden /><span className="absolute -inset-1 rounded-full border border-current opacity-10" /></span>
    <div className="min-w-0 flex-1"><p className="text-[10px] font-semibold uppercase tracking-[0.16em] text-[var(--flow-inline-accent)]">FLOW · {timing.expectedSeconds <= 0 ? 'Estimate unavailable' : overtime ? 'Overtime' : atmosphere === 'approaching' ? 'Approaching finish' : 'In service'}</p><p className="font-mono text-sm font-semibold tabular-nums">{timing.expectedSeconds <= 0 ? '—:—' : overtime ? `+${formatClock(-remaining)}` : formatClock(remaining)} <span className="font-sans text-xs font-normal text-ink-soft">· {formatClock(elapsed)} elapsed</span></p></div>
    {timing.expectedSeconds > 0 && <span className="h-1.5 w-14 overflow-hidden rounded-full bg-ink/10" aria-hidden><span className="block h-full rounded-full bg-[var(--flow-inline-accent)] transition-[width] duration-700 motion-reduce:transition-none" style={{ width: `${ratio * 100}%` }} /></span>}
    <button type="button" onClick={openFocus} className="inline-flex min-h-9 items-center gap-1.5 rounded-xl border border-edge px-3 text-xs font-semibold hover:bg-panel-2"><Expand size={14} aria-hidden /> Focus</button>
  </div>;
}
