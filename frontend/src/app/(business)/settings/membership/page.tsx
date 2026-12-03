'use client';

import { useEffect, useRef, useState } from 'react';
import {
  Crown, CheckCircle2, AlertTriangle, TrendingUp,
  Calendar, Download, ChevronRight, Sparkles, Shield,
  Zap, Users, Building2, HardDrive, MessageSquare,
  ArrowUpRight, ArrowDownRight, Clock, CreditCard, Star, Gift,
  RefreshCw, Lock, ExternalLink, XCircle
} from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { motion, AnimatePresence } from 'framer-motion';
import DashboardLayout from '@/components/DashboardLayout';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { useRole } from '@/contexts/RoleContext';
import { usePlanFeatures } from '@/hooks/usePlanFeatures';
import {
  useMembership,
  useStartTrial,
  useSubscriptionCheckout,
  useCheckoutVerification,
  usePendingCheckout,
  useResumeCheckout,
  readPendingCheckout,
  type CheckoutInput,
} from '@/hooks/useMembership';
import {
  formatTrialRemaining,
  type BillingCycle,
  type CheckoutError,
  type PendingCheckout,
  type SubscriptionCheckoutSession,
} from '@/lib/subscription';

// ─── Types ────────────────────────────────────────────────────────────────────

interface Plan {
  id: string;
  name: string;
  slug: string;
  description: string;
  monthly_price: number;
  yearly_price: number;
  features: string[];
  staff_limit: number;
  branches_limit: number;
  storage_limit_gb: number;
  support_level: string;
}

interface Subscription {
  id: string;
  provider_id: string;
  plan_id: string;
  status: string;
  billing_cycle: string;
  trial_ends_at: string | null;
  starts_at: string;
  ends_at: string | null;
  renews_at: string | null;
  cancelled_at: string | null;
  plan: Plan;
}

interface UsageMetric {
  metric: string;
  current_value: number;
  limit: number;
  remaining: number;
  percentage: number;
  is_near_limit: boolean;
  is_over_limit: boolean;
}

interface Invoice {
  id: string;
  invoice_number: string;
  status: string;
  currency: string;
  total: number;
  due_date: string | null;
  paid_at: string | null;
  created_at: string;
}

interface TimelineEvent {
  id: string;
  type: string;
  description: string;
  created_at: string;
  payload: any;
}

// ─── Helpers ──────────────────────────────────────────────────────────────────

const planIcons: Record<string, any> = {
  'free-trial': Gift,
  starter:      Zap,
  professional: Star,
  premium:      Crown,
  enterprise:   Building2,
};

const planColors: Record<string, string> = {
  'free-trial': 'from-emerald-400 to-teal-500',
  starter:      'from-slate-400 to-slate-500',
  professional: 'from-blue-400 to-indigo-500',
  premium:      'from-brand to-brand-2',
  enterprise:   'from-violet-400 to-purple-500',
};

function formatCurrency(amount: number, currency: string = 'UGX'): string {
  return new Intl.NumberFormat('en-UG', {
    style: 'currency',
    currency: currency,
    minimumFractionDigits: 0,
    maximumFractionDigits: 0,
  }).format(amount);
}

function formatDate(dateString: string): string {
  return new Date(dateString).toLocaleDateString('en-UG', {
    month: 'short',
    day: 'numeric',
    year: 'numeric',
  });
}

function getDaysUntil(dateString: string): number {
  const date = new Date(dateString);
  const now = new Date();
  const diff = date.getTime() - now.getTime();
  return Math.ceil(diff / (1000 * 60 * 60 * 24));
}

// Transform old quota format to new format
function transformQuota(quota: any) {
  if (!quota) return null;
  if ('base_limit' in quota) return quota; // Already in new format
  return {
    used: quota.used,
    base_limit: quota.limit,
    addon_limit: 0,
    effective_limit: quota.limit,
    available: quota.remaining,
    is_over_limit: quota.isOverLimit,
  };
}

// Transform credits format to quota format
function transformCredits(credits: any) {
  if (!credits) return null;
  return {
    used: 0,
    base_limit: credits.available,
    addon_limit: 0,
    effective_limit: credits.available,
    available: credits.available,
    is_over_limit: false,
  };
}

// ─── Status Badge ─────────────────────────────────────────────────────────────

function StatusBadge({ status }: { status: string }) {
  const config = {
    active: { color: 'bg-emerald-500', text: 'text-emerald-400', bg: 'bg-emerald-500/10', border: 'border-emerald-500/25', label: 'Active' },
    trialing: { color: 'bg-blue-500', text: 'text-blue-400', bg: 'bg-blue-500/10', border: 'border-blue-500/25', label: 'Trial' },
    past_due: { color: 'bg-orange-500', text: 'text-orange-400', bg: 'bg-orange-500/10', border: 'border-orange-500/25', label: 'Past Due' },
    cancelled: { color: 'bg-red-500', text: 'text-red-400', bg: 'bg-red-500/10', border: 'border-red-500/25', label: 'Cancelled' },
    expired: { color: 'bg-zinc-500', text: 'text-zinc-400', bg: 'bg-zinc-500/10', border: 'border-zinc-500/25', label: 'Expired' },
  };

  const cfg = config[status as keyof typeof config] || config.active;

  return (
    <div className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-xs font-semibold ${cfg.bg} ${cfg.text} border ${cfg.border}`}>
      <div className={`w-1.5 h-1.5 rounded-full ${cfg.color}`} />
      {cfg.label}
    </div>
  );
}

// ─── Usage Card ───────────────────────────────────────────────────────────────

function UsageCard({ 
  resourceCode, 
  quota 
}: { 
  resourceCode: string;
  quota: {
    used: number;
    base_limit: number;
    addon_limit: number;
    effective_limit: number;
    available: number;
    is_over_limit: boolean;
  } | null;
}) {
  const icons: Record<string, any> = {
    STAFF_SEAT: Users,
    BRANCH: Building2,
    STORAGE_GB: HardDrive,
    SMS: MessageSquare,
  };

  const labels: Record<string, string> = {
    STAFF_SEAT: 'Staff',
    BRANCH: 'Branches',
    STORAGE_GB: 'Storage',
    SMS: 'SMS Credits',
  };

  const Icon = icons[resourceCode] || Zap;
  const label = labels[resourceCode] || resourceCode;

  if (!quota) {
    return null;
  }

  const isUnlimited = quota.effective_limit === -1;
  const isNotIncluded = quota.effective_limit === 0;
  const isWarning = !isUnlimited && !isNotIncluded && quota.available <= 1 && !quota.is_over_limit;
  const isCritical = quota.is_over_limit || (isNotIncluded && quota.used > 0);

  const percentage = isUnlimited ? 100 : isNotIncluded ? (quota.used > 0 ? 100 : 0) : (quota.used / quota.effective_limit) * 100;

  return (
    <div className={`bg-card border rounded-xl p-4 ${
      isCritical ? 'border-red-500/50' : isWarning ? 'border-amber-500/50' : 'border-border-medium'
    }`}>
      <div className="flex items-center justify-between mb-3">
        <div className="flex items-center gap-2">
          <Icon className={`w-4 h-4 ${isCritical ? 'text-red-400' : isWarning ? 'text-amber-400' : 'text-text-secondary'}`} />
          <span className="text-text-secondary text-sm font-medium">{label}</span>
        </div>
        {isCritical && (
          <AlertTriangle className="w-4 h-4 text-red-400" />
        )}
        {isUnlimited && (
          <span className="text-xs font-semibold text-[#FFD700] bg-[#FFD700]/10 px-2 py-0.5 rounded-full">∞</span>
        )}
      </div>

      <div className="flex items-end justify-between mb-2">
        <div>
          <span className={`text-2xl font-bold ${isCritical ? 'text-red-400' : isWarning ? 'text-amber-400' : 'text-text-primary'}`}>
            {isNotIncluded && quota.used === 0 ? '—' : quota.used}
          </span>
          <span className="text-text-secondary text-sm ml-1">
            {isUnlimited ? '/ ∞' : isNotIncluded ? '' : `/ ${quota.effective_limit}`}
          </span>
        </div>
        <span className={`text-xs font-medium ${isCritical ? 'text-red-400' : isWarning ? 'text-amber-400' : 'text-text-secondary'}`}>
          {isUnlimited ? 'Unlimited' : isNotIncluded ? 'Not included' : `${quota.available} remaining`}
        </span>
      </div>

      <div className="h-2 bg-surface rounded-full overflow-hidden">
        <div
          className={`h-full rounded-full transition-all ${
            isUnlimited
              ? 'bg-gradient-to-r from-[#FFD700]/30 to-[#C9A227]/30'
              : isNotIncluded
                ? (isCritical ? 'bg-red-500' : 'bg-surface')
                : isCritical ? 'bg-red-500' : isWarning ? 'bg-amber-500' : 'bg-gradient-to-r from-[#FFD700] to-[#C9A227]'
          }`}
          style={{ width: `${Math.min(percentage, 100)}%` }}
        />
      </div>
    </div>
  );
}


// ─── Feature List ─────────────────────────────────────────────────────────────

function FeatureList({ features }: { features: string[] | string | null | undefined }) {
  const featuresArray = Array.isArray(features) ? features : [];
  return (
    <div className="space-y-2">
      {featuresArray.map((feature, i) => (
        <div key={i} className="flex items-start gap-3">
          <CheckCircle2 className="w-5 h-5 text-[#FFD700] flex-shrink-0 mt-0.5" />
          <span className="text-text-primary text-sm">{feature}</span>
        </div>
      ))}
    </div>
  );
}

// ─── Invoice Row ───────────────────────────────────────────────────────────────

function InvoiceRow({ invoice }: { invoice: Invoice }) {
  const statusConfig = {
    paid: { color: 'text-emerald-400', bg: 'bg-emerald-500/10', label: 'Paid' },
    pending: { color: 'text-amber-400', bg: 'bg-amber-500/10', label: 'Pending' },
    failed: { color: 'text-red-400', bg: 'bg-red-500/10', label: 'Failed' },
    cancelled: { color: 'text-zinc-400', bg: 'bg-zinc-500/10', label: 'Cancelled' },
  };

  const cfg = statusConfig[invoice.status as keyof typeof statusConfig] || statusConfig.pending;

  return (
    <div className="bg-card border border-border-medium rounded-xl p-4 flex items-center justify-between hover:border-border-light transition-colors">
      <div className="flex items-center gap-4">
        <div className={`w-10 h-10 rounded-lg ${cfg.bg} flex items-center justify-center`}>
          <CreditCard className={`w-5 h-5 ${cfg.color}`} />
        </div>
        <div>
          <p className="text-text-primary font-medium">{invoice.invoice_number}</p>
          <p className="text-text-secondary text-xs">{formatDate(invoice.created_at)}</p>
        </div>
      </div>

      <div className="flex items-center gap-6">
        <div className="text-right">
          <p className="text-text-primary font-semibold">{formatCurrency(invoice.total, invoice.currency)}</p>
          <span className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-medium ${cfg.bg} ${cfg.color}`}>
            {cfg.label}
          </span>
        </div>
        <button className="p-2 hover:bg-surface rounded-lg transition-colors text-text-secondary hover:text-text-primary">
          <Download className="w-4 h-4" />
        </button>
      </div>
    </div>
  );
}

// ─── Timeline Event ───────────────────────────────────────────────────────────

function TimelineEvent({ event }: { event: TimelineEvent }) {
  const icons: Record<string, any> = {
    subscription_created: Crown,
    subscription_updated: Sparkles,
    subscription_cancelled: AlertTriangle,
    payment_succeeded: CheckCircle2,
    payment_failed: AlertTriangle,
    invoice_created: CreditCard,
    trial_started: Zap,
    trial_ended: Clock,
  };

  const Icon = icons[event.type] || Sparkles;

  return (
    <div className="flex gap-4">
      <div className="flex flex-col items-center">
        <div className="w-8 h-8 rounded-full bg-[#FFD700]/10 border border-[#FFD700]/25 flex items-center justify-center">
          <Icon className="w-4 h-4 text-[#FFD700]" />
        </div>
        <div className="w-px h-full bg-border-light mt-2" />
      </div>
      <div className="flex-1 pb-6">
        <p className="text-text-primary text-sm font-medium mb-1">{event.description}</p>
        <p className="text-text-secondary text-xs">{formatDate(event.created_at)}</p>
      </div>
    </div>
  );
}

// ─── Plan Comparison Card ─────────────────────────────────────────────────────

function PlanCard({
  plan,
  isCurrent,
  onSelect,
  disabled = false,
  isStarting = false,
  actionLabel,
}: {
  plan: Plan;
  isCurrent: boolean;
  onSelect: () => void;
  disabled?: boolean;
  isStarting?: boolean;
  actionLabel?: string;
}) {
  const key = plan.slug || plan.name.toLowerCase();
  const Icon = planIcons[key] || Star;
  const gradient = planColors[key] || 'from-white/20 to-white/10';
  const isPopular = key === 'professional' || key === 'premium';

  return (
    <motion.div
      whileHover={{ y: -4 }}
      className={`relative bg-card border rounded-2xl p-6 ${
        isCurrent ? 'border-[#FFD700] shadow-lg shadow-[#FFD700]/10' : 'border-border-medium'
      }`}
    >
      {isCurrent && (
        <div className="absolute -top-3 left-1/2 -translate-x-1/2 bg-gradient-to-r from-[#FFD700] to-[#C9A227] text-black px-3 py-1 rounded-full text-xs font-bold">
          Current Plan
        </div>
      )}
      {isPopular && !isCurrent && (
        <div className="absolute -top-2.5 left-4 bg-gradient-to-r from-[#FFD700] to-[#C9A227] text-black px-2.5 py-0.5 rounded-full text-[10px] font-bold flex items-center gap-1">
          <Star className="w-2.5 h-2.5" /> Popular
        </div>
      )}

      {/* Icon */}
      <div className={`w-12 h-12 rounded-xl bg-gradient-to-br ${gradient} flex items-center justify-center mb-4 mx-auto`}>
        <Icon className="w-6 h-6 text-white" />
      </div>

      <div className="text-center mb-6">
        <h3 className="text-text-primary text-xl font-bold mb-2">{plan.name}</h3>
        <div className="flex items-baseline justify-center gap-1">
          <span className="text-3xl font-bold text-text-primary">{formatCurrency(plan.monthly_price)}</span>
          <span className="text-text-secondary text-sm">/month</span>
        </div>
        {plan.yearly_price && (
          <p className="text-text-secondary text-xs mt-1">{formatCurrency(plan.yearly_price)}/year billed annually</p>
        )}
      </div>

      <div className="space-y-3 mb-6">
        <div className="flex items-center justify-between text-sm">
          <span className="text-text-secondary">Staff</span>
          <span className="text-text-primary font-medium">{plan.staff_limit === null || plan.staff_limit === -1 ? 'Unlimited' : plan.staff_limit}</span>
        </div>
        <div className="flex items-center justify-between text-sm">
          <span className="text-text-secondary">Branches</span>
          <span className="text-text-primary font-medium">{plan.branches_limit === null || plan.branches_limit === -1 ? 'Unlimited' : plan.branches_limit}</span>
        </div>
        {plan.storage_limit_gb !== undefined && plan.storage_limit_gb !== null && (
          <div className="flex items-center justify-between text-sm">
            <span className="text-text-secondary">Storage</span>
            <span className="text-text-primary font-medium">{plan.storage_limit_gb === null || plan.storage_limit_gb === -1 ? 'Unlimited' : `${plan.storage_limit_gb} GB`}</span>
          </div>
        )}
        {plan.support_level && (
          <div className="flex items-center justify-between text-sm">
            <span className="text-text-secondary">Support</span>
            <span className="text-text-primary font-medium capitalize">{plan.support_level}</span>
          </div>
        )}
      </div>

      {plan.features && plan.features.length > 0 && (
        <div className="mb-6">
          <FeatureList features={plan.features} />
        </div>
      )}

      <button
        onClick={onSelect}
        disabled={isCurrent || disabled || isStarting}
        className={`w-full py-3 rounded-xl font-semibold transition-all flex items-center justify-center gap-2 ${
          isCurrent || disabled || isStarting
            ? 'bg-surface text-text-secondary cursor-not-allowed border border-border-medium'
            : 'bg-gradient-to-r from-[#FFD700] to-[#C9A227] text-black hover:opacity-90'
        }`}
      >
        {isStarting && <RefreshCw className="w-4 h-4 animate-spin" />}
        {isCurrent ? 'Current Plan' : isStarting ? 'Starting...' : actionLabel || 'Select Plan'}
      </button>
    </motion.div>
  );
}

// ─── Pending Checkout Banner (backend-backed recovery) ────────────────────────

function PendingCheckoutBanner({
  checkout,
  isResuming,
  error,
  onContinue,
}: {
  checkout: PendingCheckout;
  isResuming: boolean;
  error: CheckoutError | null;
  onContinue: () => void;
}) {
  const planName = checkout.plan?.name ?? 'your selected plan';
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
          <button
            onClick={onContinue}
            disabled={isResuming}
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

// ─── Main Page ─────────────────────────────────────────────────────────────────

export default function MembershipPage() {
  const { providerId, providerTypeContext, user, isLoading: isRoleLoading } = useRole();
  const queryClient = useQueryClient();
  const [showUpgradeModal, setShowUpgradeModal] = useState(false);

  // Use the new capability system
  const { capabilities, loading: capabilitiesLoading, can, getQuota, getCredits, refresh } = usePlanFeatures(providerId);

  // Organization-scoped subscription + canonical trial status. Eligibility and
  // trial consumption come from GET /v1/membership — never inferred client-side.
  const {
    subscription,
    experience,
    isLoading: subscriptionLoading,
    isError: subscriptionError,
    refetch: refetchMembership,
  } = useMembership(providerId);

  // One-time trial activation (POST /v1/membership/start-trial).
  const trial = useStartTrial(providerId, { onActivated: refresh });

  // Backend-backed recovery of an unfinished paid-plan checkout (Phase 5): the
  // backend, not `sessionStorage`, is the source of truth for "continue payment".
  const { pendingCheckout } = usePendingCheckout(providerId);
  const resume = useResumeCheckout();
  const checkout = useSubscriptionCheckout();
  const verification = useCheckoutVerification();
  const [sessionCheckout] = useState<SubscriptionCheckoutSession | null>(() => readPendingCheckout());

  // Recover a payment the buyer may have completed before returning: verify the
  // known reference server-side once. A confirmed payment flips the membership
  // queries; otherwise the "Continue payment" surface is shown.
  const verifyCheckout = verification.verify;
  const verifiedReference = useRef<string | null>(null);
  const recoverableReference = pendingCheckout?.reference ?? sessionCheckout?.reference ?? null;

  useEffect(() => {
    if (!recoverableReference || verifiedReference.current === recoverableReference) return;
    verifiedReference.current = recoverableReference;
    verifyCheckout(recoverableReference);
  }, [recoverableReference, verifyCheckout]);

  // Hand the buyer off to the gateway once a checkout (or resume) link is ready.
  const checkoutSession = checkout.session;
  const handoffToGateway = checkout.handoff;
  useEffect(() => {
    if (checkoutSession?.paymentLink) {
      handoffToGateway();
    }
  }, [checkoutSession, handoffToGateway]);

  const handleContinuePayment = () => {
    if (!pendingCheckout) return;
    resume.resume({
      invoiceId: pendingCheckout.invoice_id,
      email: user?.email ?? '',
      customerName: user?.name ?? 'Account owner',
      customerPhone: user?.phone ?? undefined,
    });
  };

  const startPaidCheckout = (plan: Plan) => {
    checkout.startCheckout({
      planId: plan.id,
      planName: plan.name,
      billingCycle: 'monthly',
      email: user?.email ?? '',
      customerName: user?.name ?? undefined,
      customerPhone: user?.phone ?? undefined,
    });
  };

  const hasSubscription = !!subscription;

  // Fetch invoices (only if subscription exists)
  const { data: invoicesData } = useQuery({
    queryKey: ['membership-invoices', providerId],
    queryFn: () => apiClient.getMembershipInvoices(),
    enabled: !!providerId && hasSubscription,
    retry: false,
  });

  // Fetch timeline (only if subscription exists)
  const { data: timelineData } = useQuery({
    queryKey: ['membership-timeline', providerId],
    queryFn: () => apiClient.getMembershipTimeline(),
    enabled: !!providerId && hasSubscription,
    retry: false,
  });

  // Fetch all plans for the server-resolved Provider Type. Never guess a
  // fallback type when the authenticated context is unresolved.
  const providerType = providerTypeContext?.provider_type ?? null;

  const { data: plansData } = useQuery({
    queryKey: ['plans', providerType],
    queryFn: () => {
      if (!providerType) {
        throw new Error('Provider type is not available in the current context.');
      }
      return apiClient.getMembershipPlans(providerType);
    },
    enabled: !!providerType,
  });

  // Change plan mutation
  const changePlanMutation = useMutation({
    mutationFn: (planId: string) => apiClient.changeMembershipPlan(planId),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['membership'] });
      refresh(); // Refresh capabilities
      setShowUpgradeModal(false);
    },
  });

  const invoices = invoicesData?.invoices || [];
  const timeline = timelineData?.timeline || [];
  const plans = plansData?.plans || [];

  if (isRoleLoading || subscriptionLoading) {
    return (
      <DashboardLayout>
        <div className="flex items-center justify-center h-64">
          <div className="text-ink-soft">Loading membership information...</div>
        </div>
      </DashboardLayout>
    );
  }

  // Subscription information could not be loaded (network / auth / missing
  // context). Never fall back to a trial offer here — an Organization whose
  // eligibility is unknown must not be shown an activation it may not be
  // entitled to.
  if (!subscription && (subscriptionError || experience.state === 'unavailable')) {
    return (
      <DashboardLayout>
        <div className="max-w-3xl mx-auto">
          <div className="bg-panel border border-edge rounded-2xl p-8 text-center">
            <AlertTriangle className="w-14 h-14 text-amber-400 mx-auto mb-4" />
            <h2 className="text-ink text-2xl font-bold mb-2">Subscription information unavailable</h2>
            <p className="text-ink-soft mb-6">
              We could not load your subscription details right now. Your business data is safe.
              Please try again.
            </p>
            <button
              onClick={() => refetchMembership()}
              className="inline-flex items-center gap-2 px-4 py-2 bg-gradient-to-r from-brand to-brand-2 text-on-brand rounded-xl text-sm font-semibold hover:opacity-90 transition-opacity"
            >
              <RefreshCw className="w-4 h-4" />
              Try again
            </button>
          </div>
        </div>
      </DashboardLayout>
    );
  }

  if (!subscription) {
    // Only the server-confirmed `trial_eligible` state may offer activation.
    const canStartTrial = experience.state === 'trial_eligible';
    const trialConsumed = experience.state === 'trial_consumed';

    return (
      <DashboardLayout>
        <div className="max-w-7xl mx-auto space-y-6">
          {trial.error && (
            <div className="bg-red-500/10 border border-red-500/25 rounded-xl p-4 flex items-start gap-3">
              <AlertTriangle className="w-5 h-5 text-red-400 flex-shrink-0 mt-0.5" />
              <div>
                <p className="text-red-400 text-sm font-semibold">We couldn&apos;t start your trial</p>
                <p className="text-ink-soft text-sm mt-0.5">{trial.error.message}</p>
              </div>
            </div>
          )}

          {checkout.error && (
            <div className="bg-red-500/10 border border-red-500/25 rounded-xl p-4 flex items-start gap-3">
              <AlertTriangle className="w-5 h-5 text-red-400 flex-shrink-0 mt-0.5" />
              <div>
                <p className="text-red-400 text-sm font-semibold">We couldn&apos;t start the checkout</p>
                <p className="text-ink-soft text-sm mt-0.5">{checkout.error.message}</p>
              </div>
            </div>
          )}

          {/* Backend-backed recovery: an unfinished checkout is offered as
              "Continue payment" instead of a fresh checkout. */}
          {pendingCheckout && (
            <PendingCheckoutBanner
              checkout={pendingCheckout}
              isResuming={resume.isResuming}
              error={resume.error}
              onContinue={handleContinuePayment}
            />
          )}

          {(verification.state === 'verifying' || verification.state === 'pending') && (
            <div className="bg-blue-500/10 border border-blue-500/25 rounded-xl p-4 flex items-center gap-3">
              <RefreshCw className="w-5 h-5 text-blue-400 flex-shrink-0 animate-spin" />
              <p className="text-ink-soft text-sm">
                {verification.message ?? 'Confirming your payment…'}
              </p>
            </div>
          )}

          <div className="bg-panel border border-edge rounded-2xl p-8 text-center">
            {canStartTrial ? (
              <>
                <Crown className="w-16 h-16 text-brand mx-auto mb-4" />
                <h2 className="text-ink text-2xl font-bold mb-2">Start your 30-day free trial</h2>
                <p className="text-ink-soft mb-2">
                  Pick the plan that fits your business. Each organisation can use the trial once.
                </p>
                <p className="text-ink-soft text-sm mb-6">
                  No credit card required. You can move to a paid subscription any time before the trial ends.
                </p>
              </>
            ) : (
              <>
                <Lock className="w-16 h-16 text-ink-soft mx-auto mb-4" />
                <h2 className="text-ink text-2xl font-bold mb-2">
                  {trialConsumed
                    ? 'Your free trial has already been used'
                    : 'Trial eligibility unavailable'}
                </h2>
                <p className="text-ink-soft mb-6 max-w-2xl mx-auto">
                  {trialConsumed
                    ? 'This organisation has already used its one-time 30-day free trial. A paid subscription is required to keep subscription-dependent features active. Your business data is preserved.'
                    : 'We could not confirm this organisation\u2019s trial eligibility. Please contact support to continue.'}
                </p>
              </>
            )}

            <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
              {plans.map((plan: Plan) => {
                // A fresh paid checkout would create a duplicate record while an
                // existing checkout is unfinished — continue that instead.
                const paidBlocked = !canStartTrial && !!pendingCheckout;
                return (
                  <PlanCard
                    key={plan.id}
                    plan={plan}
                    isCurrent={false}
                    disabled={paidBlocked}
                    isStarting={
                      canStartTrial
                        ? trial.pendingPlanId === plan.id
                        : checkout.pendingPlanId === plan.id
                    }
                    actionLabel={
                      canStartTrial ? 'Start Free Trial' : paidBlocked ? 'Pending payment' : 'Choose Plan'
                    }
                    onSelect={() => {
                      if (canStartTrial) {
                        trial.startTrial(plan.id);
                        return;
                      }
                      if (paidBlocked) return;
                      startPaidCheckout(plan);
                    }}
                  />
                );
              })}
            </div>
          </div>
        </div>
      </DashboardLayout>
    );
  }

  const daysUntilRenewal = subscription.renews_at ? getDaysUntil(subscription.renews_at) : 0;
  // Canonical trial state (never derived from the raw row status alone).
  const isTrial = experience.state === 'trialing';
  const isTrialExpired = experience.state === 'trial_expired';
  const isExpired = isTrialExpired || experience.state === 'expired';
  const trialEndsAt = experience.trialEndsAt ?? subscription.trial_ends_at;
  const displayStatus = isTrialExpired || experience.state === 'expired' ? 'expired' : subscription.status;

  return (
    <DashboardLayout>
      <div className="max-w-7xl mx-auto space-y-8">

        {/* Backend-backed recovery of an unfinished checkout (e.g. an expired
            subscription that was being replaced by a paid plan). */}
        {pendingCheckout && (
          <PendingCheckoutBanner
            checkout={pendingCheckout}
            isResuming={resume.isResuming}
            error={resume.error}
            onContinue={handleContinuePayment}
          />
        )}

        {/* ── Trial Activated Confirmation ─────────────────────────────────── */}
        {trial.feedback && (
          <div className="bg-emerald-500/10 border border-emerald-500/30 rounded-2xl p-4 flex items-start gap-3">
            <CheckCircle2 className="w-5 h-5 text-emerald-400 flex-shrink-0 mt-0.5" />
            <div>
              <p className="text-emerald-400 text-sm font-semibold">
                {trial.feedback.kind === 'already_active' ? 'Trial already active' : 'Trial activated'}
              </p>
              <p className="text-ink-soft text-sm mt-0.5">{trial.feedback.message}</p>
            </div>
          </div>
        )}

        {/* ── Expired Trial / Subscription Banner ───────────────────────────── */}
        {isExpired && (
          <div className="bg-amber-500/10 border border-amber-500/30 rounded-2xl p-6">
            <div className="flex items-start gap-3">
              <AlertTriangle className="w-6 h-6 text-amber-400 flex-shrink-0 mt-0.5" />
              <div>
                <h2 className="text-ink text-lg font-bold mb-1">
                  {isTrialExpired ? 'Your free trial has ended' : 'Your subscription has ended'}
                </h2>
                <p className="text-ink-soft text-sm">
                  {isTrialExpired
                    ? `The 30-day free trial${trialEndsAt ? ` ended on ${formatDate(trialEndsAt)}` : ' has ended'}.`
                    : 'Your subscription is no longer active.'}{' '}
                  Subscription-dependent features are paused until a paid subscription is active.
                  Your business data has been preserved.
                </p>
                <p className="text-ink-soft text-sm mt-2">
                  Next step: choose a paid plan below to restore full access. No payment has been
                  taken and online payment is not available yet.
                </p>
              </div>
            </div>
          </div>
        )}

        {/* ── Trial Approaching Expiry Banner ───────────────────────────────── */}
        {experience.isApproachingExpiry && (
          <div className="bg-amber-500/10 border border-amber-500/30 rounded-2xl p-6">
            <div className="flex items-start gap-3">
              <Clock className="w-6 h-6 text-amber-400 flex-shrink-0 mt-0.5" />
              <div>
                <h2 className="text-ink text-lg font-bold mb-1">
                  Your trial ends in {formatTrialRemaining(experience.trialDaysRemaining)}
                </h2>
                <p className="text-ink-soft text-sm">
                  When the trial ends, subscription-dependent features pause until a paid
                  subscription is active. Your business data is preserved.
                </p>
              </div>
            </div>
          </div>
        )}

        {/* ── Hero Section ─────────────────────────────────────────────────── */}
        <div className="bg-gradient-to-br from-brand/10 via-brand/5 to-transparent border border-brand/25 rounded-2xl p-8">
          <div className="flex items-start justify-between mb-6">
            <div>
              <div className="flex items-center gap-3 mb-2">
                <Crown className="w-6 h-6 text-brand" />
                <h1 className="text-ink text-2xl font-bold">Your Workspace</h1>
              </div>
              <p className="text-ink-soft">
                {isTrialExpired
                  ? 'Your free trial has ended'
                  : isTrial
                    ? 'Free trial in progress'
                    : 'Everything is running smoothly'}
              </p>
            </div>
            <StatusBadge status={displayStatus} />
          </div>

          <div className="grid grid-cols-1 md:grid-cols-3 gap-6 mb-6">
            <div>
              <p className="text-ink-soft text-sm mb-1">Plan</p>
              <p className="text-ink text-xl font-bold">{subscription.plan.name}</p>
            </div>
            <div>
              <p className="text-ink-soft text-sm mb-1">Billing Cycle</p>
              <p className="text-ink text-xl font-bold capitalize">{subscription.billing_cycle}</p>
            </div>
            <div>
              <p className="text-ink-soft text-sm mb-1">
                {isTrial ? 'Trial ends' : isTrialExpired ? 'Trial ended' : 'Renews in'}
              </p>
              <p className="text-ink text-xl font-bold">
                {isTrial && trialEndsAt
                  ? `${getDaysUntil(trialEndsAt)} days`
                  : !isTrial && subscription.renews_at
                  ? `${daysUntilRenewal} days`
                  : 'N/A'
                }
              </p>
            </div>
          </div>

          {/* Trial dates (Organization-scoped) */}
          {(isTrial || isTrialExpired) && (subscription.starts_at || trialEndsAt) && (
            <div className="flex flex-wrap gap-x-6 gap-y-1 text-sm mb-6">
              {subscription.starts_at && (
                <span className="text-ink-soft">
                  Trial started:{' '}
                  <span className="text-ink font-medium">{formatDate(subscription.starts_at)}</span>
                </span>
              )}
              {trialEndsAt && (
                <span className="text-ink-soft">
                  Trial {isTrialExpired ? 'ended' : 'ends'}:{' '}
                  <span className="text-ink font-medium">{formatDate(trialEndsAt)}</span>
                </span>
              )}
              {isTrial && experience.trialDaysRemaining !== null && (
                <span className="text-ink-soft">
                  Remaining:{' '}
                  <span className="text-ink font-medium">
                    {formatTrialRemaining(experience.trialDaysRemaining)}
                  </span>
                </span>
              )}
            </div>
          )}

          <div className="flex gap-3">
            <button
              onClick={() => setShowUpgradeModal(true)}
              className="flex items-center gap-2 px-4 py-2 bg-gradient-to-r from-brand to-brand-2 text-on-brand rounded-xl text-sm font-semibold hover:opacity-90 transition-opacity"
            >
              <ArrowUpRight className="w-4 h-4" />
              Upgrade Plan
            </button>
            {subscription.cancelled_at ? (
              <button className="flex items-center gap-2 px-4 py-2 bg-panel-2 text-ink rounded-xl text-sm font-medium hover:bg-panel transition-colors border border-edge">
                <ArrowDownRight className="w-4 h-4" />
                Resume Subscription
              </button>
            ) : (
              <button className="flex items-center gap-2 px-4 py-2 bg-panel-2 text-ink-soft rounded-xl text-sm font-medium hover:bg-panel hover:text-ink transition-colors border border-edge">
                Cancel
              </button>
            )}
          </div>
        </div>

        {/* ── Usage Cards ───────────────────────────────────────────────────── */}
        <div>
          <h2 className="text-ink text-lg font-semibold mb-4 flex items-center gap-2">
            <TrendingUp className="w-5 h-5 text-brand" />
            Usage Overview
          </h2>
          <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
            <UsageCard resourceCode="STAFF_SEAT" quota={transformQuota(getQuota('STAFF_SEAT'))} />
            <UsageCard resourceCode="BRANCH" quota={transformQuota(getQuota('BRANCH'))} />
            <UsageCard resourceCode="STORAGE_GB" quota={transformQuota(getQuota('STORAGE_GB'))} />
            <UsageCard resourceCode="SMS" quota={transformCredits(getCredits('SMS'))} />
          </div>
        </div>

        {/* ── Membership Benefits ─────────────────────────────────────────────── */}
        <div>
          <h2 className="text-ink text-lg font-semibold mb-4 flex items-center gap-2">
            <Sparkles className="w-5 h-5 text-brand" />
            Included Features
          </h2>
          <div className="bg-panel border border-edge rounded-2xl p-6">
            {subscription.plan.features && subscription.plan.features.length > 0 ? (
              <FeatureList features={subscription.plan.features} />
            ) : (
              <p className="text-ink-soft text-sm">No features listed for this plan</p>
            )}
          </div>
        </div>

        {/* ── Billing Timeline ───────────────────────────────────────────────── */}
        <div>
          <h2 className="text-ink text-lg font-semibold mb-4 flex items-center gap-2">
            <Clock className="w-5 h-5 text-brand" />
            Account History
          </h2>
          <div className="bg-panel border border-edge rounded-2xl p-6">
            {timeline.length > 0 ? (
              <div className="max-h-64 overflow-y-auto">
                {timeline.map((event: TimelineEvent) => (
                  <TimelineEvent key={event.id} event={event} />
                ))}
              </div>
            ) : (
              <p className="text-ink-soft text-sm">No history available</p>
            )}
          </div>
        </div>

        {/* ── Invoices ───────────────────────────────────────────────────────── */}
        <div>
          <h2 className="text-ink text-lg font-semibold mb-4 flex items-center gap-2">
            <CreditCard className="w-5 h-5 text-brand" />
            Invoices
          </h2>
          <div className="space-y-3">
            {invoices.length > 0 ? (
              invoices.map((invoice: Invoice) => (
                <InvoiceRow key={invoice.id} invoice={invoice} />
              ))
            ) : (
              <div className="bg-panel border border-edge rounded-2xl p-8 text-center">
                <CreditCard className="w-12 h-12 text-ink-soft/30 mx-auto mb-3" />
                <p className="text-ink-soft text-sm">No invoices yet</p>
              </div>
            )}
          </div>
        </div>

      </div>

      {/* ── Upgrade Modal ───────────────────────────────────────────────────── */}
      <AnimatePresence>
        {showUpgradeModal && (
          <>
            <motion.div
              initial={{ opacity: 0 }}
              animate={{ opacity: 1 }}
              exit={{ opacity: 0 }}
              onClick={() => setShowUpgradeModal(false)}
              className="fixed inset-0 bg-[var(--overlay)] backdrop-blur-sm z-40"
            />
            <motion.div
              initial={{ opacity: 0, scale: 0.95 }}
              animate={{ opacity: 1, scale: 1 }}
              exit={{ opacity: 0, scale: 0.95 }}
              className="fixed inset-4 md:inset-auto md:top-1/2 md:left-1/2 md:-translate-x-1/2 md:-translate-y-1/2 md:max-w-6xl md:w-full bg-panel border border-edge rounded-2xl z-50 shadow-2xl overflow-hidden"
            >
              <div className="p-6 border-b border-edge flex items-center justify-between">
                <div>
                  <h2 className="text-ink text-xl font-bold">Choose Your Workspace</h2>
                  <p className="text-ink-soft text-sm">Select the plan that fits your business</p>
                </div>
                <button
                  onClick={() => setShowUpgradeModal(false)}
                  className="p-2 hover:bg-panel-2 rounded-lg transition-colors text-ink-soft hover:text-ink"
                >
                  <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M6 18L18 6M6 6l12 12" />
                  </svg>
                </button>
              </div>

              <div className="p-6 grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4 max-h-[60vh] overflow-y-auto">
                {plans.map((plan: Plan) => (
                  <PlanCard
                    key={plan.id}
                    plan={plan}
                    isCurrent={plan.id === subscription.plan_id}
                    onSelect={() => changePlanMutation.mutate(plan.id)}
                  />
                ))}
              </div>
            </motion.div>
          </>
        )}
      </AnimatePresence>
    </DashboardLayout>
  );
}
