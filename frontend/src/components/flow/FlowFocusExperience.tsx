'use client';

import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Bell, CalendarDays, Check, Clock3, Ellipsis, History, MapPin, Minimize2, UserRound, X } from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { useTheme } from '@/contexts/ThemeContext';
import { deriveAtmosphere, formatClock, formatDuration, type FlowAtmosphere, type FlowSessionSnapshot, type FlowTiming } from './flow-state';
import DelayIntelligencePanel from '@/components/delays/DelayIntelligencePanel';

type NotificationRow = {
  id: number;
  type: string;
  title: string;
  message: string;
  data?: Record<string, unknown> | null;
  read_at: string | null;
  created_at: string;
};
type DrawerKey = 'customer' | 'agenda' | 'session' | 'signals' | 'more' | null;
type AgendaRow = {
  id: string | number;
  date?: string;
  time?: string;
  starts_at?: string | null;
  status?: string;
  operational_state?: string | null;
  scheduled?: { date?: string; start_time?: string; timezone?: string } | null;
  customer?: { name?: string } | null;
  service?: { name?: string } | null;
  service_name?: string;
};
type FocusProps = {
  session: FlowSessionSnapshot;
  timing: FlowTiming;
  bookedDurationSeconds: number;
  outcome: 'completed' | 'ended_early' | null;
  outcomeActualEndAt: string | null;
  outcomeReason: string | null;
  syncing: boolean;
  syncError: string | null;
  onComplete: () => Promise<void>;
  onEndEarly: (reason: string) => Promise<void>;
  onRevise: (minutes: number) => Promise<void>;
  onMinimize: () => void;
  onReturn: () => void;
};

type AmbienceTrackId = 'still-waters' | 'golden-hour' | 'quiet-garden' | 'weightless';
type FlowAudioPreferences = {
  selected: AmbienceTrackId;
  volume: number;
  muted: boolean;
  notificationSound: boolean;
  completionSound: boolean;
  haptics: boolean;
};
const AUDIO_TRACKS: Array<{ id: AmbienceTrackId; label: string; src: string; available: boolean }> = [
  { id: 'still-waters', label: 'Still Waters', src: '/flow/ambience/still-waters.wav', available: false },
  { id: 'golden-hour', label: 'Golden Hour', src: '/flow/ambience/golden-hour.wav', available: false },
  { id: 'quiet-garden', label: 'Quiet Garden', src: '/flow/ambience/quiet-garden.wav', available: false },
  { id: 'weightless', label: 'Weightless', src: '/flow/ambience/weightless.wav', available: false },
];
const DEFAULT_AUDIO_PREFERENCES: FlowAudioPreferences = {
  selected: 'still-waters', volume: 0.22, muted: false, notificationSound: false, completionSound: false, haptics: false,
};
function readAudioPreferences(key: string): FlowAudioPreferences {
  if (typeof window === 'undefined') return DEFAULT_AUDIO_PREFERENCES;
  try {
    const saved = JSON.parse(localStorage.getItem(key) || 'null') as Partial<FlowAudioPreferences> | null;
    return { ...DEFAULT_AUDIO_PREFERENCES, ...saved, volume: Math.max(0, Math.min(1, Number(saved?.volume ?? DEFAULT_AUDIO_PREFERENCES.volume))) };
  } catch { return DEFAULT_AUDIO_PREFERENCES; }
}
function businessLocalMinute(timeZone?: string): string {
  try {
    const parts = new Intl.DateTimeFormat('en-CA', {
      timeZone: timeZone || Intl.DateTimeFormat().resolvedOptions().timeZone,
      year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
    }).formatToParts(new Date());
    const part = (key: string) => parts.find(item => item.type === key)?.value || '';
    return `${part('year')}-${part('month')}-${part('day')}T${part('hour')}:${part('minute')}`;
  } catch { return new Date().toISOString().slice(0, 16); }
}
function relevantAgenda(rows: AgendaRow[], currentBookingId: string): AgendaRow[] {
  const terminal = new Set(['completed', 'cancelled', 'canceled', 'no_show', 'rejected', 'expired']);
  return rows
    .filter(row => String(row.id) !== String(currentBookingId))
    .map(row => {
      const status = (row.status || '').toLowerCase();
      const operational = (row.operational_state || '').toLowerCase();
      const localDate = row.scheduled?.date || row.date || '';
      const localTime = row.scheduled?.start_time || row.time || '';
      const localKey = localDate && localTime ? `${localDate}T${localTime.slice(0, 5)}` : '';
      const currentKey = businessLocalMinute(row.scheduled?.timezone || undefined);
      const overdue = !!localKey && localKey < currentKey;
      const active = ['in_progress', 'arrived', 'waiting'].includes(status) || ['in_progress', 'arrived', 'waiting'].includes(operational);
      const unresolvedOverdue = overdue && (active || /attention|overdue|delay|waiting|arrived/.test(operational));
      const future = !!localKey && localKey >= currentKey;
      const priority = status === 'in_progress' || operational === 'in_progress' ? 0
        : ['arrived', 'waiting'].includes(status) || ['arrived', 'waiting'].includes(operational) ? 1
          : unresolvedOverdue ? 2 : 3;
      return { row, status, active, overdue, unresolvedOverdue, future, priority, localKey };
    })
    .filter(item => !terminal.has(item.status) && (item.future || item.active || item.unresolvedOverdue))
    .sort((a, b) => a.priority - b.priority || a.localKey.localeCompare(b.localKey) || String(a.row.id).localeCompare(String(b.row.id)))
    .map(item => item.row);
}

const FLOW_PALETTES: Record<FlowAtmosphere, { dark: [string, string, string]; light: [string, string, string]; label: string }> = {
  anticipation: { dark: ['#211c37', '#342b53', '#b6a8ff'], light: ['#f0edfa', '#e3ddf5', '#7566b3'], label: 'Settling into the session' },
  harmony: { dark: ['#102b2b', '#164441', '#74d2c0'], light: ['#e7f5f0', '#c8e8df', '#287c72'], label: 'In your flow' },
  approaching: { dark: ['#302719', '#4a3920', '#e5b762'], light: ['#fbf3e4', '#f0dfbd', '#a5752f'], label: 'Approaching expected finish' },
  overtime: { dark: ['#302022', '#4a2d31', '#df8d7c'], light: ['#f8ece9', '#eed2ca', '#a75e51'], label: 'Beyond expected finish' },
  fulfilment: { dark: ['#192b23', '#214332', '#83d09a'], light: ['#eaf5ed', '#d0ead6', '#38814c'], label: 'Service completed' },
  stillness: { dark: ['#211e29', '#302a38', '#afa1c4'], light: ['#f0edf3', '#e1dce9', '#756780'], label: 'Session concluded' },
};

const SIGNALS = [
  { key: 'bookings', label: 'Bookings', match: (type: string) => type.includes('book') || type.includes('assign') || type.includes('reschedul'), Icon: CalendarDays },
  { key: 'arrivals', label: 'Arrivals', match: (type: string) => type.includes('arriv'), Icon: UserRound },
  { key: 'checkins', label: 'Check-ins', match: (type: string) => type.includes('check') || type.includes('wait'), Icon: Clock3 },
  { key: 'attention', label: 'Attention', match: (type: string) => type.includes('attention') || type.includes('delay') || type.includes('no_show') || type.includes('no-show'), Icon: Bell },
  { key: 'activity', label: 'All activity', match: () => true, Icon: History },
] as const;

export default function FlowFocusExperience(props: FocusProps) {
  const { theme } = useTheme();
  const { session, timing, bookedDurationSeconds, outcome, outcomeActualEndAt, outcomeReason, syncError, syncing, onComplete, onEndEarly, onRevise, onMinimize, onReturn } = props;
  const audioRef = useRef<HTMLAudioElement | null>(null);
  const [modeOverride, setModeOverride] = useState<'dark' | 'light' | null>(null);
  const mode = modeOverride ?? (theme === 'light' || theme === 'apple-store' ? 'light' : 'dark');
  const [drawer, setDrawer] = useState<DrawerKey>(null);
  const [signalFilter, setSignalFilter] = useState<string>('activity');
  const [confirmComplete, setConfirmComplete] = useState(false);
  const [earlyReason, setEarlyReason] = useState('');
  const [actionError, setActionError] = useState<string | null>(null);
  const [actionBusy, setActionBusy] = useState(false);
  const [estimateBusy, setEstimateBusy] = useState(false);
  const [notifications, setNotifications] = useState<NotificationRow[]>([]);
  const [notificationError, setNotificationError] = useState<string | null>(null);
  const [popupId, setPopupId] = useState<number | null>(null);
  const [popupSettled, setPopupSettled] = useState(false);
  const [agenda, setAgenda] = useState<AgendaRow[] | null>(null);
  const [agendaError, setAgendaError] = useState<string | null>(null);
  const [agendaBusy, setAgendaBusy] = useState(false);
  const seenPopupIds = useRef(new Set<number>());
  const audioPreferenceKey = `tybuel.flow.audio.v1.${session.actor}.${session.staffId || session.specialistId || 'user'}.${session.providerId}`;
  const [audioPreferences, setAudioPreferences] = useState(() => readAudioPreferences(audioPreferenceKey));
  const [ambiencePlaying, setAmbiencePlaying] = useState(false);
  const [audioMessage, setAudioMessage] = useState<string | null>(null);
  const fulfilledHapticRef = useRef(false);

  const atmosphere = outcome ? (outcome === 'completed' ? 'fulfilment' : 'stillness') : deriveAtmosphere('in_progress', timing);
  const palette = FLOW_PALETTES[atmosphere];
  const [background, surface, accent] = palette[mode];
  const cssVars = { '--flow-background': background, '--flow-surface': surface, '--flow-accent': accent } as React.CSSProperties;
  const hasEstimate = timing.expectedSeconds > 0;
  const remainingText = !hasEstimate ? '—:—' : timing.hasOvertime ? `+${formatClock(timing.overtimeSeconds)}` : formatClock(timing.remainingSeconds);
  const unreadBySignal = useMemo(() => Object.fromEntries(SIGNALS.map(signal => [signal.key, signal.key === 'activity'
    ? notifications.filter(row => !row.read_at).length
    : notifications.filter(row => !row.read_at && signal.match(row.type.toLowerCase())).length])) as Record<string, number>, [notifications]);
  const latestUnread = notifications.find(row => !row.read_at);
  const popup = latestUnread?.id === popupId ? latestUnread : null;

  const fetchNotifications = useCallback(async () => {
    try {
      const response = await apiClient.get('/v1/notifications');
      const rows = (response?.notifications?.data ?? []) as NotificationRow[];
      setNotifications(rows);
      setNotificationError(null);
      const firstUnread = rows.find(row => !row.read_at && !seenPopupIds.current.has(row.id));
      if (firstUnread) {
        seenPopupIds.current.add(firstUnread.id);
        setPopupId(firstUnread.id);
        setPopupSettled(false);
      }
    } catch {
      setNotificationError('Signals are temporarily unavailable.');
    }
  }, []);

  useEffect(() => {
    const initial = window.setTimeout(() => void fetchNotifications(), 0);
    const interval = window.setInterval(() => void fetchNotifications(), 20000);
    return () => { window.clearTimeout(initial); window.clearInterval(interval); };
  }, [fetchNotifications]);

  useEffect(() => {
    if (!popup || popupSettled) return;
    const timeout = window.setTimeout(() => setPopupSettled(true), 6000);
    return () => window.clearTimeout(timeout);
  }, [popup, popupSettled]);

  const loadAgenda = useCallback(async () => {
    if (agenda || agendaBusy) return;
    setAgendaBusy(true);
    try {
      const response = session.actor === 'specialist'
        ? await apiClient.get('/v1/specialist-portal/bookings?scope=today')
        : await apiClient.getBookings({ staff_id: session.staffId });
      const rows = session.actor === 'specialist' ? response?.bookings ?? [] : response?.data ?? response?.bookings ?? response ?? [];
      setAgenda(Array.isArray(rows) ? rows : []);
      setAgendaError(null);
    } catch {
      setAgendaError('The authorized agenda could not be loaded.');
    } finally {
      setAgendaBusy(false);
    }
  }, [agenda, agendaBusy, session.actor, session.staffId]);

  useEffect(() => {
    if (drawer !== 'agenda') return;
    const request = window.setTimeout(() => void loadAgenda(), 0);
    return () => window.clearTimeout(request);
  }, [drawer, loadAgenda]);

  const openDrawer = (key: DrawerKey) => {
    setDrawer(current => current === key ? null : key);
    if (key !== 'more') setActionError(null);
  };

  const markRead = async (row: NotificationRow) => {
    if (row.read_at) return;
    try {
      await apiClient.put(`/v1/notifications/${row.id}/read`);
      setNotifications(current => current.map(item => item.id === row.id ? { ...item, read_at: new Date().toISOString() } : item));
      if (popupId === row.id) setPopupSettled(true);
    } catch {
      setNotificationError('Could not update the notification read status.');
    }
  };

  const revise = async (minutes: number) => {
    setEstimateBusy(true);
    setActionError(null);
    try { await onRevise(minutes); }
    catch (error) { setActionError((error as Error).message); }
    finally { setEstimateBusy(false); }
  };

  const complete = async () => {
    if (actionBusy) return;
    setActionBusy(true);
    setActionError(null);
    try {
      await onComplete();
      setConfirmComplete(false);
    }
    catch (error) { setActionError((error as Error).message); }
    finally { setActionBusy(false); }
  };

  const endEarly = async () => {
    if (earlyReason.trim().length < 3) { setActionError('Enter a reason of at least three characters.'); return; }
    if (actionBusy) return;
    setActionBusy(true);
    setActionError(null);
    try { await onEndEarly(earlyReason.trim()); }
    catch (error) { setActionError((error as Error).message); }
    finally { setActionBusy(false); }
  };

  const progress = outcome === 'completed' ? 1 : Math.max(0, Math.min(1, timing.progress));
  const circumference = 2 * Math.PI * 72;
  const agendaRows = relevantAgenda(agenda ?? [], session.bookingId).slice(0, 12);
  const selectedTrack = AUDIO_TRACKS.find(track => track.id === audioPreferences.selected) ?? AUDIO_TRACKS[0];
  const actualDurationSeconds = outcomeActualEndAt
    ? Math.max(0, Math.floor((new Date(outcomeActualEndAt).getTime() - new Date(session.startedAt).getTime()) / 1000))
    : null;

  const updateAudioPreferences = (patch: Partial<FlowAudioPreferences>) => {
    setAudioPreferences(current => {
      const next = { ...current, ...patch };
      try { localStorage.setItem(audioPreferenceKey, JSON.stringify(next)); } catch { /* preferences remain usable for this view */ }
      if (next.muted) { audioRef.current?.pause(); setAmbiencePlaying(false); }
      return next;
    });
  };

  useEffect(() => {
    if (audioRef.current) audioRef.current.volume = audioPreferences.volume;
  }, [audioPreferences.volume]);
  useEffect(() => {
    if (!outcome && !audioPreferences.muted) return;
    audioRef.current?.pause();
  }, [outcome, audioPreferences.muted]);
  useEffect(() => {
    if (outcome !== 'completed' || fulfilledHapticRef.current) return;
    fulfilledHapticRef.current = true;
    if (audioPreferences.haptics && typeof navigator !== 'undefined' && 'vibrate' in navigator) navigator.vibrate?.(12);
  }, [outcome, audioPreferences.haptics]);
  useEffect(() => () => { audioRef.current?.pause(); }, []);

  const toggleAmbience = async () => {
    setAudioMessage(null);
    if (!selectedTrack.available) {
      setAudioMessage(`${selectedTrack.label} audio is not available in this build.`);
      return;
    }
    if (!audioRef.current) return;
    if (ambiencePlaying) {
      audioRef.current.pause();
      setAmbiencePlaying(false);
    } else {
      audioRef.current.src = selectedTrack.src;
      audioRef.current.volume = audioPreferences.volume;
      try { await audioRef.current.play(); setAmbiencePlaying(true); }
      catch { setAudioMessage('Playback needs a direct tap. Try Play again.'); }
    }
  };

  return <main role="dialog" aria-modal="true" aria-label="Active FLOW service session" className="flow-focus fixed inset-0 z-[100] overflow-hidden text-[var(--flow-ink)]" data-mode={mode} data-atmosphere={atmosphere} style={{ ...cssVars, '--flow-ink': mode === 'dark' ? '#f3f3f0' : '#202624', '--flow-muted': mode === 'dark' ? 'rgba(243,243,240,.67)' : 'rgba(32,38,36,.66)' } as React.CSSProperties}>
    <div className="flow-focus__wash" aria-hidden />
    <header className="relative z-10 flex h-[56px] items-center justify-between px-5 sm:px-8">
      <span className="text-[11px] font-semibold uppercase tracking-[0.28em] opacity-75">TYBUEL / FLOW</span>
      <div className="flex items-center gap-2"><button type="button" onClick={() => setModeOverride(mode === 'dark' ? 'light' : 'dark')} className="rounded-full border border-current/15 px-3 py-1.5 text-xs font-semibold" aria-label={`Switch to ${mode === 'dark' ? 'light' : 'dark'} focus theme`}>{mode === 'dark' ? 'Dark' : 'Light'}</button><button type="button" onClick={onMinimize} className="inline-flex items-center gap-1.5 rounded-full border border-current/15 px-3 py-1.5 text-xs font-semibold"><Minimize2 size={14} aria-hidden /> Minimize</button></div>
    </header>
    {syncError && !outcome && <p role="alert" className="absolute left-1/2 top-[60px] z-20 w-[min(92vw,34rem)] -translate-x-1/2 rounded-xl border border-amber-300/20 bg-black/20 px-4 py-2 text-center text-xs text-[var(--flow-ink)]">{syncError}{syncing ? ' · syncing' : ''}</p>}

    <div className="relative mx-auto flex h-[calc(100dvh-56px-env(safe-area-inset-bottom))] max-w-[1180px] items-center justify-center px-2 pb-[max(.5rem,env(safe-area-inset-bottom))] sm:px-8">
      <section className="flow-clock relative grid h-full max-h-[860px] w-full grid-rows-[minmax(0,1fr)_auto] overflow-hidden px-1 pb-2 pt-1 sm:px-8 sm:pb-7" aria-label="FLOW active service clock">
        <div className="flex min-h-0 items-center justify-center pr-10 sm:pr-16">
          <div className="flow-clock__face relative aspect-square w-[min(76vw,calc(100dvh-250px),560px)] max-h-full max-w-full">
            <svg className="absolute inset-0 h-full w-full" viewBox="0 0 200 200" role="img" aria-label={`${Math.round(progress * 100)} percent of expected service duration elapsed`}>
              <circle cx="100" cy="100" r="91" fill="none" stroke="currentColor" strokeOpacity=".12" strokeWidth=".7" />
              <circle cx="100" cy="100" r="84" fill="none" stroke="currentColor" strokeOpacity=".09" strokeWidth=".8" />
              {Array.from({ length: 60 }, (_, i) => <line key={i} x1="100" y1={i % 5 === 0 ? '16' : '18'} x2="100" y2={i % 5 === 0 ? '21' : '20'} transform={`rotate(${i * 6} 100 100)`} stroke="currentColor" strokeOpacity={i % 5 === 0 ? '.56' : '.25'} strokeWidth={i % 5 === 0 ? '0.75' : '0.45'} />)}
              <circle cx="100" cy="100" r="72" fill="none" stroke="currentColor" strokeOpacity=".13" strokeWidth="2.8" />
              <circle cx="100" cy="100" r="72" fill="none" stroke="var(--flow-accent)" strokeWidth="2.8" strokeLinecap="round" strokeDasharray={circumference} strokeDashoffset={circumference * (1 - progress)} transform="rotate(-90 100 100)" className="flow-clock__arc" />
              <circle cx="100" cy="100" r="62" fill="none" stroke="currentColor" strokeOpacity=".08" strokeWidth=".55" />
            </svg>
            <div className="absolute inset-[12%] flex flex-col items-center justify-center text-center">
              <p className="text-[9px] font-medium uppercase tracking-[0.18em] text-[var(--flow-accent)] sm:text-xs sm:tracking-[0.22em]">{outcome === 'completed' ? 'Service complete' : outcome === 'ended_early' ? 'Session ended early' : !hasEstimate ? 'Estimate unavailable' : timing.hasOvertime ? 'Overtime' : 'Time remaining'}</p>
              <p className="mt-1.5 max-w-full truncate font-display text-[clamp(1.8rem,9vw,6.2rem)] font-light leading-none tracking-[-0.055em] tabular-nums">{outcome === 'completed' ? '✓' : remainingText}</p>
              <p className="mt-1 text-[10px] text-[var(--flow-muted)] sm:mt-2 sm:text-sm">{formatDuration(actualDurationSeconds ?? timing.elapsedSeconds)} elapsed · {formatDuration(bookedDurationSeconds)} booked</p>
              <h1 className="mt-2 max-w-full truncate text-[clamp(1rem,4vw,2rem)] font-medium sm:mt-4">{session.customerName}</h1>
              <p className="mt-0.5 max-w-full truncate text-xs text-[var(--flow-muted)] sm:text-lg">{session.serviceName}</p>
              <p className="mt-2 max-w-full text-[10px] font-medium text-[var(--flow-accent)] sm:mt-4 sm:text-sm">{outcome ? FLOW_PALETTES[atmosphere].label : palette.label}</p>
              {outcome && <div className="mt-1 text-[9px] leading-tight text-[var(--flow-muted)] sm:text-xs"><p>Actual service: {actualDurationSeconds !== null && Number.isFinite(actualDurationSeconds) ? formatDuration(actualDurationSeconds) : 'Unavailable'}</p>{outcome === 'ended_early' && outcomeReason && <p>Reason: {outcomeReason}</p>}<button type="button" onClick={onReturn} className="mt-1 rounded-full border border-current/20 px-3 py-1 font-semibold">Return to workspace</button></div>}
            </div>
          </div>
        </div>

        <div className="relative z-10 mx-auto flex w-full max-w-2xl items-center justify-center gap-2 sm:gap-3">
          <OrbitalButton label="Customer" active={drawer === 'customer'} onClick={() => openDrawer('customer')}><UserRound size={18} /></OrbitalButton>
          <OrbitalButton label="Agenda" active={drawer === 'agenda'} onClick={() => openDrawer('agenda')}><CalendarDays size={18} /></OrbitalButton>
          <OrbitalButton label="Session information" active={drawer === 'session'} onClick={() => openDrawer('session')}><Clock3 size={18} /></OrbitalButton>
          {!outcome && <button type="button" aria-label="Complete service" onClick={() => setConfirmComplete(true)} className="flow-complete grid size-12 shrink-0 place-items-center rounded-full text-[#15241c] shadow-lg transition-transform hover:scale-105 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-current sm:size-14"><Check size={23} strokeWidth={2.5} /></button>}
          <OrbitalButton label="More session controls" active={drawer === 'more'} onClick={() => openDrawer('more')}><Ellipsis size={20} /></OrbitalButton>
        </div>

        <div className="flow-signals absolute right-2 top-1/2 z-20 flex -translate-y-1/2 flex-col gap-2 sm:right-4" aria-label="FLOW Signals">
          {SIGNALS.map(({ key, label, Icon }) => <button key={key} type="button" onClick={() => { setSignalFilter(key); setDrawer('signals'); }} aria-label={`${label}${unreadBySignal[key] ? `, ${unreadBySignal[key]} unread` : ''}`} className={`flow-signal relative grid size-10 place-items-center rounded-[15px] border border-current/10 transition-colors hover:bg-white/15 ${drawer === 'signals' && signalFilter === key ? 'bg-white/15' : 'bg-white/[.055]'}`}><Icon size={17} aria-hidden />{unreadBySignal[key] > 0 && <span className="absolute -right-1 -top-1 grid min-w-[17px] place-items-center rounded-full bg-[var(--flow-accent)] px-1 text-[10px] font-bold text-[#13231e]">{unreadBySignal[key] > 99 ? '99+' : unreadBySignal[key]}</span>}</button>)}
        </div>

        {popup && <div className={`flow-signal-popup absolute right-16 top-1/2 z-30 w-[min(19rem,calc(100vw-6rem))] -translate-y-1/2 rounded-2xl border border-current/10 bg-[var(--flow-surface)]/95 p-4 shadow-xl backdrop-blur-xl sm:right-20 ${popupSettled ? 'flow-signal-popup--settled' : ''}`}><div className="flex items-start justify-between gap-2"><div><p className="text-[10px] uppercase tracking-[.18em] text-[var(--flow-muted)]">{popup.type.replaceAll('_', ' ')}</p><p className="mt-1 font-semibold">{popup.title}</p></div><button type="button" aria-label="Dismiss popup" onClick={() => setPopupSettled(true)} className="rounded-full p-1 hover:bg-white/10"><X size={16} /></button></div><p className="mt-2 text-sm text-[var(--flow-muted)]">{popup.message}</p><button type="button" onClick={() => { setSignalFilter('activity'); setDrawer('signals'); void markRead(popup); }} className="mt-3 w-full rounded-full border border-current/15 px-3 py-1.5 text-xs font-semibold">Settle into Signals <span aria-hidden>↘</span></button></div>}
      </section>
    </div>

    {drawer && <div className="absolute inset-0 z-40" onMouseDown={event => { if (event.target === event.currentTarget) setDrawer(null); }}>
      <section role="dialog" aria-modal="true" aria-label={drawerTitle(drawer)} className="flow-drawer absolute right-0 top-0 flex h-full w-full max-w-[390px] flex-col border-l border-current/10 bg-[var(--flow-surface)]/95 text-[var(--flow-ink)] shadow-2xl backdrop-blur-2xl max-sm:inset-x-0 max-sm:bottom-0 max-sm:top-auto max-sm:h-[min(78dvh,680px)] max-sm:max-w-none max-sm:rounded-t-[1.75rem] max-sm:border-l-0 max-sm:border-t">
        <header className="flex items-center justify-between border-b border-current/10 px-5 py-4"><div><p className="text-[10px] uppercase tracking-[.2em] text-[var(--flow-muted)]">TYBUEL / FLOW</p><h2 className="mt-1 font-semibold">{drawerTitle(drawer)}</h2></div><button type="button" aria-label="Close drawer" onClick={() => setDrawer(null)} className="grid size-9 place-items-center rounded-full border border-current/10"><X size={17} /></button></header>
        <div className="min-h-0 flex-1 overflow-y-auto p-5">
          {drawer === 'customer' && <div className="space-y-3"><p className="text-2xl font-medium">{session.customerName}</p><p className="text-[var(--flow-muted)]">{session.serviceName}</p>{session.customerPhone ? <a className="inline-flex rounded-full border border-current/15 px-4 py-2 text-sm" href={`tel:${session.customerPhone}`}>Call customer</a> : <p className="text-sm text-[var(--flow-muted)]">No customer contact is available in this session.</p>}</div>}
          {drawer === 'agenda' && <div>{agendaBusy && <p className="text-sm text-[var(--flow-muted)]">Loading authorized appointments…</p>}{agendaError && <p role="alert" className="text-sm text-red-400">{agendaError}</p>}{!agendaBusy && !agendaError && agendaRows.length === 0 && <p className="text-sm text-[var(--flow-muted)]">No other appointments were returned for this workspace.</p>}<ul className="space-y-3">{agendaRows.map(row => <li key={row.id} className="rounded-xl border border-current/10 p-3"><p className="font-medium">{row.customer?.name || 'Appointment'} · {row.service?.name || row.service_name || 'Service'}</p><p className="mt-1 text-xs text-[var(--flow-muted)]">{row.date || ''} {row.time || ''}{row.status ? ` · ${row.status.replaceAll('_', ' ')}` : ''}</p></li>)}</ul></div>}
          {drawer === 'session' && <div className="space-y-4 text-sm"><Info label="Original reservation" value={session.originalStartAt && session.originalFinishAt ? `${displayTime(session.originalStartAt)} – ${displayTime(session.originalFinishAt)}` : 'Unavailable'} /><Info label="Booked duration" value={bookedDurationSeconds > 0 ? formatDuration(bookedDurationSeconds) : 'Unavailable'} /><Info label="Expected finish" value={session.expectedFinishAt ? displayTime(session.expectedFinishAt) : 'Unavailable'} /><Info label="Workspace" value={session.workspaceLabel || 'Current authorized workspace'} /><div className="pt-2"><h3 className="mb-2 font-medium">Session activity</h3><ol className="space-y-2 border-l border-current/15 pl-3 text-xs"><li><span className="font-medium">Service started</span><span className="mt-0.5 block text-[var(--flow-muted)]">{displayTime(session.startedAt)} · confirmed session timestamp</span></li>{session.estimateRevisedAt && <li><span className="font-medium">Expected finish revised</span><span className="mt-0.5 block text-[var(--flow-muted)]">{displayTime(session.estimateRevisedAt)} · confirmed estimate update</span></li>}</ol></div>{syncing && <p className="text-xs text-[var(--flow-muted)]">Checking the latest session state…</p>}{syncError && <p role="alert" className="text-xs text-amber-300">{syncError}</p>}</div>}
          {drawer === 'signals' && <div><p className="mb-3 text-xs text-[var(--flow-muted)]">Notifications remain in history. Reading updates read status only; it does not resolve an operational issue.</p><div className="mb-3 flex flex-wrap gap-1.5">{SIGNALS.map(signal => <button key={signal.key} type="button" onClick={() => setSignalFilter(signal.key)} className={`rounded-full border border-current/10 px-2.5 py-1 text-[10px] ${signalFilter === signal.key ? 'bg-white/10 font-semibold' : 'opacity-70'}`}>{signal.label}</button>)}</div>{notificationError && <p role="alert" className="mb-3 text-xs text-amber-300">{notificationError}</p>}{notifications.length === 0 ? <p className="text-sm text-[var(--flow-muted)]">No notifications are available.</p> : <ul className="space-y-2">{notifications.filter(row => signalFilter === 'activity' || SIGNALS.find(signal => signal.key === signalFilter)?.match(row.type.toLowerCase())).map(row => <li key={row.id}><button type="button" onClick={() => void markRead(row)} className={`w-full rounded-xl border border-current/10 p-3 text-left ${row.read_at ? 'opacity-70' : 'bg-white/[.06]'}`}><span className="flex items-center justify-between gap-2"><strong className="text-sm">{row.title}</strong>{!row.read_at && <span className="size-2 rounded-full bg-[var(--flow-accent)]" aria-label="Unread" />}</span><span className="mt-1 block text-xs text-[var(--flow-muted)]">{row.message}</span><span className="mt-2 block text-[10px] text-[var(--flow-muted)]">{new Date(row.created_at).toLocaleString()}</span></button></li>)}</ul>}</div>}
          {drawer === 'more' && <div className="space-y-5"><div><h3 className="font-medium">Revise expected finish</h3><p className="mt-1 text-xs text-[var(--flow-muted)]">Adds time to the current server estimate and recalculates the queue.</p><div className="mt-3 flex flex-wrap gap-2">{[5, 10, 15].map(minutes => <button key={minutes} type="button" disabled={estimateBusy || !!outcome} onClick={() => void revise(minutes)} className="rounded-full border border-current/15 px-3 py-2 text-xs font-semibold disabled:opacity-50">+{minutes} min</button>)}</div>{estimateBusy && <p className="mt-2 text-xs text-[var(--flow-muted)]">Saving estimate…</p>}</div><div><h3 className="font-medium">Delay intelligence</h3><p className="mb-3 mt-1 text-xs text-[var(--flow-muted)]">Authorized queue information and available resolution choices.</p><DelayIntelligencePanel audience={session.actor === 'specialist' ? 'specialist' : 'business'} /></div><div className="rounded-xl border border-current/10 p-3"><div className="flex items-center gap-2 font-medium"><MapPin size={15} /> Authorized workplace</div><p className="mt-1 text-xs text-[var(--flow-muted)]">{session.workspaceLabel || 'Current workspace assignment'}</p></div><div><h3 className="font-medium">End service early</h3><label className="mt-2 block text-xs text-[var(--flow-muted)]" htmlFor="flow-early-reason">Reason required</label><textarea id="flow-early-reason" rows={2} maxLength={500} value={earlyReason} onChange={event => setEarlyReason(event.target.value)} className="mt-1 w-full rounded-xl border border-current/15 bg-black/10 px-3 py-2 text-sm" /><button type="button" disabled={actionBusy} onClick={() => void endEarly()} className="mt-2 rounded-full border border-current/15 px-4 py-2 text-xs font-semibold disabled:opacity-50">Confirm early end</button></div></div>}
          {drawer === 'more' && <section className="mt-6 space-y-3 border-t border-current/10 pt-5" aria-label="Optional sensory preferences"><h3 className="font-medium">Sensory preferences</h3><p className="text-xs text-[var(--flow-muted)]">Audio is off unless you start it. Preferences stay on this device.</p><label className="block text-xs"><span className="mb-1 block">Ambience</span><select value={audioPreferences.selected} onChange={event => updateAudioPreferences({ selected: event.target.value as AmbienceTrackId })} className="w-full rounded-xl border border-current/15 bg-transparent px-3 py-2 text-sm">{AUDIO_TRACKS.map(track => <option key={track.id} value={track.id} className="text-black">{track.label}{track.available ? '' : ' · unavailable'}</option>)}</select></label><div className="flex items-center gap-2"><button type="button" disabled={!selectedTrack.available || audioPreferences.muted} onClick={() => void toggleAmbience()} className="rounded-full border border-current/15 px-4 py-2 text-xs font-semibold disabled:opacity-50">{ambiencePlaying ? 'Pause' : 'Play'}</button><span className="text-xs text-[var(--flow-muted)]">{selectedTrack.available ? 'Ready' : 'Track unavailable'}</span></div><label className="block text-xs">Volume <input type="range" min="0" max="1" step="0.01" value={audioPreferences.volume} onChange={event => updateAudioPreferences({ volume: Number(event.target.value) })} className="mt-1 block w-full" /></label><label className="flex items-center gap-2 text-xs"><input type="checkbox" checked={audioPreferences.muted} onChange={event => updateAudioPreferences({ muted: event.target.checked })} /> Mute all FLOW audio</label><label className="flex items-center gap-2 text-xs"><input type="checkbox" disabled checked={audioPreferences.notificationSound} onChange={event => updateAudioPreferences({ notificationSound: event.target.checked })} /> Notification chime · unavailable</label><label className="flex items-center gap-2 text-xs"><input type="checkbox" disabled checked={audioPreferences.completionSound} onChange={event => updateAudioPreferences({ completionSound: event.target.checked })} /> Completion sound · unavailable</label><label className="flex items-center gap-2 text-xs"><input type="checkbox" checked={audioPreferences.haptics} onChange={event => updateAudioPreferences({ haptics: event.target.checked })} /> Subtle completion haptic when supported</label>{audioMessage && <p role="status" className="text-xs text-[var(--flow-muted)]">{audioMessage}</p>}{!AUDIO_TRACKS.some(track => track.available) && <p className="text-[10px] text-[var(--flow-muted)]">The four approved tracks are not available as saved audio files in this build. Playback remains disabled.</p>}</section>}
          {actionError && <p role="alert" className="mt-4 rounded-lg border border-red-300/20 bg-red-500/10 p-3 text-xs text-red-300">{actionError}</p>}
        </div>
      </section>
    </div>}

    {confirmComplete && !outcome && <div className="absolute inset-0 z-50 grid place-items-center bg-black/45 p-4" role="presentation"><section role="dialog" aria-modal="true" aria-label="Confirm service completion" className="w-full max-w-sm rounded-2xl border border-current/10 bg-[var(--flow-surface)] p-5 shadow-2xl"><h2 className="text-lg font-semibold">Complete service?</h2><p className="mt-1 text-sm text-[var(--flow-muted)]">The session closes after the server confirms completion.</p>{actionError && <p role="alert" className="mt-3 text-xs text-red-300">{actionError}</p>}<div className="mt-5 flex justify-end gap-2"><button type="button" onClick={() => { setConfirmComplete(false); setActionError(null); }} className="rounded-full border border-current/15 px-4 py-2 text-sm">Keep session open</button><button type="button" onClick={() => void complete()} className="rounded-full bg-[var(--flow-accent)] px-4 py-2 text-sm font-semibold text-[#17221e]">Confirm complete</button></div></section></div>}

    <audio ref={audioRef} loop preload="none" aria-hidden="true" onPause={() => setAmbiencePlaying(false)} />
    <style jsx>{`
      .flow-focus { background: var(--flow-background); transition: background-color 900ms ease, color 500ms ease; }
      .flow-focus__wash { position:absolute; inset:0; pointer-events:none; background: radial-gradient(ellipse at 50% 45%, color-mix(in srgb,var(--flow-accent) 18%,transparent), transparent 58%); opacity:.8; }
      .flow-clock { background: color-mix(in srgb,var(--flow-surface) 38%,transparent); transition: background-color 900ms ease,border-color 600ms ease; }
      .flow-clock__arc { transition: stroke-dashoffset 900ms linear,stroke 700ms ease; }
      .flow-complete { background:var(--flow-accent); }
      .flow-signal-popup { animation: flow-arrive 400ms cubic-bezier(.2,.75,.25,1) both; }
      .flow-signal-popup--settled { opacity:0; transform:translate(calc(100% + 2rem),-50%) scale(.2); transition:opacity 450ms ease,transform 450ms cubic-bezier(.2,.7,.2,1); pointer-events:none; }
      .flow-drawer { animation: flow-drawer-in 240ms cubic-bezier(.2,.7,.2,1) both; }
      @keyframes flow-arrive { from { opacity:0; transform:translate(12px,-50%) scale(.96); } to { opacity:1; transform:translate(0,-50%) scale(1); } }
      @keyframes flow-drawer-in { from { opacity:0; transform:translateX(12px); } to { opacity:1; transform:translateX(0); } }
      @media (prefers-reduced-motion: reduce) { .flow-focus,.flow-clock,.flow-clock__arc,.flow-drawer,.flow-signal-popup { transition:none!important; animation:none!important; } .flow-signal-popup--settled { opacity:0; transform:none; } }
      @media (max-width: 639px) { .flow-drawer { animation-name:flow-sheet-in; } @keyframes flow-sheet-in { from { opacity:0; transform:translateY(12px); } to { opacity:1; transform:translateY(0); } } }
    `}</style>
  </main>;
}

function OrbitalButton({ children, label, active, onClick }: { children: React.ReactNode; label: string; active: boolean; onClick: () => void }) {
  return <button type="button" aria-label={label} aria-pressed={active} onClick={onClick} className={`grid size-10 shrink-0 place-items-center rounded-full border border-current/15 transition-colors hover:bg-white/10 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-current sm:size-11 ${active ? 'bg-white/15' : 'bg-black/10'}`}>{children}</button>;
}

function Info({ label, value }: { label: string; value: string }) { return <div className="flex items-start justify-between gap-4 border-b border-current/10 pb-2"><span className="text-[var(--flow-muted)]">{label}</span><strong className="text-right font-medium">{value}</strong></div>; }
function displayTime(value: string) { const date = new Date(value); return Number.isNaN(date.getTime()) ? 'Unavailable' : date.toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' }); }
function drawerTitle(drawer: Exclude<DrawerKey, null>) { return ({ customer: 'Customer context', agenda: 'Agenda', session: 'Session information', signals: 'FLOW Signals', more: 'Session controls' })[drawer]; }
