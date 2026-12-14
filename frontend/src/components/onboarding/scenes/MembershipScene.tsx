'use client';

import { useOnboarding } from '@/contexts/OnboardingContext';
import { useCategory } from '@/contexts/CategoryContext';
import { useQuery } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';
import { motion } from 'framer-motion';
import type { LucideIcon } from 'lucide-react';
import { Check, Star, Loader2, Zap, Building2, Crown, Gift, Sparkles, AlertCircle } from 'lucide-react';
import SceneLayout from './SceneLayout';
import { BRANCHES_HINT, TEAM_SIZE_HINT } from './BusinessProfileScene';

const planIcons: Record<string, LucideIcon> = {
  'free-trial': Gift,
  starter:      Zap,
  professional: Star,
  premium:      Crown,
  enterprise:   Building2,
};

const planColors: Record<string, string> = {
  'free-trial': 'from-emerald-500 to-teal-600',
  starter:      'from-[#8D74BD] to-[#46336E]',
  professional: 'from-[#AD61F9] to-[#7C1CF0]',
  premium:      'from-[#7C1CF0] to-[#3A0299]',
  enterprise:   'from-[#3A0299] to-[#7C1CF0]',
};

interface MembershipPlan {
  id: string;
  slug?: string;
  name: string;
  monthly_price?: number;
  yearly_price?: number;
  staff_limit?: number | null;
  branches_limit?: number | null;
  storage_limit_gb?: number | null;
  support_level?: string;
  features?: string[];
}

function formatCurrency(amount: number, currency: string = 'UGX'): string {
  return new Intl.NumberFormat('en-UG', {
    style: 'currency',
    currency: currency,
    minimumFractionDigits: 0,
    maximumFractionDigits: 0,
  }).format(amount);
}

export default function MembershipScene() {
  const { selectedPlanId, setSelectedPlanId, providerData } = useOnboarding();
  const { terminology } = useCategory();

  const { data: plansData, isLoading, error } = useQuery({
    queryKey: ['plans', providerData.providerType],
    queryFn: () => {
      if (!providerData.providerType) {
        throw new Error('Select a business category before choosing a plan.');
      }
      return apiClient.getMembershipPlans(providerData.providerType);
    },
    enabled: !!providerData.providerType,
  });

  const plans: MembershipPlan[] = plansData?.plans || [];

  // ── Advisory plan recommendation (PR-2 D5) ────────────────────────────────
  // Derived from the LIVE plan catalogue (canonical branches_limit /
  // staff_limit columns) against the stated intent from the business-profile
  // scene. Advisory only: it never pre-selects, never activates, and never
  // charges anything — the owner still picks a plan explicitly.
  const intendedBranches = BRANCHES_HINT[providerData.branches] ?? 1;
  const intendedStaff = TEAM_SIZE_HINT[providerData.teamSize] ?? 1;

  const fitsIntent = (plan: MembershipPlan) => {
    const branchFits =
      plan.branches_limit === null || plan.branches_limit === undefined ||
      plan.branches_limit === -1 || plan.branches_limit >= intendedBranches;
    const staffFits =
      plan.staff_limit === null || plan.staff_limit === undefined ||
      plan.staff_limit === -1 || plan.staff_limit >= intendedStaff;
    return branchFits && staffFits;
  };

  const recommendedPlan =
    plans
      .filter(fitsIntent)
      .sort((a, b) => (a.monthly_price ?? 0) - (b.monthly_price ?? 0))[0] ?? null;

  const selectedPlan: MembershipPlan | undefined =
    plans.find((p) => p.id === selectedPlanId);

  // Over-capacity messaging: what the SELECTED plan cannot hold, stated
  // without blocking anyone and without discarding the stated intent.
  const selectedBranchLimit = selectedPlan?.branches_limit;
  const exceedsBranches =
    selectedPlan &&
    selectedBranchLimit !== null &&
    selectedBranchLimit !== undefined &&
    selectedBranchLimit !== -1 &&
    intendedBranches > selectedBranchLimit;
  const selectedStaffLimit = selectedPlan?.staff_limit;
  const exceedsStaff =
    selectedPlan &&
    selectedStaffLimit !== null &&
    selectedStaffLimit !== undefined &&
    selectedStaffLimit !== -1 &&
    intendedStaff > selectedStaffLimit;

  return (
    <SceneLayout
      nextLabel={selectedPlanId ? 'Start My Free Trial' : 'Choose a plan to continue'}
      nextDisabled={!selectedPlanId}
      hint="No credit card required. Cancel anytime."
    >
      <div className="text-center mb-8">
        <p className="text-brand text-xs font-semibold tracking-widest uppercase mb-3 font-mono">
          Your {terminology.business.toLowerCase()} is ready
        </p>
        <h2 className="font-display text-3xl md:text-4xl font-bold text-ink mb-3">
          Choose the tools that help you grow.
        </h2>
        <p className="text-ink-soft text-base">
          Start with a 30-day free trial. Pick the plan that fits your vision.
        </p>
      </div>

      {isLoading ? (
        <div className="flex items-center justify-center py-16">
          <Loader2 className="w-8 h-8 text-brand animate-spin" />
        </div>
      ) : error ? (
        <div className="text-center py-8 text-bad">Failed to load plans</div>
      ) : plans.length === 0 ? (
        <div className="text-center py-8 text-ink-soft">No plans available</div>
      ) : (
        <>
          {recommendedPlan && (
            <div className="flex items-start gap-2.5 mb-4 rounded-2xl border border-brand/30 bg-brand/[0.07] px-4 py-3">
              <Sparkles className="w-4 h-4 text-brand flex-shrink-0 mt-0.5" />
              <p className="text-xs text-ink-soft leading-relaxed">
                <span className="font-semibold text-ink">Suggested for you: </span>
                {recommendedPlan.name} — fits {intendedBranches}{' '}
                {intendedBranches === 1 ? 'location' : 'locations'} and up to {intendedStaff}{' '}
                {intendedStaff === 1 ? 'person' : 'people'} from the live plan catalogue. It&apos;s
                advice only: nothing is activated or charged until you pick a plan and start your
                trial.
              </p>
            </div>
          )}

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 pb-6">
          {plans.map((plan: MembershipPlan, i: number) => {
            const key = plan.slug || plan.name.toLowerCase();
            const Icon = planIcons[key] || Star;
            const gradient = planColors[key] || 'from-[#7C1CF0] to-[#3A0299]';
            const isSelected = selectedPlanId === plan.id;
            const isPopular = key === 'professional' || key === 'premium';
            const isRecommended = recommendedPlan?.id === plan.id;

            return (
              <motion.button
                key={plan.id}
                type="button"
                initial={{ opacity: 0, y: 16 }}
                animate={{ opacity: 1, y: 0 }}
                transition={{ delay: i * 0.07 }}
                onClick={() => setSelectedPlanId(plan.id)}
                className={`relative text-left p-5 rounded-2xl border-2 transition-all duration-200 cursor-pointer shadow-sm ${
                  isSelected
                    ? 'border-brand bg-brand/10 shadow-xl shadow-brand/15'
                    : 'border-edge bg-panel hover:border-brand/45 hover:bg-panel-2'
                }`}
              >
                {/* Advisory recommendation badge — never auto-selected */}
                {isRecommended && (
                  <div className="absolute -top-2.5 left-4 bg-ok/90 text-white px-2.5 py-0.5 rounded-full text-[10px] font-bold flex items-center gap-1 shadow">
                    <Sparkles className="w-2.5 h-2.5" /> Recommended
                  </div>
                )}
                {/* Popular badge */}
                {isPopular && !isSelected && !isRecommended && (
                  <div className="absolute -top-2.5 left-4 bg-brand-gradient text-on-brand px-2.5 py-0.5 rounded-full text-[10px] font-bold flex items-center gap-1 shadow">
                    <Star className="w-2.5 h-2.5" /> Popular
                  </div>
                )}
                {isSelected && (
                  <motion.div
                    initial={{ scale: 0 }}
                    animate={{ scale: 1 }}
                    className="absolute top-4 right-4 w-6 h-6 rounded-full bg-brand flex items-center justify-center shadow"
                  >
                    <Check className="w-3.5 h-3.5 text-on-brand" />
                  </motion.div>
                )}

                {/* Icon */}
                <div className={`w-9 h-9 rounded-xl bg-gradient-to-br ${gradient} flex items-center justify-center mb-3 shadow-sm`}>
                  <Icon className="w-4 h-4 text-white" />
                </div>

                <h3 className="font-display text-base font-bold text-ink mb-0.5">{plan.name}</h3>
                <div className="flex items-baseline gap-1 mb-3">
                  <span className="font-display text-2xl font-bold text-ink">
                    {formatCurrency(plan.monthly_price || 0)}
                  </span>
                  <span className="text-ink-mute text-xs">/month</span>
                </div>
                {plan.yearly_price && (
                  <p className="text-ink-mute text-xs mb-3">
                    {formatCurrency(plan.yearly_price)}/year billed annually
                  </p>
                )}

                <div className="space-y-1.5">
                  <div className="flex items-center justify-between text-xs">
                    <span className="text-ink-mute">Staff</span>
                    <span className="text-ink-soft font-medium">
                      {plan.staff_limit === null || plan.staff_limit === -1 ? 'Unlimited' : plan.staff_limit}
                    </span>
                  </div>
                  <div className="flex items-center justify-between text-xs">
                    <span className="text-ink-mute">Branches</span>
                    <span className="text-ink-soft font-medium">
                      {plan.branches_limit === null || plan.branches_limit === -1 ? 'Unlimited' : plan.branches_limit}
                    </span>
                  </div>
                  {plan.storage_limit_gb !== undefined && plan.storage_limit_gb !== null && (
                    <div className="flex items-center justify-between text-xs">
                      <span className="text-ink-mute">Storage</span>
                      <span className="text-ink-soft font-medium">
                        {plan.storage_limit_gb === null || plan.storage_limit_gb === -1
                          ? 'Unlimited'
                          : `${plan.storage_limit_gb} GB`}
                      </span>
                    </div>
                  )}
                  {plan.support_level && (
                    <div className="flex items-center justify-between text-xs">
                      <span className="text-ink-mute">Support</span>
                      <span className="text-ink-soft font-medium capitalize">{plan.support_level}</span>
                    </div>
                  )}
                  {Array.isArray(plan.features) &&
                    plan.features.map((f: string, fi: number) => (
                      <div key={fi} className="flex items-center gap-1.5 text-xs text-ink-soft">
                        <Check className="w-3 h-3 text-brand flex-shrink-0" />
                        {f}
                      </div>
                    ))}
                </div>
              </motion.button>
            );
          })}
          </div>

          {(exceedsBranches || exceedsStaff) && (
            <div className="flex items-start gap-2.5 mb-6 rounded-2xl border border-amber-500/30 bg-amber-500/[0.07] px-4 py-3">
              <AlertCircle className="w-4 h-4 text-amber-500 flex-shrink-0 mt-0.5" />
              <p className="text-xs text-ink-soft leading-relaxed">
                {exceedsBranches && (
                  <>
                    <span className="font-semibold text-ink">{selectedPlan?.name}</span> includes{' '}
                    {selectedBranchLimit}{' '}
                    {selectedBranchLimit === 1 ? 'location' : 'locations'}. Your remaining{' '}
                    {intendedBranches - (selectedBranchLimit ?? 0)}{' '}
                    {intendedBranches - (selectedBranchLimit ?? 0) === 1 ? 'location stays' : 'locations stay'}{' '}
                    pending setup until you upgrade or add the EXTRA_BRANCH add-on — nothing is
                    discarded and nothing is charged automatically.{' '}
                  </>
                )}
                {exceedsStaff && (
                  <>
                    <span className="font-semibold text-ink">{selectedPlan?.name}</span> includes{' '}
                    {selectedStaffLimit} staff {selectedStaffLimit === 1 ? 'seat' : 'seats'} — extra
                    team members wait until you upgrade or add EXTRA_STAFF_SEAT capacity.
                  </>
                )}
              </p>
            </div>
          )}
        </>
      )}
    </SceneLayout>
  );
}
