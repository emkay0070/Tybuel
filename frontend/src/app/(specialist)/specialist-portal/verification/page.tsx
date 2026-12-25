'use client';

import { useSpecialistAuth } from '@/contexts/SpecialistAuthContext';
import { useQuery } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';

export default function VerificationPage() {
  const { specialist } = useSpecialistAuth();
  const status = useQuery({
    queryKey: ['specialist-verification', specialist?.id],
    queryFn: () => apiClient.get('/v1/specialist-portal/verification/status'),
    enabled: !!specialist,
    retry: false,
  });

  return (
    <main className="mx-auto max-w-3xl space-y-6 p-6 text-ink">
      <h1 className="text-2xl font-bold">Professional verification</h1>
      <section className="rounded-2xl bg-panel p-6 space-y-3">
        <p role="status">{status.isLoading ? 'Checking verification status…'
          : status.data?.status ? 'Status: ' + String(status.data.status).replaceAll('_', ' ')
          : 'Verification status unavailable.'}</p>
        {status.data?.latest_verification?.reason && <p>{status.data.latest_verification.reason}</p>}
        <p className="text-ink-soft">Secure document uploads are temporarily unavailable. Please keep your identity documents private.</p>
      </section>
    </main>
  );
}
