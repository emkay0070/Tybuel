'use client';

import { useCallback, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';
import {
  deriveSubscriptionExperience,
  parseTrialActivationError,
  parseCheckoutError,
  parseCheckoutVerification,
  parseCheckoutVerificationError,
  type BillingCycle,
  type CheckoutError,
  type CheckoutPaymentState,
  type CheckoutVerification,
  type MembershipResponse,
  type PendingCheckout,
  type PendingCheckoutResponse,
  type SubscriptionCheckoutSession,
  type TrialActivationError,
} from '@/lib/subscription';

/**
 * Organization-scoped membership + canonical trial status.
 *
 * Uses the same `['membership', providerId]` query key as the existing pages so
 * every `invalidateQueries({ queryKey: ['membership'] })` keeps working.
 */
export function useMembership(providerId: string | null) {
  const query = useQuery<MembershipResponse>({
    queryKey: ['membership', providerId],
    queryFn: () => apiClient.getMembership(),
    enabled: !!providerId,
    retry: false,
    staleTime: 15 * 1000,
    refetchOnWindowFocus: true,
  });

  const experience = deriveSubscriptionExperience({
    membership: query.data ?? null,
    isLoading: query.isLoading,
    isError: query.isError,
    hasContext: !!providerId,
  });

  return {
    membership: query.data ?? null,
    subscription: query.data?.subscription ?? null,
    status: query.data?.status ?? null,
    usage: query.data?.usage ?? null,
    experience,
    isLoading: query.isLoading,
    isError: query.isError,
    error: query.error,
    refetch: query.refetch,
  };
}

export interface TrialActivationFeedback {
  kind: 'success' | 'already_active';
  message: string;
}

/**
 * Explicit, idempotent trial activation against `POST /v1/membership/start-trial`.
 *
 * `feedback` carries the friendly success/already-active message; `error`
 * carries a deliberately-parsed failure (notably HTTP 409 conflicts) so the UI
 * can show meaningful, non-misleading guidance.
 */
export function useStartTrial(
  providerId: string | null,
  options?: { onActivated?: () => void },
) {
  const queryClient = useQueryClient();
  const [error, setError] = useState<TrialActivationError | null>(null);
  const [feedback, setFeedback] = useState<TrialActivationFeedback | null>(null);

  const { mutate, isPending, variables } = useMutation({
    mutationFn: (planId: string) => apiClient.startMembershipTrial(planId),
    onSuccess: (data: { already_started?: boolean }) => {
      setError(null);
      const alreadyStarted = data?.already_started === true;
      setFeedback({
        kind: alreadyStarted ? 'already_active' : 'success',
        message: alreadyStarted
          ? 'Your free trial is already active.'
          : 'Your 30-day free trial has started.',
      });
      queryClient.invalidateQueries({ queryKey: ['membership'] });
      queryClient.invalidateQueries({ queryKey: ['membership-usage'] });
      if (typeof window !== 'undefined') {
        window.dispatchEvent(new Event('tybuel:capabilities-refresh'));
      }
      options?.onActivated?.();
    },
    onError: (err: unknown) => {
      setFeedback(null);
      setError(parseTrialActivationError(err));
      // A conflict means the server's canonical state disagrees with what the
      // client is showing (e.g. the trial was already consumed). Refetch so the
      // UI converges on the authoritative state and never re-offers the trial.
      queryClient.invalidateQueries({ queryKey: ['membership'] });
    },
  });

  const startTrial = useCallback(
    (planId: string) => {
      setError(null);
      setFeedback(null);
      mutate(planId);
    },
    [mutate],
  );

  const reset = useCallback(() => {
    setError(null);
    setFeedback(null);
  }, []);

  return {
    startTrial,
    isStarting: isPending,
    // Plan currently being activated (undefined/idle otherwise) so the UI can
    // show a per-plan spinner without holding its own effect-driven state.
    pendingPlanId: isPending && typeof variables === 'string' ? variables : null,
    error,
    feedback,
    reset,
  };
}

// ─── Paid-plan checkout (M7) ──────────────────────────────────────────────────

/**
 * Key under which an unpaid checkout is parked for the current tab. The value
 * is a `SubscriptionCheckoutSession`; it only ever carries the gateway
 * reference used for server-side verification, never a payment outcome.
 */
const PENDING_CHECKOUT_KEY = 'tybuel.pending_subscription_checkout';

/**
 * React Query key for the backend-reported pending checkout. Exported so the
 * verification hook can invalidate it when a payment is confirmed.
 */
export const PENDING_CHECKOUT_QUERY_KEY = 'membership-checkout-pending';

export function readPendingCheckout(): SubscriptionCheckoutSession | null {
  if (typeof window === 'undefined') return null;
  try {
    const raw = window.sessionStorage.getItem(PENDING_CHECKOUT_KEY);
    if (!raw) return null;
    const parsed = JSON.parse(raw) as SubscriptionCheckoutSession;
    if (!parsed?.reference || !parsed?.paymentLink) return null;
    return parsed;
  } catch {
    return null;
  }
}

export function clearPendingCheckout(): void {
  if (typeof window === 'undefined') return;
  try {
    window.sessionStorage.removeItem(PENDING_CHECKOUT_KEY);
  } catch {
    /* sessionStorage unavailable — nothing to clear */
  }
}

function persistPendingCheckout(session: SubscriptionCheckoutSession): void {
  if (typeof window === 'undefined') return;
  try {
    window.sessionStorage.setItem(PENDING_CHECKOUT_KEY, JSON.stringify(session));
  } catch {
    /* sessionStorage unavailable — the in-memory session still drives the UI */
  }
}

export interface CheckoutInput {
  planId: string;
  planName: string;
  billingCycle: BillingCycle;
  email: string;
  customerName?: string;
  customerPhone?: string;
  /** Backend-authoritative gateway channel code (e.g. mtn_momo, airtel_money). */
  gatewayChannel?: string | null;
  /** Billing intent; only `renewal` is meaningful for same-plan renewals. */
  intent?: 'renewal' | 'upgrade' | 'cycle_change' | 'reactivation' | 'trial_conversion' | 'initial_paid';
}

/**
 * Start a paid-plan checkout against `POST /v1/membership/checkout`.
 *
 * The Organization is resolved server-side; `input` only carries the plan,
 * billing cycle and buyer contact details. On success the returned hand-off
 * (payment link + reference) is parked so the flow survives the gateway
 * redirect and the tab can verify the payment when the buyer returns.
 */
export function useSubscriptionCheckout() {
  const [error, setError] = useState<CheckoutError | null>(null);
  const [session, setSession] = useState<SubscriptionCheckoutSession | null>(null);
  const [isRedirecting, setIsRedirecting] = useState(false);

  const { mutate, isPending, variables } = useMutation({
    mutationFn: (input: CheckoutInput) =>
      apiClient.startMembershipCheckout({
        plan_id: input.planId,
        billing_cycle: input.billingCycle,
        email: input.email,
        customer_name: input.customerName,
        customer_phone: input.customerPhone,
        gateway_channel: input.gatewayChannel ?? undefined,
        intent: input.intent,
      }),
    onSuccess: (data: any, input: CheckoutInput) => {
      setError(null);
      const started: SubscriptionCheckoutSession = {
        planId: data?.plan?.id ?? input.planId,
        planName: data?.plan?.name ?? input.planName,
        billingCycle: (data?.billing_cycle ?? input.billingCycle) as BillingCycle,
        amount: Number(data?.amount ?? 0),
        currency: data?.currency ?? 'UGX',
        invoiceNumber: data?.invoice_number ?? '',
        reference: data?.reference ?? '',
        paymentLink: data?.payment_link ?? '',
        startedAt: new Date().toISOString(),
      };
      if (!started.reference || !started.paymentLink) {
        setError({
          kind: 'gateway',
          message: 'The payment provider did not return a checkout link. No payment has been taken.',
        });
        setSession(null);
        return;
      }
      persistPendingCheckout(started);
      setSession(started);
    },
    onError: (err: unknown) => {
      setSession(null);
      setError(parseCheckoutError(err));
    },
  });

  const startCheckout = useCallback(
    (input: CheckoutInput) => {
      setError(null);
      setSession(null);
      setIsRedirecting(false);
      mutate(input);
    },
    [mutate],
  );

  /** Hand the buyer off to the gateway hosted checkout page. */
  const handoff = useCallback(() => {
    if (!session?.paymentLink) return;
    setIsRedirecting(true);
    window.location.href = session.paymentLink;
  }, [session]);

  const reset = useCallback(() => {
    setError(null);
    setSession(null);
    setIsRedirecting(false);
  }, []);

  return {
    startCheckout,
    isStarting: isPending,
    pendingPlanId: isPending && variables ? variables.planId : null,
    error,
    session,
    handoff,
    isRedirecting,
    reset,
  };
}

/**
 * Verify a started checkout server-side against
 * `POST /v1/payments/platform/verify`.
 *
 * Only a verified response flips the membership queries and clears the parked
 * checkout. A redirect or success query parameter is never consulted here.
 */
export function useCheckoutVerification() {
  const queryClient = useQueryClient();
  const [verification, setVerification] = useState<CheckoutVerification | null>(null);

  const { mutate, isPending } = useMutation({
    mutationFn: (reference: string) => apiClient.verifyMembershipPayment(reference),
    onSuccess: (data: unknown) => {
      const result = parseCheckoutVerification(data);
      setVerification(result);
      if (result.isActive) {
        clearPendingCheckout();
        queryClient.invalidateQueries({ queryKey: ['membership'] });
        queryClient.invalidateQueries({ queryKey: ['membership-usage'] });
        queryClient.invalidateQueries({ queryKey: ['membership-invoices'] });
        queryClient.invalidateQueries({ queryKey: ['membership-timeline'] });
        queryClient.invalidateQueries({ queryKey: [PENDING_CHECKOUT_QUERY_KEY] });
        // CE-4: a settled payment changes entitlements — refresh capability
        // state immediately (same event the trial-start path dispatches).
        queryClient.invalidateQueries({ queryKey: ['business-capabilities'] });
        if (typeof window !== 'undefined') {
          window.dispatchEvent(new Event('tybuel:capabilities-refresh'));
        }
      }
    },
    onError: (err: unknown) => {
      setVerification(parseCheckoutVerificationError(err));
    },
  });

  const verify = useCallback(
    (reference: string) => {
      if (!reference) return;
      setVerification({ state: 'verifying', isActive: false, message: 'Confirming your payment…' });
      mutate(reference);
    },
    [mutate],
  );

  const reset = useCallback(() => setVerification(null), []);

  return {
    verify,
    isVerifying: isPending,
    state: (verification?.state ?? null) as CheckoutPaymentState | null,
    message: verification?.message ?? null,
    isActive: verification?.isActive ?? false,
    reset,
  };
}

// ─── Pending-checkout recovery (Phase 5) ──────────────────────────────────────

/**
 * The Organization's resumable unpaid checkout, sourced from the backend.
 *
 * This is the source of truth for "continue payment" — it survives a closed
 * tab, cleared browser data or a different device, unlike `sessionStorage`.
 */
export function usePendingCheckout(providerId: string | null) {
  const query = useQuery<PendingCheckoutResponse>({
    queryKey: [PENDING_CHECKOUT_QUERY_KEY, providerId],
    queryFn: () => apiClient.getPendingCheckout(),
    enabled: !!providerId,
    retry: false,
  });

  return {
    pendingCheckout: (query.data?.checkout ?? null) as PendingCheckout | null,
    hasPendingCheckout: query.data?.has_pending_checkout === true,
    isLoading: query.isLoading,
    refetch: query.refetch,
  };
}

export interface ResumeCheckoutInput {
  invoiceId: string;
  email: string;
  customerName: string;
  customerPhone?: string;
  /** Optional channel to re-initialise the fresh gateway link with. */
  gatewayChannel?: string | null;
}

/**
 * Resume an interrupted checkout by re-initialising a fresh gateway link for
 * the SAME pending invoice (`POST /v1/payments/platform/initialize`), then hand
 * the buyer off. No new subscription or invoice is created.
 */
export function useResumeCheckout() {
  const [error, setError] = useState<CheckoutError | null>(null);
  const [isRedirecting, setIsRedirecting] = useState(false);

  const { mutate, isPending } = useMutation({
    mutationFn: (input: ResumeCheckoutInput) =>
      apiClient.resumeMembershipCheckout({
        invoiceId: input.invoiceId,
        email: input.email,
        customerName: input.customerName,
        customerPhone: input.customerPhone,
        gatewayChannel: input.gatewayChannel ?? undefined,
      }),
    onSuccess: (data: { payment_link?: string } | null) => {
      setError(null);
      const link: string | undefined = data?.payment_link;
      if (!link) {
        setError({
          kind: 'gateway',
          message: 'The payment provider did not return a checkout link. No payment has been taken.',
        });
        return;
      }
      setIsRedirecting(true);
      window.location.href = link;
    },
    onError: (err: unknown) => {
      setError(parseCheckoutError(err));
    },
  });

  const resume = useCallback(
    (input: ResumeCheckoutInput) => {
      setError(null);
      setIsRedirecting(false);
      mutate(input);
    },
    [mutate],
  );

  const reset = useCallback(() => {
    setError(null);
    setIsRedirecting(false);
  }, []);

  return { resume, isResuming: isPending, error, isRedirecting, reset };
}
