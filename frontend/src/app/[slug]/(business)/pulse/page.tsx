'use client';

import { useCallback, useEffect, useState, use } from 'react';
import { useRouter } from 'next/navigation';
import { Activity } from 'lucide-react';
import { useRole } from '@/contexts/RoleContext';
import DashboardLayout from '@/components/DashboardLayout';
import { providerRoutes } from '@/lib/routes';
import { usePulseSnapshot } from '@/components/pulse/usePulseSnapshot';
import PulseInteractive from '@/components/pulse/PulseInteractive';
import FloorDisplay from '@/components/pulse/FloorDisplay';
import DelayIntelligencePanel from '@/components/delays/DelayIntelligencePanel';

export default function SalonPulsePage({ params }: { params: Promise<{ slug: string }> }) {
  const { slug } = use(params);
  const router = useRouter();
  const {
    providerId,
    user,
    activeProvider,
    providerSlug,
    providerAccessError,
    isLoading: isRoleLoading,
  } = useRole();
  const routes = providerRoutes(providerSlug);
  const [displayMode, setDisplayMode] = useState(false);
  const openFloorDisplay = useCallback(() => setDisplayMode(true), []);
  const exitFloorDisplay = useCallback(() => setDisplayMode(false), []);

  const isContextReady =
    !isRoleLoading &&
    !!providerId &&
    !providerAccessError &&
    activeProvider?.slug?.toLowerCase() === slug.toLowerCase();

  useEffect(() => {
    if (!isRoleLoading && !user) {
      router.push(`/login?returnTo=/${slug}/pulse`);
    }
  }, [user, isRoleLoading, router, slug]);

  const snapshot = usePulseSnapshot(isContextReady);

  if (providerAccessError) {
    return (
      <DashboardLayout>
        <div className="flex min-h-[60vh] flex-col items-center justify-center p-6 text-center">
          <div className="mb-4 flex size-16 items-center justify-center rounded-2xl bg-bad/10 text-bad">
            <Activity className="size-8" />
          </div>
          <h2 className="mb-2 text-xl font-semibold text-ink">Access Denied</h2>
          <p className="mb-6 max-w-md text-sm text-ink-soft">{providerAccessError}</p>
          {user?.providers?.length > 0 && (
            <div className="flex flex-col items-center gap-2">
              <span className="text-xs font-medium uppercase tracking-wider text-ink-soft">
                Switch to an authorized business
              </span>
              <div className="flex flex-wrap justify-center gap-2">
                {user.providers.map((p: { id: string; slug: string; name?: string; display_name?: string }) => (
                  <button
                    key={p.id}
                    type="button"
                    onClick={() => router.push(`/${p.slug}/pulse`)}
                    className="rounded-xl bg-brand px-4 py-2 text-sm font-medium text-on-brand hover:brightness-105"
                  >
                    {p.name || p.display_name}
                  </button>
                ))}
              </div>
            </div>
          )}
        </div>
      </DashboardLayout>
    );
  }

  if (isRoleLoading || snapshot.isInitialLoading) {
    return (
      <DashboardLayout>
        <div className="flex min-h-[50vh] items-center justify-center">
          <div className="size-8 animate-spin rounded-full border-2 border-brand/25 border-t-brand" />
        </div>
      </DashboardLayout>
    );
  }

  if (displayMode) {
    return <FloorDisplay snapshot={snapshot} onExit={exitFloorDisplay} />;
  }

  return (
    <DashboardLayout>
      <div className="space-y-3">
        <DelayIntelligencePanel />
        <PulseInteractive snapshot={snapshot} bookingsHref={routes.bookings} onOpenFloorDisplay={openFloorDisplay} />
      </div>
    </DashboardLayout>
  );
}
