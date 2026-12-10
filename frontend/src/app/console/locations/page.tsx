'use client';

import Link from 'next/link';
import { useMemo } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Building2, MapPin, ArrowUpRight, Users } from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { providerRoutes } from '@/lib/routes';
import {
  ORGANIZATION_PEOPLE_ROUTE,
  formatLocationAddress,
  providerTypeLabel,
  type OrganizationLocationEntry,
  type OrganizationProvider,
} from '@/lib/organization';

/**
 * Read-only Organization-wide Location portfolio.
 *
 * Sourced from `GET /v1/organization/locations`, which returns every Location
 * of every Provider owned by the resolved Organization (scoped server-side by
 * the Organization's Providers and by the `locations` RLS policy). Locations
 * are grouped by their parent business so ownership is unambiguous.
 */
export default function ConsoleLocationsPage() {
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
      <header>
        <h1 className="font-display text-2xl font-bold text-ink">Locations</h1>
        <p className="text-ink-soft text-sm mt-1">
          Every location across your organization&apos;s businesses.
        </p>
      </header>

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
                      className="inline-flex items-center gap-1.5 text-sm font-medium text-brand hover:underline"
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
                      />
                    );
                  })}
                </div>
              </section>
            );
          })}
        </div>
      )}
    </div>
  );
}

function LocationCard({
  location,
  providerWideCount,
  locationScopedCount,
  isWorkforceLoading,
  isWorkforceError,
}: {
  location: OrganizationLocationEntry;
  providerWideCount: number;
  locationScopedCount: number;
  isWorkforceLoading: boolean;
  isWorkforceError: boolean;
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
          <span className="px-2.5 py-0.5 rounded-full text-[11px] font-medium bg-brand/15 text-brand border border-brand/25">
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
        <Link
          href={ORGANIZATION_PEOPLE_ROUTE}
          className="font-medium text-brand hover:underline shrink-0"
        >
          Manage access
        </Link>
      </div>
    </div>
  );
}

/** Display name for a Location's parent business. */
function businessName(provider?: OrganizationProvider | null): string {
  return provider?.display_name || provider?.slug || 'Unassigned business';
}
