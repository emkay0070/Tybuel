'use client';

import Link from 'next/link';
import { useQuery } from '@tanstack/react-query';
import {
  Building2,
  MapPin,
  Users,
  CreditCard,
  ArrowUpRight,
  ArrowRight,
  Zap,
} from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { useRole } from '@/contexts/RoleContext';
import { providerRoutes } from '@/lib/routes';
import { useOrganizationConsole } from '@/hooks/useOrganizationConsole';
import { PageHeader } from '@/components/ui/page-header';
import { useMembership } from '@/hooks/useMembership';
import {
  ORGANIZATION_CONSOLE_ROUTE,
  ORGANIZATION_SUBSCRIPTION_ROUTE,
  providerPrimaryLocation,
  providerTypeLabel,
  type OrganizationProvider,
  type OrganizationLocationsPayload,
} from '@/lib/organization';

/** Human label for the canonical, server-derived subscription state. */
function subscriptionLabel(state: string | undefined): string {
  switch (state) {
    case 'trialing':
      return 'Free trial';
    case 'active':
      return 'Active';
    case 'past_due':
      return 'Past due';
    case 'cancelled':
      return 'Cancelled';
    case 'expired':
    case 'trial_expired':
      return 'Expired';
    case 'trial_eligible':
    case 'trial_consumed':
      return 'No active plan';
    case 'loading':
      return 'Loading…';
    default:
      return 'Unavailable';
  }
}

export default function ConsoleOverviewPage() {
  const { providerId, organizationId } = useRole();
  const { data } = useOrganizationConsole();

  // Members are an Organization-admin read (`GET /v1/organization/members`).
  // The Console only renders for Organization admins, so this is authorized.
  const { data: membersData } = useQuery({
    queryKey: ['organization', 'members', organizationId],
    queryFn: () => apiClient.getOrganizationMembers(),
    enabled: !!organizationId,
    retry: false,
  });

  // Locations are an Organization-scoped read (`GET /v1/organization/locations`)
  // spanning every Provider the Organization owns — never user.providers or a
  // single Provider's primary location.
  const { data: locationsData } = useQuery<OrganizationLocationsPayload>({
    queryKey: ['organization', 'locations', organizationId],
    queryFn: () => apiClient.getOrganizationLocations(),
    enabled: !!organizationId,
    retry: false,
  });

  // The subscription belongs to the Organization. Its canonical status is served
  // by the existing membership endpoint, scoped to the resolved Provider context.
  const { experience } = useMembership(providerId);
  const workforce = useQuery({
    queryKey: ['organization', 'workforce', organizationId],
    queryFn: () => apiClient.getOrganizationWorkforce(),
    enabled: !!organizationId,
    retry: false,
  });

  const organization = data?.organization;
  const context = data?.context;
  const providers: OrganizationProvider[] = organization?.providers ?? [];

  const membersCount = Array.isArray(membersData?.members) ? membersData.members.length : null;
  // Count every Location of the Organization's Providers (primary, non-primary
  // and inactive alike) directly from the payload.
  const locationsCount = Array.isArray(locationsData?.locations)
    ? locationsData.locations.length
    : null;

  const roleLabel = context?.is_owner
    ? 'Owner'
    : context?.is_admin
      ? 'Admin'
      : context?.role
        ? context.role.charAt(0).toUpperCase() + context.role.slice(1)
        : 'Member';

  const summary = [
    { icon: Building2, label: 'Businesses', value: providers.length },
    { icon: MapPin, label: 'Locations', value: locationsCount },
    { icon: Users, label: 'Workforce', value: workforce.isError ? null : workforce.data?.people.length ?? null },
    { icon: CreditCard, label: 'Subscription', value: subscriptionLabel(experience.state), compact: true },
  ];

  return (
    <div className="space-y-5">
      <PageHeader title="Organization overview" subtitle="Businesses, locations and workforce across your organization." />
      <section className="bg-panel border border-edge-soft rounded-2xl p-4 sm:p-5 space-y-3" aria-label="Administrative attention">
        <h2 className="font-semibold text-ink">Administrative attention</h2>
        <p className="text-xs text-ink-mute">Organization administration across all businesses. Operational and financial figures belong in each business workspace.</p>
        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-sm">
          <Link href="/console/businesses" className="text-ink-soft hover:text-brand-ink">Businesses requiring review: {providers.filter(p => p.status && p.status !== 'active').length}</Link>
          <Link href="/console/locations" className="text-ink-soft hover:text-brand-ink">Inactive locations: {locationsData?.locations.filter(l => l.is_active === false).length ?? 'Unavailable'}</Link>
          <Link href="/console/locations" className="text-ink-soft hover:text-brand-ink">Locations with public booking paused: {locationsData?.locations.filter(l => l.accepting_online_bookings === false).length ?? 'Unavailable'}</Link>
          <Link href="/console/people" className="text-ink-soft hover:text-brand-ink">Organization members: {membersCount ?? 'Unavailable'}</Link>
        </div>
        {workforce.isError && <p role="alert" className="text-sm text-bad">Workforce unavailable. <button className="underline cursor-pointer" onClick={() => void workforce.refetch()}>Retry</button></p>}
      </section>
      {/* Organization identity */}
      <header className="bg-gradient-to-br from-brand/10 via-brand/5 to-transparent border border-brand/25 rounded-2xl p-6 lg:p-8">
        <div className="flex flex-wrap items-start justify-between gap-4">
          <div className="min-w-0">
            <p className="text-[11px] uppercase tracking-widest text-ink-mute font-mono mb-1">
              Organization
            </p>
            <h1 className="font-display text-2xl lg:text-3xl font-bold text-ink truncate">
              {organization?.name || 'Your Organization'}
            </h1>
            <div className="flex flex-wrap items-center gap-2 mt-3">
              {organization?.type && (
                <span className="px-2.5 py-1 rounded-full text-[11px] font-medium bg-panel-2 border border-edge text-ink-soft capitalize">
                  {organization.type}
                </span>
              )}
              {organization?.status && (
                <span className="px-2.5 py-1 rounded-full text-[11px] font-medium bg-emerald-500/10 text-emerald-400 border border-emerald-500/25 capitalize">
                  {organization.status}
                </span>
              )}
              <span className="px-2.5 py-1 rounded-full text-[11px] font-semibold bg-brand/15 text-brand-ink border border-brand/25">
                {roleLabel}
              </span>
            </div>
          </div>
        </div>
      </header>

      {/* Organization summary */}
      <section>
        <h2 className="text-ink text-lg font-semibold mb-4">Organization summary</h2>
        <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
          {summary.map((item) => {
            const Icon = item.icon;
            return (
              <div key={item.label} className="bg-panel border border-edge rounded-2xl p-5">
                <div className="flex items-center gap-2 mb-3">
                  <Icon className="w-4 h-4 text-brand-ink" />
                  <span className="text-ink-soft text-sm font-medium">{item.label}</span>
                </div>
                <p
                  className={`font-bold text-ink ${
                    item.compact ? 'text-xl' : 'text-3xl'
                  }`}
                >
                  {item.value === null ? '—' : item.value}
                </p>
              </div>
            );
          })}
        </div>
      </section>

      {/* Business portfolio preview */}
      <section>
        <div className="flex items-center justify-between mb-4">
          <h2 className="text-ink text-lg font-semibold">Businesses</h2>
          <Link
            href={`${ORGANIZATION_CONSOLE_ROUTE}/businesses`}
            className="inline-flex items-center gap-1.5 text-sm font-medium text-brand-ink hover:underline"
          >
            View all
            <ArrowRight className="w-4 h-4" />
          </Link>
        </div>

        {providers.length === 0 ? (
          <div className="bg-panel border border-edge rounded-2xl p-8 text-center">
            <Building2 className="w-12 h-12 text-ink-mute/40 mx-auto mb-3" />
            <p className="text-ink-soft text-sm">No businesses are associated with this organization yet.</p>
          </div>
        ) : (
          <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
            {providers.slice(0, 4).map((provider) => {
              const location = providerPrimaryLocation(provider);
              const type = providerTypeLabel(provider);
              return (
                <div
                  key={provider.id}
                  className="bg-panel border border-edge rounded-2xl p-5 flex flex-col gap-4"
                >
                  <div className="flex items-start gap-3">
                    <div className="w-11 h-11 rounded-xl bg-panel-2 border border-edge flex items-center justify-center shrink-0 overflow-hidden">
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

                  <div className="flex items-center gap-1.5 text-ink-soft text-sm">
                    <MapPin className="w-4 h-4 shrink-0" />
                    <span className="truncate">
                      {location?.name || 'No primary location'}
                    </span>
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
      </section>

      {/* Quick actions */}
      <section>
        <h2 className="text-ink text-lg font-semibold mb-4">Quick actions</h2>
        <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
          <Link
            href={`${ORGANIZATION_CONSOLE_ROUTE}/businesses`}
            className="bg-panel border border-edge rounded-2xl p-5 hover:border-brand/40 transition-colors flex items-center gap-3"
          >
            <Building2 className="w-5 h-5 text-brand-ink shrink-0" />
            <span className="text-ink text-sm font-medium">View Businesses</span>
          </Link>
          <Link
            href={ORGANIZATION_SUBSCRIPTION_ROUTE}
            className="bg-panel border border-edge rounded-2xl p-5 hover:border-brand/40 transition-colors flex items-center gap-3"
          >
            <CreditCard className="w-5 h-5 text-brand-ink shrink-0" />
            <span className="text-ink text-sm font-medium">Manage Subscription</span>
          </Link>
          {providerSlugLink(providers) ? (
            <Link
              href={providerSlugLink(providers)!}
              className="bg-panel border border-edge rounded-2xl p-5 hover:border-brand/40 transition-colors flex items-center gap-3"
            >
              <Zap className="w-5 h-5 text-brand-ink shrink-0" />
              <span className="text-ink text-sm font-medium">Enter a Workspace</span>
            </Link>
          ) : (
            <div className="bg-panel border border-edge rounded-2xl p-5 flex items-center gap-3 opacity-60">
              <Zap className="w-5 h-5 text-ink-mute shrink-0" />
              <span className="text-ink-soft text-sm font-medium">Enter a Workspace</span>
            </div>
          )}
        </div>
      </section>
    </div>
  );
}

/** First business workspace the caller can enter, if any. */
function providerSlugLink(providers: OrganizationProvider[]): string | null {
  const withSlug = providers.find((provider) => !!provider.slug);
  return withSlug?.slug ? providerRoutes(withSlug.slug).dashboard : null;
}
