'use client';

import { usePathname } from 'next/navigation';
import Link from 'next/link';
import { motion } from 'framer-motion';
import DashboardLayout from '@/components/DashboardLayout';
import { useEffect, useRef } from 'react';
import { useRole } from '@/contexts/RoleContext';
import { useCategory } from '@/contexts/CategoryContext';
import { providerRoutes } from '@/lib/routes';
import { useBusinessCapabilities } from '@/hooks/useBusinessCapabilities';
import { CapabilityUpgradeNotice, CapabilityRetryNotice } from '@/components/capabilities/CapabilityGate';

export default function AnalyticsLayout({ children }: { children: React.ReactNode }) {
  const pathname = usePathname();
  const navRef = useRef<HTMLDivElement>(null);
  const activeTabRef = useRef<HTMLAnchorElement>(null);
  const { providerSlug } = useRole();
  const { terminology } = useCategory();
  const routes = providerRoutes(providerSlug);

  // CE-3: the whole analytics section requires ANALYTICS_ADVANCED (Prof+);
  // the Intelligence tab additionally requires INTELLIGENCE_AI (Premium+).
  // CE-4 (4B): a failed capability lookup shows the compact retry state —
  // it never assumes entitlement and never claims a plan limitation.
  const {
    hasCapability,
    isLoading: capabilitiesLoading,
    isError: capabilitiesError,
    refetch: refetchCapabilities,
  } = useBusinessCapabilities();
  const canAnalytics = hasCapability('ANALYTICS_ADVANCED');
  const canIntelligence = hasCapability('INTELLIGENCE_AI');

  const tabs = [
    { name: 'Overview', href: routes.analytics },
    { name: 'Revenue', href: `${routes.analytics}/revenue` },
    { name: terminology.customerPlural, href: `${routes.analytics}/customers` },
    { name: terminology.specialistPlural, href: `${routes.analytics}/staff` },
    { name: 'Services', href: `${routes.analytics}/services` },
    { name: 'Bookings', href: `${routes.analytics}/bookings` },
    // Hidden until entitlement resolves so entitled workspaces never lose
    // the tab; denied workspaces lose it as soon as the summary lands.
    ...(capabilitiesLoading || canIntelligence
      ? [{ name: '⚡ Intelligence', href: `${routes.analytics}/intelligence` }]
      : []),
  ];

  // Auto-scroll the active tab into view (controlled scroll)
  useEffect(() => {
    if (activeTabRef.current && navRef.current) {
      const nav = navRef.current;
      const tab = activeTabRef.current;
      const tabLeft = tab.offsetLeft;
      const tabWidth = tab.offsetWidth;
      const navWidth = nav.offsetWidth;
      const scrollLeft = tabLeft - navWidth / 2 + tabWidth / 2;
      nav.scrollTo({ left: scrollLeft, behavior: 'smooth' });
    }
  }, [pathname]);

  // CE-3: Starter (no ANALYTICS_ADVANCED) gets a compact upgrade prompt
  // instead of a section whose requests would all be denied with 403.
  // CE-4 (4B): an unverifiable capability state gets the retry prompt —
  // the denial is never assumed to be a plan limitation.
  if (!capabilitiesLoading && (capabilitiesError || !canAnalytics)) {
    return (
      <DashboardLayout>
        <div className="max-w-7xl mx-auto pb-20 space-y-4">
          <div className="flex flex-col gap-1">
            <h1 className="text-xl sm:text-3xl font-semibold text-text-primary tracking-tight">Business Intelligence</h1>
            <p className="text-text-secondary text-xs sm:text-sm">Real-time pulse of your {terminology.business.toLowerCase()}</p>
          </div>
          {capabilitiesError ? (
            <CapabilityRetryNotice onRetry={() => refetchCapabilities()} />
          ) : (
            <CapabilityUpgradeNotice capability="ANALYTICS_ADVANCED" />
          )}
        </div>
      </DashboardLayout>
    );
  }

  return (
    <DashboardLayout>
      <div className="max-w-7xl mx-auto space-y-4 sm:space-y-6 pb-20 overflow-x-hidden">
        {/* Header */}
        <div className="flex flex-col gap-1">
          <h1 className="text-xl sm:text-3xl font-semibold text-text-primary tracking-tight">Business Intelligence</h1>
          <p className="text-text-secondary text-xs sm:text-sm">Real-time pulse of your {terminology.business.toLowerCase()}</p>
        </div>

        {/* Pill-style Tab Nav with controlled scroll */}
        <div className="relative">
          {/* Fade indicators for overflow hint */}
          <div className="pointer-events-none absolute left-0 top-0 bottom-0 w-6 bg-gradient-to-r from-background to-transparent z-10 sm:hidden" />
          <div className="pointer-events-none absolute right-0 top-0 bottom-0 w-6 bg-gradient-to-l from-background to-transparent z-10 sm:hidden" />

          <div
            ref={navRef}
            className="flex gap-1.5 overflow-x-auto scroll-smooth pb-1"
            style={{ scrollbarWidth: 'none', msOverflowStyle: 'none' }}
          >
            {tabs.map((tab) => {
              const isActive = pathname === tab.href || 
                (tab.href !== routes.analytics && pathname.startsWith(tab.href));
              return (
                <Link
                  key={tab.name}
                  href={tab.href}
                  ref={isActive ? activeTabRef : null}
                  className={`relative flex-shrink-0 px-3 sm:px-4 py-1.5 sm:py-2 text-xs sm:text-sm font-medium whitespace-nowrap rounded-full transition-all duration-200 ${
                    isActive
                      ? 'bg-gold text-obsidian shadow-[0_0_12px_rgba(255,215,0,0.4)]'
                      : 'text-text-secondary hover:text-text-primary hover:bg-card border border-transparent hover:border-border-light'
                  }`}
                >
                  {tab.name}
                  {isActive && (
                    <motion.span
                      layoutId="activeTabPill"
                      className="absolute inset-0 rounded-full bg-gold -z-10"
                      initial={false}
                      transition={{ type: 'spring', stiffness: 400, damping: 35 }}
                    />
                  )}
                </Link>
              );
            })}
          </div>
        </div>

        {/* Content */}
        {pathname.includes('/intelligence') ? (
          children
        ) : (
          <div className="bg-card rounded-2xl sm:rounded-3xl p-4 sm:p-6 md:p-8 min-h-[400px] sm:min-h-[600px] border border-border-light shadow-2xl">
            {children}
          </div>
        )}
      </div>
    </DashboardLayout>
  );
}
