'use client';

import { CreditCard, ExternalLink, FileText, XCircle } from 'lucide-react';
import { formatCurrency } from '@/lib/currency';
import {
  formatBillingPurpose,
  getInvoiceStatusMeta,
  type BillingInvoice,
} from '@/lib/manual-deposit';

interface CustomerBillingHistoryProps {
  invoices: BillingInvoice[];
  onResumeInvoice?: (invoice: BillingInvoice) => void;
  onCancelInvoice?: (invoiceId: string) => void;
  onDownloadProof?: (paymentId: string) => void;
  isCancellingId?: string | null;
}

export function CustomerBillingHistory({
  invoices,
  onResumeInvoice,
  onCancelInvoice,
  onDownloadProof,
  isCancellingId,
}: CustomerBillingHistoryProps) {
  if (!invoices || invoices.length === 0) {
    return (
      <div className="bg-panel border border-edge rounded-2xl p-8 text-center">
        <CreditCard className="w-10 h-10 text-ink-mute mx-auto mb-3 opacity-60" />
        <p className="text-sm text-ink-soft">No invoices or deposit submissions yet.</p>
      </div>
    );
  }

  return (
    <div className="space-y-3">
      {invoices.map((invoice) => {
        const payments = invoice.payments ?? [];
        const hasManualResolution =
          invoice.resolution_status === 'requires_manual_resolution' ||
          payments.some((p) => p.resolution_status === 'requires_manual_resolution');
        const meta = getInvoiceStatusMeta(
          invoice.status,
          hasManualResolution ? 'requires_manual_resolution' : null,
        );
        const hasPendingPayment = payments.some((p) => p.status === 'pending_verification');
        const isPayable =
          invoice.status === 'pending' ||
          invoice.status === 'awaiting_payment' ||
          invoice.status === 'rejected';
        const isCanCancel =
          !!onCancelInvoice &&
          !hasPendingPayment &&
          invoice.status !== 'paid' &&
          invoice.status !== 'cancelled' &&
          invoice.status !== 'expired' &&
          invoice.status !== 'pending_verification';

        return (
          <div
            key={invoice.id}
            className="bg-panel border border-edge rounded-2xl p-4 sm:p-5 space-y-3"
          >
            <div className="flex flex-wrap items-start justify-between gap-3">
              <div>
                <div className="flex flex-wrap items-center gap-2">
                  <span className="font-mono text-sm font-bold text-ink">
                    {invoice.invoice_number}
                  </span>
                  <span
                    className={`px-2.5 py-0.5 rounded-full text-[11px] font-semibold border ${meta.className}`}
                  >
                    {meta.label}
                  </span>
                </div>
                <p className="text-xs text-ink-soft mt-1">
                  {invoice.plan?.name ?? 'Subscription'} ({invoice.billing_cycle ?? 'monthly'}) •{' '}
                  {formatBillingPurpose(invoice.billing_purpose)}
                  {invoice.created_at
                    ? ` • Created ${new Date(invoice.created_at).toLocaleDateString()}`
                    : ''}
                </p>
              </div>

              <div className="flex items-center gap-3">
                <span className="text-base font-bold text-ink">
                  {formatCurrency(invoice.total, invoice.currency)}
                </span>
                {onResumeInvoice && (isPayable || invoice.status === 'pending_verification') && (
                  <button
                    type="button"
                    onClick={() => onResumeInvoice(invoice)}
                    className="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg bg-brand/15 text-brand-ink border border-brand/25 text-xs font-semibold hover:bg-brand/20 transition-colors cursor-pointer"
                  >
                    <span>{invoice.status === 'pending_verification' ? 'View status' : 'Pay / Submit'}</span>
                    <ExternalLink className="w-3 h-3" />
                  </button>
                )}
                {isCanCancel && (
                  <button
                    type="button"
                    disabled={isCancellingId === invoice.id}
                    onClick={() => onCancelInvoice(invoice.id)}
                    className="px-2.5 py-1.5 rounded-lg border border-edge text-xs text-ink-soft hover:text-ink hover:bg-panel-2 transition-colors disabled:opacity-50 cursor-pointer"
                  >
                    {isCancellingId === invoice.id ? 'Cancelling…' : 'Cancel'}
                  </button>
                )}
              </div>
            </div>

            {payments.length > 0 && (
              <div className="space-y-2 pt-2 border-t border-edge-soft">
                {payments.map((payment) => {
                  const pMeta = getInvoiceStatusMeta(payment.status, payment.resolution_status);
                  return (
                    <div
                      key={payment.id}
                      className="rounded-xl bg-panel-2/35 border border-edge-soft px-3.5 py-2.5 text-xs space-y-1.5"
                    >
                      <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="flex flex-wrap items-center gap-2">
                          <span className="font-semibold text-ink">
                            {payment.payment_method?.name ?? 'Manual Deposit'}
                          </span>
                          {payment.external_reference && (
                            <span className="font-mono text-ink-soft">
                              Ref: {payment.external_reference}
                            </span>
                          )}
                          <span
                            className={`px-2 py-0.5 rounded-full text-[10px] font-semibold border ${pMeta.className}`}
                          >
                            {pMeta.label}
                          </span>
                        </div>
                        <div className="flex items-center gap-3 text-ink-mute">
                          {payment.submitted_at && (
                            <span>
                              Submitted {new Date(payment.submitted_at).toLocaleString()}
                            </span>
                          )}
                          {payment.has_proof && onDownloadProof && (
                            <button
                              type="button"
                              onClick={() => onDownloadProof(payment.id)}
                              className="inline-flex items-center gap-1 text-brand-ink hover:underline cursor-pointer"
                            >
                              <FileText className="w-3 h-3" />
                              Proof
                            </button>
                          )}
                        </div>
                      </div>

                      {payment.rejection_reason && (
                        <div className="flex items-start gap-1.5 text-rose-300">
                          <XCircle className="w-3.5 h-3.5 shrink-0 mt-0.5 text-rose-400" />
                          <span>Rejection reason: {payment.rejection_reason}</span>
                        </div>
                      )}

                      {payment.resolution_status === 'requires_manual_resolution' && (
                        <div className="text-amber-300">
                          Verified funds held for administrative resolution
                          {payment.resolution_reason ? `: ${payment.resolution_reason}` : '.'}
                        </div>
                      )}
                    </div>
                  );
                })}
              </div>
            )}
          </div>
        );
      })}
    </div>
  );
}
