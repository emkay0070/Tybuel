import { Suspense } from 'react';
import PlatformInvoicesWorkspace from '@/components/platform/payments/PlatformInvoicesWorkspace';

export default function PlatformInvoicesPage() {
  return (
    <Suspense fallback={<div className="p-8 text-sm text-ink-soft">Loading invoices…</div>}>
      <PlatformInvoicesWorkspace />
    </Suspense>
  );
}
