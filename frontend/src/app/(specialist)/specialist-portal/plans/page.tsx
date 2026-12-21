'use client';

import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  AlertCircle,
  Check,
  CheckCircle2,
  Clock,
  Crown,
  Loader2,
  Receipt,
  ShieldCheck,
  Sparkles,
  XCircle,
} from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { formatCurrency } from '@/lib/currency';
import { useSpecialistAuth } from '@/contexts/SpecialistAuthContext';
import { ManualDepositCheckoutPanel } from '@/components/billing/ManualDepositCheckoutPanel';
import { CustomerBillingHistory } from '@/components/billing/CustomerBillingHistory';
import { CheckoutMethodModal } from '@/components/billing/CheckoutMethodModal';
import {
  openProofBlobInNewTab,
  type BillingInvoice,
  type GatewayPaymentChannel,
  type ManualPaymentMethod,
} from '@/lib/manual-deposit';

interface SpecialistPlanOption {
  id: string;
  name: string;
  slug: string;
  description?: string | null;
  currency?: string;
  monthly_price: number | null;
  yearly_price: number | null;
  pricing_configured: boolean;
  features: string[];
}

interface SpecialistPlansPayload {
  capabilities: {
    has_subscription: boolean;
    plan: {
      id: string | null;
      slug: string;
      name: string;
    } | null;
    subscription: {
      status: string;
      billing_cycle?: 'monthly' | 'yearly';
      is_active: boolean;
      is_trialing: boolean;
      trial_started_at: string | null;
      trial_ends_at: string | null;
      days_remaining: number;
      renews_at: string | null;
      ends_at: string | null;
      trial_consumed: boolean;
      trial_days: number;
      scheduled_plan?: {
        id: string;
        slug: string;
        name: string;
        billing_cycle: 'monthly' | 'yearly';
        effective_at?: string | null;
      } | null;
    };
  };
  plans: SpecialistPlanOption[];
  payment_available: boolean;
  payment_notice?: string | null;
  payment_methods?: ManualPaymentMethod[];
  /** Backend-authoritative Flutterwave gateway availability (never client-guessed). */
  gateway_available?: boolean;
  /** Backend-authoritative supported gateway channels; empty when unavailable. */
  gateway_channels?: GatewayPaymentChannel[];
  open_invoice?: BillingInvoice | null;
}

interface SpecialistGatewayInitResponse {
  success?: boolean;
  payment_link?: string | null;
  reference?: string;
  invoice_id?: string;
  invoice?: BillingInvoice;
  amount?: number;
  currency?: string;
  gateway_channel?: string;
  message?: string;
}

interface SpecialistGatewayVerifyResponse {
  success?: boolean;
  status?: string;
  message?: string;
  activated?: boolean;
  requires_manual_resolution?: boolean;
  resolution_reason?: string;
  invoice?: BillingInvoice;
}

interface SpecialistPendingGatewayCheckoutResponse {
  has_pending_checkout: boolean;
  checkout: {
    plan: { id: string; name: string; slug: string } | null;
    billing_cycle: 'monthly' | 'yearly' | string;
    amount: number;
    currency: string;
    specialist_id: string;
    invoice_id: string;
    invoice_number: string;
    reference: string | null;
    payment_link: string | null;
    gateway_channel: string | null;
  } | null;
}

type GatewayStatusKey =
  | 'awaiting_payment'
  | 'awaiting_authorization'
  | 'processing'
  | 'verified'
  | 'failed'
  | 'pending_manual'
  | 'requires_manual_resolution';

interface GatewayStatusMeta {
  key: GatewayStatusKey;
  label: string;
  className: string;
  hint: string;
}

/** First validation/message from an API error, never raw stack traces. */
function apiErrorMessage(err: unknown, fallback: string): string {
  const apiErr = err as {
    response?: { data?: { message?: string; errors?: Record<string, string[]> } };
    message?: string;
  };
  const firstValidation = apiErr?.response?.data?.errors
    ? Object.values(apiErr.response.data.errors).flat()[0]
    : null;
  return firstValidation || apiErr?.response?.data?.message || apiErr?.message || fallback;
}

/**
 * The ONE place the workspace decides which of the seven required states to
 * show. Every value ultimately comes from the backend: the stored invoice /
 * payment attempt (authoritative) or the server-side verification response.
 * A gateway redirect or query parameter is never consulted.
 */
function deriveGatewayStatus(
  verify: SpecialistGatewayVerifyResponse | null,
  invoice: BillingInvoice | null,
  isVerifying: boolean,
): GatewayStatusMeta {
  const gwPayment = invoice?.payments?.find((p) => !!p.payment_gateway) ?? null;
  const gwResponse = (gwPayment?.gateway_response ?? {}) as Record<string, unknown>;
  const awaitingAuth =
    !!gwResponse['auth'] || gwResponse['authorization_required'] === true;

  if (isVerifying) {
    return {
      key: 'processing',
      label: 'Processing',
      className: 'bg-sky-500/10 text-sky-300 border-sky-500/25',
      hint: 'Confirming your payment with Flutterwave…',
    };
  }

  if (verify) {
    switch (verify.status) {
      case 'completed':
      case 'already_paid':
        return {
          key: 'verified',
          label: 'Verified',
          className: 'bg-emerald-500/10 text-emerald-400 border-emerald-500/25',
          hint:
            verify.message ||
            'Payment verified with Flutterwave. Your subscription has been activated.',
        };
      case 'requires_manual_resolution':
        return {
          key: 'requires_manual_resolution',
          label: 'Requires manual resolution',
          className: 'bg-amber-500/10 text-amber-300 border-amber-500/30',
          hint:
            verify.resolution_reason ||
            'Funds were verified, but an administrator must review this purchase before access changes.',
        };
      case 'pending':
        return awaitingAuth
          ? {
              key: 'awaiting_authorization',
              label: 'Awaiting authorization',
              className: 'bg-amber-500/10 text-amber-300 border-amber-500/30',
              hint: 'Complete the authorization prompt on your phone to approve this payment.',
            }
          : {
              key: 'processing',
              label: 'Processing',
              className: 'bg-sky-500/10 text-sky-300 border-sky-500/25',
              hint: verify.message || 'Payment is still pending confirmation with Flutterwave.',
            };
      default:
        return {
          key: 'failed',
          label: 'Failed',
          className: 'bg-rose-500/10 text-rose-400 border-rose-500/25',
          hint:
            verify.message ||
            'Payment verification failed. No subscription access was granted — you can retry or switch payment method.',
        };
    }
  }

  if (gwPayment) {
    if (gwPayment.resolution_status === 'requires_manual_resolution') {
      return {
        key: 'requires_manual_resolution',
        label: 'Requires manual resolution',
        className: 'bg-amber-500/10 text-amber-300 border-amber-500/30',
        hint: gwPayment.resolution_reason || 'An administrator must review this payment.',
      };
    }
    if (gwPayment.status === 'verified' || gwPayment.status === 'completed') {
      return {
        key: 'verified',
        label: 'Verified',
        className: 'bg-emerald-500/10 text-emerald-400 border-emerald-500/25',
        hint: 'Payment verified with Flutterwave. Your subscription is active.',
      };
    }
    if (gwPayment.status === 'pending_verification') {
      return {
        key: 'pending_manual',
        label: 'Pending manual verification',
        className: 'bg-blue-500/10 text-blue-400 border-blue-400/25',
        hint: 'Your payment submission is queued for administrator verification.',
      };
    }
    if (gwPayment.status === 'failed' || gwPayment.status === 'cancelled') {
      return {
        key: 'failed',
        label: 'Failed',
        className: 'bg-rose-500/10 text-rose-400 border-rose-500/25',
        hint: 'This payment attempt did not complete. No subscription access was granted.',
      };
    }
    if (gwPayment.status === 'awaiting_payment') {
      return awaitingAuth
        ? {
            key: 'awaiting_authorization',
            label: 'Awaiting authorization',
            className: 'bg-amber-500/10 text-amber-300 border-amber-500/30',
            hint: 'Complete the authorization prompt on your phone to approve this payment.',
          }
        : {
            key: 'awaiting_payment',
            label: 'Awaiting payment',
            className: 'bg-amber-500/10 text-amber-400 border-amber-500/30',
            hint: 'Complete the payment on your phone to activate this plan.',
          };
    }
  }

  if (invoice?.status === 'pending_verification') {
    return {
      key: 'pending_manual',
      label: 'Pending manual verification',
      className: 'bg-blue-500/10 text-blue-400 border-blue-400/25',
      hint: 'Your payment submission is queued for administrator verification.',
    };
  }
  if (invoice?.status === 'paid') {
    return {
      key: 'verified',
      label: 'Verified',
      className: 'bg-emerald-500/10 text-emerald-400 border-emerald-500/25',
      hint: 'Payment verified. Your subscription is active.',
    };
  }

  return {
    key: 'awaiting_payment',
    label: 'Awaiting payment',
    className: 'bg-amber-500/10 text-amber-400 border-amber-500/30',
    hint: 'Complete the payment on your phone to activate this plan.',
  };
}

function formatDate(value?: string | null): string {
  if (!value) return '—';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return '—';
  return date.toLocaleDateString(undefined, {
    year: 'numeric',
    month: 'short',
    day: 'numeric',
  });
}

function statusBadge(status?: string): { label: string; className: string } {
  switch (status) {
    case 'active':
      return {
        label: 'Active',
        className: 'bg-emerald-500/10 text-emerald-400 border-emerald-500/25',
      };
    case 'trialing':
      return {
        label: '30-Day Free Trial',
        className: 'bg-brand/15 text-brand-ink border-brand/25',
      };
    case 'trial_expired':
      return {
        label: 'Trial Expired',
        className: 'bg-amber-500/10 text-amber-400 border-amber-500/25',
      };
    case 'past_due':
      return {
        label: 'Past Due',
        className: 'bg-rose-500/10 text-rose-400 border-rose-500/25',
      };
    case 'cancelled':
      return {
        label: 'Cancelled',
        className: 'bg-panel-2 text-ink-soft border-edge',
      };
    case 'expired':
      return {
        label: 'Expired',
        className: 'bg-amber-500/10 text-amber-400 border-amber-500/25',
      };
    default:
      return {
        label: 'No Active Subscription',
        className: 'bg-panel-2 text-ink-soft border-edge',
      };
  }
}

export default function PlansPage() {
  const { specialist } = useSpecialistAuth();
  const queryClient = useQueryClient();

  const [billingCycle, setBillingCycle] = useState<'monthly' | 'yearly'>('monthly');
  const [selectedInvoice, setSelectedInvoice] = useState<BillingInvoice | null>(null);
  const [actionError, setActionError] = useState<string | null>(null);
  const [actionNotice, setActionNotice] = useState<string | null>(null);
  const [submitSuccess, setSubmitSuccess] = useState<string | null>(null);
  const [submitError, setSubmitError] = useState<string | null>(null);

  // ── FW-2: Flutterwave gateway checkout state ─────────────────────────────
  const [checkoutMethodPlan, setCheckoutMethodPlan] = useState<{
    plan: { id: string; name: string };
    cycle: 'monthly' | 'yearly';
    intent?: 'renewal' | 'upgrade' | 'cycle_change' | 'reactivation' | 'initial_paid' | 'trial_conversion';
  } | null>(null);
  const [gatewayVerification, setGatewayVerification] = useState<SpecialistGatewayVerifyResponse | null>(null);
  /** null = fall back to the Specialist profile phone until the user types. */
  const [resumePhone, setResumePhone] = useState<string | null>(null);

  const { data, isLoading, isError, refetch } = useQuery<SpecialistPlansPayload>({
    queryKey: ['specialist-plans'],
    queryFn: () => apiClient.getSpecialistPlans(),
    enabled: !!specialist,
    retry: false,
    staleTime: 15 * 1000,
    refetchOnWindowFocus: true,
  });

  const { data: invoicesData } = useQuery<{ invoices: BillingInvoice[] }>({
    queryKey: ['specialist-invoices'],
    queryFn: () => apiClient.getSpecialistInvoices(),
    enabled: !!specialist,
    retry: false,
    staleTime: 15 * 1000,
    refetchOnWindowFocus: true,
  });

  // Backend-sourced resumable gateway checkout — survives a closed tab,
  // cleared browser data or a different device (never sessionStorage).
  const { data: pendingGatewayData, refetch: refetchPendingGateway } =
    useQuery<SpecialistPendingGatewayCheckoutResponse>({
      queryKey: ['specialist-gateway-pending'],
      queryFn: () => apiClient.getSpecialistPendingGatewayCheckout(),
      enabled: !!specialist,
      retry: false,
      staleTime: 10 * 1000,
      refetchOnWindowFocus: true,
    });

  const startCheckoutMutation = useMutation({
    mutationFn: (payload: {
      plan_id: string;
      billing_cycle: 'monthly' | 'yearly';
      intent?: 'renewal' | 'upgrade' | 'cycle_change' | 'reactivation' | 'initial_paid' | 'trial_conversion';
    }) => apiClient.startSpecialistCheckout(payload),
    onSuccess: (res: { invoice?: BillingInvoice; message?: string }) => {
      setActionError(null);
      setActionNotice(null);
      setSubmitError(null);
      setSubmitSuccess(null);
      if (res?.invoice) {
        setSelectedInvoice(res.invoice);
      }
      queryClient.invalidateQueries({ queryKey: ['specialist-plans'] });
      queryClient.invalidateQueries({ queryKey: ['specialist-invoices'] });
      queryClient.invalidateQueries({ queryKey: ['specialist-capabilities'] });
    },
    onError: (err: unknown) => {
      const apiErr = err as { response?: { data?: { message?: string } }; message?: string };
      setActionError(
        apiErr?.response?.data?.message || apiErr?.message || 'Could not start subscription checkout.',
      );
    },
  });

  /**
   * FW-2 gateway checkout: prepare the server-authoritative invoice, then
   * initialize the Flutterwave charge for it, then hand off to the hosted
   * gateway page. Initialization NEVER activates paid access — only the
   * server-side verification endpoint does.
   */
  const gatewayCheckoutMutation = useMutation({
    mutationFn: async (input: {
      plan_id: string;
      billing_cycle: 'monthly' | 'yearly';
      intent?: 'renewal' | 'upgrade' | 'cycle_change' | 'reactivation' | 'initial_paid' | 'trial_conversion';
      gateway_channel: string;
      customer_phone?: string;
    }): Promise<SpecialistGatewayInitResponse> => {
      const { gateway_channel, customer_phone, ...checkoutInput } = input;
      const checkoutRes = await apiClient.startSpecialistCheckout(checkoutInput);
      const invoiceId = checkoutRes?.invoice?.id;
      if (!invoiceId) {
        throw new Error(
          checkoutRes?.message || 'Checkout could not be prepared. No payment has been taken.',
        );
      }
      return apiClient.startSpecialistGatewayCheckout(invoiceId, {
        gateway_channel,
        ...(customer_phone ? { customer_phone } : {}),
      });
    },
    onSuccess: (res: SpecialistGatewayInitResponse) => {
      setActionError(null);
      setActionNotice(null);
      setGatewayVerification(null);
      if (!res?.payment_link) {
        setActionError(
          'The payment provider did not return a checkout link. No payment has been taken.',
        );
        return;
      }
      queryClient.invalidateQueries({ queryKey: ['specialist-plans'] });
      queryClient.invalidateQueries({ queryKey: ['specialist-invoices'] });
      queryClient.invalidateQueries({ queryKey: ['specialist-gateway-pending'] });
      window.location.href = res.payment_link;
    },
    onError: (err: unknown) => {
      setActionError(apiErrorMessage(err, 'Could not start gateway checkout.'));
    },
  });

  /**
   * The ONLY activation path: server-side verification against the stored
   * reference. A redirect or success query parameter is never consulted.
   */
  const verifyGatewayMutation = useMutation({
    mutationFn: (reference?: string) => apiClient.verifySpecialistGatewayPayment(reference),
    onSuccess: (res: SpecialistGatewayVerifyResponse) => {
      setGatewayVerification(res);
      setActionError(null);
      queryClient.invalidateQueries({ queryKey: ['specialist-plans'] });
      queryClient.invalidateQueries({ queryKey: ['specialist-invoices'] });
      queryClient.invalidateQueries({ queryKey: ['specialist-capabilities'] });
      queryClient.invalidateQueries({ queryKey: ['specialist-gateway-pending'] });
    },
    onError: (err: unknown) => {
      setGatewayVerification({
        success: false,
        status: 'failed',
        message: apiErrorMessage(err, 'Payment verification failed.'),
      });
      queryClient.invalidateQueries({ queryKey: ['specialist-gateway-pending'] });
    },
  });

  /** Resume an interrupted checkout on the SAME invoice (fresh gateway link). */
  const resumeGatewayMutation = useMutation({
    mutationFn: (input: { invoice_id: string; gateway_channel: string; customer_phone?: string }) =>
      apiClient.startSpecialistGatewayCheckout(input.invoice_id, {
        gateway_channel: input.gateway_channel,
        ...(input.customer_phone ? { customer_phone: input.customer_phone } : {}),
      }),
    onSuccess: (res: SpecialistGatewayInitResponse) => {
      setActionError(null);
      if (!res?.payment_link) {
        setActionError(
          'The payment provider did not return a checkout link. No payment has been taken.',
        );
        return;
      }
      window.location.href = res.payment_link;
    },
    onError: (err: unknown) => {
      setActionError(apiErrorMessage(err, 'Could not resume your payment.'));
    },
  });

  const scheduleDowngradeMutation = useMutation({
    mutationFn: (payload: { planId: string; billingCycle: 'monthly' | 'yearly' }) =>
      apiClient.requestSpecialistPlanChange(payload.planId, payload.billingCycle),
    onSuccess: (res: { action?: string; message?: string; effective_at?: string | null }) => {
      setActionError(null);
      if (res?.action === 'downgrade_cancelled') {
        setActionNotice('Scheduled downgrade cancelled. Your current plan remains scheduled as active.');
      } else {
        setActionNotice(
          res?.effective_at
            ? `Downgrade scheduled for ${formatDate(res.effective_at)}. Your current Pro plan remains active until then.`
            : res?.message || 'Downgrade scheduled for the end of your current billing period.',
        );
      }
      queryClient.invalidateQueries({ queryKey: ['specialist-plans'] });
      queryClient.invalidateQueries({ queryKey: ['specialist-capabilities'] });
    },
    onError: (err: unknown) => {
      const apiErr = err as { response?: { data?: { message?: string } }; message?: string };
      setActionError(
        apiErr?.response?.data?.message || apiErr?.message || 'Could not schedule plan downgrade.',
      );
    },
  });

  const submitDepositMutation = useMutation({
    mutationFn: ({ invoiceId, formData }: { invoiceId: string; formData: FormData }) =>
      apiClient.submitSpecialistManualDeposit(invoiceId, formData),
    onSuccess: (res: { invoice?: BillingInvoice; message?: string }) => {
      setSubmitError(null);
      setSubmitSuccess(
        res?.message || 'Payment submitted successfully. Your payment is awaiting verification.',
      );
      if (res?.invoice) {
        setSelectedInvoice(res.invoice);
      }
      queryClient.invalidateQueries({ queryKey: ['specialist-plans'] });
      queryClient.invalidateQueries({ queryKey: ['specialist-invoices'] });
      queryClient.invalidateQueries({ queryKey: ['specialist-capabilities'] });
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
          'Could not submit payment details.',
      );
    },
  });

  const cancelInvoiceMutation = useMutation({
    mutationFn: (invoiceId: string) => apiClient.cancelSpecialistInvoice(invoiceId),
    onSuccess: (res: { invoice?: BillingInvoice }) => {
      setActionError(null);
      setSubmitError(null);
      setSubmitSuccess(null);
      if (selectedInvoice?.id === res?.invoice?.id) {
        setSelectedInvoice(null);
      }
      queryClient.invalidateQueries({ queryKey: ['specialist-plans'] });
      queryClient.invalidateQueries({ queryKey: ['specialist-invoices'] });
      queryClient.invalidateQueries({ queryKey: ['specialist-capabilities'] });
    },
    onError: (err: unknown) => {
      const apiErr = err as { response?: { data?: { message?: string } }; message?: string };
      setActionError(
        apiErr?.response?.data?.message || apiErr?.message || 'Could not cancel invoice.',
      );
    },
  });

  const handleDownloadProof = async (paymentId: string) => {
    try {
      const blob = await apiClient.downloadSpecialistPaymentProof(paymentId);
      openProofBlobInNewTab(blob);
    } catch {
      setActionError('Could not load payment proof right now.');
    }
  };

  if (isLoading) {
    return (
      <div className="p-6 flex items-center gap-3 text-ink-soft text-sm">
        <Loader2 className="w-5 h-5 animate-spin text-brand-ink" />
        <span>Loading specialist subscription status…</span>
      </div>
    );
  }

  if (isError || !data) {
    return (
      <div className="p-6">
        <div className="bg-panel border border-edge rounded-2xl p-6 space-y-3 max-w-xl">
          <div className="flex items-center gap-2 text-rose-400 text-sm font-medium">
            <AlertCircle className="w-4 h-4 shrink-0" />
            <span>Could not load subscription status right now.</span>
          </div>
          <button
            type="button"
            onClick={() => refetch()}
            className="px-4 py-2 rounded-xl border border-edge text-sm font-medium text-ink hover:bg-panel-2 transition-colors cursor-pointer"
          >
            Retry
          </button>
        </div>
      </div>
    );
  }

  const {
    capabilities,
    plans,
    payment_available: paymentAvailable,
    payment_notice: paymentNotice,
    payment_methods: paymentMethods = [],
    gateway_available: gatewayAvailable = false,
    gateway_channels: gatewayChannels = [],
    open_invoice: serverOpenInvoice = null,
  } = data;

  const sub = capabilities.subscription;
  const badge = statusBadge(sub.status);
  const invoices = invoicesData?.invoices ?? [];
  const activeCheckoutInvoice = selectedInvoice ?? serverOpenInvoice ?? null;

  const isActivePaid = sub.status === 'active' && sub.is_active;
  const currentCycle = sub.billing_cycle ?? 'monthly';

  // Paid checkout is available when EITHER backend channel exists.
  const anyPaymentAvailable = paymentAvailable || gatewayAvailable;

  // ── FW-2: gateway panel derivation (all backend-sourced) ────────────────
  const pendingGateway = pendingGatewayData?.has_pending_checkout
    ? pendingGatewayData.checkout
    : null;
  const showGatewayPanel = !!pendingGateway || !!gatewayVerification || gatewayCheckoutMutation.isSuccess;
  const gatewayInvoice = gatewayVerification?.invoice ?? activeCheckoutInvoice ?? null;
  const gatewayStatus = showGatewayPanel
    ? deriveGatewayStatus(gatewayVerification, gatewayInvoice, verifyGatewayMutation.isPending)
    : null;
  const gatewayPlanName =
    pendingGateway?.plan?.name ??
    gatewayVerification?.invoice?.plan?.name ??
    gatewayInvoice?.plan?.name ??
    'Specialist plan';
  const gatewayAmount = pendingGateway?.amount ?? gatewayInvoice?.total ?? 0;
  const gatewayCurrency = pendingGateway?.currency ?? gatewayInvoice?.currency ?? 'UGX';
  const gatewayInvoiceNumber =
    pendingGateway?.invoice_number ?? gatewayInvoice?.invoice_number ?? '';
  const gatewayReference = pendingGateway?.reference ?? null;
  const gatewayChannelCode =
    pendingGateway?.gateway_channel ??
    gatewayInvoice?.payments?.find((p) => !!p.payment_gateway)?.payment_method_code ??
    null;
  const gatewayChannelMeta = gatewayChannels.find((c) => c.channel === gatewayChannelCode);
  const resumePhoneValue = resumePhone ?? specialist?.phone ?? '';
  const resumePhoneRequired = gatewayChannelMeta?.requires_phone === true;
  const isGatewayVerified = gatewayStatus?.key === 'verified';

  const handleContinueGatewayPayment = () => {
    if (!pendingGateway) return;
    const phone = resumePhoneValue.trim();
    if (resumePhoneRequired && phone.length === 0) {
      setActionError('Enter your mobile money number to continue this payment.');
      return;
    }
    setActionError(null);
    resumeGatewayMutation.mutate({
      invoice_id: pendingGateway.invoice_id,
      gateway_channel: pendingGateway.gateway_channel || gatewayChannels[0]?.channel || 'mtn_momo',
      ...(phone ? { customer_phone: phone } : {}),
    });
  };

  const handleVerifyGatewayPayment = () => {
    setActionError(null);
    verifyGatewayMutation.mutate(gatewayReference ?? undefined);
  };

  const handlePlanSelect = (plan: SpecialistPlanOption) => {
    setActionError(null);
    setActionNotice(null);

    if (!anyPaymentAvailable) return;

    const currentPlan = plans.find((p) => p.slug === capabilities.plan?.slug);
    const currentPrice = currentPlan
      ? Number(currentCycle === 'yearly' ? currentPlan.yearly_price ?? 0 : currentPlan.monthly_price ?? 0)
      : 0;
    const targetPrice = Number(
      billingCycle === 'yearly' ? plan.yearly_price ?? 0 : plan.monthly_price ?? 0,
    );

    const isSamePlanAndCycle =
      isActivePaid && capabilities.plan?.slug === plan.slug && currentCycle === billingCycle;
    const isScheduledRenewal =
      isActivePaid && sub.scheduled_plan?.id === plan.id && sub.scheduled_plan.billing_cycle === billingCycle;

    if (isSamePlanAndCycle || isScheduledRenewal) {
      setCheckoutMethodPlan({ plan: { id: plan.id, name: plan.name }, cycle: billingCycle, intent: 'renewal' });
      return;
    }

    const isDowngrade =
      isActivePaid &&
      capabilities.plan?.slug !== plan.slug &&
      targetPrice < currentPrice &&
      !(currentCycle === 'monthly' && billingCycle === 'yearly');

    if (isDowngrade) {
      scheduleDowngradeMutation.mutate({ planId: plan.id, billingCycle });
      return;
    }

    setCheckoutMethodPlan({ plan: { id: plan.id, name: plan.name }, cycle: billingCycle });
  };

  return (
    <div className="p-4 sm:p-6 lg:p-8 space-y-8 max-w-5xl mx-auto">
      <header className="space-y-2">
        <div className="inline-flex items-center gap-2 px-3 py-1.5 bg-brand/15 rounded-full">
          <Crown className="w-4 h-4 text-brand-ink" />
          <span className="text-xs font-semibold text-brand-ink uppercase tracking-wider">
            Specialist Subscription
          </span>
        </div>
        <h1 className="text-2xl sm:text-3xl font-bold text-ink">Plans &amp; Billing</h1>
        <p className="text-sm text-ink-soft max-w-2xl">
          Eligible Specialists receive one {sub.trial_days}-day free trial with no card required upfront. Choose a package below to pay online with mobile money (instant Flutterwave verification) or generate payment instructions for a manual deposit.
        </p>
      </header>

      {actionError && (
        <div className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-4 flex items-start gap-2.5 text-sm text-rose-300">
          <AlertCircle className="w-4 h-4 shrink-0 mt-0.5 text-rose-400" />
          <span>{actionError}</span>
        </div>
      )}

      {actionNotice && (
        <div className="rounded-xl border border-brand/30 bg-brand/10 p-4 flex items-start gap-2.5 text-sm text-ink">
          <Clock className="w-4 h-4 shrink-0 mt-0.5 text-brand-ink" />
          <span>{actionNotice}</span>
        </div>
      )}

      {/* Current Subscription & Trial Summary */}
      <section className="bg-panel border border-edge rounded-2xl p-6 space-y-5">
        <div className="flex flex-wrap items-start justify-between gap-4">
          <div>
            <p className="text-xs uppercase tracking-wider text-ink-mute font-mono">Current Plan</p>
            <h2 className="text-xl font-bold text-ink mt-1">
              {capabilities.plan?.name ?? 'No Active Subscription'}
            </h2>
          </div>
          <span className={`px-3 py-1 rounded-full text-xs font-semibold border ${badge.className}`}>
            {badge.label}
          </span>
        </div>

        <dl className="grid grid-cols-1 sm:grid-cols-3 gap-4 text-sm">
          <div className="rounded-xl border border-edge-soft bg-panel-2/40 p-3.5">
            <dt className="text-ink-mute text-xs uppercase tracking-wide">
              {sub.status === 'active' ? 'Billing Cycle' : 'Trial Started'}
            </dt>
            <dd className="text-ink font-medium mt-1 capitalize">
              {sub.status === 'active' ? currentCycle : formatDate(sub.trial_started_at)}
            </dd>
          </div>
          <div className="rounded-xl border border-edge-soft bg-panel-2/40 p-3.5">
            <dt className="text-ink-mute text-xs uppercase tracking-wide">
              {sub.status === 'active' ? 'Period Ends' : 'Trial Ends'}
            </dt>
            <dd className="text-ink font-medium mt-1">
              {sub.status === 'active' ? formatDate(sub.ends_at) : formatDate(sub.trial_ends_at)}
            </dd>
          </div>
          <div className="rounded-xl border border-edge-soft bg-panel-2/40 p-3.5">
            <dt className="text-ink-mute text-xs uppercase tracking-wide">Remaining</dt>
            <dd className="text-ink font-medium mt-1 flex items-center gap-1.5">
              <Clock className="w-4 h-4 text-brand-ink" />
              <span>
                {sub.is_trialing
                  ? `${sub.days_remaining} day${sub.days_remaining === 1 ? '' : 's'} left`
                  : sub.status === 'active'
                    ? 'Paid subscription active'
                    : sub.trial_consumed
                      ? '0 days (trial ended)'
                      : 'Not started'}
              </span>
            </dd>
          </div>
        </dl>

        {sub.scheduled_plan && (
          <div className="rounded-xl border border-brand/30 bg-brand/10 p-4 flex flex-wrap items-center justify-between gap-3 text-sm">
            <div className="space-y-1">
              <p className="font-semibold text-ink">
                Scheduled downgrade to {sub.scheduled_plan.name} ({sub.scheduled_plan.billing_cycle})
              </p>
              <p className="text-xs text-ink-soft">
                Takes effect on {formatDate(sub.scheduled_plan.effective_at)}. Paid renewal via manual deposit will be required for the next period.
              </p>
            </div>
            <div className="flex flex-wrap items-center gap-2">
              {anyPaymentAvailable && (
                <button
                  type="button"
                  disabled={startCheckoutMutation.isPending || gatewayCheckoutMutation.isPending}
                  onClick={() =>
                    setCheckoutMethodPlan({
                      plan: { id: sub.scheduled_plan!.id, name: sub.scheduled_plan!.name },
                      cycle: sub.scheduled_plan!.billing_cycle as 'monthly' | 'yearly',
                      intent: 'renewal',
                    })
                  }
                  className="px-3 py-1.5 rounded-lg bg-brand text-on-brand text-xs font-semibold hover:opacity-90 cursor-pointer"
                >
                  Pay Scheduled Renewal
                </button>
              )}
              {capabilities.plan?.id && (
                <button
                  type="button"
                  disabled={scheduleDowngradeMutation.isPending}
                  onClick={() =>
                    scheduleDowngradeMutation.mutate({
                      planId: capabilities.plan!.id!,
                      billingCycle: (sub.billing_cycle ?? 'monthly') as 'monthly' | 'yearly',
                    })
                  }
                  className="px-3 py-1.5 rounded-lg border border-edge text-xs font-medium text-ink-soft hover:text-ink hover:bg-panel-2 cursor-pointer"
                >
                  Keep {capabilities.plan.name}
                </button>
              )}
            </div>
          </div>
        )}

        {!sub.is_active && (
          <div className="flex items-start gap-2.5 rounded-xl border border-amber-500/30 bg-amber-500/10 p-3.5 text-sm text-amber-300">
            <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
            <span>
              Your Specialist subscription is not active. Account settings, billing checkout, and your historical profile remain accessible, while workspace capabilities unlock once your payment is verified.
            </span>
          </div>
        )}
      </section>

      {/* FW-2: Gateway checkout status, resume & server-side verification.
          Never shows "activated" before the backend confirms settlement. */}
      {showGatewayPanel && gatewayStatus && (
        <section id="specialist-gateway-status" className="bg-panel border border-edge rounded-2xl p-5 space-y-4">
          <div className="flex flex-wrap items-start justify-between gap-3">
            <div className="space-y-1">
              <p className="text-xs uppercase tracking-wider text-ink-mute font-mono">
                Online payment{gatewayChannelCode ? ` · ${gatewayChannelCode.replace('_', ' ')}` : ''}
              </p>
              <h3 className="text-lg font-bold text-ink">
                {gatewayPlanName} · {formatCurrency(gatewayAmount, gatewayCurrency)}
              </h3>
              {gatewayInvoiceNumber && (
                <p className="text-xs text-ink-soft">Invoice {gatewayInvoiceNumber}</p>
              )}
            </div>
            <span
              className={`inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-semibold border ${gatewayStatus.className}`}
            >
              {gatewayStatus.key === 'verified' && <CheckCircle2 className="w-3.5 h-3.5" />}
              {gatewayStatus.key === 'failed' && <XCircle className="w-3.5 h-3.5" />}
              {(gatewayStatus.key === 'processing' ||
                gatewayStatus.key === 'awaiting_authorization') && (
                <Loader2 className="w-3.5 h-3.5 animate-spin" />
              )}
              {gatewayStatus.label}
            </span>
          </div>

          <p className="text-sm text-ink-soft">{gatewayStatus.hint}</p>

          {resumePhoneRequired && !isGatewayVerified && pendingGateway && (
            <div className="max-w-xs">
              <label className="block text-xs font-medium text-ink-soft mb-1.5">
                Mobile money number
              </label>
              <input
                type="tel"
                inputMode="tel"
                autoComplete="tel"
                placeholder="0772 123 456"
                value={resumePhoneValue}
                onChange={(e) => setResumePhone(e.target.value)}
                disabled={resumeGatewayMutation.isPending}
                className="w-full rounded-xl border border-edge bg-panel-2/40 px-3.5 py-2.5 text-sm text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand/60 disabled:opacity-60"
              />
            </div>
          )}

          <div className="flex flex-wrap items-center gap-2">
            {!isGatewayVerified && pendingGateway && (
              <button
                type="button"
                disabled={resumeGatewayMutation.isPending || verifyGatewayMutation.isPending}
                onClick={handleContinueGatewayPayment}
                className="px-4 py-2.5 rounded-xl bg-gradient-to-r from-brand to-brand-2 text-on-brand text-sm font-bold hover:opacity-90 transition-opacity disabled:opacity-50 cursor-pointer disabled:cursor-not-allowed inline-flex items-center gap-2"
              >
                {resumeGatewayMutation.isPending && <Loader2 className="w-4 h-4 animate-spin" />}
                <span>Continue payment</span>
              </button>
            )}
            {!isGatewayVerified && (
              <button
                type="button"
                disabled={verifyGatewayMutation.isPending}
                onClick={handleVerifyGatewayPayment}
                className="px-4 py-2.5 rounded-xl border border-edge text-sm font-medium text-ink hover:bg-panel-2 transition-colors disabled:opacity-50 cursor-pointer disabled:cursor-not-allowed inline-flex items-center gap-2"
              >
                {verifyGatewayMutation.isPending && <Loader2 className="w-4 h-4 animate-spin" />}
                <span>
                  {verifyGatewayMutation.isPending ? 'Verifying…' : 'I have paid — verify payment'}
                </span>
              </button>
            )}
            {isGatewayVerified && (
              <button
                type="button"
                onClick={() => setGatewayVerification(null)}
                className="px-4 py-2.5 rounded-xl border border-edge text-sm font-medium text-ink-soft hover:text-ink hover:bg-panel-2 transition-colors cursor-pointer"
              >
                Dismiss
              </button>
            )}
          </div>
        </section>
      )}

      {/* Active Checkout Panel */}
      {activeCheckoutInvoice && !showGatewayPanel && (
        <section id="specialist-checkout-panel" className="space-y-3">
          <ManualDepositCheckoutPanel
            invoice={activeCheckoutInvoice}
            paymentMethods={paymentMethods}
            currentPlan={{
              name: capabilities.plan?.name,
              status: sub.status,
              billing_cycle: currentCycle,
              ends_at: sub.ends_at,
            }}
            isSubmitting={submitDepositMutation.isPending}
            isCancelling={cancelInvoiceMutation.isPending}
            submitError={submitError}
            submitSuccess={submitSuccess}
            onSubmitDeposit={(formData) =>
              submitDepositMutation.mutate({
                invoiceId: activeCheckoutInvoice.id,
                formData,
              })
            }
            onCancelInvoice={(invoiceId) => cancelInvoiceMutation.mutate(invoiceId)}
            onDownloadProof={handleDownloadProof}
            onClose={() => setSelectedInvoice(null)}
          />
        </section>
      )}

      {/* Available Plans + Billing Cycle Toggle */}
      <section className="space-y-4">
        <div className="flex flex-wrap items-center justify-between gap-4">
          <h2 className="text-lg font-semibold text-ink">Available Specialist Plans</h2>

          <div className="inline-flex items-center p-1 rounded-xl bg-panel border border-edge">
            <button
              type="button"
              onClick={() => setBillingCycle('monthly')}
              className={`px-3.5 py-1.5 rounded-lg text-xs font-semibold transition-colors cursor-pointer ${
                billingCycle === 'monthly'
                  ? 'bg-brand text-on-brand'
                  : 'text-ink-soft hover:text-ink'
              }`}
            >
              Monthly
            </button>
            <button
              type="button"
              onClick={() => setBillingCycle('yearly')}
              className={`px-3.5 py-1.5 rounded-lg text-xs font-semibold transition-colors cursor-pointer ${
                billingCycle === 'yearly'
                  ? 'bg-brand text-on-brand'
                  : 'text-ink-soft hover:text-ink'
              }`}
            >
              Annual
            </button>
          </div>
        </div>

        {!anyPaymentAvailable && paymentNotice && (
          <div className="rounded-xl border border-amber-500/30 bg-amber-500/10 p-4 text-xs text-amber-300">
            {paymentNotice} Payment submission is disabled until an administrator configures a payment channel.
          </div>
        )}

        {plans.length === 0 ? (
          <div className="bg-panel border border-edge rounded-2xl p-6 text-sm text-ink-soft">
            No Specialist plans are currently published.
          </div>
        ) : (
          <div className="grid md:grid-cols-2 gap-6">
            {plans.map((plan) => {
              const isCurrent = capabilities.has_subscription && capabilities.plan?.slug === plan.slug;
              const displayedPrice =
                billingCycle === 'yearly' ? plan.yearly_price : plan.monthly_price;
              const isStartingThis =
                (startCheckoutMutation.isPending &&
                  startCheckoutMutation.variables?.plan_id === plan.id) ||
                (gatewayCheckoutMutation.isPending &&
                  gatewayCheckoutMutation.variables?.plan_id === plan.id);

              let buttonLabel = `Select ${plan.name}`;
              if (!anyPaymentAvailable) {
                buttonLabel = 'Payment Configuration Pending';
              } else if (sub.is_trialing) {
                buttonLabel = `Pay for ${plan.name}`;
              } else if (isActivePaid) {
                if (isCurrent && currentCycle === billingCycle) {
                  buttonLabel = `Renew ${plan.name}`;
                } else if (isCurrent && currentCycle !== billingCycle) {
                  buttonLabel = `Switch to ${billingCycle === 'yearly' ? 'Annual' : 'Monthly'}`;
                } else {
                  const currentPlan = plans.find((p) => p.slug === capabilities.plan?.slug);
                  const currentPrice = Number(
                    currentCycle === 'yearly'
                      ? currentPlan?.yearly_price ?? 0
                      : currentPlan?.monthly_price ?? 0,
                  );
                  buttonLabel =
                    Number(displayedPrice ?? 0) >= currentPrice
                      ? `Upgrade to ${plan.name}`
                      : `Schedule ${plan.name} at Renewal`;
                }
              }

              return (
                <div
                  key={plan.id}
                  className="bg-panel border border-edge rounded-2xl p-6 flex flex-col justify-between space-y-6"
                >
                  <div className="space-y-4">
                    <div className="flex items-start justify-between gap-3">
                      <div className="flex items-center gap-3">
                        <div className="w-11 h-11 rounded-full bg-brand/15 flex items-center justify-center">
                          <Sparkles className="w-5 h-5 text-brand-ink" />
                        </div>
                        <div>
                          <h3 className="text-xl font-bold text-ink">{plan.name}</h3>
                          {plan.description && (
                            <p className="text-xs text-ink-soft mt-0.5">{plan.description}</p>
                          )}
                        </div>
                      </div>
                      {isCurrent && (
                        <span className="px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-brand/15 text-brand-ink border border-brand/25">
                          Current
                        </span>
                      )}
                    </div>

                    <div className="pt-1">
                      {plan.pricing_configured && displayedPrice !== null ? (
                        <div className="space-y-1">
                          <div className="flex items-baseline gap-1">
                            <span className="text-3xl font-bold text-ink">
                              {formatCurrency(displayedPrice, plan.currency)}
                            </span>
                            <span className="text-sm text-ink-soft">
                              /{billingCycle === 'yearly' ? 'year' : 'month'}
                            </span>
                          </div>
                          {plan.yearly_price !== null && plan.monthly_price !== null && (
                            <p className="text-xs text-ink-soft">
                              {billingCycle === 'yearly'
                                ? `Monthly option: ${formatCurrency(plan.monthly_price, plan.currency)}/month`
                                : `Annual option: ${formatCurrency(plan.yearly_price, plan.currency)}/year`}
                            </p>
                          )}
                        </div>
                      ) : (
                        <p className="text-sm font-medium text-ink-soft">
                          Pricing pending commercial release
                        </p>
                      )}
                    </div>

                    {plan.features.length > 0 && (
                      <ul className="space-y-2 pt-2">
                        {plan.features.map((feature) => (
                          <li key={feature} className="flex items-start gap-2.5 text-sm text-ink">
                            <Check className="w-4 h-4 text-brand-ink shrink-0 mt-0.5" />
                            <span>{feature}</span>
                          </li>
                        ))}
                      </ul>
                    )}
                  </div>

                  <div className="space-y-2 pt-2">
                    <button
                      type="button"
                      disabled={!anyPaymentAvailable || !plan.pricing_configured || isStartingThis}
                      onClick={() => handlePlanSelect(plan)}
                      className={`w-full py-3 rounded-xl text-sm font-semibold transition-all flex items-center justify-center gap-2 ${
                        !anyPaymentAvailable || !plan.pricing_configured
                          ? 'border border-edge bg-panel-2 text-ink-soft opacity-75 cursor-not-allowed'
                          : 'bg-gradient-to-r from-brand to-brand-2 text-on-brand hover:opacity-90 cursor-pointer'
                      }`}
                    >
                      {isStartingThis && <Loader2 className="w-4 h-4 animate-spin" />}
                      <span>{isStartingThis ? 'Preparing checkout…' : buttonLabel}</span>
                    </button>
                  </div>
                </div>
              );
            })}
          </div>
        )}
      </section>

      {/* Billing History */}
      <section className="space-y-4">
        <div className="flex items-center gap-2">
          <Receipt className="w-5 h-5 text-brand-ink" />
          <h2 className="text-lg font-semibold text-ink">Invoices &amp; Payment Submissions</h2>
        </div>
        <CustomerBillingHistory
          invoices={invoices}
          onResumeInvoice={(inv) => {
            // A gateway-owned attempt resumes through the gateway panel
            // (backend pending-checkout source of truth), never the manual
            // deposit form.
            if ((inv.payments ?? []).some((p) => !!p.payment_gateway)) {
              refetchPendingGateway();
              return;
            }
            setSelectedInvoice(inv);
          }}
          onCancelInvoice={(invoiceId) => cancelInvoiceMutation.mutate(invoiceId)}
          onDownloadProof={handleDownloadProof}
          isCancellingId={
            cancelInvoiceMutation.isPending ? cancelInvoiceMutation.variables ?? null : null
          }
        />
      </section>

      {/* Commercial Policy Summary */}
      <section className="bg-panel border border-edge rounded-2xl p-6 space-y-3">
        <div className="flex items-center gap-2 text-ink font-semibold text-sm">
          <ShieldCheck className="w-4 h-4 text-brand-ink" />
          <span>Specialist Subscription Policy</span>
        </div>
        <ul className="text-sm text-ink-soft space-y-1.5 list-disc pl-5">
          <li>
            Every newly registered eligible Specialist receives one {sub.trial_days}-day free trial with no card required upfront.
          </li>
          <li>
            Submitting manual deposit details never unlocks or downgrades entitlements immediately; your purchased plan activates after verification.
          </li>
          <li>
            There is no permanent Free tier; paid activation is required once your trial expires.
          </li>
          <li>
            Your profile, appointment history, and client records are preserved after trial expiry.
          </li>
        </ul>
      </section>

      {/* Payment-method chooser (shared FW-1 component): only channels the
          backend reported as available are ever rendered. */}
      {checkoutMethodPlan && (
        <CheckoutMethodModal
          planName={checkoutMethodPlan.plan.name}
          billingCycle={checkoutMethodPlan.cycle}
          gatewayChannels={gatewayChannels}
          manualAvailable={paymentAvailable}
          defaultPhone={specialist?.phone ?? null}
          isStarting={gatewayCheckoutMutation.isPending || startCheckoutMutation.isPending}
          error={
            gatewayCheckoutMutation.isError
              ? apiErrorMessage(gatewayCheckoutMutation.error, 'Could not start gateway checkout.')
              : startCheckoutMutation.isError
                ? apiErrorMessage(
                    startCheckoutMutation.error,
                    'Could not start subscription checkout.',
                  )
                : null
          }
          onSelectGateway={(channel, phone) =>
            gatewayCheckoutMutation.mutate({
              plan_id: checkoutMethodPlan.plan.id,
              billing_cycle: checkoutMethodPlan.cycle,
              intent: checkoutMethodPlan.intent,
              gateway_channel: channel,
              ...(phone ? { customer_phone: phone } : {}),
            })
          }
          onSelectManual={() =>
            startCheckoutMutation.mutate({
              plan_id: checkoutMethodPlan.plan.id,
              billing_cycle: checkoutMethodPlan.cycle,
              intent: checkoutMethodPlan.intent,
            })
          }
          onClose={() => setCheckoutMethodPlan(null)}
        />
      )}
    </div>
  );
}
