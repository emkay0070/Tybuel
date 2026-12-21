'use client';

import { useState } from 'react';
import Link from 'next/link';
import { useQuery } from '@tanstack/react-query';
import { Building2, MapPin, ArrowUpRight, Plus } from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { providerRoutes } from '@/lib/routes';
import CreateBusinessModal from '@/components/console/CreateBusinessModal';
import { PageHeader } from '@/components/ui/page-header';
import { Button } from '@/components/ui/button';
import {
  providerPrimaryLocation,
  providerTypeLabel,
  type OrganizationProvider,
} from '@/lib/organization';

/**
 * Read-only Organization-wide business portfolio.
 *
 * Sourced from `GET /v1/organization/providers` (`organization.providers`), NOT
 * the caller's own providers — the Organization may own businesses that are not
 * directly assigned to the current user. No create/edit/delete/transfer in M1.
 */
export default function ConsoleBusinessesPage() {
  const [isAddOpen, setIsAddOpen] = useState(false);
  const { data, isLoading, isError } = useQuery({
    queryKey: ['organization', 'providers'],
    queryFn: () => apiClient.getOrganizationProviders(),
    retry: false,
  });

  const providers: OrganizationProvider[] = data?.providers ?? [];

  return (
    <div className="space-y-6">
      <PageHeader
        title="Businesses"
        subtitle="Businesses owned by your organization."
        actions={
          <Button size="sm" onClick={() => setIsAddOpen(true)}>
            <Plus className="w-4 h-4" />
            Add business
          </Button>
        }
      />

      {isLoading ? (
        <div className="bg-panel border border-edge rounded-2xl p-8 text-center">
          <p className="text-ink-soft text-sm">Loading businesses…</p>
        </div>
      ) : isError ? (
        <div className="bg-panel border border-edge rounded-2xl p-8 text-center">
          <p className="text-ink-soft text-sm">We could not load your businesses right now.</p>
        </div>
      ) : providers.length === 0 ? (
        <div className="bg-panel border border-edge rounded-2xl p-10 text-center">
          <Building2 className="w-12 h-12 text-ink-mute/40 mx-auto mb-3" />
          <p className="text-ink font-semibold mb-1">No businesses yet</p>
          <p className="text-ink-soft text-sm">
            This organization does not own any businesses at the moment.
          </p>
        </div>
      ) : (
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          {providers.map((provider) => {
            const location = providerPrimaryLocation(provider);
            const type = providerTypeLabel(provider);
            return (
              <div
                key={provider.id}
                className="bg-panel border border-edge rounded-2xl p-5 flex flex-col gap-4"
              >
                <div className="flex items-start gap-3">
                  <div className="w-12 h-12 rounded-xl bg-panel-2 border border-edge flex items-center justify-center shrink-0 overflow-hidden">
                    {provider.logo_url ? (
                      <img
                        src={provider.logo_url}
                        alt={provider.display_name || ''}
                        className="w-full h-full object-cover"
                      />
                    ) : (
                      <Building2 className="w-5 h-5 text-ink-mute" />
                    )}
                  </div>
                  <div className="min-w-0">
                    <p className="text-ink font-semibold truncate">
                      {provider.display_name || provider.slug || 'Business'}
                    </p>
                    {type && <p className="text-ink-soft text-xs capitalize">{type}</p>}
                  </div>
                </div>

                <div className="space-y-2 text-sm">
                  <div className="flex items-center gap-1.5 text-ink-soft">
                    <MapPin className="w-4 h-4 shrink-0" />
                    <span className="truncate">{location?.name || 'No primary location'}</span>
                  </div>
                  {provider.status && (
                    <span className="inline-block px-2.5 py-0.5 rounded-full text-[11px] font-medium bg-panel-2 border border-edge text-ink-soft capitalize">
                      {provider.status}
                    </span>
                  )}
                </div>

                {provider.slug ? (
                  <Link
                    href={providerRoutes(provider.slug).dashboard}
                    className="inline-flex items-center justify-center gap-2 w-full py-2.5 rounded-xl bg-brand/15 text-brand-ink border border-brand/25 text-sm font-semibold hover:bg-brand/20 transition-colors"
                  >
                    Enter Workspace
                    <ArrowUpRight className="w-4 h-4" />
                  </Link>
                ) : (
                  <span className="inline-flex items-center justify-center w-full py-2.5 rounded-xl bg-panel-2 text-ink-mute text-sm font-medium border border-edge cursor-not-allowed">
                    Workspace unavailable
                  </span>
                )}
              </div>
            );
          })}
        </div>
      )}

      <CreateBusinessModal open={isAddOpen} onClose={() => setIsAddOpen(false)} />
    </div>
  );
}
