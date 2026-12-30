'use client';

import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import { usePathname, useRouter } from 'next/navigation';
import { useQueryClient } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';
import FlowFocusExperience from './FlowFocusExperience';
import { deriveAtmosphere, deriveTiming, formatClock, type FlowActor, type FlowPresentation, type FlowSessionSnapshot } from './flow-state';

type FlowSessionContextValue = {
  session: FlowSessionSnapshot | null;
  presentation: FlowPresentation;
  now: number;
  syncing: boolean;
  syncError: string | null;
  outcomeActualEndAt: string | null;
  outcomeReason: string | null;
  bindSession: (snapshot: FlowSessionSnapshot) => void;
  openFocus: () => void;
  minimize: () => void;
  returnEmbedded: () => void;
  complete: () => Promise<void>;
  endEarly: (reason: string) => Promise<void>;
  revise: (minutes: number, reason?: string) => Promise<void>;
  returnToWorkspace: () => void;
};

const FlowSessionContext = createContext<FlowSessionContextValue | null>(null);

type SessionApiLine = {
  id: string | number;
  session_status?: string | null;
  status?: string | null;
  started_at?: string | null;
  start_time?: string | null;
  end_time?: string | null;
  expected_finish_at?: string | null;
  estimate_revised?: boolean;
  estimate_revised_at?: string | null;
  queue_projection?: { original_start?: string | null; original_finish?: string | null } | null;
};
type SessionApiBooking = {
  sessions?: SessionApiLine[];
  booking_services?: SessionApiLine[];
  bookingServices?: SessionApiLine[];
};

const readToken = (actor: FlowActor): string | null => {
  if (typeof window === 'undefined') return null;
  return localStorage.getItem(actor === 'specialist' ? 'specialist_auth_token' : 'auth_token');
};

function expectedDurationSeconds(session: FlowSessionSnapshot): number {
  const started = new Date(session.startedAt).getTime();
  const expected = session.expectedFinishAt ? new Date(session.expectedFinishAt).getTime() : NaN;
  if (Number.isFinite(started) && Number.isFinite(expected) && expected > started) return Math.floor((expected - started) / 1000);
  const originalStart = session.originalStartAt ? new Date(session.originalStartAt).getTime() : NaN;
  const originalFinish = session.originalFinishAt ? new Date(session.originalFinishAt).getTime() : NaN;
  return Number.isFinite(originalStart) && Number.isFinite(originalFinish) && originalFinish > originalStart
    ? Math.floor((originalFinish - originalStart) / 1000)
    : 0;
}

function bookedDurationSeconds(session: FlowSessionSnapshot): number {
  if (Number.isFinite(session.bookedDurationSeconds) && (session.bookedDurationSeconds ?? 0) > 0) {
    return Math.floor(session.bookedDurationSeconds!);
  }
  const start = session.originalStartAt ? new Date(session.originalStartAt).getTime() : NaN;
  const finish = session.originalFinishAt ? new Date(session.originalFinishAt).getTime() : NaN;
  return Number.isFinite(start) && Number.isFinite(finish) && finish > start ? Math.floor((finish - start) / 1000) : 0;
}

function findLine(booking: SessionApiBooking | undefined, lineId: string): SessionApiLine | null {
  const lines = booking?.sessions ?? booking?.booking_services ?? booking?.bookingServices ?? [];
  return lines.find(line => String(line.id) === String(lineId)) ?? null;
}

export function FlowSessionProvider({ children }: { children: React.ReactNode }) {
  const pathname = usePathname();
  const router = useRouter();
  const queryClient = useQueryClient();
  const [session, setSession] = useState<FlowSessionSnapshot | null>(null);
  const [presentation, setPresentation] = useState<FlowPresentation>('embedded');
  const [now, setNow] = useState(() => Date.now());
  const [syncing, setSyncing] = useState(false);
  const [syncError, setSyncError] = useState<string | null>(null);
  const [outcome, setOutcome] = useState<'completed' | 'ended_early' | null>(null);
  const [outcomeActualEndAt, setOutcomeActualEndAt] = useState<string | null>(null);
  const [outcomeReason, setOutcomeReason] = useState<string | null>(null);
  const identityRef = useRef<string | null>(null);
  const sessionRef = useRef<FlowSessionSnapshot | null>(null);
  const outcomeTimerRef = useRef<number | null>(null);

  useEffect(() => { sessionRef.current = session; }, [session]);

  const bindSession = useCallback((snapshot: FlowSessionSnapshot) => {
    const token = readToken(snapshot.actor);
    if (!token || !snapshot.startedAt || !snapshot.serviceLineId) return;
    if (identityRef.current && identityRef.current !== token) {
      setSession(null);
      setPresentation('embedded');
      setOutcome(null);
      setOutcomeActualEndAt(null);
      setOutcomeReason(null);
    }
    identityRef.current = token;
    setSession(current => current?.serviceLineId === snapshot.serviceLineId && current.actor === snapshot.actor
      ? (Object.keys(snapshot) as Array<keyof FlowSessionSnapshot>).every(key => current[key] === snapshot[key])
        ? current
        : { ...current, ...snapshot, originPath: current.originPath }
      : snapshot);
    setSyncError(null);
  }, []);

  const clear = useCallback(() => {
    sessionRef.current = null;
    setSession(null);
    setPresentation('embedded');
    setOutcome(null);
    setOutcomeActualEndAt(null);
    setOutcomeReason(null);
    setSyncError(null);
    if (outcomeTimerRef.current !== null) {
      window.clearTimeout(outcomeTimerRef.current);
      outcomeTimerRef.current = null;
    }
  }, []);

  const sync = useCallback(async () => {
    const current = sessionRef.current;
    if (!current) return;
    if (!identityRef.current || readToken(current.actor) !== identityRef.current) {
      clear();
      identityRef.current = null;
      return;
    }
    setSyncing(true);
    try {
      let booking: SessionApiBooking | undefined;
      if (current.actor === 'specialist') {
        const data = await apiClient.get('/v1/specialist-portal/bookings?scope=today') as { bookings?: Array<SessionApiBooking & { id: string | number }> };
        booking = data.bookings?.find(row => String(row.id) === String(current.bookingId));
      } else {
        booking = await apiClient.getBooking(current.bookingId) as SessionApiBooking;
      }
      const line = findLine(booking, current.serviceLineId);
      if (!line || (line.session_status ?? line.status) !== 'in_progress' || !line.started_at) {
        clear();
        return;
      }
      setSession(previous => previous ? {
        ...previous,
        startedAt: line.started_at ?? previous.startedAt,
        originalStartAt: line.queue_projection?.original_start ?? line.start_time ?? previous.originalStartAt,
        originalFinishAt: line.queue_projection?.original_finish ?? line.end_time ?? previous.originalFinishAt,
        bookedDurationSeconds: line.queue_projection?.original_start && line.queue_projection?.original_finish
          ? (new Date(line.queue_projection.original_finish).getTime() - new Date(line.queue_projection.original_start).getTime()) / 1000
          : previous.bookedDurationSeconds,
        expectedFinishAt: line.expected_finish_at ?? previous.expectedFinishAt,
        estimateRevisedAt: line.estimate_revised_at ?? previous.estimateRevisedAt,
        estimateRevised: Boolean(line.estimate_revised ?? previous.estimateRevised),
      } : previous);
      setSyncError(null);
    } catch (error) {
      const status = (error as { response?: { status?: number } })?.response?.status;
      if (status === 401 || status === 403 || status === 404) clear();
      else setSyncError('Connection interrupted. Session timing is shown from the last confirmed server update.');
    } finally {
      setSyncing(false);
    }
  }, [clear]);

  useEffect(() => {
    if (!session) return;
    const tick = () => setNow(Date.now());
    tick();
    const clock = window.setInterval(tick, 1000);
    const server = window.setInterval(() => void sync(), 20000);
    const onVisible = () => { if (document.visibilityState === 'visible') { tick(); void sync(); } };
    document.addEventListener('visibilitychange', onVisible);
    return () => {
      window.clearInterval(clock);
      window.clearInterval(server);
      document.removeEventListener('visibilitychange', onVisible);
    };
  }, [session, sync]);

  useEffect(() => {
    if (!session) return;
    const checkIdentity = () => {
      if (readToken(session.actor) !== identityRef.current) {
        identityRef.current = null;
        clear();
      }
    };
    const interval = window.setInterval(checkIdentity, 1000);
    window.addEventListener('storage', checkIdentity);
    return () => { window.clearInterval(interval); window.removeEventListener('storage', checkIdentity); };
  }, [session, clear]);

  const requireSession = useCallback(() => {
    const current = sessionRef.current;
    if (!current) throw new Error('There is no active service session.');
    if (readToken(current.actor) !== identityRef.current) {
      clear();
      throw new Error('Your workspace session changed. Open the active service again.');
    }
    return current;
  }, [clear]);

  const finish = useCallback(async (earlyReason?: string) => {
    const current = requireSession();
    setSyncError(null);
    try {
      let confirmed: { actual_end_at?: string | null; booking_service?: { actual_end_at?: string | null } } | undefined;
      if (current.actor === 'specialist') {
        confirmed = await apiClient.post(`/v1/specialist-portal/sessions/${current.serviceLineId}/${earlyReason ? 'end-early' : 'complete'}`, earlyReason ? { reason: earlyReason } : {});
      } else {
        confirmed = await apiClient.post(`/v1/bookings/${current.bookingId}/services/${current.serviceLineId}/${earlyReason ? 'end-early' : 'complete'}`, earlyReason ? { reason: earlyReason } : {});
      }
      setOutcome(earlyReason ? 'ended_early' : 'completed');
      setOutcomeActualEndAt(confirmed?.booking_service?.actual_end_at ?? confirmed?.actual_end_at ?? null);
      setOutcomeReason(earlyReason ?? null);
      void queryClient.invalidateQueries();
      outcomeTimerRef.current = window.setTimeout(() => {
        const origin = current.originPath;
        clear();
        router.replace(origin);
      }, earlyReason ? 3600 : 4800);
    } catch (error) {
      const message = (error as { response?: { data?: { message?: string } }; message?: string })?.response?.data?.message
        ?? (error as { message?: string })?.message
        ?? 'The server did not confirm that action. The service remains active.';
      setSyncError(message);
      throw error;
    }
  }, [clear, queryClient, requireSession, router]);

  const complete = useCallback(() => finish(), [finish]);
  const endEarly = useCallback(async (reason: string) => {
    if (reason.trim().length < 3) throw new Error('Enter a reason of at least three characters.');
    await finish(reason.trim());
  }, [finish]);

  const revise = useCallback(async (minutes: number, reason = 'Updated from FLOW session view.') => {
    const current = requireSession();
    if (!Number.isInteger(minutes) || minutes < 1 || minutes > 480) throw new Error('Choose between 1 and 480 minutes.');
    const path = current.actor === 'specialist'
      ? `/v1/specialist-portal/sessions/${current.serviceLineId}/expected-finish`
      : `/v1/bookings/${current.bookingId}/services/${current.serviceLineId}/expected-finish`;
    const response = await apiClient.post(path, { add_minutes: minutes, reason });
    const line = response?.booking_service ?? response;
    const expectedFinishAt = line?.expected_finish_at;
    if (expectedFinishAt) setSession(previous => previous ? { ...previous, expectedFinishAt, estimateRevised: true } : previous);
    await sync();
  }, [requireSession, sync]);

  const returnToWorkspace = useCallback(() => {
    const origin = sessionRef.current?.originPath;
    clear();
    if (origin) router.replace(origin);
  }, [clear, router]);

  const availableHere = !!session && pathname.startsWith(session.workspaceRoot);

  useEffect(() => {
    if (presentation !== 'focus') return;
    const onKeyDown = (event: KeyboardEvent) => { if (event.key === 'Escape') setPresentation('floating'); };
    window.addEventListener('keydown', onKeyDown);
    return () => window.removeEventListener('keydown', onKeyDown);
  }, [presentation]);
  const value = useMemo<FlowSessionContextValue>(() => ({
    session, presentation, now, syncing, syncError, outcomeActualEndAt, outcomeReason, bindSession,
    openFocus: () => { if (session) { setOutcome(null); setOutcomeActualEndAt(null); setOutcomeReason(null); setPresentation('focus'); } },
    minimize: () => setPresentation('floating'),
    returnEmbedded: () => setPresentation('embedded'),
    complete, endEarly, revise, returnToWorkspace,
  }), [session, presentation, now, syncing, syncError, outcomeActualEndAt, outcomeReason, bindSession, complete, endEarly, revise, returnToWorkspace]);

  const expected = session ? expectedDurationSeconds(session) : 0;
  const timing = session ? deriveTiming(session.startedAt, expected / 60, now) : null;
  const elapsed = timing?.elapsedSeconds ?? 0;
  const remaining = timing?.remainingSeconds ?? 0;
  const overtime = timing?.hasOvertime ?? false;
  const atmosphere = timing ? deriveAtmosphere('in_progress', timing) : 'stillness';
  const atmosphereAccent = atmosphere === 'overtime' ? '#d38170' : atmosphere === 'approaching' ? '#d7a653' : '#55b9a5';
  const progress = Math.max(0, Math.min(1, timing?.progress ?? 0));

  return <FlowSessionContext.Provider value={value}>
    {children}
    {session && availableHere && presentation === 'floating' && !outcome && (
      <div className="fixed bottom-[max(1rem,env(safe-area-inset-bottom))] right-[max(1rem,env(safe-area-inset-right))] z-[90] w-[min(22rem,calc(100vw-2rem))] rounded-2xl border border-white/20 bg-panel/90 p-4 text-ink shadow-2xl backdrop-blur-2xl" style={{ '--flow-accent': atmosphereAccent } as React.CSSProperties} data-atmosphere={atmosphere}>
        <div className="flex items-start justify-between gap-3">
          <div className="min-w-0"><p className="text-[10px] font-semibold uppercase tracking-[0.18em] text-[var(--flow-accent)]">TYBUEL / FLOW · Session</p><p className="mt-1 truncate font-semibold">{session.customerName} · {session.serviceName}</p></div>
          <span className="rounded-full border border-[var(--flow-accent)]/25 px-2 py-1 text-[10px] font-semibold text-[var(--flow-accent)]">{!timing?.expectedSeconds ? 'Estimate unavailable' : overtime ? 'Overtime' : atmosphere === 'approaching' ? 'Approaching' : 'In service'}</span>
        </div>
        <div className="mt-3 flex items-center gap-3"><svg className="size-10 shrink-0 -rotate-90" viewBox="0 0 40 40" aria-hidden><circle cx="20" cy="20" r="16" fill="none" stroke="currentColor" strokeOpacity=".12" strokeWidth="3" /><circle className="transition-[stroke-dashoffset] duration-700 motion-reduce:transition-none" cx="20" cy="20" r="16" fill="none" stroke="var(--flow-accent)" strokeWidth="3" strokeLinecap="round" strokeDasharray={100.5} strokeDashoffset={100.5 * (1 - progress)} /></svg><span className="font-mono text-2xl tabular-nums">{timing?.expectedSeconds ? overtime ? `+${formatClock(-remaining)}` : formatClock(remaining) : '—:—'}</span><span className="ml-auto text-xs text-ink-soft">Elapsed {formatClock(elapsed)}</span></div>
        <button type="button" onClick={() => setPresentation('focus')} className="mt-3 w-full rounded-xl border border-[var(--flow-accent)]/30 px-3 py-2 text-sm font-semibold hover:bg-panel-2">Restore Focus</button>
      </div>
    )}
    {session && availableHere && presentation === 'focus' && timing && <FlowFocusExperience
      session={session}
      timing={timing}
      bookedDurationSeconds={bookedDurationSeconds(session)}
      outcome={outcome}
      outcomeActualEndAt={outcomeActualEndAt}
      outcomeReason={outcomeReason}
      syncing={syncing}
      syncError={syncError}
      onComplete={complete}
      onEndEarly={endEarly}
      onRevise={minutes => revise(minutes)}
      onMinimize={() => setPresentation('floating')}
      onReturn={returnToWorkspace}
    />}
  </FlowSessionContext.Provider>;
}

export function useFlowSession(): FlowSessionContextValue {
  const value = useContext(FlowSessionContext);
  if (!value) throw new Error('useFlowSession must be used within FlowSessionProvider.');
  return value;
}

export { bookedDurationSeconds, expectedDurationSeconds };
