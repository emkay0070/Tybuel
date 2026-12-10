/**
 * Organization-scoped subscription + 30-day trial helpers (M5).
 *
 * The backend is authoritative. Trial eligibility, trial consumption and the
 * canonical subscription status all originate from `GET /v1/membership`, which
 * embeds `SubscriptionService::checkSubscriptionStatus()`. Nothing in the
 * frontend may infer trial eligibility from local state — the helpers below
 * only *interpret* the server's canonical payload for display.
 */

/** Single day count for the one-time free trial (mirrors SubscriptionService::TRIAL_DAYS). */
export const TRIAL_DAYS_DEFAULT = 30;

/** Trial is "approaching expiry" within this many days. */
export const TRIAL_EXPIRY_WARNING_DAYS = 7;

/**
 * Canonical status payload embedded in `GET /v1/membership` as `status`.
 * Field names match `SubscriptionService::checkSubscriptionStatus()` exactly.
 */
export interface SubscriptionStatusPayload {
  has_subscription: boolean;
  status?: string;
  /** Trial length in days — only present when there is no subscription. */
  trial_days?: number;
  /** True when the Organization has already consumed its one-time trial. */
  trial_consumed?: boolean;
  /** Server-computed eligibility to start the trial. Never derive this client-side. */
  can_start_trial?: boolean;
  is_active?: boolean;
  is_trialing?: boolean;
  on_trial?: boolean;
  cancelled?: boolean;
  on_grace_period?: boolean;
  trial_ends_at?: string | null;
  renews_at?: string | null;
  ends_at?: string | null;
}

export interface SubscriptionPlanSummary {
  id: string;
  name: string;
  slug?: string;
  description?: string;
  monthly_price?: number;
  yearly_price?: number;
  features?: string[];
  staff_limit?: number | null;
  branches_limit?: number | null;
  storage_limit_gb?: number | null;
  support_level?: string;
}

export interface OrganizationSubscription {
  id: string;
  provider_id: string;
  plan_id: string;
  status: string;
  billing_cycle: string;
  starts_at: string;
  trial_ends_at: string | null;
  ends_at: string | null;
  renews_at: string | null;
  cancelled_at: string | null;
  plan: SubscriptionPlanSummary;
}

export interface MembershipResponse {
  has_subscription: boolean;
  subscription: OrganizationSubscription | null;
  scheduled_plan?: {
    id: string;
    name: string;
    slug?: string;
    billing_cycle: 'monthly' | 'yearly' | string;
    effective_at?: string | null;
  } | null;
  usage: unknown;
  status: SubscriptionStatusPayload;
  payment_available?: boolean;
  payment_methods?: import('@/lib/manual-deposit').ManualPaymentMethod[];
  /** Backend-authoritative Flutterwave gateway availability (never client-guessed). */
  gateway_available?: boolean;
  /** Backend-authoritative supported gateway channels; empty when unavailable. */
  gateway_channels?: import('@/lib/manual-deposit').GatewayPaymentChannel[];
  open_invoice?: import('@/lib/manual-deposit').BillingInvoice | null;
}

/**
 * Backend-authoritative payment availability derived from GET /v1/membership.
 *
 * `gateway_available` and `payment_available` (manual deposit methods) are
 * computed server-side; the UI must never advertise a channel the backend did
 * not return.
 */
export function derivePaymentAvailability(membership: MembershipResponse | null | undefined): {
  gatewayAvailable: boolean;
  manualAvailable: boolean;
  anyAvailable: boolean;
  channels: import('@/lib/manual-deposit').GatewayPaymentChannel[];
} {
  const channels = membership?.gateway_channels ?? [];
  const gatewayAvailable = membership?.gateway_available === true && channels.length > 0;
  const manualAvailable = membership?.payment_available === true;
  return {
    gatewayAvailable,
    manualAvailable,
    anyAvailable: gatewayAvailable || manualAvailable,
    channels: gatewayAvailable ? channels : [],
  };
}

/**
 * Intent for a paid checkout, mirroring the manual path: only a same-plan,
 * same-cycle renewal on a live active subscription is labelled `renewal`
 * (the gateway invoice resolver requires it to accept that renewal).
 */
export function resolveCheckoutIntent(input: {
  planId: string;
  subscription: { plan_id: string; status: string } | null;
  isExpired: boolean;
  billingCycle: BillingCycle;
  currentCycle?: string | null;
}): 'renewal' | undefined {
  const { planId, subscription, isExpired, billingCycle } = input;
  if (!subscription || isExpired || subscription.status !== 'active') return undefined;
  const currentCycle = (input.currentCycle ?? 'monthly') as string;
  if (subscription.plan_id === planId && currentCycle === billingCycle) return 'renewal';
  return undefined;
}

/**
 * Distinct experience states the membership surface must render. Each maps to a
 * specific, non-misleading message — most importantly, only `trial_eligible`
 * may ever offer trial activation.
 */
export type SubscriptionExperienceState =
  | 'loading'
  | 'unavailable'
  | 'trial_eligible'
  | 'trial_consumed'
  | 'eligibility_unknown'
  | 'trialing'
  | 'trial_expired'
  | 'active'
  | 'past_due'
  | 'cancelled'
  | 'expired';

export interface SubscriptionExperience {
  state: SubscriptionExperienceState;
  /** Raw canonical status ('none' | 'trialing' | 'active' | ...). */
  status: string;
  /** Trial length in days. */
  trialDays: number;
  /** Whole days left in the trial (only set while actively trialing). */
  trialDaysRemaining: number | null;
  trialStartsAt: string | null;
  trialEndsAt: string | null;
  /** True when a running trial is within TRIAL_EXPIRY_WARNING_DAYS of ending. */
  isApproachingExpiry: boolean;
  /** Backend-reported entitlement (active, or trialing/grace with time left). */
  isEntitled: boolean;
  canStartTrial: boolean;
  trialConsumed: boolean;
}

/** Whole days between now and an ISO date (rounded up). */
export function daysUntil(iso: string, now: Date = new Date()): number {
  const then = new Date(iso).getTime();
  if (Number.isNaN(then)) return 0;
  return Math.ceil((then - now.getTime()) / (1000 * 60 * 60 * 24));
}

/** Human-readable remaining trial time, e.g. "12 days left". */
export function formatTrialRemaining(days: number | null | undefined): string {
  if (days === null || days === undefined) return '';
  if (days <= 0) return 'Ends today';
  return days === 1 ? '1 day left' : `${days} days left`;
}

export interface DeriveExperienceInput {
  membership: MembershipResponse | null | undefined;
  isLoading: boolean;
  isError: boolean;
  /** False when there is no authenticated Provider/Organization context. */
  hasContext: boolean;
  now?: Date;
}

const EMPTY_STATE = {
  status: 'none',
  trialDays: TRIAL_DAYS_DEFAULT,
  trialDaysRemaining: null as number | null,
  trialStartsAt: null as string | null,
  trialEndsAt: null as string | null,
  isApproachingExpiry: false,
  isEntitled: false,
  canStartTrial: false,
  trialConsumed: false,
};

export function deriveSubscriptionExperience({
  membership,
  isLoading,
  isError,
  hasContext,
  now = new Date(),
}: DeriveExperienceInput): SubscriptionExperience {
  const trialDays = membership?.status?.trial_days ?? TRIAL_DAYS_DEFAULT;
  const base = { ...EMPTY_STATE, trialDays };

  // Missing context or a failed request: the canonical state is unknown. This
  // must never degrade into a trial offer.
  if (!hasContext || isError || (!isLoading && !membership)) {
    return { ...base, state: 'unavailable' };
  }

  if (isLoading) {
    return { ...base, state: 'loading' };
  }

  const status: SubscriptionStatusPayload = membership!.status ?? { has_subscription: false };
  const subscription = membership!.subscription;

  if (!subscription) {
    const trialConsumed = status.trial_consumed === true;
    const canStartTrial = status.can_start_trial === true && !trialConsumed;
    const state: SubscriptionExperienceState = canStartTrial
      ? 'trial_eligible'
      : trialConsumed
        ? 'trial_consumed'
        : 'eligibility_unknown';

    return {
      ...base,
      state,
      status: status.status ?? 'none',
      canStartTrial,
      trialConsumed,
    };
  }

  const rawStatus = status.status ?? subscription.status;
  const trialEndsAt = status.trial_ends_at ?? subscription.trial_ends_at ?? null;
  const trialStartsAt = subscription.starts_at ?? null;
  const remaining = trialEndsAt ? daysUntil(trialEndsAt, now) : null;
  const isTrialing = status.is_trialing === true;

  let state: SubscriptionExperienceState;
  if (isTrialing) {
    state = 'trialing';
  } else if (rawStatus === 'trialing') {
    // Subscription row not yet swept from `trialing`, but the trial period has
    // ended (is_trialing is false). Treat as expired, never as an active trial.
    state = 'trial_expired';
  } else if (rawStatus === 'active') {
    state = 'active';
  } else if (rawStatus === 'past_due') {
    state = 'past_due';
  } else if (rawStatus === 'cancelled') {
    state = 'cancelled';
  } else if (rawStatus === 'expired') {
    state = trialEndsAt ? 'trial_expired' : 'expired';
  } else {
    state = 'expired';
  }

  const isEntitled =
    status.is_active === true || (state === 'cancelled' && status.on_grace_period === true);

  return {
    ...base,
    state,
    status: rawStatus,
    trialDaysRemaining: state === 'trialing' ? remaining : null,
    trialStartsAt,
    trialEndsAt,
    isApproachingExpiry:
      state === 'trialing' &&
      remaining !== null &&
      remaining > 0 &&
      remaining <= TRIAL_EXPIRY_WARNING_DAYS,
    isEntitled,
    // An existing subscription row always means the one-time trial is no longer
    // available for this Organization.
    trialConsumed: true,
  };
}

export type TrialActivationErrorKind =
  | 'trial_consumed'
  | 'subscription_exists'
  | 'auth'
  | 'network'
  | 'conflict'
  | 'unknown';

export interface TrialActivationError {
  kind: TrialActivationErrorKind;
  message: string;
  status?: number;
}

/**
 * Interpret a failed `POST /v1/membership/start-trial` response.
 *
 * The endpoint is documented to return:
 *  - 200 `{ already_started: true }`   — idempotent replay (handled as success)
 *  - 409 `{ has_subscription:true }`   — a live subscription already exists
 *  - 409 `{ has_subscription:false }`  — trial already consumed / no Organization
 *  - 401/403                           — session / authorization
 */
export function parseTrialActivationError(error: unknown): TrialActivationError {
  const response = (error as {
    response?: { status?: number; data?: { has_subscription?: boolean; message?: string } };
  })?.response;

  if (!response) {
    return {
      kind: 'network',
      message: 'We could not reach the server. Check your connection and try again.',
    };
  }

  const status = response.status;
  const data = response.data;
  const backendMessage =
    typeof data?.message === 'string' && data.message.trim() !== '' ? data.message : undefined;

  if (status === 401 || status === 403) {
    return { kind: 'auth', status, message: 'Your session has expired. Please sign in again.' };
  }

  if (status === 409) {
    if (data?.has_subscription === true) {
      return {
        kind: 'subscription_exists',
        status,
        message: backendMessage ?? 'A subscription already exists for this organisation.',
      };
    }
    if (backendMessage && /trial/i.test(backendMessage)) {
      return { kind: 'trial_consumed', status, message: backendMessage };
    }
    if (backendMessage) {
      return { kind: 'conflict', status, message: backendMessage };
    }
    return {
      kind: 'conflict',
      status,
      message: 'This request could not be completed.',
    };
  }

  return {
    kind: 'unknown',
    status,
    message: backendMessage ?? 'Something went wrong while starting your trial. Please try again.',
  };
}

// ─── Paid-plan checkout (M7) ──────────────────────────────────────────────────

export type BillingCycle = 'monthly' | 'yearly';

/**
 * A started (but not yet paid) paid-plan checkout.
 *
 * Held in `sessionStorage` for the current tab so the checkout survives the
 * gateway hand-off and return. Its `reference` is the ONLY thing sent back to
 * the server for verification — never a redirect status or success parameter.
 */
export interface SubscriptionCheckoutSession {
  planId: string;
  planName: string;
  billingCycle: BillingCycle;
  amount: number;
  currency: string;
  invoiceNumber: string;
  /** Gateway payment reference — used to verify server-side. */
  reference: string;
  /** Gateway hosted checkout URL the buyer is handed off to. */
  paymentLink: string;
  /** ISO timestamp the checkout was started. */
  startedAt: string;
}

/**
 * Interpret a failed `POST /v1/membership/checkout` response. The endpoint is
 * documented to return:
 *  - 409 `{ message }` — a live subscription already exists / no Organization
 *  - 403 `{ message }` — caller is not an Organization owner or admin
 *  - 422              — invalid plan or billing cycle
 *  - 500 `{ message }` — gateway/hand-off failure (no false success)
 */
export type CheckoutErrorKind =
  | 'already_active'
  | 'forbidden'
  | 'auth'
  | 'invalid_plan'
  | 'no_organization'
  | 'gateway'
  | 'network'
  | 'unknown';

export interface CheckoutError {
  kind: CheckoutErrorKind;
  message: string;
  status?: number;
}

export function parseCheckoutError(error: unknown): CheckoutError {
  const response = (error as {
    response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]> } };
  })?.response;

  if (!response) {
    return {
      kind: 'network',
      message: 'We could not reach the server. Check your connection and try again.',
    };
  }

  const status = response.status;
  const backendMessage =
    typeof response.data?.message === 'string' && response.data.message.trim() !== ''
      ? response.data.message
      : undefined;

  if (status === 401 || status === 403) {
    return {
      kind: 'forbidden',
      status,
      message:
        backendMessage ??
        'Only an organisation owner or admin can purchase a subscription.',
    };
  }

  if (status === 409) {
    if (backendMessage && /already has/i.test(backendMessage)) {
      return { kind: 'already_active', status, message: backendMessage };
    }
    return {
      kind: 'no_organization',
      status,
      message: backendMessage ?? 'No organisation was resolved for this request.',
    };
  }

  if (status === 422) {
    return {
      kind: 'invalid_plan',
      status,
      message: backendMessage ?? 'The selected plan is not available for this organisation.',
    };
  }

  return {
    kind: 'gateway',
    status,
    message:
      backendMessage ??
      'We could not start the checkout right now. No payment has been taken. Please try again.',
  };
}

/**
 * Canonical verification outcome as rendered by the membership surface. Only
 * `succeeded` reflects a server-verified payment that activated the
 * subscription.
 */
export type CheckoutPaymentState =
  | 'pending'
  | 'verifying'
  | 'succeeded'
  | 'failed'
  | 'cancelled'
  | 'expired';

export interface CheckoutVerification {
  state: CheckoutPaymentState;
  message: string;
  /** True only when the server confirmed the payment and activated access. */
  isActive: boolean;
}

/**
 * Interpret a `POST /v1/payments/platform/verify` response.
 *
 * The service returns:
 *  - `{ success:true,  status:'completed' }`   — activated (or renewed)
 *  - `{ success:true,  status:'already_paid' }` — idempotent replay, activated
 *  - `{ success:false, status:'pending'|'successful'<gateway> }` — not yet settled
 *  - `{ success:false, status:'failed'|'cancelled' }` — did not complete
 */
export function parseCheckoutVerification(data: unknown): CheckoutVerification {
  const payload = (data as { success?: boolean; status?: string; message?: string }) ?? {};
  const status = (payload.status ?? '').toLowerCase();

  if (payload.success === true && (status === 'completed' || status === 'already_paid')) {
    return {
      state: 'succeeded',
      isActive: true,
      message:
        status === 'already_paid'
          ? 'This payment was already confirmed. Your subscription is active.'
          : 'Payment confirmed. Your subscription is now active.',
    };
  }

  if (status === 'cancelled') {
    return {
      state: 'cancelled',
      isActive: false,
      message: 'This payment was cancelled. No subscription was activated.',
    };
  }

  if (status === 'failed') {
    return {
      state: 'failed',
      isActive: false,
      message: 'The payment did not complete. No subscription was activated. You can try again.',
    };
  }

  if (status === 'pending' || status === 'successful' || status === 'processing') {
    return {
      state: 'pending',
      isActive: false,
      message:
        'We have not received confirmation from the payment provider yet. This can take a few moments.',
    };
  }

  return {
    state: 'expired',
    isActive: false,
    message:
      payload.message ??
      'We could not confirm this payment. No subscription was activated.',
  };
}

/**
 * Interpret a thrown verification error (network / authorization / server)
 * into the same canonical outcome shape used for successful responses.
 */
export function parseCheckoutVerificationError(error: unknown): CheckoutVerification {
  const response = (error as { response?: { status?: number; data?: { message?: string } } })?.response;

  if (!response) {
    return {
      state: 'pending',
      isActive: false,
      message: 'We could not reach the server to confirm your payment. Please try again shortly.',
    };
  }

  const backendMessage =
    typeof response.data?.message === 'string' && response.data.message.trim() !== ''
      ? response.data.message
      : undefined;

  if (response.status === 403) {
    return {
      state: 'failed',
      isActive: false,
      message: backendMessage ?? 'This payment does not belong to your organisation.',
    };
  }

  return {
    state: 'failed',
    isActive: false,
    message: backendMessage ?? 'We could not confirm this payment right now. No access was granted.',
  };
}

// ─── Pending-checkout recovery (Phase 5) ──────────────────────────────────────

/**
 * The Organization's resumable unpaid checkout, as reported by
 * `GET /v1/membership/checkout/pending`. The backend — not browser storage — is
 * the source of truth for an unfinished paid-plan checkout, so it can be
 * recovered after a refresh, a closed tab, cleared data or a new device.
 */
export interface PendingCheckout {
  plan: { id: string; name: string; slug?: string | null } | null;
  billing_cycle: BillingCycle;
  amount: number;
  currency: string;
  subscription_id: string;
  invoice_id: string;
  invoice_number: string;
  /** Gateway payment reference recorded on the invoice, if any. */
  reference: string | null;
  /** Last known gateway link — a hint only; the resume re-initialises a fresh one. */
  payment_link: string | null;
}

export interface PendingCheckoutResponse {
  has_pending_checkout: boolean;
  checkout: PendingCheckout | null;
}

