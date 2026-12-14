import { Suspense } from 'react';
import PlatformPaymentsWorkspace from '@/components/platform/payments/PlatformPaymentsWorkspace';

export default function PlatformPaymentsRoutePage() {
  return (
    <Suspense fallback={<div className="p-8 text-sm text-ink-soft">Loading payments workspace…</div>}>
      <PlatformPaymentsWorkspace mode="full" />
    </Suspense>
  );
}
