'use client';

import { useRouter, useSearchParams } from 'next/navigation';
import { AlertCircle, ArrowRight, Clock } from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { useEffect, useState, Suspense } from 'react';
import TybuelLogo from '@/components/ui/TybuelLogo';

/**
 * PaymentFailurePage
 *
 * Shown when a customer's Flutterwave payment is verified as failed or cancelled.
 * Provides options to retry or contact the salon.
 */
function PaymentFailureContent() {
  const router = useRouter();
  const searchParams = useSearchParams();
  const bookingId = searchParams.get('booking_id') || '';

  const [retryable, setRetryable] = useState(true);

  useEffect(() => {
    if (bookingId) {
      apiClient
        .get('/payments/customer/status', { params: { booking_id: bookingId } })
        .then((data) => {
          const status = data?.payment_request?.status || data?.payment_status;
          // Expired payments can be retried by creating a new booking
          setRetryable(status === 'expired' || status === 'failed' || status === 'cancelled');
        })
        .catch(() => setRetryable(true));
    }
  }, [bookingId]);

  const handleRetry = () => {
    if (bookingId) {
      router.push(`/book?booking_id=${encodeURIComponent(bookingId)}`);
    } else {
      router.push('/');
    }
  };

  return (
    <div className="min-h-screen bg-canvas text-ink flex items-center justify-center p-6">
      <div className="text-center max-w-md w-full">
        <div className="flex justify-center mb-8">
          <TybuelLogo size="sm" animated />
        </div>
        <div className="w-16 h-16 bg-bad/15 border border-bad/25 rounded-full flex items-center justify-center mx-auto mb-6 shadow-lg shadow-bad/20">
          <AlertCircle className="w-8 h-8 text-bad" />
        </div>
        <h2 className="font-display text-2xl font-bold text-ink mb-4">Payment Not Completed</h2>
        <p className="text-ink-soft text-sm mb-8">
          We were unable to verify a successful payment for your booking. This can happen if the payment was cancelled, failed, or is still pending.
        </p>

        <div className="bg-panel border border-edge-soft rounded-2xl p-6 text-left mb-8">
          <div className="flex justify-between items-center py-2 border-b border-edge-soft mb-4">
            <span className="text-ink-soft text-sm">Booking ID</span>
            <span className="text-ink font-mono text-sm">{bookingId || '—'}</span>
          </div>
          <div className="flex justify-between items-center py-2">
            <span className="text-ink-soft text-sm">What you can do</span>
            <span className="text-ink font-medium text-sm">Retry payment or contact the provider</span>
          </div>
        </div>

        <div className="space-y-3">
          <button
            onClick={handleRetry}
            disabled={!retryable}
            className="w-full py-3.5 bg-gradient-to-r from-brand to-brand-2 hover:brightness-110 transition-all text-on-brand font-semibold rounded-xl text-sm shadow-lg shadow-brand/20 flex items-center justify-center gap-2 cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed"
          >
            {retryable ? (
              <>
                <ArrowRight className="w-4 h-4" /> Retry Payment
              </>
            ) : (
              <>
                <Clock className="w-4 h-4" /> Payment Expired
              </>
            )}
          </button>
          <button
            onClick={() => router.push('/')}
            className="w-full py-3 bg-panel-2 hover:bg-panel border border-edge transition-all text-ink font-medium rounded-xl text-sm flex items-center justify-center gap-2 cursor-pointer"
          >
            Return Home
          </button>
        </div>

        <p className="text-ink-soft text-xs mt-6">
          If you were charged but your booking was not confirmed, please contact the provider with your booking reference.
        </p>
      </div>
    </div>
  );
}

export default function PaymentFailurePage() {
  return (
    <Suspense fallback={<div className="min-h-screen bg-canvas flex items-center justify-center p-6 text-ink-soft">Loading...</div>}>
      <PaymentFailureContent />
    </Suspense>
  );
}
