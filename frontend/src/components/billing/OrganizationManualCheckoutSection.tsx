'use client';

import { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';
import { ManualDepositCheckoutPanel } from '@/components/billing/ManualDepositCheckoutPanel';
import { CustomerBillingHistory } from '@/components/billing/CustomerBillingHistory';
import {
  openProofBlobInNewTab,
  type BillingInvoice,
  type ManualPaymentMethod,
} from '@/lib/manual-deposit';

interface OrgPlanLike {
  id: string;
  name: string;
  monthly_price: number;
  yearly_price: number;
}

interface OrgSubLike {
  plan_id: string;
  status: string;
  billing_cycle?: string | null;
  ends_at?: string | null;
  plan?: {
    id: string;
    name: string;
    monthly_price?: number;
    yearly_price?: number;
  };
}

export function useOrganizationManualBilling(options?: {
  openInvoiceFromServer?: BillingInvoice | null;
  onDowngradeScheduled?: (message: string) => void;
  onRefresh?: () => void;
}) {
  const queryClient = useQueryClient();
  const [selectedInvoice, setSelectedInvoice] = useState<BillingInvoice | null>(null);
  const [billingCycle, setBillingCycle] = useState<'monthly' | 'yearly'>('monthly');
  const [checkoutError, setCheckoutError] = useState<string | null>(null);
  const [checkoutNotice, setCheckoutNotice] = useState<string | null>(null);
  const [submitSuccess, setSubmitSuccess] = useState<string | null>(null);
  const [submitError, setSubmitError] = useState<string | null>(null);

  const activeInvoice = selectedInvoice ?? options?.openInvoiceFromServer ?? null;

  const startManualCheckoutMutation = useMutation({
    mutationFn: (payload: {
      plan_id: string;
      billing_cycle: 'monthly' | 'yearly';
      intent?: 'renewal' | 'upgrade' | 'cycle_change' | 'reactivation' | 'initial_paid' | 'trial_conversion';
    }) => apiClient.startMembershipManualCheckout(payload),
    onSuccess: (res: { invoice?: BillingInvoice }) => {
      setCheckoutError(null);
      setCheckoutNotice(null);
      setSubmitError(null);
      setSubmitSuccess(null);
      if (res?.invoice) {
        setSelectedInvoice(res.invoice);
      }
      queryClient.invalidateQueries({ queryKey: ['membership'] });
      queryClient.invalidateQueries({ queryKey: ['membership-invoices'] });
      queryClient.invalidateQueries({ queryKey: ['membership-timeline'] });
      if (typeof window !== 'undefined') {
        window.dispatchEvent(new Event('tybuel:capabilities-refresh'));
      }
      options?.onRefresh?.();
    },
    onError: (err: unknown) => {
      const apiErr = err as { response?: { data?: { message?: string } }; message?: string };
      setCheckoutError(
        apiErr?.response?.data?.message || apiErr?.message || 'Could not prepare subscription checkout.',
      );
    },
  });

  const scheduleDowngradeMutation = useMutation({
    mutationFn: ({ planId, cycle }: { planId: string; cycle: 'monthly' | 'yearly' }) =>
      apiClient.changeMembershipPlan(planId, cycle),
    onSuccess: (res: { action?: string; effective_at?: string | null; message?: string }) => {
      setCheckoutError(null);
      const msg =
        res?.action === 'downgrade_cancelled'
          ? 'Scheduled downgrade cancelled. Your current plan remains active.'
          : res?.effective_at
            ? `Downgrade scheduled for ${new Date(res.effective_at).toLocaleDateString()}. Your current plan remains active until then.`
            : res?.message || 'Downgrade scheduled for the end of your current billing period.';
      setCheckoutNotice(msg);
      options?.onDowngradeScheduled?.(msg);
      queryClient.invalidateQueries({ queryKey: ['membership'] });
      queryClient.invalidateQueries({ queryKey: ['membership-timeline'] });
      if (typeof window !== 'undefined') {
        window.dispatchEvent(new Event('tybuel:capabilities-refresh'));
      }
      options?.onRefresh?.();
    },
    onError: (err: unknown) => {
      const apiErr = err as { response?: { data?: { message?: string } }; message?: string };
      setCheckoutError(
        apiErr?.response?.data?.message || apiErr?.message || 'Could not process plan change request.',
      );
    },
  });

  const submitDepositMutation = useMutation({
    mutationFn: ({ invoiceId, formData }: { invoiceId: string; formData: FormData }) =>
      apiClient.submitMembershipManualDeposit(invoiceId, formData),
    onSuccess: (res: { invoice?: BillingInvoice; message?: string }) => {
      setSubmitError(null);
      setSubmitSuccess(
        res?.message || 'Payment submitted successfully. Your payment is awaiting verification.',
      );
      if (res?.invoice) {
        setSelectedInvoice(res.invoice);
      }
      queryClient.invalidateQueries({ queryKey: ['membership'] });
      queryClient.invalidateQueries({ queryKey: ['membership-invoices'] });
      queryClient.invalidateQueries({ queryKey: ['membership-timeline'] });
      if (typeof window !== 'undefined') {
        window.dispatchEvent(new Event('tybuel:capabilities-refresh'));
      }
      options?.onRefresh?.();
    },
    onError: (err: unknown) => {
      setSubmitSuccess(null);
      const apiErr = err as {
        response?: { data?: { message?: string; errors?: Record<string, string[]> } };
        message?: string;
      };
      const firstValidation = apiErr?.response?.data?.errors
        ? Object.values(apiErr.response.data.errors).flat()[0]
        : null;
      setSubmitError(
        firstValidation ||
          apiErr?.response?.data?.message ||
          apiErr?.message ||
          'Could not submit manual deposit details.',
      );
    },
  });

  const cancelInvoiceMutation = useMutation({
    mutationFn: (invoiceId: string) => apiClient.cancelMembershipInvoice(invoiceId),
    onSuccess: (res: { invoice?: BillingInvoice }) => {
      setCheckoutError(null);
      setSubmitError(null);
      setSubmitSuccess(null);
      if (selectedInvoice?.id === res?.invoice?.id) {
        setSelectedInvoice(null);
      }
      queryClient.invalidateQueries({ queryKey: ['membership'] });
      queryClient.invalidateQueries({ queryKey: ['membership-invoices'] });
      if (typeof window !== 'undefined') {
        window.dispatchEvent(new Event('tybuel:capabilities-refresh'));
      }
      options?.onRefresh?.();
    },
    onError: (err: unknown) => {
      const apiErr = err as { response?: { data?: { message?: string } }; message?: string };
      setCheckoutError(
        apiErr?.response?.data?.message || apiErr?.message || 'Could not cancel invoice.',
      );
    },
  });

  const downloadProof = async (paymentId: string) => {
    try {
      const blob = await apiClient.downloadMembershipPaymentProof(paymentId);
      openProofBlobInNewTab(blob);
    } catch {
      setCheckoutError('Could not open payment proof.');
    }
  };

  const selectPlanForPurchase = (
    plan: OrgPlanLike,
    subscription: OrgSubLike | null,
    isExpired: boolean,
    cycleOverride?: 'monthly' | 'yearly',
    forceCheckout?: boolean,
  ) => {
    const cycle = cycleOverride ?? billingCycle;
    setCheckoutError(null);
    setCheckoutNotice(null);

    if (!subscription || isExpired || subscription.status !== 'active') {
      startManualCheckoutMutation.mutate({
        plan_id: plan.id,
        billing_cycle: cycle,
      });
      return;
    }

    const currentCycle = (subscription.billing_cycle === 'yearly' ? 'yearly' : 'monthly') as
      | 'monthly'
      | 'yearly';
    const currentPrice = Number(
      currentCycle === 'yearly' ? subscription.plan?.yearly_price ?? 0 : subscription.plan?.monthly_price ?? 0,
    );
    const targetPrice = Number(cycle === 'yearly' ? plan.yearly_price : plan.monthly_price);

    if (subscription.plan_id === plan.id && currentCycle === cycle) {
      startManualCheckoutMutation.mutate({
        plan_id: plan.id,
        billing_cycle: cycle,
        intent: 'renewal',
      });
      return;
    }

    const isDowngrade =
      subscription.plan_id !== plan.id &&
      targetPrice < currentPrice &&
      !(currentCycle === 'monthly' && cycle === 'yearly');

    // `forceCheckout` is set when paying an already-scheduled downgrade
    // renewal: that payment must start checkout, not re-schedule the change.
    if (isDowngrade && !forceCheckout) {
      scheduleDowngradeMutation.mutate({ planId: plan.id, cycle });
      return;
    }

    startManualCheckoutMutation.mutate({
      plan_id: plan.id,
      billing_cycle: cycle,
    });
  };

  return {
    billingCycle,
    setBillingCycle,
    activeInvoice,
    setSelectedInvoice,
    checkoutError,
    checkoutNotice,
    submitError,
    submitSuccess,
    isPreparing: startManualCheckoutMutation.isPending || scheduleDowngradeMutation.isPending,
    preparingPlanId:
      startManualCheckoutMutation.isPending
        ? startManualCheckoutMutation.variables?.plan_id ?? null
        : scheduleDowngradeMutation.isPending
          ? scheduleDowngradeMutation.variables?.planId ?? null
          : null,
    isSubmitting: submitDepositMutation.isPending,
    isCancellingId: cancelInvoiceMutation.isPending
      ? cancelInvoiceMutation.variables ?? null
      : null,
    selectPlanForPurchase,
    submitDeposit: (invoiceId: string, formData: FormData) =>
      submitDepositMutation.mutate({ invoiceId, formData }),
    cancelInvoice: (invoiceId: string) => cancelInvoiceMutation.mutate(invoiceId),
    downloadProof,
  };
}

interface OrganizationCheckoutAndHistoryProps {
  invoice: BillingInvoice | null;
  invoices: BillingInvoice[];
  paymentMethods: ManualPaymentMethod[];
  currentSubscription: OrgSubLike | null;
  isSubmitting: boolean;
  isCancellingId: string | null;
  submitError: string | null;
  submitSuccess: string | null;
  onSubmitDeposit: (invoiceId: string, formData: FormData) => void;
  onCancelInvoice: (invoiceId: string) => void;
  onSelectInvoice: (invoice: BillingInvoice | null) => void;
  onDownloadProof: (paymentId: string) => void;
}

export function OrganizationCheckoutSection({
  invoice,
  invoices,
  paymentMethods,
  currentSubscription,
  isSubmitting,
  isCancellingId,
  submitError,
  submitSuccess,
  onSubmitDeposit,
  onCancelInvoice,
  onSelectInvoice,
  onDownloadProof,
}: OrganizationCheckoutAndHistoryProps) {
  return (
    <div className="space-y-8">
      {invoice && (
        <ManualDepositCheckoutPanel
          invoice={invoice}
          paymentMethods={paymentMethods}
          currentPlan={
            currentSubscription?.plan
              ? {
                  name: currentSubscription.plan.name,
                  status: currentSubscription.status,
                  billing_cycle: currentSubscription.billing_cycle,
                  ends_at: currentSubscription.ends_at,
                }
              : null
          }
          isSubmitting={isSubmitting}
          isCancelling={isCancellingId === invoice.id}
          submitError={submitError}
          submitSuccess={submitSuccess}
          onSubmitDeposit={(formData) => onSubmitDeposit(invoice.id, formData)}
          onCancelInvoice={onCancelInvoice}
          onDownloadProof={onDownloadProof}
          onClose={() => onSelectInvoice(null)}
        />
      )}

      <div>
        <h2 className="text-ink text-lg font-semibold mb-4">Invoices &amp; Manual Deposits</h2>
        <CustomerBillingHistory
          invoices={invoices}
          onResumeInvoice={(inv) => onSelectInvoice(inv)}
          onCancelInvoice={onCancelInvoice}
          onDownloadProof={onDownloadProof}
          isCancellingId={isCancellingId}
        />
      </div>
    </div>
  );
}
