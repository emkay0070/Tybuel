import {
  isOrganizationAdmin,
  type OrganizationContextData,
} from './organization';

export type AdaptiveWorkspaceMode =
  | 'single_provider_single_location'
  | 'single_provider_multi_location'
  | 'multi_provider';

export interface AdaptiveWorkspaceProviderLike {
  id?: string | null;
  organization_id?: string | null;
  locations?: unknown[] | null;
}

export interface ResolveAdaptiveWorkspaceInput {
  organizationContext?: OrganizationContextData | null;
  userProviders?: AdaptiveWorkspaceProviderLike[] | null;
  activeProvider?: AdaptiveWorkspaceProviderLike | null;
  organizationsCount?: number;
}

export interface AdaptiveWorkspaceContext {
  mode: AdaptiveWorkspaceMode;
  providerCount: number;
  locationCount: number;
  isMultiProvider: boolean;
  isMultiLocation: boolean;
  isOrganizationAdmin: boolean;
  showOrganizationConsoleNav: boolean;
  showOrganizationSwitcher: boolean;
  showBusinessSwitcher: boolean;
  showLocationSwitcher: boolean;
  defaultLandingWorkspace: 'organization' | 'business';
  canAccessGovernanceInSettings: boolean;
}

/**
 * Derive the authoritative Provider count for the active Organization.
 *
 * Uses the server-resolved `organization_context.provider_count` whenever
 * present so workspace activation never depends on UI flags, subscription
 * tiers, business categories, or local storage. Falls back to counting the
 * user's authorized providers in that Organization only when the field is
 * absent (e.g. partial payloads).
 */
export function resolveOrganizationProviderCount(
  organizationContext?: OrganizationContextData | null,
  userProviders?: AdaptiveWorkspaceProviderLike[] | null
): number {
  if (
    typeof organizationContext?.provider_count === 'number' &&
    Number.isFinite(organizationContext.provider_count) &&
    organizationContext.provider_count >= 0
  ) {
    return organizationContext.provider_count;
  }

  const providers = userProviders ?? [];
  const orgId = organizationContext?.organization_id;
  if (orgId) {
    const scoped = providers.filter((p) => p?.organization_id === orgId);
    if (scoped.length > 0) {
      return scoped.length;
    }
  }

  return providers.length;
}

/**
 * Reusable Adaptive Workspace context resolver (AW-1).
 *
 * Determines the workspace presentation and navigation capabilities strictly
 * from the authoritative Organization > Provider > Location structure and
 * server-resolved Organization authority.
 */
export function resolveAdaptiveWorkspace({
  organizationContext = null,
  userProviders = [],
  activeProvider = null,
  organizationsCount = 0,
}: ResolveAdaptiveWorkspaceInput): AdaptiveWorkspaceContext {
  const providers = userProviders ?? [];
  const providerCount = resolveOrganizationProviderCount(organizationContext, providers);
  const locationCount = Array.isArray(activeProvider?.locations)
    ? activeProvider.locations.length
    : 0;

  const isMultiProvider = providerCount > 1;
  const isMultiLocation = locationCount > 1;
  const orgAdmin = isOrganizationAdmin(organizationContext);

  const mode: AdaptiveWorkspaceMode = isMultiProvider
    ? 'multi_provider'
    : isMultiLocation
      ? 'single_provider_multi_location'
      : 'single_provider_single_location';

  const showOrganizationConsoleNav = isMultiProvider && orgAdmin;

  return {
    mode,
    providerCount,
    locationCount,
    isMultiProvider,
    isMultiLocation,
    isOrganizationAdmin: orgAdmin,
    showOrganizationConsoleNav,
    showOrganizationSwitcher: showOrganizationConsoleNav || organizationsCount > 1,
    showBusinessSwitcher: providers.length > 1,
    showLocationSwitcher: isMultiLocation,
    defaultLandingWorkspace: showOrganizationConsoleNav ? 'organization' : 'business',
    canAccessGovernanceInSettings: orgAdmin,
  };
}
