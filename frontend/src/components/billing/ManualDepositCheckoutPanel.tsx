'use client';

import { useState } from 'react';
import {
  AlertCircle,
  Building2,
  Check,
  CheckCircle2,
  Clock,
  Copy,
  FileText,
  Loader2,
  ShieldAlert,
  Smartphone,
  Upload,
  X,
  XCircle,
} from 'lucide-react';
import { formatCurrency } from '@/lib/currency';
import {
  formatBillingPurpose,
  getInvoiceStatusMeta,
  getMethodBadgeText,
  type BillingInvoice,
  type ManualPaymentMethod,
} from '@/lib/manual-deposit';

interface CurrentPlanContext {
  name?: string | null;
  status?: string | null;
  billing_cycle?: string | null;
  ends_at?: string | null;
}

interface ManualDepositCheckoutPanelProps {
  invoice: BillingInvoice;
  paymentMethods: ManualPaymentMethod[];
  currentPlan?: CurrentPlanContext | null;
  isSubmitting: boolean;
  isCancelling: boolean;
  submitError?: string | null;
  submitSuccess?: string | null;
  onSubmitDeposit: (formData: FormData) => void;
  onCancelInvoice?: (invoiceId: string) => void;
  onDownloadProof?: (paymentId: string) => void;
  onClose?: () => void;
}

export function ManualDepositCheckoutPanel({
  invoice,
  paymentMethods,
  currentPlan,
  isSubmitting,
  isCancelling,
  submitError,
  submitSuccess,
  onSubmitDeposit,
  onCancelInvoice,
  onDownloadProof,
  onClose,
}: ManualDepositCheckoutPanelProps) {
  const [selectedMethodId, setSelectedMethodId] = useState<string>(
    () => paymentMethods[0]?.id ?? '',
  );
  const [payerName, setPayerName] = useState('');
  const [externalReference, setExternalReference] = useState('');
  const [payerContact, setPayerContact] = useState('');
  const [customerNotes, setCustomerNotes] = useState('');
  const [proofFile, setProofFile] = useState<File | null>(null);
  const [localValidationError, setLocalValidationError] = useState<string | null>(null);
  const [copiedField, setCopiedField] = useState<string | null>(null);

  const effectiveSelectedId =
    paymentMethods.find((m) => m.id === selectedMethodId)?.id ?? paymentMethods[0]?.id ?? '';
  const activeMethod = paymentMethods.find((m) => m.id === effectiveSelectedId) ?? null;

  const payments = invoice.payments ?? [];
  const manualResolutionPayment = payments.find(
    (p) => p.resolution_status === 'requires_manual_resolution',
  );
  const hasManualResolution =
    invoice.resolution_status === 'requires_manual_resolution' || !!manualResolutionPayment;
  const resolutionReason =
    manualResolutionPayment?.resolution_reason ?? invoice.resolution_reason ?? null;

  const statusMeta = getInvoiceStatusMeta(
    invoice.status,
    hasManualResolution ? 'requires_manual_resolution' : null,
  );
  const pendingVerificationPayment = payments.find((p) => p.status === 'pending_verification');
  const latestRejectedPayment = payments.find(
    (p) => p.status === 'rejected' || p.status === 'failed',
  );

  const isPaid = invoice.status === 'paid';
  const isPendingVerification =
    invoice.status === 'pending_verification' || !!pendingVerificationPayment;
  const isClosed = invoice.status === 'cancelled' || invoice.status === 'expired';
  const canSubmit =
    !isPaid && !isPendingVerification && !isClosed && paymentMethods.length > 0 && !!activeMethod;
  const canCancel = !!onCancelInvoice && !isPaid && !isPendingVerification && !isClosed;

  const copyValue = async (key: string, value?: string | null) => {
    if (!value) return;
    try {
      await navigator.clipboard.writeText(value);
      setCopiedField(key);
      setTimeout(() => setCopiedField(null), 1800);
    } catch {
      /* clipboard permission unavailable */
    }
  };

  const handleFileChange = (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0] ?? null;
    setLocalValidationError(null);

    if (!file) {
      setProofFile(null);
      return;
    }

    const allowed = ['image/jpeg', 'image/png', 'application/pdf'];
    if (!allowed.includes(file.type)) {
      setLocalValidationError('Proof of payment must be a JPEG, PNG, or PDF file.');
      setProofFile(null);
      return;
    }

    if (file.size > 5 * 1024 * 1024) {
      setLocalValidationError('Proof of payment must not exceed 5 MB.');
      setProofFile(null);
      return;
    }

    setProofFile(file);
  };

  const handleFormSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    setLocalValidationError(null);

    if (!activeMethod) {
      setLocalValidationError('Please select a configured manual deposit payment method.');
      return;
    }
    if (!payerName.trim()) {
      setLocalValidationError('Please enter the payer name.');
      return;
    }
    if (externalReference.trim().length < 4) {
      setLocalValidationError('Please enter a valid transaction reference (at least 4 characters).');
      return;
    }

    const formData = new FormData();
    formData.append('payment_method_id', activeMethod.id);
    formData.append('payer_name', payerName.trim());
    formData.append('external_reference', externalReference.trim());
    if (payerContact.trim()) formData.append('payer_contact', payerContact.trim());
    if (customerNotes.trim()) formData.append('customer_notes', customerNotes.trim());
    if (proofFile) formData.append('proof', proofFile);

    onSubmitDeposit(formData);
  };

  return (
    <div className="bg-panel border border-edge rounded-2xl overflow-hidden shadow-xl">
      {/* Header */}
      <div className="px-6 py-4 border-b border-edge flex items-center justify-between gap-4 bg-panel-2/40">
        <div>
          <div className="flex items-center gap-2">
            <span className="text-xs font-bold tracking-widest uppercase text-brand-ink">TYBUEL</span>
            <span className="text-xs text-ink-mute">•</span>
            <span className="text-xs text-ink-soft">Subscription checkout</span>
          </div>
          <h3 className="text-lg font-bold text-ink mt-0.5">
            {invoice.plan?.name ?? 'Subscription Plan'}
          </h3>
        </div>
        <div className="flex items-center gap-3">
          <span className={`px-3 py-1 rounded-full text-xs font-semibold border ${statusMeta.className}`}>
            {statusMeta.label}
          </span>
          {onClose && (
            <button
              type="button"
              onClick={onClose}
              className="p-1.5 rounded-lg text-ink-soft hover:text-ink hover:bg-panel-2 transition-colors cursor-pointer"
              aria-label="Close checkout"
            >
              <X className="w-4 h-4" />
            </button>
          )}
        </div>
      </div>

      <div className="p-6 space-y-6">
        {/* A. Order Summary */}
        <section className="rounded-xl border border-edge bg-panel-2/30 p-4 sm:p-5 space-y-4">
          <div className="flex flex-wrap items-start justify-between gap-4">
            <div className="space-y-1">
              <p className="text-[11px] font-mono uppercase tracking-wider text-ink-mute">
                Order Summary
              </p>
              <p className="text-xl font-bold text-ink">{invoice.plan?.name ?? 'Selected Plan'}</p>
              <p className="text-xs text-ink-soft">
                {invoice.billing_cycle === 'yearly' ? 'Annual subscription' : 'Monthly subscription'} •{' '}
                {formatBillingPurpose(invoice.billing_purpose)}
              </p>
              {currentPlan?.name && (
                <p className="text-xs text-ink-mute">
                  Current package: <span className="text-ink-soft font-medium">{currentPlan.name}</span>
                  {currentPlan.ends_at
                    ? ` (expires ${new Date(currentPlan.ends_at).toLocaleDateString()})`
                    : ''}
                </p>
              )}
            </div>

            <div className="text-left sm:text-right">
              <p className="text-xs text-ink-mute uppercase tracking-wide">Payable Amount</p>
              <p className="text-2xl sm:text-3xl font-bold text-brand-ink mt-0.5">
                {formatCurrency(invoice.total, invoice.currency)}
              </p>
              {invoice.prorated && invoice.full_plan_price && invoice.full_plan_price > invoice.total && (
                <p className="text-xs text-ink-soft mt-0.5">
                  Prorated (full price {formatCurrency(invoice.full_plan_price, invoice.currency)})
                </p>
              )}
            </div>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-2 border-t border-edge-soft text-xs">
            <div className="flex items-center justify-between gap-2 bg-panel rounded-lg px-3 py-2 border border-edge-soft">
              <span className="text-ink-mute">Invoice reference</span>
              <div className="flex items-center gap-1.5 font-mono text-ink font-semibold">
                <span>{invoice.invoice_number}</span>
                <button
                  type="button"
                  onClick={() => copyValue('invoice', invoice.invoice_number)}
                  className="text-ink-soft hover:text-brand-ink transition-colors cursor-pointer"
                  title="Copy invoice reference"
                >
                  {copiedField === 'invoice' ? (
                    <Check className="w-3.5 h-3.5 text-emerald-400" />
                  ) : (
                    <Copy className="w-3.5 h-3.5" />
                  )}
                </button>
              </div>
            </div>

            {invoice.expires_at && !isPaid && !isClosed && (
              <div className="flex items-center justify-between gap-2 bg-panel rounded-lg px-3 py-2 border border-edge-soft">
                <span className="text-ink-mute">Checkout valid until</span>
                <span className="text-ink font-medium">
                  {new Date(invoice.expires_at).toLocaleString()}
                </span>
              </div>
            )}
          </div>
        </section>

        {/* Status Banners */}
        {submitSuccess && (
          <div className="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-4 flex items-start gap-3 text-sm text-emerald-300">
            <CheckCircle2 className="w-5 h-5 shrink-0 mt-0.5 text-emerald-400" />
            <div>
              <p className="font-semibold">Payment submitted successfully. Your payment is awaiting verification.</p>
              <p className="text-xs text-ink-soft mt-1">
                Your existing subscription status remains unchanged until a TYBUEL administrator verifies the deposit.
              </p>
            </div>
          </div>
        )}

        {isPendingVerification && !submitSuccess && (
          <div className="rounded-xl border border-blue-500/30 bg-blue-500/10 p-4 space-y-2">
            <div className="flex items-center gap-2 text-blue-300 text-sm font-semibold">
              <Clock className="w-4 h-4 text-blue-400" />
              <span>Submitted — Awaiting Administrator Verification</span>
            </div>
            <p className="text-xs text-ink-soft">
              Reference{' '}
              <span className="font-mono text-ink font-semibold">
                {pendingVerificationPayment?.external_reference ?? 'Submitted'}
              </span>{' '}
              was submitted{' '}
              {pendingVerificationPayment?.submitted_at
                ? `on ${new Date(pendingVerificationPayment.submitted_at).toLocaleString()}`
                : ''}.
              Your requested plan will unlock automatically once verified.
            </p>
            {pendingVerificationPayment?.has_proof && onDownloadProof && (
              <button
                type="button"
                onClick={() => onDownloadProof(pendingVerificationPayment.id)}
                className="inline-flex items-center gap-1.5 text-xs font-medium text-brand-ink hover:underline cursor-pointer"
              >
                <FileText className="w-3.5 h-3.5" />
                View uploaded payment proof
              </button>
            )}
          </div>
        )}

        {latestRejectedPayment && !isPendingVerification && !isPaid && (
          <div className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-4 flex items-start gap-3 text-sm">
            <XCircle className="w-5 h-5 text-rose-400 shrink-0 mt-0.5" />
            <div className="space-y-1">
              <p className="font-semibold text-rose-300">Previous submission was rejected</p>
              {latestRejectedPayment.rejection_reason && (
                <p className="text-xs text-ink-soft">
                  Reason: <span className="text-ink">{latestRejectedPayment.rejection_reason}</span>
                </p>
              )}
              <p className="text-xs text-ink-mute">
                Your existing entitlements remain unchanged. Review the payment instructions below and submit a valid transaction reference to retry.
              </p>
            </div>
          </div>
        )}

        {isPaid && !hasManualResolution && (
          <div className="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-4 flex items-start gap-3 text-sm text-emerald-300">
            <CheckCircle2 className="w-5 h-5 shrink-0 mt-0.5 text-emerald-400" />
            <div>
              <p className="font-semibold">Payment verified and subscription active.</p>
              <p className="text-xs text-ink-soft mt-1">
                {invoice.scheduled_downgrade_applied
                  ? 'Your scheduled plan change has been applied for this billing period.'
                  : 'Your plan entitlements are now unlocked for your workspace.'}
              </p>
            </div>
          </div>
        )}

        {hasManualResolution && (
          <div className="rounded-xl border border-amber-500/35 bg-amber-500/10 p-4 flex items-start gap-3 text-sm text-amber-200">
            <ShieldAlert className="w-5 h-5 shrink-0 mt-0.5 text-amber-400" />
            <div className="space-y-1">
              <p className="font-semibold">
                Payment received — pending administrative activation resolution
              </p>
              <p className="text-xs text-ink-soft">
                Your funds were verified, but your underlying subscription state changed while this payment was awaiting review, so automatic activation was safely paused.
              </p>
              {resolutionReason && (
                <p className="text-xs text-amber-200/90">
                  Details: <span className="font-medium">{resolutionReason}</span>
                </p>
              )}
            </div>
          </div>
        )}

        {isClosed && (
          <div className="rounded-xl border border-amber-500/30 bg-amber-500/10 p-4 flex items-start gap-3 text-sm text-amber-300">
            <AlertCircle className="w-5 h-5 shrink-0 mt-0.5" />
            <span>
              This invoice has been {invoice.status}. Select a plan again to generate a fresh checkout invoice.
            </span>
          </div>
        )}

        {/* B & C: Payment Methods + Payment Instructions */}
        {!isPaid && !isClosed && (
          <>
            {paymentMethods.length === 0 ? (
              <div className="rounded-xl border border-amber-500/30 bg-amber-500/10 p-4 flex items-start gap-3 text-sm text-amber-300">
                <ShieldAlert className="w-5 h-5 shrink-0 mt-0.5" />
                <div>
                  <p className="font-semibold">Manual deposit channels unavailable</p>
                  <p className="text-xs text-ink-soft mt-1">
                    No configured TYBUEL manual payment methods are currently enabled for this currency. No deposit destinations are displayed.
                  </p>
                </div>
              </div>
            ) : (
              <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                {/* Method selector + Instructions */}
                <div className="space-y-4">
                  <div className="space-y-2">
                    <h4 className="text-sm font-semibold text-ink">Select payment method</h4>
                    <div className="space-y-2">
                      {paymentMethods.map((method) => {
                        const selected = method.id === activeMethod?.id;
                        const isBank = method.method_category === 'bank_deposit';
                        return (
                          <button
                            key={method.id}
                            type="button"
                            onClick={() => setSelectedMethodId(method.id)}
                            className={`w-full text-left p-3.5 rounded-xl border transition-all flex items-center justify-between gap-3 cursor-pointer ${
                              selected
                                ? 'border-brand bg-brand/10'
                                : 'border-edge bg-panel-2/25 hover:border-brand/50'
                            }`}
                          >
                            <div className="flex items-center gap-3">
                              <div className="w-10 h-10 rounded-lg bg-panel border border-edge flex items-center justify-center text-xs font-bold text-brand-ink shrink-0">
                                {isBank ? (
                                  <Building2 className="w-4 h-4" />
                                ) : (
                                  <Smartphone className="w-4 h-4" />
                                )}
                              </div>
                              <div>
                                <p className="text-sm font-semibold text-ink">{method.name}</p>
                                <p className="text-xs text-ink-soft">
                                  {getMethodBadgeText(method.method_category)} • Manual deposit
                                </p>
                              </div>
                            </div>
                            <span
                              className={`w-4 h-4 rounded-full border flex items-center justify-center ${
                                selected ? 'border-brand bg-brand' : 'border-edge'
                              }`}
                            >
                              {selected && <span className="w-1.5 h-1.5 rounded-full bg-on-brand" />}
                            </span>
                          </button>
                        );
                      })}
                    </div>
                  </div>

                  {activeMethod && (
                    <div className="rounded-xl border border-edge bg-panel-2/30 p-4 space-y-3 text-sm">
                      <h4 className="text-xs font-semibold uppercase tracking-wider text-ink-mute">
                        Payment instructions
                      </h4>
                      <dl className="space-y-2.5 text-xs">
                        <div className="flex items-center justify-between gap-2">
                          <dt className="text-ink-mute">Payment method</dt>
                          <dd className="font-medium text-ink">{activeMethod.name}</dd>
                        </div>
                        <div className="flex items-center justify-between gap-2">
                          <dt className="text-ink-mute">Recipient</dt>
                          <dd className="font-medium text-ink">{activeMethod.recipient_name ?? '—'}</dd>
                        </div>
                        <div className="flex items-center justify-between gap-2">
                          <dt className="text-ink-mute">Destination</dt>
                          <dd className="font-mono font-semibold text-ink flex items-center gap-1.5">
                            <span>{activeMethod.destination ?? '—'}</span>
                            {activeMethod.destination && (
                              <button
                                type="button"
                                onClick={() => copyValue('dest', activeMethod.destination)}
                                className="text-ink-soft hover:text-brand-ink cursor-pointer"
                                title="Copy destination"
                              >
                                {copiedField === 'dest' ? (
                                  <Check className="w-3.5 h-3.5 text-emerald-400" />
                                ) : (
                                  <Copy className="w-3.5 h-3.5" />
                                )}
                              </button>
                            )}
                          </dd>
                        </div>
                        <div className="flex items-center justify-between gap-2">
                          <dt className="text-ink-mute">Amount</dt>
                          <dd className="font-bold text-brand-ink flex items-center gap-1.5">
                            <span>{formatCurrency(invoice.total, invoice.currency)}</span>
                            <button
                              type="button"
                              onClick={() => copyValue('amount', String(invoice.total))}
                              className="text-ink-soft hover:text-brand-ink cursor-pointer"
                              title="Copy amount"
                            >
                              {copiedField === 'amount' ? (
                                <Check className="w-3.5 h-3.5 text-emerald-400" />
                              ) : (
                                <Copy className="w-3.5 h-3.5" />
                              )}
                            </button>
                          </dd>
                        </div>
                        <div className="flex items-center justify-between gap-2">
                          <dt className="text-ink-mute">Invoice reference</dt>
                          <dd className="font-mono font-medium text-ink">{invoice.invoice_number}</dd>
                        </div>
                      </dl>
                      {activeMethod.instructions && (
                        <div className="pt-2 border-t border-edge-soft text-xs text-ink-soft whitespace-pre-line">
                          {activeMethod.instructions}
                        </div>
                      )}
                    </div>
                  )}
                </div>

                {/* D. Submission Form */}
                <form onSubmit={handleFormSubmit} className="space-y-4">
                  <h4 className="text-sm font-semibold text-ink">Submit payment details</h4>

                  {(localValidationError || submitError) && (
                    <div className="rounded-xl border border-rose-500/30 bg-rose-500/10 px-3.5 py-2.5 text-xs text-rose-300 flex items-start gap-2">
                      <AlertCircle className="w-4 h-4 shrink-0 mt-0.5 text-rose-400" />
                      <span>{localValidationError || submitError}</span>
                    </div>
                  )}

                  <div className="space-y-1.5">
                    <label className="block text-xs font-medium text-ink-soft">
                      Payer name <span className="text-rose-400">*</span>
                    </label>
                    <input
                      type="text"
                      value={payerName}
                      onChange={(e) => setPayerName(e.target.value)}
                      placeholder="Account holder or sender full name"
                      disabled={!canSubmit || isSubmitting}
                      required
                      className="w-full px-3.5 py-2.5 rounded-xl bg-panel-2/40 border border-edge text-sm text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand disabled:opacity-60"
                    />
                  </div>

                  <div className="space-y-1.5">
                    <label className="block text-xs font-medium text-ink-soft">
                      Transaction reference <span className="text-rose-400">*</span>
                    </label>
                    <input
                      type="text"
                      value={externalReference}
                      onChange={(e) => setExternalReference(e.target.value)}
                      placeholder="e.g. MP2412081234 or bank ref"
                      disabled={!canSubmit || isSubmitting}
                      required
                      className="w-full px-3.5 py-2.5 rounded-xl bg-panel-2/40 border border-edge text-sm font-mono text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand disabled:opacity-60"
                    />
                  </div>

                  <div className="space-y-1.5">
                    <label className="block text-xs font-medium text-ink-soft">
                      Payer contact <span className="text-ink-mute">(optional)</span>
                    </label>
                    <input
                      type="text"
                      value={payerContact}
                      onChange={(e) => setPayerContact(e.target.value)}
                      placeholder="Phone number used for deposit"
                      disabled={!canSubmit || isSubmitting}
                      className="w-full px-3.5 py-2.5 rounded-xl bg-panel-2/40 border border-edge text-sm text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand disabled:opacity-60"
                    />
                  </div>

                  <div className="space-y-1.5">
                    <label className="block text-xs font-medium text-ink-soft">
                      Proof of payment <span className="text-ink-mute">(optional • JPG, PNG, PDF up to 5MB)</span>
                    </label>
                    <label className="flex items-center justify-between gap-2 px-3.5 py-2.5 rounded-xl bg-panel-2/40 border border-dashed border-edge text-xs text-ink-soft hover:border-brand/60 transition-colors cursor-pointer">
                      <span className="flex items-center gap-2 truncate">
                        <Upload className="w-4 h-4 text-brand-ink shrink-0" />
                        <span className="truncate">
                          {proofFile ? proofFile.name : 'Attach receipt screenshot or PDF'}
                        </span>
                      </span>
                      <input
                        type="file"
                        accept=".jpg,.jpeg,.png,.pdf"
                        onChange={handleFileChange}
                        disabled={!canSubmit || isSubmitting}
                        className="sr-only"
                      />
                    </label>
                  </div>

                  <div className="space-y-1.5">
                    <label className="block text-xs font-medium text-ink-soft">
                      Optional notes
                    </label>
                    <textarea
                      rows={2}
                      value={customerNotes}
                      onChange={(e) => setCustomerNotes(e.target.value)}
                      placeholder="Any helpful context for our verification team"
                      disabled={!canSubmit || isSubmitting}
                      className="w-full px-3.5 py-2 rounded-xl bg-panel-2/40 border border-edge text-sm text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand disabled:opacity-60"
                    />
                  </div>

                  <p className="text-xs text-ink-mute">
                    Your subscription will be activated after TYBUEL verifies your payment.
                  </p>

                  <div className="flex flex-wrap items-center gap-3 pt-1">
                    <button
                      type="submit"
                      disabled={!canSubmit || isSubmitting}
                      className="flex-1 inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-xl bg-gradient-to-r from-brand to-brand-2 text-on-brand text-sm font-semibold hover:opacity-90 transition-opacity disabled:opacity-50 disabled:cursor-not-allowed cursor-pointer"
                    >
                      {isSubmitting && <Loader2 className="w-4 h-4 animate-spin" />}
                      <span>{isSubmitting ? 'Submitting…' : 'Submit for verification'}</span>
                    </button>

                    {canCancel && (
                      <button
                        type="button"
                        onClick={() => onCancelInvoice(invoice.id)}
                        disabled={isCancelling}
                        className="px-4 py-2.5 rounded-xl border border-edge text-xs font-medium text-ink-soft hover:text-ink hover:bg-panel-2 transition-colors disabled:opacity-50 cursor-pointer"
                      >
                        {isCancelling ? 'Cancelling…' : 'Cancel invoice'}
                      </button>
                    )}
                  </div>
                </form>
              </div>
            )}
          </>
        )}
      </div>
    </div>
  );
}
