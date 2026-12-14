import { Suspense } from 'react';
import PlatformPaymentsWorkspace from '@/components/platform/payments/PlatformPaymentsWorkspace';

export default function PlatformCollectionAccountsPage() {
  return (
    <Suspense fallback={<div className="p-8 text-sm text-ink-soft">Loading collection accounts…</div>}>
      <PlatformPaymentsWorkspace mode="collection-accounts" />
    </Suspense>
  );
}
