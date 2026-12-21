'use client';

import { useState, useEffect } from 'react';
import Link from 'next/link';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  MapPin,
  Clock,
  Users,
  Scissors,
  ShieldAlert,
  X,
  Loader2,
  Check,
  AlertCircle,
} from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { ORGANIZATION_PEOPLE_ROUTE } from '@/lib/organization';

export interface LocationConfigTarget {
  id: string;
  name?: string | null;
  address?: string | null;
  city?: string | null;
  country?: string | null;
  phone?: string | null;
  email?: string | null;
  timezone?: string | null;
  is_primary?: boolean;
  is_active?: boolean;
  is_open?: boolean;
  accepting_online_bookings?: boolean;
  provider_id?: string | null;
  provider?: {
    id: string;
    display_name?: string | null;
    slug?: string | null;
  } | null;
}

interface LocationConfigModalProps {
  location: LocationConfigTarget | null;
  onClose: () => void;
  onUpdated?: () => void;
}

type TabKey = 'details' | 'hours' | 'workforce' | 'services' | 'booking';

const DAYS = [
  'Monday',
  'Tuesday',
  'Wednesday',
  'Thursday',
  'Friday',
  'Saturday',
  'Sunday',
] as const;

export default function LocationConfigModal({
  location,
  onClose,
  onUpdated,
}: LocationConfigModalProps) {
  const queryClient = useQueryClient();
  const [tab, setTab] = useState<TabKey>('details');
  const [feedback, setFeedback] = useState<{ type: 'ok' | 'err'; text: string } | null>(null);

  // Details form
  const [name, setName] = useState('');
  const [address, setAddress] = useState('');
  const [city, setCity] = useState('');
  const [country, setCountry] = useState('');
  const [phone, setPhone] = useState('');
  const [email, setEmail] = useState('');
  const [timezone, setTimezone] = useState('Africa/Kampala');
  const [isActive, setIsActive] = useState(true);
  const [isOpen, setIsOpen] = useState(true);
  const [acceptingOnline, setAcceptingOnline] = useState(true);

  // Hours state
  const [schedules, setSchedules] = useState<
    Array<{ day_of_week: string; open_time: string; close_time: string; is_closed: boolean }>
  >(
    DAYS.map((d) => ({
      day_of_week: d,
      open_time: '09:00',
      close_time: '18:00',
      is_closed: d === 'Sunday',
    }))
  );

  // Booking config state
  const [advanceDays, setAdvanceDays] = useState<string>('');
  const [minNoticeHours, setMinNoticeHours] = useState<string>('');
  const [allowOnlineBooking, setAllowOnlineBooking] = useState(true);

  useEffect(() => {
    if (!location) return;
    setTab('details');
    setFeedback(null);
    setName(location.name ?? '');
    setAddress(location.address ?? '');
    setCity(location.city ?? '');
    setCountry(location.country ?? '');
    setPhone(location.phone ?? '');
    setEmail(location.email ?? '');
    setTimezone(location.timezone ?? 'Africa/Kampala');
    setIsActive(location.is_active ?? true);
    setIsOpen(location.is_open ?? true);
    setAcceptingOnline(location.accepting_online_bookings ?? true);
  }, [location]);

  // Queries for sub-tabs
  const { data: schedulesData, isLoading: loadingSchedules } = useQuery({
    queryKey: ['organization', 'location-schedules', location?.id],
    queryFn: () => apiClient.getOrganizationLocationSchedules(location!.id),
    enabled: !!location && tab === 'hours',
    retry: false,
  });

  useEffect(() => {
    const rows: any[] = schedulesData?.schedules ?? [];
    if (rows.length > 0) {
      setSchedules(
        DAYS.map((day) => {
          const match = rows.find((r) => r.day_of_week === day);
          return {
            day_of_week: day,
            open_time: (match?.open_time ?? '09:00:00').slice(0, 5),
            close_time: (match?.close_time ?? '18:00:00').slice(0, 5),
            is_closed: match ? !!match.is_closed : day === 'Sunday',
          };
        })
      );
    }
  }, [schedulesData]);

  const { data: workforceData, isLoading: loadingWorkforce } = useQuery({
    queryKey: ['organization', 'people', 'workforce'],
    queryFn: () => apiClient.getOrganizationWorkforce(),
    enabled: !!location && tab === 'workforce',
    retry: false,
  });

  const {
    data: branchServicesData,
    isLoading: loadingBranchServices,
    refetch: refetchBranchServices,
  } = useQuery({
    queryKey: ['location', 'branch-services', location?.id],
    queryFn: () => apiClient.getLocationBranchServices(location!.id),
    enabled: !!location && tab === 'services',
    retry: false,
  });

  const { data: providerServicesData } = useQuery({
    queryKey: ['provider', 'services', location?.provider_id],
    queryFn: () => apiClient.getServices({ provider_id: location?.provider_id }),
    enabled: !!location && tab === 'services',
    retry: false,
  });

  const {
    data: bookingConfigData,
    isLoading: loadingBookingConfig,
    error: bookingConfigError,
  } = useQuery({
    queryKey: ['location', 'booking-config', location?.id],
    queryFn: () => apiClient.getLocationBookingConfig(location!.id),
    enabled: !!location && tab === 'booking',
    retry: false,
  });

  useEffect(() => {
    const cfg = bookingConfigData?.config ?? bookingConfigData?.data ?? bookingConfigData;
    if (cfg && typeof cfg === 'object') {
      const bp = cfg.booking_policy ?? {};
      const ap = cfg.availability_policy ?? {};
      setAdvanceDays(
        ap.advance_booking_days != null ? String(ap.advance_booking_days) : ''
      );
      setMinNoticeHours(
        ap.min_notice_hours != null ? String(ap.min_notice_hours) : ''
      );
      setAllowOnlineBooking(bp.allow_online_booking ?? true);
    }
  }, [bookingConfigData]);

  const saveDetailsMutation = useMutation({
    mutationFn: () =>
      apiClient.updateOrganizationLocation(location!.id, {
        name: name.trim(),
        address: address.trim(),
        city: city.trim() || null,
        country: country.trim() || null,
        phone: phone.trim() || null,
        email: email.trim() || null,
        timezone: timezone.trim() || 'Africa/Kampala',
        is_active: isActive,
        is_open: isOpen,
        accepting_online_bookings: acceptingOnline,
      }),
    onSuccess: async () => {
      setFeedback({ type: 'ok', text: 'Location details saved.' });
      await queryClient.invalidateQueries({ queryKey: ['organization', 'locations'] });
      onUpdated?.();
    },
    onError: (err: any) => {
      setFeedback({
        type: 'err',
        text: err?.response?.data?.message || 'Failed to update location.',
      });
    },
  });

  const saveHoursMutation = useMutation({
    mutationFn: () =>
      apiClient.updateOrganizationLocationSchedules(
        location!.id,
        schedules.map((s) => ({
          day_of_week: s.day_of_week,
          open_time: s.is_closed ? null : `${s.open_time}:00`,
          close_time: s.is_closed ? null : `${s.close_time}:00`,
          is_closed: s.is_closed,
        }))
      ),
    onSuccess: () => setFeedback({ type: 'ok', text: 'Operating hours saved.' }),
    onError: (err: any) =>
      setFeedback({
        type: 'err',
        text: err?.response?.data?.message || 'Failed to save operating hours.',
      }),
  });

  const toggleServiceMutation = useMutation({
    mutationFn: async ({ serviceId, enabled }: { serviceId: string; enabled: boolean }) => {
      if (enabled) {
        return apiClient.detachLocationBranchService(location!.id, serviceId);
      }
      return apiClient.attachLocationBranchService(location!.id, serviceId);
    },
    onSuccess: () => {
      refetchBranchServices();
      setFeedback({ type: 'ok', text: 'Location service availability updated.' });
    },
    onError: (err: any) =>
      setFeedback({
        type: 'err',
        text: err?.response?.data?.message || 'Failed to update service availability.',
      }),
  });

  const saveBookingMutation = useMutation({
    mutationFn: () =>
      apiClient.updateLocationBookingConfig(location!.id, {
        availability_policy: {
          advance_booking_days: advanceDays ? Number(advanceDays) : null,
          min_notice_hours: minNoticeHours ? Number(minNoticeHours) : null,
        },
        booking_policy: {
          allow_online_booking: allowOnlineBooking,
        },
      }),
    onSuccess: () => setFeedback({ type: 'ok', text: 'Booking rules saved.' }),
    onError: (err: any) => {
      const msg =
        err?.response?.status === 403
          ? 'Your current plan does not include per-location booking rules.'
          : err?.response?.data?.message || 'Failed to save booking rules.';
      setFeedback({ type: 'err', text: msg });
    },
  });

  if (!location) return null;

  const providerId = location.provider_id ?? location.provider?.id ?? null;
  const branchServices: any[] = branchServicesData?.services ?? [];
  const enabledServiceIds = new Set(branchServices.map((s) => s.id));
  const allProviderServices: any[] = Array.isArray(providerServicesData?.data)
    ? providerServicesData.data
    : Array.isArray(providerServicesData?.services)
      ? providerServicesData.services
      : Array.isArray(providerServicesData)
        ? providerServicesData
        : [];

  const assignedWorkforce = (workforceData?.people ?? []).filter((person: any) =>
    (person.provider_access ?? []).some(
      (a: any) =>
        a.provider_id === providerId &&
        (a.authority_scope === 'provider_wide' ||
          (a.locations ?? []).some((l: any) => l.id === location.id))
    )
  );

  const tabs: Array<{ id: TabKey; label: string; icon: any }> = [
    { id: 'details', label: 'Details', icon: MapPin },
    { id: 'hours', label: 'Hours', icon: Clock },
    { id: 'workforce', label: 'Team', icon: Users },
    { id: 'services', label: 'Services', icon: Scissors },
    { id: 'booking', label: 'Booking', icon: ShieldAlert },
  ];

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-3 sm:p-4 bg-[var(--overlay)] backdrop-blur-sm">
      <div className="w-full max-w-2xl bg-panel border border-edge rounded-2xl shadow-2xl overflow-hidden flex flex-col max-h-[90dvh]">
        <div className="flex items-center justify-between px-5 py-3.5 border-b border-edge-soft">
          <div className="min-w-0">
            <h2 className="font-display text-base font-bold text-ink truncate">
              {location.name || 'Configure Location'}
            </h2>
            {location.provider?.display_name && (
              <p className="text-[11px] text-ink-mute truncate">{location.provider.display_name}</p>
            )}
          </div>
          <button
            type="button"
            onClick={onClose}
            className="p-1.5 rounded-lg text-ink-soft hover:text-ink hover:bg-panel-2 transition-colors cursor-pointer"
          >
            <X className="w-4 h-4" />
          </button>
        </div>

        {/* Compact tab bar */}
        <div className="flex gap-1 px-4 pt-2 border-b border-edge-soft overflow-x-auto scrollbar-hide">
          {tabs.map((t) => {
            const Icon = t.icon;
            const active = tab === t.id;
            return (
              <button
                key={t.id}
                type="button"
                onClick={() => {
                  setTab(t.id);
                  setFeedback(null);
                }}
                className={`inline-flex items-center gap-1.5 px-3 py-2 text-xs font-medium border-b-2 transition-colors shrink-0 cursor-pointer ${
                  active
                    ? 'border-brand text-brand-ink'
                    : 'border-transparent text-ink-soft hover:text-ink'
                }`}
              >
                <Icon className="w-3.5 h-3.5" />
                {t.label}
              </button>
            );
          })}
        </div>

        <div className="p-5 overflow-y-auto space-y-4 flex-1">
          {feedback && (
            <div
              className={`p-2.5 rounded-xl text-xs flex items-center gap-2 border ${
                feedback.type === 'ok'
                  ? 'bg-ok/10 border-ok/25 text-ok'
                  : 'bg-bad/10 border-bad/25 text-bad'
              }`}
            >
              {feedback.type === 'ok' ? (
                <Check className="w-3.5 h-3.5 shrink-0" />
              ) : (
                <AlertCircle className="w-3.5 h-3.5 shrink-0" />
              )}
              <span>{feedback.text}</span>
            </div>
          )}

          {tab === 'details' && (
            <form
              onSubmit={(e) => {
                e.preventDefault();
                saveDetailsMutation.mutate();
              }}
              className="space-y-3"
            >
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label className="block text-xs font-medium text-ink-soft mb-1">Name *</label>
                  <input
                    type="text"
                    value={name}
                    onChange={(e) => setName(e.target.value)}
                    className="w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-sm text-ink"
                    required
                  />
                </div>
                <div>
                  <label className="block text-xs font-medium text-ink-soft mb-1">Timezone</label>
                  <input
                    type="text"
                    value={timezone}
                    onChange={(e) => setTimezone(e.target.value)}
                    className="w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-sm text-ink"
                  />
                </div>
              </div>

              <div>
                <label className="block text-xs font-medium text-ink-soft mb-1">Address *</label>
                <input
                  type="text"
                  value={address}
                  onChange={(e) => setAddress(e.target.value)}
                  className="w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-sm text-ink"
                  required
                />
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label className="block text-xs font-medium text-ink-soft mb-1">City</label>
                  <input
                    type="text"
                    value={city}
                    onChange={(e) => setCity(e.target.value)}
                    className="w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-sm text-ink"
                  />
                </div>
                <div>
                  <label className="block text-xs font-medium text-ink-soft mb-1">Country</label>
                  <input
                    type="text"
                    value={country}
                    onChange={(e) => setCountry(e.target.value)}
                    className="w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-sm text-ink"
                  />
                </div>
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label className="block text-xs font-medium text-ink-soft mb-1">Phone</label>
                  <input
                    type="text"
                    value={phone}
                    onChange={(e) => setPhone(e.target.value)}
                    className="w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-sm text-ink"
                  />
                </div>
                <div>
                  <label className="block text-xs font-medium text-ink-soft mb-1">Email</label>
                  <input
                    type="email"
                    value={email}
                    onChange={(e) => setEmail(e.target.value)}
                    className="w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-sm text-ink"
                  />
                </div>
              </div>

              <div className="flex flex-wrap gap-4 pt-1 text-xs text-ink">
                <label className="inline-flex items-center gap-2 cursor-pointer">
                  <input type="checkbox" checked={isActive} onChange={(e) => setIsActive(e.target.checked)} />
                  Active
                </label>
                <label className="inline-flex items-center gap-2 cursor-pointer">
                  <input type="checkbox" checked={isOpen} onChange={(e) => setIsOpen(e.target.checked)} />
                  Open
                </label>
                <label className="inline-flex items-center gap-2 cursor-pointer">
                  <input
                    type="checkbox"
                    checked={acceptingOnline}
                    onChange={(e) => setAcceptingOnline(e.target.checked)}
                  />
                  Online Bookings
                </label>
              </div>

              <div className="flex justify-end pt-2">
                <button
                  type="submit"
                  disabled={saveDetailsMutation.isPending}
                  className="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-brand-gradient text-on-brand text-xs font-semibold cursor-pointer"
                >
                  {saveDetailsMutation.isPending && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
                  Save Details
                </button>
              </div>
            </form>
          )}

          {tab === 'hours' && (
            <div className="space-y-3">
              {loadingSchedules ? (
                <p className="text-xs text-ink-soft">Loading operating hours…</p>
              ) : (
                <>
                  <div className="space-y-2">
                    {schedules.map((row, idx) => (
                      <div
                        key={row.day_of_week}
                        className="flex flex-wrap items-center justify-between gap-2 px-3 py-2 rounded-xl bg-panel-2/60 border border-edge-soft text-xs"
                      >
                        <span className="w-24 font-medium text-ink">{row.day_of_week}</span>
                        <label className="inline-flex items-center gap-1.5 text-ink-soft cursor-pointer">
                          <input
                            type="checkbox"
                            checked={!row.is_closed}
                            onChange={(e) => {
                              const next = [...schedules];
                              next[idx] = { ...row, is_closed: !e.target.checked };
                              setSchedules(next);
                            }}
                          />
                          Open
                        </label>
                        {!row.is_closed ? (
                          <div className="flex items-center gap-1.5">
                            <input
                              type="time"
                              value={row.open_time}
                              onChange={(e) => {
                                const next = [...schedules];
                                next[idx] = { ...row, open_time: e.target.value };
                                setSchedules(next);
                              }}
                              className="px-2 py-1 rounded-lg bg-panel border border-edge text-ink"
                            />
                            <span className="text-ink-mute">–</span>
                            <input
                              type="time"
                              value={row.close_time}
                              onChange={(e) => {
                                const next = [...schedules];
                                next[idx] = { ...row, close_time: e.target.value };
                                setSchedules(next);
                              }}
                              className="px-2 py-1 rounded-lg bg-panel border border-edge text-ink"
                            />
                          </div>
                        ) : (
                          <span className="text-ink-mute italic">Closed</span>
                        )}
                      </div>
                    ))}
                  </div>
                  <div className="flex justify-end pt-1">
                    <button
                      type="button"
                      onClick={() => saveHoursMutation.mutate()}
                      disabled={saveHoursMutation.isPending}
                      className="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-brand-gradient text-on-brand text-xs font-semibold cursor-pointer"
                    >
                      {saveHoursMutation.isPending && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
                      Save Hours
                    </button>
                  </div>
                </>
              )}
            </div>
          )}

          {tab === 'workforce' && (
            <div className="space-y-3">
              {loadingWorkforce ? (
                <p className="text-xs text-ink-soft">Loading team assignments…</p>
              ) : assignedWorkforce.length === 0 ? (
                <p className="text-xs text-ink-soft">No team members assigned to this location yet.</p>
              ) : (
                <div className="space-y-2">
                  {assignedWorkforce.map((person: any) => (
                    <div
                      key={person.id}
                      className="flex items-center justify-between px-3 py-2 rounded-xl bg-panel-2/60 border border-edge-soft text-xs"
                    >
                      <div className="min-w-0">
                        <p className="font-medium text-ink truncate">{person.name || person.email}</p>
                        <p className="text-ink-mute truncate">{person.email}</p>
                      </div>
                      <span className="px-2 py-0.5 rounded-full bg-panel border border-edge text-[11px] text-ink-soft">
                        Assigned
                      </span>
                    </div>
                  ))}
                </div>
              )}
              <div className="pt-1">
                <Link
                  href={ORGANIZATION_PEOPLE_ROUTE}
                  onClick={onClose}
                  className="text-xs font-medium text-brand-ink hover:underline"
                >
                  Manage location access in People →
                </Link>
              </div>
            </div>
          )}

          {tab === 'services' && (
            <div className="space-y-2.5">
              {loadingBranchServices ? (
                <p className="text-xs text-ink-soft">Loading services…</p>
              ) : allProviderServices.length === 0 ? (
                <p className="text-xs text-ink-soft">No services defined for this business yet.</p>
              ) : (
                allProviderServices.map((svc: any) => {
                  const enabled = enabledServiceIds.has(svc.id);
                  return (
                    <div
                      key={svc.id}
                      className="flex items-center justify-between px-3 py-2 rounded-xl bg-panel-2/60 border border-edge-soft text-xs"
                    >
                      <div className="min-w-0">
                        <p className="font-medium text-ink truncate">{svc.name}</p>
                        <p className="text-ink-mute">{svc.duration} min</p>
                      </div>
                      <button
                        type="button"
                        disabled={toggleServiceMutation.isPending}
                        onClick={() =>
                          toggleServiceMutation.mutate({ serviceId: svc.id, enabled })
                        }
                        className={`px-3 py-1 rounded-lg font-medium transition-colors cursor-pointer ${
                          enabled
                            ? 'bg-ok/15 text-ok border border-ok/25'
                            : 'bg-panel border border-edge text-ink-soft hover:text-ink'
                        }`}
                      >
                        {enabled ? 'Enabled' : 'Enable'}
                      </button>
                    </div>
                  );
                })
              )}
            </div>
          )}

          {tab === 'booking' && (
            <div className="space-y-3">
              {loadingBookingConfig ? (
                <p className="text-xs text-ink-soft">Loading booking rules…</p>
              ) : bookingConfigError ? (
                <p className="text-xs text-ink-soft">
                  Per-location booking rules require an active plan entitlement or provider access.
                </p>
              ) : (
                <form
                  onSubmit={(e) => {
                    e.preventDefault();
                    saveBookingMutation.mutate();
                  }}
                  className="space-y-3"
                >
                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                      <label className="block text-xs font-medium text-ink-soft mb-1">
                        Advance Booking (days)
                      </label>
                      <input
                        type="number"
                        min={1}
                        value={advanceDays}
                        onChange={(e) => setAdvanceDays(e.target.value)}
                        placeholder="Inherit business default"
                        className="w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-sm text-ink"
                      />
                    </div>
                    <div>
                      <label className="block text-xs font-medium text-ink-soft mb-1">
                        Minimum Notice (hours)
                      </label>
                      <input
                        type="number"
                        min={0}
                        value={minNoticeHours}
                        onChange={(e) => setMinNoticeHours(e.target.value)}
                        placeholder="Inherit business default"
                        className="w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-sm text-ink"
                      />
                    </div>
                  </div>
                  <label className="inline-flex items-center gap-2 text-xs text-ink cursor-pointer">
                    <input
                      type="checkbox"
                      checked={allowOnlineBooking}
                      onChange={(e) => setAllowOnlineBooking(e.target.checked)}
                    />
                    Allow online booking at this location
                  </label>
                  <div className="flex justify-end pt-1">
                    <button
                      type="submit"
                      disabled={saveBookingMutation.isPending}
                      className="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-brand-gradient text-on-brand text-xs font-semibold cursor-pointer"
                    >
                      {saveBookingMutation.isPending && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
                      Save Booking Rules
                    </button>
                  </div>
                </form>
              )}
            </div>
          )}
        </div>
      </div>
    </div>
  );
}
