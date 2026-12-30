'use client';

import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Clock3, LoaderCircle } from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { portalApiClient } from '@/lib/portal-api-client';
import { useState } from 'react';

type Delay = {
  booking_id: string;
  service?: string | null;
  professional?: string | null;
  original_start: string;
  projected_start: string;
  expected_delay_minutes: number;
  uncertain: boolean;
  arrival_state: 'arrived' | 'waiting' | 'expected_later';
  resolution_state: string;
};

type Audience = 'business' | 'specialist' | 'customer';
type DelayOptions = {
  switch_professionals: Array<{ specialist_id: string; professional: string; date: string; time: string }>;
  reschedule_slots: Array<{ date: string; time: string }>;
};

export default function DelayIntelligencePanel({ audience = 'business' }: { audience?: Audience }) {
  const queryClient = useQueryClient();
  const [expanded, setExpanded] = useState<string | null>(null);
  const [choices, setChoices] = useState<Record<string, DelayOptions>>({});
  const [busy, setBusy] = useState<string | null>(null);
  const endpoint = audience === 'customer' ? '/portal/bookings/delays' : audience === 'specialist' ? '/v1/specialist-portal/delays' : '/v1/bookings/delays';
  const query = useQuery({
    queryKey: ['flow-delays', audience],
    queryFn: async () => {
      const response = audience === 'customer' ? await portalApiClient.get(endpoint) : await apiClient.get(endpoint);
      return (response?.delays ?? []) as Delay[];
    },
    staleTime: 30_000,
    retry: (failureCount, error) => {
      const status = (error as { response?: { status?: number } })?.response?.status;
      return status !== 401 && status !== 403 && status !== 404 && failureCount < 1;
    },
    refetchInterval: query => query.state.error ? false : 60_000,
  });

  async function keepReservation(bookingId: string) {
    const path = audience === 'customer' ? `/portal/bookings/${bookingId}/delay-resolution/wait` : `/v1/bookings/${bookingId}/delay-resolution/wait`;
    if (audience === 'customer') await portalApiClient.post(path, {});
    else await apiClient.post(path, {});
    await queryClient.invalidateQueries({ queryKey: ['flow-delays'] });
  }

  async function loadOptions(bookingId: string) {
    if (choices[bookingId]) { setExpanded(expanded === bookingId ? null : bookingId); return; }
    const path = audience === 'customer' ? `/portal/bookings/${bookingId}/delay-options` : `/v1/bookings/${bookingId}/delay-options`;
    const response = audience === 'customer' ? await portalApiClient.get(path) : await apiClient.get(path);
    setChoices(current => ({ ...current, [bookingId]: response?.options ?? { switch_professionals: [], reschedule_slots: [] } }));
    setExpanded(bookingId);
  }

  async function choose(bookingId: string, action: 'switch_professional' | 'reschedule', choice: { specialist_id?: string; date: string; time: string }) {
    setBusy(bookingId);
    try {
      if (audience === 'customer') {
        await portalApiClient.post(`/portal/bookings/${bookingId}/reschedule`, { date: choice.date, time: choice.time });
      } else {
        await apiClient.post(`/v1/bookings/${bookingId}/delay-resolution`, {
          action, date: choice.date, time: choice.time, specialist_id: choice.specialist_id,
        });
      }
      await queryClient.invalidateQueries();
    } finally {
      setBusy(null);
    }
  }

  if (query.isLoading || !query.data?.length) return null;
  return (
    <section aria-label="Projected service delays" className="rounded-2xl border border-warn/25 bg-panel px-4 py-3 text-ink">
      <div className="mb-2 flex items-center gap-2 text-sm font-semibold"><Clock3 size={16} className="text-warn" /> Projected service delays</div>
      <ul className="divide-y divide-edge-soft">
        {query.data.map((delay) => (
          <li key={`${delay.booking_id}:${delay.original_start}`} className="flex flex-wrap items-center justify-between gap-3 py-2 text-sm">
            <div className="min-w-0">
              <p className="font-medium">{delay.service || 'Appointment'}{delay.professional ? ` · ${delay.professional}` : ''}</p>
              <p className="text-xs text-ink-soft">
                Reserved {new Date(delay.original_start).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })} · projected about {delay.expected_delay_minutes} min later
                {delay.uncertain ? ' · estimate may change' : ''}
              </p>
            </div>
            {audience !== 'specialist' && <div className="flex flex-wrap gap-2">
              {delay.resolution_state !== 'open' && <button type="button" disabled={busy === delay.booking_id} onClick={() => void keepReservation(delay.booking_id)} className="rounded-full border border-edge-soft px-3 py-1 text-xs font-medium hover:bg-panel-2 disabled:opacity-50">
                Keep reservation and wait
              </button>}
              <button type="button" disabled={busy === delay.booking_id} onClick={() => void loadOptions(delay.booking_id)} className="rounded-full border border-edge-soft px-3 py-1 text-xs font-medium hover:bg-panel-2 disabled:opacity-50">
                Review available options
              </button>
            </div>}
            {delay.resolution_state === 'open' && <span className="text-xs text-ink-soft">Waiting for preferred professional</span>}
            {expanded === delay.booking_id && choices[delay.booking_id] && <div className="w-full space-y-2 rounded-xl bg-panel-2 p-3">
              {choices[delay.booking_id].switch_professionals.map(option => <button key={option.specialist_id} type="button" disabled={busy === delay.booking_id} onClick={() => void choose(delay.booking_id, 'switch_professional', option)} className="block text-left text-xs font-medium underline disabled:opacity-50">
                Switch to {option.professional} at {option.time}
              </button>)}
              {choices[delay.booking_id].reschedule_slots.map(option => <button key={`${option.date}:${option.time}`} type="button" disabled={busy === delay.booking_id} onClick={() => void choose(delay.booking_id, 'reschedule', option)} className="block text-left text-xs font-medium underline disabled:opacity-50">
                Reschedule to {new Date(`${option.date}T${option.time}:00`).toLocaleString([], { weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })}
              </button>)}
              {!choices[delay.booking_id].switch_professionals.length && !choices[delay.booking_id].reschedule_slots.length && <p className="text-xs text-ink-soft">No verified alternatives are available right now.</p>}
            </div>}
          </li>
        ))}
      </ul>
      {query.isFetching && <LoaderCircle aria-label="Refreshing delays" size={14} className="mt-2 animate-spin text-ink-soft" />}
    </section>
  );
}
