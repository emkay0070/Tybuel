'use client';

import type { ReactNode } from 'react';
import Link from 'next/link';
import { Lock, RefreshCw } from 'lucide-react';
import {
  useBusinessCapabilities,
  type BusinessCapability,
} from '@/hooks/useBusinessCapabilities';
import { providerRoutes } from '@/lib/routes';
import { useRole } from '@/contexts/RoleContext';

/**
 * Compact contextual upgrade prompt. Deliberately small — a single inline
 * row, not an oversized card, and no plan-name authorization (the backend
 * CapabilityResolver is the only authority).
 */
export function CapabilityUpgradeNotice({
  capability,
  className = '',
}: {
  capability: BusinessCapability;
  className?: string;
}) {
  const { providerSlug } = useRole();
  const routes = providerRoutes(providerSlug);

  return (
    <div
      className={`flex items-center gap-3 bg-card border border-border-light rounded-xl px-4 py-3 ${className}`}
      data-capability-denied={capability}
    >
      <Lock className="w-4 h-4 text-text-secondary shrink-0" aria-hidden />
      <p className="text-sm text-text-secondary flex-1">
        This feature isn&rsquo;t included in your current plan.
      </p>
      <Link
        href={routes.settings}
        className="text-xs font-medium text-brand-ink hover:opacity-80 whitespace-nowrap transition-opacity"
      >
        Upgrade &rarr;
      </Link>
    </div>
  );
}

/**
 * CE-4 (4B) — compact retry state for a failed capability lookup.
 *
 * A fetch error must never assume entitlement (children stay hidden) and
 * never claim the feature is missing from the plan (no upgrade copy): the
 * workspace simply could not be verified, so the user retries.
 */
export function CapabilityRetryNotice({
  onRetry,
  className = '',
}: {
  onRetry: () => void;
  className?: string;
}) {
  return (
    <div
      className={`flex items-center gap-3 bg-card border border-border-light rounded-xl px-4 py-3 ${className}`}
      data-capability-retry
    >
      <RefreshCw className="w-4 h-4 text-text-secondary shrink-0" aria-hidden />
      <p className="text-sm text-text-secondary flex-1">
        Couldn&rsquo;t verify access to this feature.
      </p>
      <button
        type="button"
        onClick={onRetry}
        className="text-xs font-medium text-brand-ink hover:opacity-80 whitespace-nowrap transition-opacity"
      >
        Retry
      </button>
    </div>
  );
}

interface CapabilityGateProps {
  capability: BusinessCapability;
  children: ReactNode;
  /** Rendered instead of the default notice when the capability is denied. */
  fallback?: ReactNode;
  /** Rendered while capability state is loading. */
  loading?: ReactNode;
}

/**
 * Reusable capability guard: renders children only when the Organization's
 * entitlements grant the capability; otherwise a compact upgrade prompt.
 *
 * CE-4 (4B): a capability-fetch error does NOT assume entitlement and does
 * NOT assume denial-by-plan — it renders the compact retry state instead
 * (the backend still enforces every request either way).
 */
export default function CapabilityGate({
  capability,
  children,
  fallback,
  loading,
}: CapabilityGateProps) {
  const { hasCapability, isLoading, isError, refetch } = useBusinessCapabilities();

  if (isLoading) {
    return (
      <>
        {loading ?? (
          <div
            className="animate-pulse h-24 bg-card rounded-2xl border border-border-light"
            aria-busy
          />
        )}
      </>
    );
  }

  if (isError) {
    return <>{fallback ?? <CapabilityRetryNotice onRetry={() => refetch()} />}</>;
  }

  if (!hasCapability(capability)) {
    return <>{fallback ?? <CapabilityUpgradeNotice capability={capability} />}</>;
  }

  return <>{children}</>;
}
