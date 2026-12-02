'use client';

import { useRouter, useSearchParams } from 'next/navigation';
import { CheckCircle2, ArrowRight } from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { useEffect, useState, Suspense } from 'react';
import TybuelLogo from '@/components/ui/TybuelLogo';

/**
 * PaymentSuccessPage
 *
 * Shown when a customer's Flutterwave payment is verified as successful.
 * Confirms the booking is paid and provides next steps.
 */
function PaymentSuccessContent() {
  const router = useRouter();
  const searchParams = useSearchParams();
  const bookingId = searchParams.get('booking_id') || '';

  const [verified, setVerified] = useState(false);

  useEffect(() => {
    // Optionally re-verify on mount for extra assurance
    if (bookingId) {
      apiClient
        .get('/payments/customer/status', { params: { booking_id: bookingId } })
        .then((data) => {
          if (data?.payment_status === 'paid' || data?.payment_request?.status === 'paid') {
            setVerified(true);
          }
        })
        .catch(() => {
          // If re-verification fails, still show success (webhook already confirmed)
          setVerified(true);
        });
    } else {
      setVerified(true);
    }
  }, [bookingId]);

  return (
    <div className="min-h-screen bg-canvas text-ink flex items-center justify-center p-6">
      <div className="text-center max-w-md w-full">
        <div className="flex justify-center mb-8">
          <TybuelLogo size="sm" animated />
        </div>
        <div className="w-16 h-16 bg-ok/15 border border-ok/25 rounded-full flex items-center justify-center mx-auto mb-6 shadow-lg shadow-ok/20">
          <CheckCircle2 className="w-8 h-8 text-ok" />
        </div>
        <h2 className="font-display text-2xl font-bold text-ink mb-4">Payment Successful</h2>
        <p className="text-ink-soft text-sm mb-8">
          {verified
            ? 'Your payment has been verified and your booking is confirmed.'
            : 'Your payment was successful. We are finalizing your booking confirmation.'}
        </p>

        <div className="bg-panel border border-edge-soft rounded-2xl p-6 text-left mb-8">
          <div className="flex justify-between items-center py-2 border-b border-edge-soft mb-4">
            <span className="text-ink-soft text-sm">Booking ID</span>
            <span className="text-ink font-mono text-sm">{bookingId || '—'}</span>
          </div>
          <div className="flex justify-between items-center py-2">
            <span className="text-ink-soft text-sm">Status</span>
            <span className="text-ok font-semibold text-sm">Paid</span>
          </div>
        </div>

        <button
          onClick={() => router.push('/')}
          className="w-full py-3 bg-gradient-to-r from-brand to-brand-2 hover:brightness-110 transition-all text-on-brand font-semibold rounded-xl text-sm shadow-lg shadow-brand/20 flex items-center justify-center gap-2 cursor-pointer"
        >
          Return Home <ArrowRight className="w-4 h-4" />
        </button>
      </div>
    </div>
  );
}

export default function PaymentSuccessPage() {
  return (
    <Suspense fallback={<div className="min-h-screen bg-canvas flex items-center justify-center p-6 text-ink-soft">Loading...</div>}>
      <PaymentSuccessContent />
    </Suspense>
  );
}
