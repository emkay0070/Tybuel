'use client';
import { useEffect } from 'react';
import { useRouter, useParams, usePathname } from 'next/navigation';
import { useQuery } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';
import { useRole } from '@/contexts/RoleContext';
import { providerRoutes } from '@/lib/routes';
import Loading from '../loading';
import SignalsBoard from '@/components/intelligence/SignalsBoard';
import RevenuePipeline from '@/components/intelligence/RevenuePipeline';
import ChurnRadar from '@/components/intelligence/ChurnRadar';
import StaffLeaderboard from '@/components/intelligence/StaffLeaderboard';
import DemandHeatmap from '@/components/intelligence/DemandHeatmap';
import { CopilotChat } from '@/components/analytics/CopilotChat';
import CapabilityGate from '@/components/capabilities/CapabilityGate';
import { money } from '../ReportCharts';

export default function SalonIntelligenceCenterPage() {
  // CE-3: Intelligence Center is Premium+ — denied workspaces get a compact
  // upgrade prompt instead of a denied request / broken page.
  return (
    <CapabilityGate capability="INTELLIGENCE_AI">
      <SalonIntelligenceCenterContent />
    </CapabilityGate>
  );
}

function SalonIntelligenceCenterContent() {
  const {slug} = useParams<{slug?:string}>();
  const path = usePathname();
  const router = useRouter();
  const { providerId, locationId, user, activeProvider, providerSlug, providerAccessError, isLoading: isRoleLoading } = useRole();
  const routes = providerRoutes(providerSlug);
  const isContextReady = !isRoleLoading && !!providerId && !providerAccessError && !!user && (!slug || activeProvider?.slug?.toLowerCase() === slug.toLowerCase());

  // Verify user is authenticated
  useEffect(() => {
    if (!isRoleLoading && !user) {
      router.push('/login?returnTo='+path);
      return;
    }
  }, [user, isRoleLoading, router, path]);

  const { data: intelligence, isLoading, error } = useQuery({
    queryKey: ['intelligence', providerId, locationId,user?.id],
    queryFn: () => apiClient.getIntelligence({providerId,locationId}),
    enabled: isContextReady,
  });

  if (isLoading || isRoleLoading) return <Loading/>;

  if (!isContextReady || error || !intelligence) {
    return (
      <div className="flex items-center justify-center h-96 text-ink-soft">
        Failed to load Intelligence Center.
      </div>
    );
  }

  return (
    <div className="space-y-4 pb-24 relative">
      {/* Executive Briefing - Command Center Header */}
      <div className="rounded-b-3xl md:rounded-3xl bg-brand text-on-brand p-5 md:p-7">
        {intelligence.briefing && (
          <div className="space-y-6">
            <div>
              <h1 className="text-xl font-semibold text-on-brand mb-2">
                {intelligence.briefing.greeting || 'Briefing'}
              </h1>
              <p className="text-on-brand leading-relaxed">
                {intelligence.briefing.narrative || ''}
              </p>
            </div>

            {/* Key Metrics Row */}
            <div className="grid grid-cols-2 md:grid-cols-4 gap-4 pt-6 border-t border-on-brand/20">
              <div className="min-w-0 break-words">
                <div className="text-xs text-on-brand uppercase tracking-wider mb-1">Today’s appointments</div>
                <div className="text-xl font-semibold text-on-brand">
                  {intelligence.analytics?.today?.appointments ?? '—'}
                </div>
              </div>
              <div className="min-w-0 break-words">
                <div className="text-xs text-on-brand uppercase tracking-wider mb-1">Net revenue today</div>
                <div className="text-xl font-semibold text-on-brand">
                  {money(intelligence.analytics?.today?.revenue,intelligence.currency)}
                </div>
              </div>
              <div className="min-w-0 break-words">
                <div className="text-xs text-on-brand uppercase tracking-wider mb-1">Active Specialists</div>
                <div className="text-xl font-semibold text-on-brand">
                  {intelligence.analytics?.today?.specialists ?? '—'}
                </div>
              </div>
              <div className="min-w-0 break-words">
                <div className="text-xs text-on-brand uppercase tracking-wider mb-1">Net revenue</div>
                <div className="text-xl font-semibold text-on-brand">
                  {money(intelligence.analytics?.revenue?.net,intelligence.currency)}
                </div>
              </div>
            </div>
          </div>
        )}
      </div>

      {/* Attention Signals Section */}
      {intelligence.signals && intelligence.signals.length > 0 && (
        <div className="bg-panel rounded-3xl p-5">
          <h2 className="text-lg font-semibold text-text-primary mb-4">Needs Your Attention</h2>
          <SignalsBoard signals={intelligence.signals} />
        </div>
      )}

      {/* Deep Intelligence Section */}
      <div className="space-y-6">
        <div className="flex items-center justify-between">
          <h2 className="text-lg font-semibold text-text-primary">Deep Intelligence</h2>
          <button className="text-sm text-brand-ink hover:underline" onClick={()=>router.push(slug ? routes.analytics : '/analytics')} aria-label="Analytics overview">Explore full analytics →</button>
        </div>

        <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
          <RevenuePipeline currency={intelligence.currency} revenue={intelligence.analytics?.revenue || {}} fees={intelligence.analytics?.fees || {}} />
          <ChurnRadar currency={intelligence.currency} risks={intelligence.analytics?.customers?.churn_risks || []} />
        </div>

        <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
          <DemandHeatmap demand={intelligence.analytics?.demand || { by_day_of_week: [] }} />
          <StaffLeaderboard currency={intelligence.currency} staff={intelligence.analytics?.staff || []} />
        </div>
      </div>

      {/* Embedded Context-Aware Copilot */}
      <div className="fixed bottom-24 md:bottom-6 right-4 z-50">
        <CopilotChat key={String(providerId)+locationId} defaultOpen={false} initialContext={intelligence._copilot_context || {}} />
      </div>
    </div>
  );
}
