'use client';

import { useState } from 'react';
import { ArrowUpRight, CreditCard, RefreshCw } from 'lucide-react';
import { formatCurrency } from '@/lib/currency';
import { Input } from '@/components/ui/input';
import type { CheckoutError, PendingCheckout } from '@/lib/subscription';

/**
 * Backend-backed "Continue payment" recovery surface for an unfinished
 * paid-plan checkout. Shared by both membership routes so the recovery UX is
 * identical wherever the buyer lands.
 *
 * Resuming re-initialises a gateway payment for the SAME invoice, so the
 * mobile money number is collected here as well (the Flutterwave v4 charge
 * cannot be created without it).
 */
export function PendingCheckoutBanner({
  checkout,
  isResuming,
  error,
  defaultPhone,
  onContinue,
}: {
  checkout: PendingCheckout;
  isResuming: boolean;
  error: CheckoutError | null;
  /** Signed-in user's phone, pre-filling the mobile money number field. */
  defaultPhone?: string | null;
  onContinue: (phone: string) => void;
}) {
  const [phone, setPhone] = useState(defaultPhone ?? '');
  const planName = checkout.plan?.name ?? 'your selected plan';
  const phoneMissing = phone.trim().length === 0;

  return (
    <div className="bg-blue-500/10 border border-blue-500/30 rounded-2xl p-6">
      <div className="flex items-start gap-4">
        <div className="w-12 h-12 rounded-xl bg-blue-500/15 flex items-center justify-center flex-shrink-0">
          <CreditCard className="w-6 h-6 text-blue-400" />
        </div>
        <div className="flex-1">
          <h2 className="text-ink text-lg font-bold mb-1">You have an unfinished payment</h2>
          <p className="text-ink-soft text-sm mb-3">
            Your checkout for the <span className="text-ink font-semibold">{planName}</span> plan
            {' '}({checkout.billing_cycle}) was not completed. Amount due:{' '}
            <span className="text-ink font-semibold">
              {formatCurrency(checkout.amount, checkout.currency)}
            </span>
            {checkout.invoice_number ? ` · Invoice ${checkout.invoice_number}` : ''}.
          </p>
          {error && (
            <p className="text-red-400 text-sm mb-3">{error.message}</p>
          )}
          <div className="mb-3 max-w-xs">
            <Input
              label="Mobile money number"
              type="tel"
              inputMode="tel"
              autoComplete="tel"
              placeholder="0772 123 456"
              value={phone}
              onChange={(e) => setPhone(e.target.value)}
              disabled={isResuming}
            />
          </div>
          <button
            onClick={() => onContinue(phone.trim())}
            disabled={isResuming || phoneMissing}
            className="inline-flex items-center gap-2 px-4 py-2 bg-gradient-to-r from-brand to-brand-2 text-on-brand rounded-xl text-sm font-semibold hover:opacity-90 transition-opacity disabled:opacity-60"
          >
            {isResuming ? <RefreshCw className="w-4 h-4 animate-spin" /> : <ArrowUpRight className="w-4 h-4" />}
            Continue payment
          </button>
        </div>
      </div>
    </div>
  );
}
