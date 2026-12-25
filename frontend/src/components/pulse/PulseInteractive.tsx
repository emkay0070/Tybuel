'use client';

import { useState } from 'react';
import Link from 'next/link';
import Image from 'next/image';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import {
  AlertCircle,
  ArrowUpRight,
  CheckCircle2,
  Maximize2,
  RefreshCw,
  WifiOff,
  X,
} from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import {
  elapsedMinutesFrom,
  type FloorAvailability,
  type PulseProfessional,
  type PulseSnapshot,
  type SyncState,
} from './usePulseSnapshot';

interface PulseInteractiveProps {
  snapshot: PulseSnapshot;
  bookingsHref: string;
  onOpenFloorDisplay: () => void;
}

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

function statusMeta(state: FloorAvailability) {
  switch (state) {
    case 'occupied':
      return { label: 'In service', dot: 'bg-brand', text: 'text-brand-ink', sub: 'Currently occupied' };
    case 'committed':
      return { label: 'Between services', dot: 'bg-warn', text: 'text-warn', sub: 'Appointment committed, session not started' };
    case 'available':
      return { label: 'Available', dot: 'bg-ok', text: 'text-ok', sub: 'Ready for service' };
    case 'off_duty':
      return { label: 'Off duty', dot: 'bg-ink-mute', text: 'text-ink-soft', sub: 'Not on active shift' };
    case 'unknown':
    default:
      return { label: 'Status unknown', dot: 'bg-ink-mute/60', text: 'text-ink-soft', sub: 'No shift schedule set' };
  }
}

function syncBadge(state: SyncState, lastSyncLabel: string) {
  switch (state) {
    case 'connected':
      return { label: `Live · ${lastSyncLabel}`, cls: 'bg-ok/10 text-ok', dot: 'bg-ok' };
    case 'reconnecting':
      return { label: 'Reconnecting…', cls: 'bg-warn/10 text-warn', dot: 'bg-warn' };
    case 'stale':
      return { label: `Stale · ${lastSyncLabel}`, cls: 'bg-warn/10 text-warn', dot: 'bg-warn' };
    case 'error':
    default:
      return { label: 'Unable to sync', cls: 'bg-bad/10 text-bad', dot: 'bg-bad' };
  }
}

function ProfessionalCard({ pro, index, bookingsHref }: { pro: PulseProfessional; index: number; bookingsHref: string }) {
  const meta = statusMeta(pro.state);
  const serviceName = pro.currentBooking?.service?.name;
  const customerName = pro.currentBooking?.customer?.name;

  const content = (
    <div className="flex h-full flex-col gap-2.5 rounded-2xl bg-panel-2 p-3.5 transition-colors hover:opacity-95">
      <div className="flex items-center gap-2.5">
        <span
          className={`grid size-9 shrink-0 place-items-center overflow-hidden rounded-full text-xs font-semibold ${
            AVATAR_TONES[index % AVATAR_TONES.length]
          }`}
        >
          {pro.member.photo_url ? (
            <Image
              unoptimized
              src={pro.member.photo_url}
              alt=""
              width={36}
              height={36}
              className="size-full object-cover"
            />
          ) : (
            getInitials(pro.member.name)
          )}
        </span>
        <strong className="min-w-0 flex-1 truncate text-sm font-semibold text-ink">
          {pro.member.name}
        </strong>
        <span className={`size-2 shrink-0 rounded-full ${meta.dot}`} aria-hidden="true" />
      </div>

      <div className="min-w-0">
        {pro.state === 'occupied' && pro.currentBooking ? (
          <>
            <p className="truncate text-xs font-medium text-brand-ink">
              {[customerName || 'Guest', pro.activeSession?.service_name || serviceName || 'Service']
                .filter(Boolean)
                .join(' · ')}
            </p>
            <p className="mt-0.5 text-[11px] text-ink-soft">
              {pro.elapsedMinutes !== null ? `${pro.elapsedMinutes} min elapsed` : 'In progress'}
            </p>
          </>
        ) : pro.state === 'committed' && pro.currentBooking ? (
          <>
            <p className="truncate text-xs font-medium text-warn">
              {[customerName || 'Guest', serviceName || 'Service'].filter(Boolean).join(' · ')}
            </p>
            <p className="mt-0.5 text-[11px] text-ink-soft">Between services · session not started</p>
          </>
        ) : (
          <>
            <p className={`text-xs font-medium ${meta.text}`}>{meta.label}</p>
            <p className="mt-0.5 truncate text-[11px] text-ink-soft">{meta.sub}</p>
          </>
        )}
      </div>
    </div>
  );

  if (pro.currentBooking) {
    return (
      <Link href={`${bookingsHref}?appointment=${encodeURIComponent(pro.currentBooking.id)}`} className="block">
        {content}
      </Link>
    );
  }
  return content;
}

export default function PulseInteractive({
  snapshot,
  bookingsHref,
  onOpenFloorDisplay,
}: PulseInteractiveProps) {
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
    recoveryRecommendations,
    activityStream,
    syncState,
    lastSyncLabel,
    hasError,
    refetchAll,
  } = snapshot;

  const queryClient = useQueryClient();
  const [recoveryError, setRecoveryError] = useState<string | null>(null);
  const refreshRecovery = () => {
    void queryClient.invalidateQueries({ queryKey: ['floor-snapshot'] });
    void queryClient.invalidateQueries({ queryKey: ['bookings'] });
    refetchAll();
  };
  const assignRecovery = useMutation({
    mutationFn: (recommendationId: string) => apiClient.assignFloorRecovery(recommendationId),
    onMutate: () => setRecoveryError(null),
    onSuccess: refreshRecovery,
    onError: (error: any) =>
      setRecoveryError(error?.response?.data?.message || error?.message || 'Unable to assign customer.'),
  });
  const dismissRecovery = useMutation({
    mutationFn: (recommendationId: string) => apiClient.dismissFloorRecovery(recommendationId),
    onMutate: () => setRecoveryError(null),
    onSuccess: refreshRecovery,
    onError: (error: any) =>
      setRecoveryError(error?.response?.data?.message || error?.message || 'Unable to dismiss recommendation.'),
  });

  const sync = syncBadge(syncState, lastSyncLabel);
  const card = 'min-w-0 rounded-[22px] bg-panel p-4 sm:p-5';
  const nextAppt = upcomingAppointments[0];
  const segments = 12;
  const filledSegments =
    counts.utilization !== null ? Math.round((counts.utilization / 100) * segments) : 0;

  return (
    <div className="mx-auto max-w-6xl min-w-0 space-y-4 px-1.5 py-2 pb-24 text-ink tabular-nums sm:p-4 lg:pb-10">
      {/* Top identity bar */}
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="text-[11px] font-semibold uppercase tracking-[0.14em] text-ink-soft">
          TYBUEL / Pulse
        </p>
        <div className="flex flex-wrap items-center gap-2">
          {identityLabel && (
            <span className="text-xs text-ink-soft">{identityLabel}</span>
          )}
          <span className={`inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-[11px] font-medium ${sync.cls}`}>
            <span className={`size-1.5 rounded-full ${sync.dot}`} />
            {sync.label}
          </span>
          <button
            type="button"
            onClick={onOpenFloorDisplay}
            className="inline-flex items-center gap-1.5 rounded-full bg-brand px-3 py-1.5 text-xs font-semibold text-on-brand transition hover:brightness-105"
          >
            <Maximize2 size={13} />
            Floor Display
          </button>
        </div>
      </div>

      {/* Sync error notice (never presents failed data as live) */}
      {(hasError || syncState === 'stale') && (
        <div
          role="alert"
          className={`flex flex-wrap items-center justify-between gap-3 rounded-2xl px-4 py-3 text-sm ${
            hasError ? 'bg-bad/10 text-bad' : 'bg-warn/10 text-warn'
          }`}
        >
          <span className="inline-flex items-center gap-2">
            <WifiOff size={15} />
            {hasError
              ? 'Unable to retrieve live operational information.'
              : 'Displayed information may be out of date.'}
          </span>
          <button
            type="button"
            onClick={refetchAll}
            className="inline-flex items-center gap-1.5 rounded-full bg-panel px-3 py-1 text-xs font-semibold text-ink"
          >
            <RefreshCw size={12} />
            Retry
          </button>
        </div>
      )}

      {/* Clock + Business Status (separated from Floor Activity) */}
      <header className="flex flex-wrap items-end justify-between gap-4 pt-1 pb-1">
        <div>
          <div className="flex items-baseline gap-2">
            <h1 className="text-4xl font-semibold tracking-tight text-ink sm:text-5xl">
              {clockTime}
            </h1>
            {clockPeriod && (
              <span className="text-lg font-medium text-ink-soft sm:text-xl">{clockPeriod}</span>
            )}
          </div>
          <p className="mt-1 text-sm text-ink-soft">{dateDisplay}</p>
        </div>

        <div className="text-left sm:text-right">
          <p className="text-[10px] font-semibold uppercase tracking-[0.14em] text-ink-soft">
            Business status
          </p>
          <p className="mt-1 inline-flex items-center gap-2 text-lg font-semibold">
            <span
              className={`size-2 rounded-full ${
                operatingStatus === 'open'
                  ? 'bg-ok'
                  : operatingStatus === 'closed'
                    ? 'bg-ink-mute'
                    : 'bg-warn'
              }`}
            />
            <span className={operatingStatus === 'open' ? 'text-ok' : 'text-ink'}>
              {operatingStatus === 'open'
                ? 'Open'
                : operatingStatus === 'closed'
                  ? 'Closed'
                  : 'Hours unavailable'}
            </span>
          </p>
          {hoursLabel && <p className="text-xs text-ink-soft">{hoursLabel}</p>}
        </div>
      </header>

      {/* Floor Activity card */}
      <section className={card}>
        <div className="flex flex-wrap items-end justify-between gap-4">
          <div>
            <p className="text-[10px] font-semibold uppercase tracking-[0.14em] text-ink-soft">
              Floor activity
            </p>
            <h2 className="mt-1 text-xl font-semibold tracking-tight text-ink sm:text-2xl">
              {floorActivity.headline}
            </h2>
          </div>

          <div className="text-left sm:text-right">
            <p className="text-2xl font-semibold tracking-tight text-brand-ink sm:text-3xl">
              {counts.utilization !== null ? `${counts.utilization}%` : '—'}
            </p>
            <p className="text-[11px] text-ink-soft">
              {counts.utilization !== null
                ? 'On-duty professionals in service'
                : 'Utilization unavailable'}
            </p>
          </div>
        </div>

        {/* Segmented utilization strip */}
        <div
          className="mt-4 grid gap-1.5"
          style={{ gridTemplateColumns: `repeat(${segments}, minmax(0, 1fr))` }}
          aria-hidden="true"
        >
          {Array.from({ length: segments }, (_, i) => (
            <span
              key={i}
              className={`h-1.5 rounded-full ${
                counts.utilization !== null && i < filledSegments ? 'bg-brand' : 'bg-panel-2'
              }`}
            />
          ))}
        </div>

        {/* Counters */}
        <div className="mt-4 grid grid-cols-2 gap-4 sm:grid-cols-4">
          <div>
            <strong className="block text-2xl font-semibold text-brand-ink">{counts.inService}</strong>
            <span className="text-xs text-ink-soft">In service</span>
            {counts.committed > 0 && (
              <span className="block text-[11px] text-warn">{counts.committed} between services</span>
            )}
          </div>
          <div>
            <strong className="block text-2xl font-semibold text-ok">{counts.available}</strong>
            <span className="text-xs text-ink-soft">Available</span>
          </div>
          <div>
            <strong className="block text-2xl font-semibold text-warn">{counts.waiting}</strong>
            <span className="text-xs text-ink-soft">Waiting</span>
          </div>
          <div>
            <strong className="block text-2xl font-semibold text-ink-soft">
              {counts.offDuty}
              {counts.unknown > 0 && (
                <span className="ml-1 text-xs font-normal text-ink-mute">
                  +{counts.unknown} unknown
                </span>
              )}
            </strong>
            <span className="text-xs text-ink-soft">Off duty</span>
          </div>
        </div>
      </section>

      {/* Assisted slot recovery — compact recommendations from released capacity */}
      {recoveryRecommendations.length > 0 && (
        <section className={card}>
          <div className="mb-3 flex items-center justify-between gap-2">
            <div>
              <p className="text-[10px] font-semibold uppercase tracking-[0.14em] text-ink-soft">
                Slot recovery
              </p>
              <h2 className="mt-0.5 text-sm font-semibold text-ink">Freed capacity</h2>
            </div>
            <span className="text-xs text-ink-soft">
              {recoveryRecommendations.length} {recoveryRecommendations.length === 1 ? 'opportunity' : 'opportunities'}
            </span>
          </div>
          <div className="space-y-2.5">
            {recoveryRecommendations.slice(0, 3).map(rec => {
              const firstName = (rec.customer.name || 'Guest').trim().split(/\s+/)[0] || 'Guest';
              const assigning = assignRecovery.isPending && assignRecovery.variables === rec.id;
              const dismissing = dismissRecovery.isPending && dismissRecovery.variables === rec.id;
              const busy = assignRecovery.isPending || dismissRecovery.isPending;
              return (
                <div key={rec.id} className="rounded-2xl bg-ok/10 p-3.5">
                  <p className="text-sm font-semibold text-ink">{rec.message}</p>
                  <p className="mt-1 text-xs text-ink-soft">
                    {rec.start_time.slice(0, 5)} · {rec.specialist.name} · {rec.service.name}
                  </p>
                  <div className="mt-3 flex flex-wrap gap-2">
                    <button
                      type="button"
                      onClick={() => assignRecovery.mutate(rec.id)}
                      disabled={busy}
                      className="inline-flex items-center gap-1.5 rounded-full bg-ok/20 px-3 py-1.5 text-xs font-semibold text-ok transition hover:bg-ok/30 disabled:opacity-50"
                    >
                      <CheckCircle2 size={13} />
                      {assigning ? 'Assigning…' : `Assign ${firstName}`}
                    </button>
                    <button
                      type="button"
                      onClick={() => dismissRecovery.mutate(rec.id)}
                      disabled={busy}
                      className="inline-flex items-center gap-1.5 rounded-full bg-panel px-3 py-1.5 text-xs font-semibold text-ink-soft transition hover:text-ink disabled:opacity-50"
                    >
                      <X size={13} />
                      {dismissing ? 'Dismissing…' : 'Dismiss'}
                    </button>
                  </div>
                </div>
              );
            })}
          </div>
          {recoveryError && (
            <p role="alert" className="mt-3 rounded-xl bg-bad/10 px-3 py-2 text-xs text-bad">
              {recoveryError}
            </p>
          )}
        </section>
      )}

      {/* Main asymmetric row: Live Floor + Side Stack */}
      <div className="grid gap-4 lg:grid-cols-[minmax(0,1.55fr)_minmax(0,1fr)]">
        {/* Live Floor */}
        <section className={card + ' flex flex-col'}>
          <div className="mb-3.5 flex items-center justify-between gap-2">
            <h2 className="text-sm font-semibold text-ink">Live Floor</h2>
            <span className="text-xs text-ink-soft">
              {operatingStatus === 'closed' && counts.inService === 0
                ? 'Outside operating hours'
                : `${counts.onDuty} on duty`}
            </span>
          </div>

          {!professionals.length ? (
            <p className="rounded-2xl bg-panel-2 p-4 text-sm text-ink-soft">
              No active team members in this location.
            </p>
          ) : (
            <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
              {professionals.map((pro, i) => (
                <ProfessionalCard
                  key={pro.member.id}
                  pro={pro}
                  index={i}
                  bookingsHref={bookingsHref}
                />
              ))}
            </div>
          )}
        </section>

        {/* Right column: Next up, Waiting queue, Needs attention */}
        <div className="space-y-4">
          <section className={card}>
            <div className="mb-3 flex items-center justify-between gap-2">
              <h2 className="text-sm font-semibold text-ink">Next up</h2>
              <Link
                href={bookingsHref}
                className="inline-flex items-center gap-1 text-xs font-semibold text-brand-ink"
              >
                Agenda <ArrowUpRight size={13} />
              </Link>
            </div>
            {!nextAppt ? (
              <p className="text-xs text-ink-soft">No remaining appointments today.</p>
            ) : (
              <div className="space-y-2.5">
                <Link
                  href={`${bookingsHref}?appointment=${encodeURIComponent(nextAppt.id)}`}
                  className="block rounded-2xl bg-brand/10 p-3.5 transition hover:bg-brand/15"
                >
                  <p className="text-2xl font-semibold tracking-tight text-ink">
                    {nextAppt.time.slice(0, 5)}
                  </p>
                  <p className="mt-0.5 text-sm font-semibold text-ink">
                    {nextAppt.customer?.name || 'Guest'}
                  </p>
                  <p className="text-xs text-ink-soft">
                    {[nextAppt.service?.name, nextAppt.specialist?.name || nextAppt.staff?.name || 'Unassigned']
                      .filter(Boolean)
                      .join(' · ')}
                  </p>
                </Link>
                {upcomingAppointments.slice(1, 3).map(b => (
                  <Link
                    key={b.id}
                    href={`${bookingsHref}?appointment=${encodeURIComponent(b.id)}`}
                    className="flex items-center gap-3 border-t border-edge-soft pt-2.5 text-sm hover:opacity-80"
                  >
                    <time className="w-12 shrink-0 font-semibold">{b.time.slice(0, 5)}</time>
                    <div className="min-w-0 flex-1">
                      <strong className="block truncate">{b.customer?.name || 'Guest'}</strong>
                      <span className="block truncate text-xs text-ink-soft">
                        {[b.service?.name, b.specialist?.name || b.staff?.name || 'Unassigned'].filter(Boolean).join(' · ')}
                      </span>
                    </div>
                  </Link>
                ))}
              </div>
            )}
          </section>

          <section className={card}>
            <h2 className="mb-3 text-sm font-semibold text-ink">Waiting queue</h2>
            {!waitingQueue.length ? (
              <p className="text-xs text-ink-soft">No customers waiting.</p>
            ) : (
              <div className="divide-y divide-edge-soft">
                {waitingQueue.map(b => {
                  const waited = b.arrived_at ? elapsedMinutesFrom(b.arrived_at, now.getTime()) : null;
                  return (
                    <Link
                      key={b.id}
                      href={`${bookingsHref}?appointment=${encodeURIComponent(b.id)}`}
                      className="flex items-center justify-between gap-2 py-2.5 first:pt-0 last:pb-0 hover:opacity-80"
                    >
                      <div className="min-w-0">
                        <strong className="block truncate text-sm">{b.customer?.name || 'Guest'}</strong>
                        <span className="block truncate text-xs text-ink-soft">
                          {b.service?.name || 'Appointment'}
                        </span>
                      </div>
                      <span className="shrink-0 text-xs font-semibold text-warn">
                        {waited !== null ? `${waited} min` : 'Waiting'}
                      </span>
                    </Link>
                  );
                })}
              </div>
            )}
          </section>

          <section className={card}>
            <h2 className="mb-3 text-sm font-semibold text-ink">Needs attention</h2>
            {!attentionItems.length ? (
              <div className="rounded-2xl bg-ok/10 p-3">
                <p className="flex items-center gap-2 text-sm font-semibold text-ok">
                  <CheckCircle2 size={15} />
                  All caught up
                </p>
                <p className="mt-0.5 text-xs text-ink-soft">No unresolved operational matters.</p>
              </div>
            ) : (
              <div className="space-y-2">
                {attentionItems.slice(0, 4).map(item => (
                  <Link
                    key={item.id}
                    href={item.bookingId ? `${bookingsHref}?appointment=${encodeURIComponent(item.bookingId)}` : bookingsHref}
                    className="block rounded-2xl bg-warn/10 p-3 text-xs transition hover:opacity-90"
                  >
                    <p className="flex items-center gap-1.5 font-semibold text-warn">
                      <AlertCircle size={13} />
                      {item.label}
                    </p>
                    <p className="mt-0.5 text-ink-soft">{item.detail}</p>
                  </Link>
                ))}
              </div>
            )}
          </section>
        </div>
      </div>

      {/* Activity stream — strictly real booking events in location timezone */}
      <section className={card}>
        <div className="mb-3 flex items-center justify-between gap-2">
          <h2 className="text-sm font-semibold text-ink">Activity stream</h2>
          <span className="text-xs text-ink-soft">Today’s activity</span>
        </div>
        {!activityStream.length ? (
          <p className="text-xs text-ink-soft">No recent operational activity.</p>
        ) : (
          <div className="divide-y divide-edge-soft">
            {activityStream.map(ev => (
              <div key={ev.id} className="flex items-center gap-3 py-2.5 text-sm first:pt-0 last:pb-0">
                <span className="grid size-8 shrink-0 place-items-center rounded-xl bg-brand/10 text-brand-ink">
                  <ArrowUpRight size={14} />
                </span>
                <div className="min-w-0 flex-1">
                  <strong className="block truncate text-sm font-medium text-ink">{ev.title}</strong>
                  <span className="block truncate text-xs text-ink-soft">{ev.detail}</span>
                </div>
                <time className="shrink-0 text-xs font-medium text-ink-soft">{ev.formattedTime}</time>
              </div>
            ))}
          </div>
        )}
      </section>
    </div>
  );
}
