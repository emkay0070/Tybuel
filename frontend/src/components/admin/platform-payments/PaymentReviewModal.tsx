'use client';

import { useEffect, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import {
  AlertCircle,
  AlertTriangle,
  CheckCircle2,
  ExternalLink,
  FileText,
  Loader2,
  ShieldCheck,
  X,
  XCircle,
} from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { formatCurrency } from '@/lib/currency';
import { getInvoiceStatusMeta } from '@/lib/manual-deposit';
import type { AdminPaymentDetailPayload } from './types';

interface PaymentReviewModalProps {
  domain: 'organization' | 'specialist';
  paymentId: string;
  canVerifyReject: boolean;
  isLoading: boolean;
  detail: AdminPaymentDetailPayload | null;
  actionError: string | null;
  actionNotice: string | null;
  isApproving: boolean;
  isRejecting: boolean;
  onApprove: (payload: {
    verified_amount: number;
    confirmed_funds_received: boolean;
    verification_notes?: string;
  }) => void;
  onReject: (payload: {
    rejection_reason: string;
    verification_notes?: string;
  }) => void;
  onClose: () => void;
}

export function PaymentReviewModal({
  domain,
  paymentId,
  canVerifyReject,
  isLoading,
  detail,
  actionError,
  actionNotice,
  isApproving,
  isRejecting,
  onApprove,
  onReject,
  onClose,
}: PaymentReviewModalProps) {
  const [verifiedAmountOverride, setVerifiedAmountOverride] = useState<string | null>(null);
  const [confirmedFunds, setConfirmedFunds] = useState(false);
  const [verificationNotes, setVerificationNotes] = useState('');
  const [rejectionReason, setRejectionReason] = useState('');

  const defaultAmount =
    detail?.invoice?.total !== undefined ? String(detail.invoice.total) : '';
  const verifiedAmount = verifiedAmountOverride ?? defaultAmount;

  const hasProof = !!detail?.payment?.has_proof;
  const proofQuery = useQuery({
    queryKey: ['admin-payment-proof', domain, paymentId],
    queryFn: async () => {
      const blob = await apiClient.downloadAdminPaymentProof(domain, paymentId);
      return {
        mime: blob.type || null,
        url: URL.createObjectURL(blob),
      };
    },
    enabled: hasProof,
    staleTime: 60_000,
    retry: false,
  });

  const proofPreviewUrl = proofQuery.data?.url ?? null;
  const proofMime = proofQuery.data?.mime ?? null;

  useEffect(() => {
    return () => {
      if (proofPreviewUrl) {
        URL.revokeObjectURL(proofPreviewUrl);
      }
    };
  }, [proofPreviewUrl]);

  const isPending = detail?.payment?.status === 'pending_verification';
  // Gateway transactions are settled exclusively by server-side Flutterwave
  // verification — ordinary manual approve/reject must never override them.
  const isGatewayPayment =
    detail?.payment?.payment_channel_kind === 'gateway' || !!detail?.payment?.payment_gateway;
  const statusMeta = getInvoiceStatusMeta(
    detail?.payment?.status,
    detail?.payment?.resolution_status,
    detail?.payment?.payment_gateway,
  );

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div
        onClick={onClose}
        className="absolute inset-0 bg-[var(--overlay)] backdrop-blur-sm"
      />
      <div className="relative w-full max-w-4xl max-h-[90vh] overflow-y-auto bg-panel border border-edge rounded-2xl shadow-2xl">
        {/* Header */}
        <div className="sticky top-0 z-10 px-6 py-4 bg-panel border-b border-edge flex items-center justify-between gap-4">
          <div>
            <div className="flex items-center gap-2 text-xs text-ink-mute uppercase tracking-wider">
              <span className="font-semibold text-brand-ink">
                {domain === 'organization' ? 'Organization Billing' : 'Specialist Billing'}
              </span>
              <span>•</span>
              <span className="font-mono">{detail?.invoice?.invoice_number ?? paymentId}</span>
            </div>
            <h2 className="text-lg font-bold text-ink mt-0.5">Payment Review &amp; Settlement</h2>
          </div>

          <div className="flex items-center gap-3">
            {detail && (
              <span className={`px-3 py-1 rounded-full text-xs font-semibold border ${statusMeta.className}`}>
                {statusMeta.label}
              </span>
            )}
            <button
              type="button"
              onClick={onClose}
              className="p-2 rounded-lg text-ink-soft hover:text-ink hover:bg-panel-2 cursor-pointer"
            >
              <X className="w-4 h-4" />
            </button>
          </div>
        </div>

        <div className="p-6 space-y-6">
          {isLoading || !detail ? (
            <div className="py-12 flex items-center justify-center gap-2 text-sm text-ink-soft">
              <Loader2 className="w-5 h-5 animate-spin text-brand-ink" />
              <span>Loading payment inspection details…</span>
            </div>
          ) : (
            <>
              {actionError && (
                <div className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3.5 text-xs text-rose-300 flex items-start gap-2">
                  <AlertCircle className="w-4 h-4 shrink-0 mt-0.5 text-rose-400" />
                  <span>{actionError}</span>
                </div>
              )}

              {actionNotice && (
                <div className="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3.5 text-xs text-emerald-300 flex items-start gap-2">
                  <CheckCircle2 className="w-4 h-4 shrink-0 mt-0.5 text-emerald-400" />
                  <span>{actionNotice}</span>
                </div>
              )}

              {detail.payment.resolution_status === 'requires_manual_resolution' && (
                <div className="rounded-xl border border-amber-500/30 bg-amber-500/10 p-4 text-xs text-amber-300 space-y-1">
                  <div className="flex items-center gap-2 font-semibold">
                    <AlertTriangle className="w-4 h-4" />
                    <span>Manual Resolution Required</span>
                  </div>
                  <p>{detail.payment.resolution_reason}</p>
                </div>
              )}

              {detail.conflicting_references.length > 0 && (
                <div className="rounded-xl border border-amber-500/35 bg-amber-500/10 p-4 text-xs text-amber-300 space-y-1.5">
                  <div className="flex items-center gap-2 font-semibold">
                    <AlertTriangle className="w-4 h-4" />
                    <span>
                      Competing Reference Notice ({detail.conflicting_references.length} match
                      {detail.conflicting_references.length === 1 ? '' : 'es'} in settlement registry)
                    </span>
                  </div>
                  {detail.conflicting_references.map((c) => (
                    <p key={c.id} className="font-mono text-[11px] text-ink-soft">
                      {c.billing_domain} • invoice {c.invoice_id} • state: {c.claim_state}
                    </p>
                  ))}
                </div>
              )}

              {/* Customer + Transition + Invoice grid */}
              <div className="grid grid-cols-1 md:grid-cols-2 gap-4 text-xs">
                <div className="rounded-xl border border-edge bg-panel-2/30 p-4 space-y-2">
                  <p className="text-[11px] uppercase tracking-wider text-ink-mute font-semibold">
                    Customer &amp; Subscription Transition
                  </p>
                  <p className="text-sm font-bold text-ink">{detail.customer.name}</p>
                  {detail.customer.email && (
                    <p className="text-ink-soft">{detail.customer.email}</p>
                  )}
                  <div className="pt-2 border-t border-edge-soft space-y-1">
                    <p className="text-ink-soft">
                      Current package:{' '}
                      <span className="text-ink font-medium">
                        {detail.transition.current_plan_name ?? 'None'} ({detail.transition.current_sub_status ?? 'none'})
                      </span>
                    </p>
                    <p className="text-ink-soft">
                      Requested package:{' '}
                      <span className="text-brand-ink font-semibold">
                        {detail.transition.requested_plan_name ?? '—'} ({detail.transition.billing_cycle})
                      </span>
                    </p>
                    <p className="text-ink-soft">
                      Purpose:{' '}
                      <span className="text-ink font-medium">{detail.invoice.billing_purpose ?? '—'}</span>
                    </p>
                  </div>
                </div>

                <div className="rounded-xl border border-edge bg-panel-2/30 p-4 space-y-2">
                  <p className="text-[11px] uppercase tracking-wider text-ink-mute font-semibold">
                    Deposit Snapshot &amp; Transaction
                  </p>
                  <p className="text-2xl font-bold text-brand-ink">
                    {formatCurrency(detail.invoice.total, detail.invoice.currency)}
                  </p>
                  {detail.invoice.prorated && (
                    <p className="text-ink-soft">
                      Prorated upgrade (full plan price:{' '}
                      {formatCurrency(detail.invoice.full_plan_price, detail.invoice.currency)})
                    </p>
                  )}
                  <div className="pt-2 border-t border-edge-soft space-y-1">
                    <p className="text-ink-soft">
                      Channel:{' '}
                      <span className="text-ink font-medium">
                        {detail.payment.payment_method_name ?? '—'}
                      </span>
                    </p>
                    <p className="text-ink-soft">
                      Recipient snapshot:{' '}
                      <span className="text-ink font-medium">
                        {detail.payment.recipient_name_snapshot ?? '—'}
                      </span>
                    </p>
                    <p className="text-ink-soft">
                      Destination snapshot:{' '}
                      <span className="text-ink font-mono font-semibold">
                        {detail.payment.destination_snapshot ?? '—'}
                      </span>
                    </p>
                    <p className="text-ink-soft">
                      Transaction reference:{' '}
                      <span className="text-ink font-mono font-semibold">
                        {detail.payment.external_reference ?? '—'}
                      </span>
                    </p>
                    <p className="text-ink-soft">
                      Payer: <span className="text-ink">{detail.payment.payer_name ?? '—'}</span>
                      {detail.payment.payer_contact ? ` (${detail.payment.payer_contact})` : ''}
                    </p>
                    {detail.payment.customer_notes && (
                      <p className="text-ink-soft">Notes: {detail.payment.customer_notes}</p>
                    )}
                  </div>
                </div>
              </div>

              {/* Private Proof Preview */}
              <div className="rounded-xl border border-edge bg-panel-2/25 p-4 space-y-3">
                <div className="flex items-center justify-between">
                  <span className="text-xs font-semibold text-ink">
                    Uploaded Proof of Payment (Private Storage)
                  </span>
                  {proofPreviewUrl && (
                    <a
                      href={proofPreviewUrl}
                      target="_blank"
                      rel="noopener noreferrer"
                      className="inline-flex items-center gap-1 text-xs font-medium text-brand-ink hover:underline"
                    >
                      <ExternalLink className="w-3.5 h-3.5" />
                      <span>Open in new tab</span>
                    </a>
                  )}
                </div>

                {!hasProof ? (
                  isGatewayPayment ? (
                    <p className="text-xs text-ink-mute italic">
                      No proof file exists for automated gateway payments. Settlement is confirmed
                      directly with Flutterwave via server-side verification.
                    </p>
                  ) : (
                    <p className="text-xs text-ink-mute italic">
                      Customer did not attach a proof file. Independently verify the transaction reference on the selected TYBUEL collection account before approving.
                    </p>
                  )
                ) : proofQuery.isLoading ? (
                  <div className="flex items-center gap-2 text-xs text-ink-soft">
                    <Loader2 className="w-4 h-4 animate-spin text-brand-ink" />
                    <span>Loading encrypted private proof…</span>
                  </div>
                ) : proofPreviewUrl && proofMime?.startsWith('image/') ? (
                  <img
                    src={proofPreviewUrl}
                    alt="Customer manual deposit proof"
                    className="max-h-72 rounded-xl border border-edge object-contain bg-panel"
                  />
                ) : proofPreviewUrl ? (
                  <div className="flex items-center gap-2 text-xs text-ink">
                    <FileText className="w-4 h-4 text-brand-ink" />
                    <span>PDF proof ready. Use &ldquo;Open in new tab&rdquo; to inspect.</span>
                  </div>
                ) : (
                  <p className="text-xs text-rose-400">Could not preview proof file.</p>
                )}
              </div>

              {/* Admin Approval / Rejection Actions */}
              {isPending && (
                <div className="rounded-xl border border-edge bg-panel-2/40 p-5 space-y-5">
                  {isGatewayPayment ? (
                    <div className="flex items-start gap-2 text-xs text-sky-300">
                      <ShieldCheck className="w-4 h-4 shrink-0 mt-0.5 text-sky-400" />
                      <div>
                        <p className="font-semibold">
                          Automated Flutterwave gateway transaction
                        </p>
                        <p className="text-ink-soft mt-1">
                          This payment settles only through authoritative server-side gateway
                          verification. Manual approval and rejection are disabled here and are
                          rejected by the backend — gateway state can never be overridden from
                          this queue.
                        </p>
                      </div>
                    </div>
                  ) : !canVerifyReject ? (
                    <p className="text-xs text-ink-soft">
                      You have read-only invoice inspection permissions. Approval and rejection require payment verification authority.
                    </p>
                  ) : (
                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                      {/* Approve */}
                      <div className="space-y-3">
                        <div className="flex items-center gap-2 text-sm font-bold text-emerald-400">
                          <ShieldCheck className="w-4 h-4" />
                          <span>Verify Funds &amp; Activate</span>
                        </div>
                        <div className="space-y-1 text-xs">
                          <label className="block text-ink-soft font-medium">
                            Independently Confirmed Amount ({detail.invoice.currency})
                          </label>
                          <input
                            type="number"
                            step="0.01"
                            value={verifiedAmount}
                            onChange={(e) => setVerifiedAmountOverride(e.target.value)}
                            className="w-full px-3 py-2 rounded-xl bg-panel border border-edge text-ink font-mono"
                          />
                        </div>
                        <div className="space-y-1 text-xs">
                          <label className="block text-ink-soft font-medium">
                            Verification Notes (optional)
                          </label>
                          <textarea
                            rows={2}
                            value={verificationNotes}
                            onChange={(e) => setVerificationNotes(e.target.value)}
                            placeholder="e.g. Verified statement match on MTN merchant portal"
                            className="w-full px-3 py-2 rounded-xl bg-panel border border-edge text-ink"
                          />
                        </div>
                        <label className="flex items-start gap-2 text-xs text-ink cursor-pointer">
                          <input
                            type="checkbox"
                            checked={confirmedFunds}
                            onChange={(e) => setConfirmedFunds(e.target.checked)}
                            className="mt-0.5 rounded border-edge"
                          />
                          <span>
                            I confirm I have independently verified actual received funds matching{' '}
                            <strong>{formatCurrency(detail.invoice.total, detail.invoice.currency)}</strong> in the TYBUEL collection account.
                          </span>
                        </label>
                        <button
                          type="button"
                          disabled={isApproving || isRejecting || !confirmedFunds || !verifiedAmount}
                          onClick={() =>
                            onApprove({
                              verified_amount: Number(verifiedAmount),
                              confirmed_funds_received: confirmedFunds,
                              verification_notes: verificationNotes.trim() || undefined,
                            })
                          }
                          className="w-full inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-xl bg-emerald-500 text-black text-xs font-bold hover:bg-emerald-400 transition-colors disabled:opacity-50 cursor-pointer"
                        >
                          {isApproving && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
                          <span>Approve Payment &amp; Activate Subscription</span>
                        </button>
                      </div>

                      {/* Reject */}
                      <div className="space-y-3">
                        <div className="flex items-center gap-2 text-sm font-bold text-rose-400">
                          <XCircle className="w-4 h-4" />
                          <span>Reject Submission</span>
                        </div>
                        <div className="space-y-1 text-xs">
                          <label className="block text-ink-soft font-medium">
                            Rejection Reason (shown to customer) *
                          </label>
                          <textarea
                            rows={3}
                            value={rejectionReason}
                            onChange={(e) => setRejectionReason(e.target.value)}
                            placeholder="e.g. Transaction ID not found on collection statement or amount mismatch."
                            className="w-full px-3 py-2 rounded-xl bg-panel border border-edge text-ink"
                          />
                        </div>
                        <button
                          type="button"
                          disabled={isRejecting || isApproving || !rejectionReason.trim()}
                          onClick={() =>
                            onReject({
                              rejection_reason: rejectionReason.trim(),
                              verification_notes: verificationNotes.trim() || undefined,
                            })
                          }
                          className="w-full inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-xl border border-rose-500/40 bg-rose-500/15 text-rose-300 text-xs font-bold hover:bg-rose-500/25 transition-colors disabled:opacity-50 cursor-pointer"
                        >
                          {isRejecting && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
                          <span>Reject Payment Submission</span>
                        </button>
                      </div>
                    </div>
                  )}
                </div>
              )}

              {/* Previous attempts & Audit logs */}
              {(detail.attempts.length > 0 || detail.audit_logs.length > 0) && (
                <div className="grid grid-cols-1 md:grid-cols-2 gap-4 text-xs">
                  <div className="rounded-xl border border-edge bg-panel-2/20 p-4 space-y-2">
                    <p className="font-semibold text-ink">Invoice Submission Attempts</p>
                    {detail.attempts.map((a) => (
                      <div
                        key={a.id}
                        className="border-t border-edge-soft pt-2 flex items-start justify-between gap-2"
                      >
                        <div>
                          <p className="font-mono text-ink">{a.external_reference ?? '—'}</p>
                          <p className="text-ink-mute">{a.payer_name ?? '—'}</p>
                          {a.rejection_reason && (
                            <p className="text-rose-400 mt-0.5">Reason: {a.rejection_reason}</p>
                          )}
                        </div>
                        <span className="text-ink-soft capitalize">{a.status}</span>
                      </div>
                    ))}
                  </div>

                  <div className="rounded-xl border border-edge bg-panel-2/20 p-4 space-y-2">
                    <p className="font-semibold text-ink">Audit History</p>
                    {detail.audit_logs.length === 0 ? (
                      <p className="text-ink-mute">No audit entries yet.</p>
                    ) : (
                      detail.audit_logs.map((log) => (
                        <div key={log.id} className="border-t border-edge-soft pt-2 space-y-0.5">
                          <div className="flex items-center justify-between">
                            <span className="font-mono font-semibold text-ink">{log.action}</span>
                            <span className="text-ink-mute">
                              {log.created_at ? new Date(log.created_at).toLocaleString() : ''}
                            </span>
                          </div>
                          {log.actor_name && (
                            <p className="text-ink-soft">By {log.actor_name}</p>
                          )}
                        </div>
                      ))
                    )}
                  </div>
                </div>
              )}
            </>
          )}
        </div>
      </div>
    </div>
  );
}
