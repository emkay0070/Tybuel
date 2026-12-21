'use client';

import { useEffect, useState, Suspense } from 'react';
import { useRouter, useSearchParams } from 'next/navigation';
import { Loader2, AlertCircle, CheckCircle, Clock, MessageCircle } from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import TybuelLogo from '@/components/ui/TybuelLogo';

/**
 * FlutterwaveCallbackPage
 *
 * Flutterwave redirects the customer here after payment completion.
 * Verifies the payment server-side via the public
 * /payments/customer/status endpoint, then redirects to the appropriate
 * success/failure/pending page.
 *
 * Query params:
 *   booking_id - Booking UUID
 *   (Flutterwave may also append status, transaction_id, tx_ref, etc.)
 */
function FlutterwaveCallbackContent() {
  const router = useRouter();
  const searchParams = useSearchParams();

  const bookingId = searchParams.get('booking_id') || '';
  const flwStatus = searchParams.get('status') || ''; // Flutterwave's client-side status (untrusted)

  const [isVerifying, setIsVerifying] = useState(true);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    let cancelled = false;

    async function verifyPayment() {
      if (!bookingId) {
        setError('Missing booking reference.');
        setIsVerifying(false);
        return;
      }

      try {
        const data = await apiClient.get('/payments/customer/status', {
          booking_id: bookingId,
        });

        if (cancelled) return;

        const paymentStatus = data?.payment_status || data?.payment_request?.status || 'unknown';

        // Map server-side status to outcome page
        switch (paymentStatus) {
          case 'paid':
          case 'completed':
            router.push(`/payment/success?booking_id=${encodeURIComponent(bookingId)}`);
            break;
          case 'failed':
          case 'cancelled':
            router.push(`/payment/failure?booking_id=${encodeURIComponent(bookingId)}`);
            break;
          case 'pending':
          case 'sent':
            router.push(`/payment/pending?booking_id=${encodeURIComponent(bookingId)}`);
            break;
          default:
            router.push(`/payment/pending?booking_id=${encodeURIComponent(bookingId)}`);
            break;
        }
      } catch (err: any) {
        if (cancelled) return;
        console.error('Payment verification failed:', err);
        setError(err?.response?.data?.message || 'Failed to verify payment status.');
        setIsVerifying(false);
      }
    }

    verifyPayment();

    return () => {
      cancelled = true;
    };
  }, [bookingId, flwStatus, router]);

  if (error) {
    return (
      <div className="min-h-screen bg-canvas text-ink flex items-center justify-center p-6">
        <div className="text-center max-w-md w-full">
          <div className="flex justify-center mb-8">
            <TybuelLogo size="sm" animated />
          </div>
          <div className="w-16 h-16 bg-bad/15 border border-bad/25 rounded-full flex items-center justify-center mx-auto mb-6">
            <AlertCircle className="w-8 h-8 text-bad" />
          </div>
          <h2 className="font-display text-2xl font-bold text-ink mb-4">Verification Failed</h2>
          <p className="text-ink-soft text-sm mb-6">{error}</p>
          <button
            onClick={() => router.push('/')}
            className="w-full py-3 bg-gradient-to-r from-brand to-brand-2 hover:brightness-110 transition-all text-on-brand font-semibold rounded-xl text-sm shadow-lg shadow-brand/20 flex items-center justify-center gap-2 cursor-pointer"
          >
            Return Home
          </button>
        </div>
      </div>
    );
  }

  return (
    <div className="min-h-screen bg-canvas text-ink flex items-center justify-center p-6">
      <div className="text-center max-w-md w-full">
        <div className="flex justify-center mb-8">
          <TybuelLogo size="sm" animated />
        </div>
        <div className="w-16 h-16 bg-brand/15 border border-brand/25 rounded-full flex items-center justify-center mx-auto mb-6">
          <Loader2 className="w-8 h-8 text-brand-ink animate-spin" />
        </div>
        <h2 className="font-display text-2xl font-bold text-ink mb-4">Verifying Payment...</h2>
        <p className="text-ink-soft text-sm mb-8">
          We are confirming your payment with Flutterwave. Please wait.
        </p>
        <div className="bg-panel border border-edge-soft rounded-2xl p-6 text-left">
          <div className="flex items-center gap-3 mb-4">
            <div className="w-8 h-8 rounded-xl bg-brand/15 flex items-center justify-center shrink-0">
              <Clock className="w-4 h-4 text-brand-ink" />
            </div>
            <div>
              <p className="text-ink text-sm font-medium">Server-side verification</p>
              <p className="text-ink-soft text-xs">Your payment status is being verified on our servers before redirecting you.</p>
            </div>
          </div>
          {flwStatus && (
            <div className="flex items-center gap-3">
              <div className="w-8 h-8 rounded-xl bg-brand/15 flex items-center justify-center shrink-0">
                <MessageCircle className="w-4 h-4 text-brand-ink" />
              </div>
              <div>
                <p className="text-ink text-sm font-medium">Provider response</p>
                <p className="text-ink-soft text-xs">Flutterwave reported: {flwStatus}</p>
              </div>
            </div>
          )}
        </div>
      </div>
    </div>
  );
}

export default function FlutterwaveCallbackPage() {
  return (
    <Suspense fallback={<div className="min-h-screen bg-canvas flex items-center justify-center p-6 text-ink-soft">Loading...</div>}>
      <FlutterwaveCallbackContent />
    </Suspense>
  );
}
