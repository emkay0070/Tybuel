'use client';

import Link from 'next/link';
import { useMemo, useState } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { Building2, MapPin, ArrowUpRight, Users, Plus, X, Loader2, AlertCircle, Settings2 } from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { useRole } from '@/contexts/RoleContext';
import LocationConfigModal, { type LocationConfigTarget } from '@/components/locations/LocationConfigModal';
import { PageHeader } from '@/components/ui/page-header';
import { Button } from '@/components/ui/button';
import { providerRoutes } from '@/lib/routes';
import {
  ORGANIZATION_PEOPLE_ROUTE,
  formatLocationAddress,
  providerTypeLabel,
  type OrganizationLocationEntry,
  type OrganizationProvider,
} from '@/lib/organization';

/**
 * Organization-wide Location portfolio plus the post-onboarding
 * "Add location" (branch) action (PR-2 D7).
 *
 * Sourced from `GET /v1/organization/locations`, which returns every Location
 * of every Provider owned by the resolved Organization (scoped server-side by
 * the Organization's Providers and by the `locations` RLS policy). Locations
 * are grouped by their parent business so ownership is unambiguous.
 *
 * Creation goes through `POST /v1/organization/locations`, which enforces
 * Organization ownership, administrative authority, the plan's BRANCH
 * entitlement (under the Provider row lock) and primary-Location integrity —
 * this page never bypasses those checks.
 */
export default function ConsoleLocationsPage() {
  const [isAddOpen, setIsAddOpen] = useState(false);
  const [configLocation, setConfigLocation] = useState<LocationConfigTarget | null>(null);

  const { data, isLoading, isError } = useQuery({
    queryKey: ['organization', 'locations'],
    queryFn: () => apiClient.getOrganizationLocations(),
    retry: false,
  });

  const {
    data: workforceData,
    isLoading: isWorkforceLoading,
    isError: isWorkforceError,
  } = useQuery({
    queryKey: ['organization', 'people', 'workforce'],
    queryFn: () => apiClient.getOrganizationWorkforce(),
    retry: false,
  });

  const locations: OrganizationLocationEntry[] = data?.locations ?? [];

  // Count ProviderUser access only (never Staff profiles or Specialist assignments),
  // scoped strictly to each Location's parent Provider.
  const { providerWideByProvider, locationScopedByLocation } = useMemo(() => {
    const providerWide = new Map<string, number>();
    const locationScoped = new Map<string, number>();

    for (const person of workforceData?.people ?? []) {
      for (const access of person.provider_access) {
        if (access.authority_scope === 'provider_wide') {
          providerWide.set(access.provider_id, (providerWide.get(access.provider_id) ?? 0) + 1);
        } else if (access.authority_scope === 'location_scoped') {
          for (const loc of access.locations) {
            const key = `${access.provider_id}:${loc.id}`;
            locationScoped.set(key, (locationScoped.get(key) ?? 0) + 1);
          }
        }
      }
    }

    return { providerWideByProvider: providerWide, locationScopedByLocation: locationScoped };
  }, [workforceData?.people]);

  // Group Locations by their parent business, in a stable display order.
  const groups = (() => {
    const map = new Map<
      string,
      { provider: OrganizationProvider | null; locations: OrganizationLocationEntry[] }
    >();
    locations.forEach((location) => {
      const key = location.provider_id ?? location.provider?.id ?? location.id;
      let group = map.get(key);
      if (!group) {
        group = { provider: location.provider ?? null, locations: [] };
        map.set(key, group);
      }
      group.locations.push(location);
    });
    return Array.from(map.values()).sort((a, b) =>
      businessName(a.provider).localeCompare(businessName(b.provider))
    );
  })();

  return (
    <div className="space-y-6">
      <PageHeader
        title="Locations"
        subtitle="Locations across your organization's businesses."
        actions={
          <Button size="sm" onClick={() => setIsAddOpen(true)}>
            <Plus className="w-4 h-4" />
            Add location
          </Button>
        }
      />

      {isLoading ? (
        <div className="bg-panel border border-edge rounded-2xl p-8 text-center">
          <p className="text-ink-soft text-sm">Loading locations…</p>
        </div>
      ) : isError ? (
        <div className="bg-panel border border-edge rounded-2xl p-8 text-center">
          <p className="text-ink-soft text-sm">We could not load your locations right now.</p>
        </div>
      ) : locations.length === 0 ? (
        <div className="bg-panel border border-edge rounded-2xl p-10 text-center">
          <MapPin className="w-12 h-12 text-ink-mute/40 mx-auto mb-3" />
          <p className="text-ink font-semibold mb-1">No locations yet</p>
          <p className="text-ink-soft text-sm">
            This organization&apos;s businesses do not have any locations at the moment.
          </p>
        </div>
      ) : (
        <div className="space-y-8">
          {groups.map((group) => {
            const type = providerTypeLabel(group.provider);
            return (
              <section key={group.provider?.id ?? group.locations[0].id}>
                <div className="flex flex-wrap items-center justify-between gap-3 mb-3">
                  <div className="flex items-center gap-2 min-w-0">
                    <Building2 className="w-4 h-4 text-ink-mute shrink-0" />
                    <span className="text-ink font-semibold truncate">
                      {businessName(group.provider)}
                    </span>
                    {type && (
                      <span className="text-ink-mute text-xs capitalize">{type}</span>
                    )}
                  </div>
                  {group.provider?.slug && (
                    <Link
                      href={providerRoutes(group.provider.slug).dashboard}
                      className="inline-flex items-center gap-1.5 text-sm font-medium text-brand-ink hover:underline"
                    >
                      Enter Workspace
                      <ArrowUpRight className="w-4 h-4" />
                    </Link>
                  )}
                </div>

                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                  {group.locations.map((location) => {
                    const parentProviderId = location.provider_id ?? location.provider?.id ?? '';
                    return (
                      <LocationCard
                        key={location.id}
                        location={location}
                        providerWideCount={providerWideByProvider.get(parentProviderId) ?? 0}
                        locationScopedCount={
                          locationScopedByLocation.get(`${parentProviderId}:${location.id}`) ?? 0
                        }
                        isWorkforceLoading={isWorkforceLoading}
                        isWorkforceError={isWorkforceError}
                        onConfigure={() => setConfigLocation(location)}
                      />
                    );
                  })}
                </div>
              </section>
            );
          })}
        </div>
      )}

      {isAddOpen && <AddLocationModal onClose={() => setIsAddOpen(false)} />}
      <LocationConfigModal
        location={configLocation}
        onClose={() => setConfigLocation(null)}
      />
    </div>
  );
}

/**
 * Add-location form. On capacity exhaustion the typed 403 is rendered with
 * the authoritative numbers and upgrade/add-on guidance while the entered
 * details are preserved — nothing is discarded and no capacity is granted.
 */
function AddLocationModal({ onClose }: { onClose: () => void }) {
  const queryClient = useQueryClient();
  const { refreshUser } = useRole();

  const { data: providersData } = useQuery({
    queryKey: ['organization', 'providers'],
    queryFn: () => apiClient.getOrganizationProviders(),
    retry: false,
  });
  const providers: OrganizationProvider[] = providersData?.providers ?? [];

  const [form, setForm] = useState({
    provider_id: '',
    name: '',
    address: '',
    city: '',
    phone: '',
  });
  const [serverError, setServerError] = useState<{
    message: string;
    capacity?: { limit: number; current: number; remaining: number };
  } | null>(null);

  const mutation = useMutation({
    mutationFn: () =>
      apiClient.createLocation({
        provider_id: form.provider_id,
        name: form.name.trim(),
        address: form.address.trim(),
        city: form.city.trim() || undefined,
        phone: form.phone.trim() || undefined,
      }),
    onSuccess: async () => {
      await queryClient.invalidateQueries({ queryKey: ['organization', 'locations'] });
      await refreshUser();
      onClose();
    },
    onError: (err: unknown) => {
      const data = (err as {
        response?: {
          data?: {
            error?: string;
            limit?: number;
            current?: number;
            remaining?: number;
            message?: string;
            errors?: unknown;
          };
        };
      })?.response?.data;
      if (data?.error === 'BRANCH_LIMIT_EXCEEDED') {
        setServerError({
          message:
            'Branch limit reached for the current package. Your details are kept below — ' +
            'nothing was created and nothing was charged.',
          capacity: {
            limit: data.limit ?? 0,
            current: data.current ?? 0,
            remaining: data.remaining ?? 0,
          },
        });
      } else {
        setServerError({
          message:
            (Array.isArray(data?.errors)
              ? data.errors.join(' ')
              : data?.errors && typeof data.errors === 'object'
                ? Object.values(data.errors as Record<string, string[]>).flat().join(' ')
                : '') ||
            data?.message ||
            'Could not create the location. Please try again.',
        });
      }
    },
  });

  const inputClass =
    'w-full px-4 py-3 rounded-xl bg-field border border-field-border hover:border-field-border-hover text-ink placeholder:text-ink-mute text-sm focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-all duration-200';
  const canSubmit =
    !!form.provider_id && !!form.name.trim() && !!form.address.trim() && !mutation.isPending;

  return (
    <div className="fixed inset-0 bg-[var(--overlay)] backdrop-blur-sm z-50 flex items-end sm:items-center justify-center p-4">
      <div className="bg-panel border border-edge rounded-3xl p-6 w-full max-w-md shadow-2xl max-h-[90vh] overflow-y-auto">
        <div className="flex items-center justify-between mb-5">
          <div>
            <h2 className="font-display text-lg font-bold text-ink">Add location</h2>
            <p className="text-ink-mute text-xs mt-0.5">
              A new branch of an existing business — never a new business.
            </p>
          </div>
          <button
            type="button"
            onClick={onClose}
            className="p-2 rounded-xl text-ink-soft hover:text-ink hover:bg-panel-2 transition-all cursor-pointer"
            aria-label="Close"
          >
            <X className="w-4 h-4" />
          </button>
        </div>

        <div className="space-y-3">
          <div>
            <label className="block text-xs font-semibold text-ink-soft tracking-widest uppercase mb-1.5">
              Business <span className="text-brand-ink">*</span>
            </label>
            <select
              value={form.provider_id}
              onChange={(e) => setForm({ ...form, provider_id: e.target.value })}
              className={`${inputClass} appearance-none cursor-pointer`}
            >
              <option value="" className="bg-panel text-ink">
                Select a business…
              </option>
              {providers.map((p) => (
                <option key={p.id} value={p.id} className="bg-panel text-ink">
                  {p.display_name || p.slug || 'Business'}
                </option>
              ))}
            </select>
          </div>

          <div>
            <label className="block text-xs font-semibold text-ink-soft tracking-widest uppercase mb-1.5">
              Location name <span className="text-brand-ink">*</span>
            </label>
            <input
              type="text"
              value={form.name}
              onChange={(e) => setForm({ ...form, name: e.target.value })}
              placeholder="e.g. Main Street"
              className={inputClass}
            />
          </div>

          <div>
            <label className="block text-xs font-semibold text-ink-soft tracking-widest uppercase mb-1.5">
              Address <span className="text-brand-ink">*</span>
            </label>
            <input
              type="text"
              value={form.address}
              onChange={(e) => setForm({ ...form, address: e.target.value })}
              placeholder="Street, area, city"
              className={inputClass}
            />
            <p className="text-ink-mute text-xs mt-1">
              Required — a location without an address cannot accept bookings.
            </p>
          </div>

          <div className="grid grid-cols-2 gap-3">
            <div>
              <label className="block text-xs font-semibold text-ink-soft tracking-widest uppercase mb-1.5">
                City
              </label>
              <input
                type="text"
                value={form.city}
                onChange={(e) => setForm({ ...form, city: e.target.value })}
                placeholder="City"
                className={inputClass}
              />
            </div>
            <div>
              <label className="block text-xs font-semibold text-ink-soft tracking-widest uppercase mb-1.5">
                Phone
              </label>
              <input
                type="tel"
                value={form.phone}
                onChange={(e) => setForm({ ...form, phone: e.target.value })}
                placeholder="+256 700 000 000"
                className={inputClass}
              />
            </div>
          </div>

          {serverError && (
            <div className="flex items-start gap-2.5 rounded-xl border border-amber-500/30 bg-amber-500/[0.07] px-3.5 py-3">
              <AlertCircle className="w-4 h-4 text-amber-500 shrink-0 mt-0.5" />
              <div className="text-xs text-ink-soft leading-relaxed">
                <p className="font-semibold text-ink mb-1">{serverError.message}</p>
                {serverError.capacity && (
                  <p>
                    This package includes{' '}
                    <span className="font-medium text-ink">{serverError.capacity.limit}</span>{' '}
                    {serverError.capacity.limit === 1 ? 'location' : 'locations'} (
                    {serverError.capacity.current} in use,{' '}
                    {serverError.capacity.remaining} remaining). Upgrade the plan or add the
                    EXTRA_BRANCH add-on in Settings → Add Ons to create more.
                  </p>
                )}
              </div>
            </div>
          )}
        </div>

        <div className="flex gap-3 mt-5">
          <button
            type="button"
            onClick={onClose}
            className="flex-1 py-3 rounded-xl border border-edge text-ink-soft text-sm font-semibold hover:bg-panel-2 transition cursor-pointer"
          >
            Cancel
          </button>
          <button
            type="button"
            disabled={!canSubmit}
            onClick={() => {
              setServerError(null);
              mutation.mutate();
            }}
            className="flex-1 inline-flex items-center justify-center gap-2 py-3 rounded-xl bg-brand-gradient text-on-brand text-sm font-semibold shadow-lg shadow-brand/20 hover:brightness-110 transition disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer"
          >
            {mutation.isPending && <Loader2 className="w-4 h-4 animate-spin" />}
            Create location
          </button>
        </div>
      </div>
    </div>
  );
}

function LocationCard({
  location,
  providerWideCount,
  locationScopedCount,
  isWorkforceLoading,
  isWorkforceError,
  onConfigure,
}: {
  location: OrganizationLocationEntry;
  providerWideCount: number;
  locationScopedCount: number;
  isWorkforceLoading: boolean;
  isWorkforceError: boolean;
  onConfigure: () => void;
}) {
  const address = formatLocationAddress(location);
  const isActive = location.is_active !== false;

  return (
    <div className="bg-panel border border-edge rounded-2xl p-5 flex flex-col gap-3">
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0">
          <p className="text-ink font-semibold truncate">
            {location.name || 'Unnamed location'}
          </p>
          {address ? (
            <p className="text-ink-soft text-xs mt-1 flex items-center gap-1.5">
              <MapPin className="w-3.5 h-3.5 shrink-0" />
              <span className="truncate">{address}</span>
            </p>
          ) : (
            <p className="text-ink-mute text-xs mt-1">No address on file</p>
          )}
        </div>
        <span
          className={`shrink-0 px-2.5 py-0.5 rounded-full text-[11px] font-medium border capitalize ${
            isActive
              ? 'bg-emerald-500/10 text-emerald-400 border-emerald-500/25'
              : 'bg-panel-2 text-ink-mute border-edge'
          }`}
        >
          {isActive ? 'Active' : 'Inactive'}
        </span>
      </div>

      <div className="flex flex-wrap gap-2">
        {location.is_primary && (
          <span className="px-2.5 py-0.5 rounded-full text-[11px] font-medium bg-brand/15 text-brand-ink border border-brand/25">
            Primary
          </span>
        )}
        {typeof location.is_open === 'boolean' && (
          <span className="px-2.5 py-0.5 rounded-full text-[11px] font-medium bg-panel-2 border border-edge text-ink-soft">
            {location.is_open ? 'Open now' : 'Closed'}
          </span>
        )}
        {location.accepting_online_bookings && (
          <span className="px-2.5 py-0.5 rounded-full text-[11px] font-medium bg-panel-2 border border-edge text-ink-soft">
            Online bookings
          </span>
        )}
      </div>

      <div className="pt-2.5 border-t border-edge-soft flex flex-wrap items-center justify-between gap-2 text-xs">
        {isWorkforceLoading ? (
          <span className="text-ink-mute">Loading access summary…</span>
        ) : isWorkforceError ? (
          <span className="text-amber-400">Access summary unavailable</span>
        ) : (
          <div className="flex flex-wrap items-center gap-1.5 text-ink-soft">
            <Users className="w-3.5 h-3.5 text-ink-mute shrink-0" />
            <span>
              <span className="font-medium text-ink">{providerWideCount}</span> provider-wide (all
              locations)
            </span>
            <span className="text-ink-mute">·</span>
            <span>
              <span className="font-medium text-ink">{locationScopedCount}</span> location-scoped
              (assigned here)
            </span>
          </div>
        )}
        <div className="flex items-center gap-3 shrink-0">
          <button
            type="button"
            onClick={onConfigure}
            className="inline-flex items-center gap-1 font-medium text-ink-soft hover:text-ink cursor-pointer"
          >
            <Settings2 className="w-3.5 h-3.5" />
            Configure
          </button>
          <Link
            href={ORGANIZATION_PEOPLE_ROUTE}
            className="font-medium text-brand-ink hover:underline shrink-0"
          >
            Manage access
          </Link>
        </div>
      </div>
    </div>
  );
}

/** Display name for a Location's parent business. */
function businessName(provider?: OrganizationProvider | null): string {
  return provider?.display_name || provider?.slug || 'Unassigned business';
}
