'use client';

import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect } from 'react';
import { apiClient } from '@/lib/api-client';
import { useRole } from '@/contexts/RoleContext';

/**
 * CE-3 — Shared business capability hook.
 *
 * Reads the authoritative Organization entitlement summary from the backend
 * (CapabilityResolver via GET /v1/providers/{id}/capabilities). Authorization
 * is always capability-based — never plan-name based. Organization-owned
 * subscriptions are resolved server-side; this hook only reflects them.
 *
 * Independent of dashboard/navigation layouts (Adaptive Workspace ready).
 */
export type BusinessCapability =
  | 'ANALYTICS_ADVANCED'
  | 'BOOKING_SERVICE_RULES'
  | 'BOOKING_LOCATION_RULES'
  | 'INTELLIGENCE_AI'
  | 'BRANDING_CUSTOM'
  | 'CALENDAR_WEEK'
  | 'CALENDAR_MONTH'
  | 'CUSTOMER_PORTAL'
  | 'SMS_NOTIFICATIONS';

export interface BusinessCapabilitiesPayload {
  has_subscription: boolean;
  plan: { id: string | null; slug: string; name: string } | null;
  subscription?: {
    status?: string;
    entitlement_eligible?: boolean;
    is_trialing?: boolean;
    trial_ends_at?: string | null;
    renews_at?: string | null;
  };
  features: Partial<Record<BusinessCapability, boolean>>;
  resources?: Record<string, unknown>;
  credits?: Record<string, unknown>;
}

/** Structured 403 produced by api-client for entitlement denials. */
export interface EntitlementDenial extends Error {
  code: 'ENTITLEMENT_DENIED';
  capability: string;
  required_plan?: string;
}

export function isEntitlementDenial(error: unknown): error is EntitlementDenial {
  return Boolean(
    error && typeof error === 'object' && (error as { code?: string }).code === 'ENTITLEMENT_DENIED'
  );
}

/**
 * @param providerIdOverride Optional provider id; defaults to the active
 * provider from RoleContext. Kept as a parameter so the hook works in any
 * workspace context (single-provider, multi-location, Organization Console).
 */
export function useBusinessCapabilities(providerIdOverride?: string | null) {
  const role = useRole();
  const providerId = providerIdOverride ?? role.providerId ?? null;
  const enabled = Boolean(providerId) && providerId !== 'null' && providerId !== 'undefined';

  const query = useQuery<BusinessCapabilitiesPayload>({
    queryKey: ['business-capabilities', providerId],
    queryFn: () => apiClient.getProviderCapabilities(providerId as string),
    enabled,
    staleTime: 60 * 1000,
    refetchOnWindowFocus: true,
    retry: false,
  });

  const queryClient = useQueryClient();

  // CE-4 — capability refresh: membership transitions (trial start, verified
  // payment settlement, plan changes) dispatch this event so entitlement
  // state updates immediately instead of waiting for staleTime or focus.
  useEffect(() => {
    const refresh = () => {
      queryClient.invalidateQueries({ queryKey: ['business-capabilities'] });
    };
    window.addEventListener('tybuel:capabilities-refresh', refresh);
    return () => window.removeEventListener('tybuel:capabilities-refresh', refresh);
  }, [queryClient]);

  const features = query.data?.features ?? {};
  const hasCapability = (capability: BusinessCapability): boolean => Boolean(features[capability]);
  const denial = isEntitlementDenial(query.error) ? query.error : null;

  return {
    providerId,
    capabilities: query.data ?? null,
    isLoading: query.isLoading,
    isError: query.isError,
    error: query.error,
    denial,
    hasCapability,
    hasActiveSubscription: Boolean(query.data?.has_subscription),
    plan: query.data?.plan ?? null,
    planSlug: query.data?.plan?.slug ?? null,
    isTrialing: Boolean(query.data?.subscription?.is_trialing),
    refetch: query.refetch,
  };
}
