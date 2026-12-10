'use client';

import { useEffect } from 'react';
import { useRouter } from 'next/navigation';
import { RefreshCw } from 'lucide-react';

/**
 * Flutterwave return target for subscription checkout
 * (`services.flutterwave.redirect_url` fallback: `/billing/payment/callback`).
 *
 * The gateway redirect is NEVER treated as proof of payment: no query
 * parameter is read here. The buyer is forwarded to the membership surface,
 * where the backend-reported pending checkout reference is verified
 * server-side (`POST /v1/payments/platform/verify`) before any access flips.
 */
export default function BillingPaymentCallbackPage() {
  const router = useRouter();

  useEffect(() => {
    router.replace('/settings/membership');
  }, [router]);

  return (
    <div className="min-h-screen flex items-center justify-center bg-[var(--canvas)]">
      <div className="flex items-center gap-3 text-sm text-[var(--ink-soft)]">
        <RefreshCw className="w-4 h-4 animate-spin text-[var(--brand)]" />
        <span>Returning to your membership…</span>
      </div>
    </div>
  );
}
