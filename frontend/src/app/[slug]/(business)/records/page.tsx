'use client';

import { Suspense, use, useCallback, useEffect, useMemo, useState } from 'react';
import { useRouter, useSearchParams } from 'next/navigation';
import { FileClock } from 'lucide-react';
import DashboardLayout from '@/components/DashboardLayout';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useRole } from '@/contexts/RoleContext';
import { RecordExplorer } from '@/components/records/RecordExplorer';
import { RecordDetailDrawer, type DetailKind } from '@/components/records/RecordDetailDrawer';
import type { RecordKind } from '@/components/records/types';

const TABS: { value: RecordKind; label: string }[] = [
  { value: 'all', label: 'All records' },
  { value: 'booking', label: 'Booking' },
  { value: 'financial', label: 'Financial' },
  { value: 'service', label: 'Service execution' },
  { value: 'document', label: 'Documents' },
];

export default function ProviderRecordsPage({ params }: { params: Promise<{ slug: string }> }) {
  const { slug } = use(params);
  const { organizationId, providerId, locationId } = useRole();
  return (
    <DashboardLayout>
      <Suspense fallback={null}>
        <Workspace key={[organizationId, providerId, locationId].join('/')} slug={slug} />
      </Suspense>
    </DashboardLayout>
  );
}

/** Read the `?record=kind:id` deep link so a record is directly linkable. */
function parseRecordParam(value: string | null): { kind: DetailKind; id: string } | null {
  if (!value) return null;
  const [kind, id] = value.split(':');
  if (!id || (kind !== 'booking' && kind !== 'financial' && kind !== 'service')) return null;
  return { kind, id };
}

function Workspace({ slug }: { slug: string }) {
  const router = useRouter();
  const searchParams = useSearchParams();
  const { user, providerId, providerAccessError, isLoading: loadingRole, activeProvider, role } = useRole();
  const documentsBase = `/${slug}/media`;

  // Receptionists and ordinary employees keep operational records only.
  // Financial records and customer documents remain owner/manager surfaces.
  const isOrdinaryEmployee = !['owner', 'manager', 'receptionist'].includes(role ?? '');
  const isReceptionist = role === 'receptionist';
  const tabs = useMemo(
    () => (isOrdinaryEmployee || isReceptionist ? TABS.filter((entry) => entry.value === 'booking' || entry.value === 'service') : TABS),
    [isOrdinaryEmployee, isReceptionist],
  );

  const [requestedTab, setRequestedTab] = useState<RecordKind>('all');
  // Never leave an ordinary employee on a tab they are not authorized to read;
  // the effective tab is derived so no effect/late state is needed.
  const tab: RecordKind = tabs.some((entry) => entry.value === requestedTab) ? requestedTab : 'booking';
  const initial = useMemo(() => parseRecordParam(searchParams.get('record')), [searchParams]);
  const [detail, setDetail] = useState<{ kind: DetailKind; id: string } | null>(initial);

  const ready = !loadingRole && !!user && !!providerId && !providerAccessError && activeProvider?.slug?.toLowerCase() === slug.toLowerCase();
  const detailAllowed = ready && !!detail && tabs.some((entry) => entry.value === detail.kind);

  useEffect(() => {
    if (!loadingRole && !user) router.push(`/login?returnTo=/${slug}/records`);
  }, [loadingRole, user, router, slug]);

  // Keep the deep link in sync without triggering a route navigation/refetch.
  useEffect(() => {
    if (!ready) return;
    if (typeof window === 'undefined') return;
    const url = new URL(window.location.href);
    if (detail && tabs.some((entry) => entry.value === detail.kind)) url.searchParams.set('record', `${detail.kind}:${detail.id}`);
    else url.searchParams.delete('record');
    window.history.replaceState(null, '', url.toString());
  }, [detail, ready, tabs]);

  const openRecord = useCallback((kind: RecordKind, id: string) => {
    if (kind === 'document' || kind === 'all') return;
    setDetail({ kind, id });
  }, []);

  return (
    <div className="mx-auto w-full max-w-5xl space-y-4">
      <header className="flex items-start gap-3">
        <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-panel-2 text-brand-ink">
          <FileClock size={20} aria-hidden />
        </span>
        <div className="min-w-0">
          <h1 className="font-display text-xl font-bold tracking-tight text-ink">
            {isOrdinaryEmployee ? 'My records' : isReceptionist ? 'Front Desk records' : 'Records'}
          </h1>
          <p className="text-sm text-ink-soft">
            {isOrdinaryEmployee
              ? 'Your appointments and service history. Read-only.'
              : isReceptionist
                ? 'Operational history of bookings and service delivery.'
                : 'Permanent, authorized history of bookings, financial movements and service delivery.'}
          </p>
        </div>
      </header>

      <Tabs value={tab} onValueChange={(v) => setRequestedTab(v as RecordKind)}>
        <TabsList className="w-full justify-start overflow-x-auto">
          {tabs.map((entry) => (
            <TabsTrigger key={entry.value} value={entry.value}>
              {entry.label}
            </TabsTrigger>
          ))}
        </TabsList>

        {tabs.map((entry) => (
          <TabsContent key={entry.value} value={entry.value} className="mt-3 focus-visible:outline-none">
            {tab === entry.value && (
              <RecordExplorer
                kind={entry.value}
                enabled={ready}
                onOpen={openRecord}
                documentsBase={documentsBase}
              />
            )}
          </TabsContent>
        ))}
      </Tabs>

      <RecordDetailDrawer
        kind={detailAllowed ? detail?.kind ?? null : null}
        id={detailAllowed ? detail?.id ?? null : null}
        onClose={() => setDetail(null)}
        onOpenRelated={(kind, id) => setDetail({ kind, id })}
        restricted={isOrdinaryEmployee || isReceptionist}
      />
    </div>
  );
}
