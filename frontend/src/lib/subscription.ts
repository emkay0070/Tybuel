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
  usage: unknown;
  status: SubscriptionStatusPayload;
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
