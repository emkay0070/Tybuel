'use client';

import { useEffect, useRef } from 'react';
import Image from 'next/image';
import { AlertCircle, CheckCircle2, Minimize2, WifiOff } from 'lucide-react';
import {
  anonymizeCustomerName,
  elapsedMinutesFrom,
  type FloorAvailability,
  type PulseSnapshot,
} from './usePulseSnapshot';

interface FloorDisplayProps {
  snapshot: PulseSnapshot;
  onExit: () => void;
}

type WakeLockSentinelLike = { release: () => Promise<void> };

const AVATAR_TONES = [
  'bg-brand/15 text-brand-ink',
  'bg-ok/15 text-ok',
  'bg-warn/15 text-warn',
  'bg-panel-2 text-ink',
];

function getInitials(name?: string | null): string {
  const words = (name || '').trim().split(/\s+/).filter(Boolean);
  if (!words.length) return 'T';
  return words.slice(0, 2).map(w => w[0]).join('').toUpperCase();
}

function statusPill(state: FloorAvailability) {
  switch (state) {
    case 'occupied':
      return { label: 'In service', cls: 'bg-brand/15 text-brand-ink', dot: 'bg-brand' };
    case 'committed':
      return { label: 'Between services', cls: 'bg-warn/10 text-warn', dot: 'bg-warn' };
    case 'available':
      return { label: 'Available', cls: 'bg-ok/15 text-ok', dot: 'bg-ok' };
    case 'off_duty':
      return { label: 'Off duty', cls: 'bg-panel-2 text-ink-soft', dot: 'bg-ink-mute' };
    case 'unknown':
    default:
      return { label: 'Unknown', cls: 'bg-panel-2 text-ink-soft', dot: 'bg-ink-mute/60' };
  }
}

/**
 * Dedicated full-screen glanceable Floor Display.
 * - Uses browser Fullscreen API with graceful overlay fallback.
 * - Requests Screen Wake Lock where supported and releases on exit.
 * - Privacy-conscious: anonymized customer names only, zero contact/financial data.
 */
export default function FloorDisplay({ snapshot, onExit }: FloorDisplayProps) {
  const rootRef = useRef<HTMLDivElement>(null);
  const wakeLockRef = useRef<WakeLockSentinelLike | null>(null);
  const onExitRef = useRef(onExit);
  const enteredFullscreenRef = useRef(false);

  useEffect(() => {
    onExitRef.current = onExit;
  }, [onExit]);

  useEffect(() => {
    const el = rootRef.current;
    const prevOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';

    // Try native Fullscreen API (gracefully fall back to fixed overlay if blocked/unsupported)
    if (el && typeof el.requestFullscreen === 'function') {
      el.requestFullscreen()
        .then(() => {
          enteredFullscreenRef.current = true;
        })
        .catch(() => {
          enteredFullscreenRef.current = false;
        });
    }

    // Request Screen Wake Lock where supported
    const nav = navigator as Navigator & {
      wakeLock?: { request: (type: 'screen') => Promise<WakeLockSentinelLike> };
    };
    if (nav.wakeLock?.request) {
      nav.wakeLock
        .request('screen')
        .then(sentinel => {
          wakeLockRef.current = sentinel;
        })
        .catch(() => {});
    }

    const onFullscreenChange = () => {
      if (document.fullscreenElement) {
        enteredFullscreenRef.current = true;
        return;
      }
      // Only exit display mode if we genuinely entered fullscreen and the user left it.
      if (enteredFullscreenRef.current) {
        enteredFullscreenRef.current = false;
        onExitRef.current();
      }
    };
    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape') {
        e.preventDefault();
        onExitRef.current();
      }
    };

    document.addEventListener('fullscreenchange', onFullscreenChange);
    window.addEventListener('keydown', onKeyDown);

    return () => {
      document.removeEventListener('fullscreenchange', onFullscreenChange);
      window.removeEventListener('keydown', onKeyDown);
      document.body.style.overflow = prevOverflow;
      if (wakeLockRef.current) {
        wakeLockRef.current.release().catch(() => {});
        wakeLockRef.current = null;
      }
      if (document.fullscreenElement && typeof document.exitFullscreen === 'function') {
        document.exitFullscreen().catch(() => {});
      }
    };
  }, []);

  const {
    now,
    clockTime,
    clockPeriod,
    dateDisplay,
    identityLabel,
    operatingStatus,
    hoursLabel,
    floorActivity,
    counts,
    professionals,
    waitingQueue,
    upcomingAppointments,
    attentionItems,
    syncState,
    lastSyncLabel,
  } = snapshot;

  const gridCols =
    professionals.length <= 2
      ? 'grid-cols-1 sm:grid-cols-2'
      : professionals.length <= 6
        ? 'grid-cols-2 lg:grid-cols-3'
        : 'grid-cols-2 md:grid-cols-3 xl:grid-cols-4';

  return (
    <div
      ref={rootRef}
      role="region"
      aria-label="Floor Display"
      className="fixed inset-0 z-[100] flex flex-col overflow-hidden bg-canvas p-5 text-ink tabular-nums sm:p-7"
    >
      {/* Display header */}
      <header className="flex shrink-0 flex-wrap items-center justify-between gap-4 pb-5">
        <div className="flex items-baseline gap-3">
          <h1 className="text-5xl font-semibold tracking-tight sm:text-6xl">{clockTime}</h1>
          {clockPeriod && <span className="text-2xl font-medium text-ink-soft">{clockPeriod}</span>}
          <div className="ml-3 hidden border-l border-edge pl-4 sm:block">
            <p className="text-sm font-semibold text-ink">{identityLabel || 'TYBUEL Floor'}</p>
            <p className="text-xs text-ink-soft">{dateDisplay}</p>
          </div>
        </div>

        <div className="flex items-center gap-3">
          <span
            className={`inline-flex items-center gap-2 rounded-full px-4 py-1.5 text-sm font-semibold ${
              operatingStatus === 'open' ? 'bg-ok/10 text-ok' : 'bg-panel text-ink-soft'
            }`}
          >
            <span
              className={`size-2.5 rounded-full ${
                operatingStatus === 'open' ? 'bg-ok' : 'bg-ink-mute'
              }`}
            />
            {operatingStatus === 'open'
              ? 'Open'
              : operatingStatus === 'closed'
                ? 'Closed'
                : 'Hours unavailable'}
            {hoursLabel && <span className="font-normal opacity-80">· {hoursLabel}</span>}
          </span>

          <span
            className={`inline-flex items-center gap-1.5 rounded-full px-3 py-1.5 text-xs font-medium ${
              syncState === 'connected'
                ? 'bg-panel text-ink-soft'
                : syncState === 'error'
                  ? 'bg-bad/10 text-bad'
                  : 'bg-warn/10 text-warn'
            }`}
          >
            {syncState === 'error' && <WifiOff size={13} />}
            {syncState === 'connected'
              ? `Synced ${lastSyncLabel}`
              : syncState === 'reconnecting'
                ? 'Reconnecting…'
                : syncState === 'stale'
                  ? `Stale · ${lastSyncLabel}`
                  : 'Offline'}
          </span>

          <button
            type="button"
            onClick={onExit}
            aria-label="Exit Floor Display"
            className="inline-flex items-center gap-1.5 rounded-full bg-panel px-3.5 py-1.5 text-xs font-semibold text-ink transition hover:bg-panel-2"
          >
            <Minimize2 size={14} />
            Exit
          </button>
        </div>
      </header>

      {/* Main glanceable grid */}
      <div className="grid min-h-0 flex-1 gap-5 lg:grid-cols-[minmax(0,1.7fr)_minmax(0,1fr)]">
        {/* Left: Activity summary + distance-readable professionals */}
        <div className="flex min-h-0 flex-col gap-5">
          <div className="flex shrink-0 flex-wrap items-center justify-between gap-4 rounded-[26px] bg-panel px-6 py-4">
            <div>
              <p className="text-xs font-semibold uppercase tracking-widest text-ink-soft">
                Floor activity
              </p>
              <p className="mt-0.5 text-2xl font-semibold">{floorActivity.headline}</p>
            </div>
            <div className="flex items-center gap-6">
              <div className="text-center">
                <strong className="block text-3xl font-semibold text-brand-ink">{counts.inService}</strong>
                <span className="text-xs text-ink-soft">In service</span>
                {counts.committed > 0 && (
                  <span className="block text-[11px] text-warn">{counts.committed} between services</span>
                )}
              </div>
              <div className="text-center">
                <strong className="block text-3xl font-semibold text-ok">{counts.available}</strong>
                <span className="text-xs text-ink-soft">Available</span>
              </div>
              <div className="text-center">
                <strong className="block text-3xl font-semibold text-warn">{counts.waiting}</strong>
                <span className="text-xs text-ink-soft">Waiting</span>
              </div>
              <div className="border-l border-edge pl-6 text-center">
                <strong className="block text-3xl font-semibold text-ink">
                  {counts.utilization !== null ? `${counts.utilization}%` : '—'}
                </strong>
                <span className="text-xs text-ink-soft">Utilization</span>
              </div>
            </div>
          </div>

          <div className={`grid min-h-0 flex-1 auto-rows-fr gap-3 overflow-y-auto ${gridCols}`}>
            {professionals.map((pro, i) => {
              const pill = statusPill(pro.state);
              return (
                <div
                  key={pro.member.id}
                  className="flex flex-col justify-between rounded-[24px] bg-panel p-5"
                >
                  <div className="flex items-center gap-3">
                    <span
                      className={`grid size-12 shrink-0 place-items-center overflow-hidden rounded-full text-sm font-semibold ${
                        AVATAR_TONES[i % AVATAR_TONES.length]
                      }`}
                    >
                      {pro.member.photo_url ? (
                        <Image
                          unoptimized
                          src={pro.member.photo_url}
                          alt=""
                          width={48}
                          height={48}
                          className="size-full object-cover"
                        />
                      ) : (
                        getInitials(pro.member.name)
                      )}
                    </span>
                    <div className="min-w-0 flex-1">
                      <strong className="block truncate text-lg font-semibold text-ink">
                        {pro.member.name}
                      </strong>
                      <span
                        className={`mt-0.5 inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium ${pill.cls}`}
                      >
                        <span className={`size-1.5 rounded-full ${pill.dot}`} />
                        {pill.label}
                      </span>
                    </div>
                  </div>

                  {pro.state === 'occupied' && pro.currentBooking && (
                    <div className="mt-4 border-t border-edge-soft pt-3">
                      <p className="truncate text-base font-medium text-brand-ink">
                        {pro.activeSession?.service_name || pro.currentBooking.service?.name || 'Service'}
                      </p>
                      <p className="mt-0.5 flex items-center justify-between gap-2 text-sm text-ink-soft">
                        <span className="truncate">
                          {anonymizeCustomerName(pro.currentBooking.customer?.name)}
                        </span>
                        <span className="shrink-0 font-medium">
                          {pro.elapsedMinutes !== null ? `${pro.elapsedMinutes}m` : 'Active'}
                        </span>
                      </p>
                    </div>
                  )}
                  {pro.state === 'committed' && pro.currentBooking && (
                    <div className="mt-4 border-t border-edge-soft pt-3">
                      <p className="truncate text-base font-medium text-warn">
                        {pro.currentBooking.service?.name || 'Service'}
                      </p>
                      <p className="mt-0.5 flex items-center justify-between gap-2 text-sm text-ink-soft">
                        <span className="truncate">
                          {anonymizeCustomerName(pro.currentBooking.customer?.name)}
                        </span>
                        <span className="shrink-0 font-medium">Next service</span>
                      </p>
                    </div>
                  )}
                </div>
              );
            })}
          </div>
        </div>

        {/* Right: Upcoming, Waiting queue, Exceptions */}
        <div className="flex min-h-0 flex-col gap-4 overflow-y-auto">
          <section className="rounded-[24px] bg-panel p-5">
            <h2 className="mb-3 text-xs font-semibold uppercase tracking-widest text-ink-soft">
              Upcoming
            </h2>
            {!upcomingAppointments.length ? (
              <p className="text-base text-ink-soft">No remaining appointments today.</p>
            ) : (
              <div className="space-y-3">
                {upcomingAppointments.slice(0, 4).map(b => (
                  <div key={b.id} className="flex items-center gap-4 text-base">
                    <time className="w-16 shrink-0 font-semibold text-brand-ink">
                      {b.time.slice(0, 5)}
                    </time>
                    <div className="min-w-0 flex-1">
                      <strong className="block truncate font-semibold">
                        {anonymizeCustomerName(b.customer?.name)}
                      </strong>
                      <span className="block truncate text-sm text-ink-soft">
                        {[b.service?.name, b.specialist?.name || b.staff?.name || 'Unassigned']
                          .filter(Boolean)
                          .join(' · ')}
                      </span>
                    </div>
                  </div>
                ))}
              </div>
            )}
          </section>

          <section className="rounded-[24px] bg-panel p-5">
            <h2 className="mb-3 text-xs font-semibold uppercase tracking-widest text-ink-soft">
              Waiting queue
            </h2>
            {!waitingQueue.length ? (
              <p className="text-base text-ink-soft">No guests waiting.</p>
            ) : (
              <div className="space-y-2.5">
                {waitingQueue.slice(0, 5).map(b => {
                  const waited = b.arrived_at ? elapsedMinutesFrom(b.arrived_at, now.getTime()) : null;
                  return (
                    <div key={b.id} className="flex items-center justify-between gap-3 text-base">
                      <span className="truncate font-medium">
                        {anonymizeCustomerName(b.customer?.name)}
                      </span>
                      <span className="shrink-0 font-semibold text-warn">
                        {waited !== null ? `${waited} min` : 'Waiting'}
                      </span>
                    </div>
                  );
                })}
              </div>
            )}
          </section>

          <section className="rounded-[24px] bg-panel p-5">
            <h2 className="mb-3 text-xs font-semibold uppercase tracking-widest text-ink-soft">
              Operational status
            </h2>
            {!attentionItems.length ? (
              <p className="flex items-center gap-2 text-base font-medium text-ok">
                <CheckCircle2 size={18} />
                All caught up
              </p>
            ) : (
              <div className="space-y-2">
                {attentionItems.slice(0, 3).map(item => (
                  <p key={item.id} className="flex items-center gap-2 text-sm font-medium text-warn">
                    <AlertCircle size={16} className="shrink-0" />
                    <span className="truncate">
                      {item.detail}
                    </span>
                  </p>
                ))}
              </div>
            )}
          </section>
        </div>
      </div>
    </div>
  );
}
