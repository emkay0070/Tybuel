'use client';

import { useEffect } from 'react';
import { useRouter } from 'next/navigation';
import { RefreshCw } from 'lucide-react';

/**
 * Flutterwave return target for Specialist subscription checkout
 * (`SpecialistGatewayCheckoutService` redirect_url:
 * `/specialist-portal/payment/callback`).
 *
 * The gateway redirect is NEVER treated as proof of payment: no query
 * parameter is read here. The Specialist is forwarded to the plans surface,
 * where the backend-reported pending checkout reference is verified
 * server-side (`POST /v1/specialist-portal/checkout/verify`) before any
 * access flips.
 */
export default function SpecialistPaymentCallbackPage() {
  const router = useRouter();

  useEffect(() => {
    router.replace('/specialist-portal/plans');
  }, [router]);

  return (
    <div className="min-h-screen flex items-center justify-center bg-[var(--canvas)]">
      <div className="flex items-center gap-3 text-sm text-[var(--ink-soft)]">
        <RefreshCw className="w-4 h-4 animate-spin text-[var(--brand)]" />
        <span>Returning to your subscription plans…</span>
      </div>
    </div>
  );
}
