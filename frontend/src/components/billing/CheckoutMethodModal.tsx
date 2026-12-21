'use client';

import { useState } from 'react';
import { AlertTriangle, Building2, Loader2, Smartphone, X, Zap } from 'lucide-react';
import { Input } from '@/components/ui/input';
import type { GatewayPaymentChannel } from '@/lib/manual-deposit';

interface CheckoutMethodModalProps {
  planName: string;
  billingCycle: 'monthly' | 'yearly';
  /** Backend-authoritative gateway channels (already filtered by availability). */
  gatewayChannels: GatewayPaymentChannel[];
  /** Whether manual deposit checkout is available (backend-computed). */
  manualAvailable: boolean;
  /** Signed-in user's phone, pre-filling the mobile money number field. */
  defaultPhone?: string | null;
  isStarting: boolean;
  error?: string | null;
  onSelectGateway: (channel: string, phone?: string) => void;
  onSelectManual: () => void;
  onClose: () => void;
}

const channelIcons: Record<string, typeof Zap> = {
  mtn_momo: Smartphone,
  airtel_money: Smartphone,
};

/**
 * Payment-method chooser shown when a paid checkout starts.
 *
 * Only channels the backend reported as available are ever rendered:
 * `gatewayChannels` comes from GET /v1/membership `gateway_channels` (empty
 * unless `gateway_available`), and the manual option only renders when
 * `payment_available`. The frontend never invents or hardcodes channels.
 */
export function CheckoutMethodModal({
  planName,
  billingCycle,
  gatewayChannels,
  manualAvailable,
  defaultPhone,
  isStarting,
  error,
  onSelectGateway,
  onSelectManual,
  onClose,
}: CheckoutMethodModalProps) {
  const [selectedChannel, setSelectedChannel] = useState<string | null>(
    gatewayChannels.length > 0 ? gatewayChannels[0].channel : null,
  );
  const [phone, setPhone] = useState(defaultPhone ?? '');

  const selectedChannelData = gatewayChannels.find((c) => c.channel === selectedChannel);
  // Flutterwave v4 mobile money charges are created against a customer payment
  // method, which requires the buyer's wallet number. The backend flags this
  // per channel (`requires_phone`); the field is only shown when it applies.
  const phoneRequired = selectedChannelData?.requires_phone === true;
  const phoneMissing = phoneRequired && phone.trim().length === 0;

  const canStartGateway = !!selectedChannel && !isStarting && !phoneMissing;

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div onClick={onClose} className="absolute inset-0 bg-[var(--overlay)] backdrop-blur-sm" />
      <div className="relative w-full max-w-lg bg-panel border border-edge rounded-2xl shadow-2xl overflow-hidden">
        <div className="px-6 py-4 border-b border-edge flex items-center justify-between gap-4">
          <div>
            <h2 className="text-ink text-lg font-bold">Choose payment method</h2>
            <p className="text-ink-soft text-xs mt-0.5">
              {planName} · {billingCycle === 'yearly' ? 'Annual' : 'Monthly'} billing
            </p>
          </div>
          <button
            type="button"
            onClick={onClose}
            disabled={isStarting}
            className="p-2 rounded-lg text-ink-soft hover:text-ink hover:bg-panel-2 cursor-pointer disabled:opacity-50"
          >
            <X className="w-4 h-4" />
          </button>
        </div>

        <div className="p-6 space-y-4">
          {error && (
            <div className="rounded-xl border border-red-500/25 bg-red-500/10 px-4 py-3 text-xs text-red-400 flex items-start gap-2">
              <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
              <span>{error}</span>
            </div>
          )}

          {gatewayChannels.length > 0 && (
            <div className="space-y-2">
              <p className="text-[11px] uppercase tracking-wider text-ink-mute font-semibold">
                Pay online — instant verification
              </p>
              {gatewayChannels.map((channel) => {
                const Icon = channelIcons[channel.channel] ?? Zap;
                const isSelected = selectedChannel === channel.channel;
                return (
                  <button
                    key={channel.id}
                    type="button"
                    disabled={isStarting}
                    onClick={() => setSelectedChannel(channel.channel)}
                    className={`w-full flex items-start gap-3 rounded-xl border p-3.5 text-left transition-colors cursor-pointer disabled:cursor-not-allowed ${
                      isSelected
                        ? 'border-brand bg-brand/10'
                        : 'border-edge bg-panel-2/40 hover:border-brand/40'
                    }`}
                  >
                    <div className="w-9 h-9 rounded-lg bg-brand/15 flex items-center justify-center flex-shrink-0">
                      <Icon className="w-4.5 h-4.5 text-brand-ink" />
                    </div>
                    <div className="flex-1 min-w-0">
                      <p className="text-ink text-sm font-semibold">{channel.name}</p>
                      <p className="text-ink-soft text-xs mt-0.5">{channel.description}</p>
                      <p className="text-ink-mute text-[10px] uppercase mt-1">
                        {channel.environment ?? 'gateway'} · {channel.currency}
                      </p>
                    </div>
                    <div
                      className={`w-4 h-4 rounded-full border-2 mt-1 flex-shrink-0 ${
                        isSelected ? 'border-brand bg-brand' : 'border-edge-strong'
                      }`}
                    />
                  </button>
                );
              })}

              {phoneRequired && (
                <Input
                  label="Mobile money number"
                  type="tel"
                  inputMode="tel"
                  autoComplete="tel"
                  placeholder="0772 123 456"
                  value={phone}
                  onChange={(e) => setPhone(e.target.value)}
                  disabled={isStarting}
                />
              )}

              <button
                type="button"
                disabled={!canStartGateway}
                onClick={() => selectedChannel && onSelectGateway(selectedChannel, phone.trim())}
                className="w-full inline-flex items-center justify-center gap-2 px-4 py-3 rounded-xl bg-gradient-to-r from-brand to-brand-2 text-on-brand text-sm font-bold hover:opacity-90 transition-opacity disabled:opacity-50 cursor-pointer disabled:cursor-not-allowed"
              >
                {isStarting && <Loader2 className="w-4 h-4 animate-spin" />}
                <span>{isStarting ? 'Preparing checkout…' : 'Continue to secure payment'}</span>
              </button>
            </div>
          )}

          {gatewayChannels.length > 0 && manualAvailable && (
            <div className="flex items-center gap-3 text-[11px] text-ink-mute uppercase tracking-wider">
              <div className="flex-1 h-px bg-edge" />
              <span>or</span>
              <div className="flex-1 h-px bg-edge" />
            </div>
          )}

          {manualAvailable && (
            <div className="space-y-2">
              {gatewayChannels.length === 0 && (
                <p className="text-[11px] uppercase tracking-wider text-ink-mute font-semibold">
                  Pay by manual deposit
                </p>
              )}
              <button
                type="button"
                disabled={isStarting}
                onClick={onSelectManual}
                className="w-full flex items-start gap-3 rounded-xl border border-edge bg-panel-2/40 p-3.5 text-left hover:border-brand/40 transition-colors cursor-pointer disabled:cursor-not-allowed"
              >
                <div className="w-9 h-9 rounded-lg bg-panel border border-edge flex items-center justify-center flex-shrink-0">
                  <Building2 className="w-4 h-4 text-ink-soft" />
                </div>
                <div className="flex-1 min-w-0">
                  <p className="text-ink text-sm font-semibold">Manual deposit</p>
                  <p className="text-ink-soft text-xs mt-0.5">
                    Transfer to a TYBUEL collection account and submit your reference for
                    administrator verification.
                  </p>
                </div>
              </button>
            </div>
          )}

          {!gatewayChannels.length && !manualAvailable && (
            <p className="text-xs text-amber-300">
              No payment method is configured yet. Paid checkout will become available as soon
              as TYBUEL configures a channel.
            </p>
          )}
        </div>
      </div>
    </div>
  );
}
