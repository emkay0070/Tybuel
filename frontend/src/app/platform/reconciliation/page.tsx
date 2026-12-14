import { Suspense } from 'react';
import PlatformReconciliationWorkspace from '@/components/platform/payments/PlatformReconciliationWorkspace';

export default function PlatformReconciliationPage() {
  return (
    <Suspense fallback={<div className="p-8 text-sm text-ink-soft">Loading reconciliation…</div>}>
      <PlatformReconciliationWorkspace />
    </Suspense>
  );
}
