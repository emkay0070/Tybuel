import { useQuery } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';

export type SpecialistCapability =
  | 'SPECIALIST_WORKSPACE'
  | 'SPECIALIST_CALENDAR'
  | 'SPECIALIST_APPOINTMENTS'
  | 'SPECIALIST_PROFILE'
  | 'SPECIALIST_CRAFT'
  | 'SPECIALIST_CLIENTS'
  | 'SPECIALIST_SETTINGS'
  | 'SPECIALIST_VERIFICATION'
  | 'SPECIALIST_CAREER'
  | 'SPECIALIST_INTELLIGENCE'
  | 'SPECIALIST_FINANCE'
  | 'SPECIALIST_JOURNEY'
  | 'SPECIALIST_CLIENT_INSIGHTS';

export type SpecialistPlan = 'specialist-starter' | 'specialist-pro';

interface SpecialistCapabilities {
  has_subscription: boolean;
  plan: {
    id: string | null;
    slug: SpecialistPlan;
    name: string;
  } | null;
  subscription: {
    status: string;
    billing_cycle?: 'monthly' | 'yearly';
    is_active?: boolean;
    is_trialing: boolean;
    trial_started_at?: string | null;
    trial_ends_at: string | null;
    days_remaining?: number;
    renews_at: string | null;
    ends_at?: string | null;
    trial_consumed?: boolean;
    trial_days?: number;
    scheduled_plan?: {
      id: string;
      slug: string;
      name: string;
      billing_cycle: 'monthly' | 'yearly';
      effective_at?: string | null;
    } | null;
  };
  features: Record<SpecialistCapability, boolean>;
}

export function useSpecialistCapabilities() {
  const { data, isLoading, error, refetch } = useQuery<SpecialistCapabilities>({
    queryKey: ['specialist-capabilities'],
    queryFn: () => apiClient.getSpecialistCapabilities(),
    staleTime: 15 * 1000,
    refetchOnWindowFocus: true,
  });

  const hasCapability = (capability: SpecialistCapability): boolean => {
    return data?.features?.[capability] ?? false;
  };

  const hasActiveSubscription = (): boolean => {
    return Boolean(data?.has_subscription);
  };

  const isPro = (): boolean => {
    return Boolean(data?.has_subscription && data?.plan?.slug === 'specialist-pro');
  };

  const isStarter = (): boolean => {
    return Boolean(data?.has_subscription && data?.plan?.slug === 'specialist-starter');
  };

  const isTrialing = (): boolean => {
    return Boolean(data?.has_subscription && data?.subscription?.is_trialing);
  };

  return {
    capabilities: data,
    isLoading,
    error,
    refetch,
    scheduledPlan: data?.subscription?.scheduled_plan ?? null,
    hasCapability,
    hasActiveSubscription,
    isPro,
    isStarter,
    isTrialing,
  };
}
