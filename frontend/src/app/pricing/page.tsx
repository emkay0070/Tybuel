'use client';

import { useRouter } from 'next/navigation';
import { useQuery } from '@tanstack/react-query';
import { motion } from 'framer-motion';
import {
  AlertCircle,
  ArrowLeft,
  ArrowRight,
  Check,
  Loader2,
  Mail,
  MapPin,
  Sparkles,
  Users,
} from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { formatCurrency } from '@/lib/currency';
import { GlassCard } from '@/components/ui/glass-card';
import { GlassButton } from '@/components/ui/glass-button';
import { ThemeToggleButton } from '@/components/ui/ThemeToggleButton';
import TybuelLogo from '@/components/ui/TybuelLogo';

/**
 * Public pricing page.
 *
 * Every price, feature line and capacity number is rendered from the live
 * catalogue served by `GET /api/v1/public/plans` — the same PlanService data
 * authenticated checkout consumes. Nothing on this page may be hardcoded, so
 * the marketing surface can never drift from what the platform actually
 * charges. Storage allowances and unsupported promises (SMS, API access,
 * white-label, marketing tools) are deliberately not displayed.
 */
interface PublicPlan {
  id: string;
  name: string;
  slug?: string;
  description?: string | null;
  monthly_price?: number | string | null;
  yearly_price?: number | string | null;
  currency?: string | null;
  features?: string[] | null;
  staff_limit?: number | null;
  branches_limit?: number | null;
  support_level?: string | null;
}

const SUPPORT_LABELS: Record<string, string> = {
  email: 'Email support',
  priority: 'Priority support',
  community: 'Community support',
  dedicated: 'Dedicated support',
};

function toAmount(value: number | string | null | undefined): number {
  const numeric = typeof value === 'string' ? Number(value) : value;
  return typeof numeric === 'number' && Number.isFinite(numeric) ? numeric : 0;
}

function capacityLabel(limit: number | null | undefined, singular: string, plural: string): string {
  if (limit === null || limit === undefined) return `Unlimited ${plural}`;
  if (limit === 1) return `Up to 1 ${singular}`;
  return `Up to ${limit} ${plural}`;
}

export default function PricingPage() {
  const router = useRouter();

  const { data, isLoading, error } = useQuery({
    queryKey: ['public-plans', 'salon'],
    queryFn: () => apiClient.getPublicPlans('salon'),
    staleTime: 1000 * 60 * 5,
  });

  const plans: PublicPlan[] = data?.plans ?? [];

  return (
    <div className="min-h-screen bg-canvas text-ink font-sans relative selection:bg-brand/30 selection:text-ink transition-colors duration-300">
      {/* Ambient TYBUEL deep-violet glows (same atmosphere as the landing page) */}
      <div className="absolute inset-0 overflow-hidden pointer-events-none z-0">
        <div className="absolute w-[560px] h-[560px] bg-brand-vivid/15 rounded-full blur-[150px] -top-96 -left-48" />
        <div className="absolute w-[620px] h-[620px] bg-brand-orchid/12 rounded-full blur-[160px] top-1/3 -right-96" />
        <div className="absolute w-[480px] h-[480px] bg-brand-deep/20 rounded-full blur-[150px] -bottom-48 left-1/4" />
      </div>

      {/* Floating navigation */}
      <nav className="fixed top-4 inset-x-4 h-16 z-50 max-w-7xl mx-auto">
        <div className="w-full h-full backdrop-blur-xl bg-panel/80 border border-edge rounded-2xl px-6 flex items-center justify-between shadow-xl">
          <button
            type="button"
            onClick={() => router.push('/')}
            className="flex items-center cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--focus)] rounded-xl"
            aria-label="TYBUEL Home"
          >
            <TybuelLogo size="md" animated />
          </button>

          <div className="hidden md:flex items-center gap-8 text-sm text-ink-soft">
            <button
              onClick={() => router.push('/')}
              className="hover:text-brand-ink transition-colors duration-300 cursor-pointer font-medium flex items-center gap-1.5"
            >
              <ArrowLeft className="w-3.5 h-3.5" />
              Home
            </button>
            <span className="text-brand-ink font-medium">Pricing</span>
          </div>

          <div className="hidden md:flex items-center gap-3">
            <ThemeToggleButton />
            <GlassButton variant="ghost" size="sm" onClick={() => router.push('/login')}>
              Sign In
            </GlassButton>
            <GlassButton variant="primary" size="sm" onClick={() => router.push('/register')} className="shadow-lg shadow-brand/20">
              Get Started
            </GlassButton>
          </div>

          <div className="flex md:hidden items-center gap-2">
            <ThemeToggleButton />
            <GlassButton variant="primary" size="sm" onClick={() => router.push('/register')}>
              Get Started
            </GlassButton>
          </div>
        </div>
      </nav>

      <main className="relative z-10 max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-32 pb-24">
        {/* Hero */}
        <header className="text-center max-w-3xl mx-auto mb-14">
          <motion.div
            initial={{ opacity: 0, y: 16 }}
            animate={{ opacity: 1, y: 0 }}
            transition={{ duration: 0.5 }}
          >
            <span className="inline-flex items-center gap-2 rounded-full border border-brand/30 bg-brand/[0.07] px-4 py-1.5 text-xs font-medium text-brand-ink">
              <Sparkles className="w-3.5 h-3.5" />
              Packages &amp; Pricing
            </span>
            <h1 className="mt-5 font-display text-4xl sm:text-5xl font-bold tracking-tight text-ink">
              Simple, transparent pricing
            </h1>
            <p className="mt-4 text-base sm:text-lg text-ink-soft leading-relaxed">
              Every package below is served live from the TYBUEL catalogue — the
              same prices, features and limits that checkout charges. New
              workspaces start with a 30-day free trial.
            </p>
          </motion.div>
        </header>

        {/* Catalogue */}
        {isLoading ? (
          <div className="flex flex-col items-center justify-center py-20 gap-3">
            <Loader2 className="w-8 h-8 text-brand-ink animate-spin" />
            <p className="text-sm text-ink-soft">Loading packages…</p>
          </div>
        ) : error ? (
          <GlassCard className="max-w-xl mx-auto px-6 py-10 text-center">
            <AlertCircle className="w-8 h-8 text-bad mx-auto mb-3" />
            <h2 className="font-display text-lg font-semibold text-ink">
              Packages are temporarily unavailable
            </h2>
            <p className="mt-2 text-sm text-ink-soft">
              We could not load the live catalogue. Please refresh in a moment.
            </p>
            <GlassButton variant="secondary" size="md" onClick={() => window.location.reload()} className="mt-5">
              Reload
            </GlassButton>
          </GlassCard>
        ) : plans.length === 0 ? (
          <GlassCard className="max-w-xl mx-auto px-6 py-10 text-center">
            <p className="text-sm text-ink-soft">
              No packages are currently offered. Please check back soon.
            </p>
          </GlassCard>
        ) : (
          <div className="grid gap-6 sm:grid-cols-2 xl:grid-cols-4">
            {plans.map((plan, index) => {
              const monthly = toAmount(plan.monthly_price);
              const yearly = toAmount(plan.yearly_price);
              const currency = plan.currency || 'UGX';
              const features = Array.isArray(plan.features) ? plan.features : [];
              const support = plan.support_level ? SUPPORT_LABELS[plan.support_level] : null;

              return (
                <motion.div
                  key={plan.id}
                  initial={{ opacity: 0, y: 24 }}
                  animate={{ opacity: 1, y: 0 }}
                  transition={{ delay: index * 0.07, duration: 0.45 }}
                >
                  <GlassCard elevation={2} hoverable className="h-full p-6 flex flex-col">
                    <div>
                      <h2 className="font-display text-xl font-semibold text-ink">{plan.name}</h2>
                      {plan.description && (
                        <p className="mt-1 text-sm text-ink-soft">{plan.description}</p>
                      )}
                    </div>

                    <div className="mt-5">
                      <div className="flex items-baseline gap-1.5">
                        <span className="font-display text-3xl font-bold text-ink">
                          {monthly > 0 ? formatCurrency(monthly, currency) : 'Free'}
                        </span>
                        {monthly > 0 && <span className="text-sm text-ink-soft">/ month</span>}
                      </div>
                      {monthly > 0 && yearly > 0 && (
                        <p className="mt-1 text-xs text-ink-mute">
                          {formatCurrency(yearly, currency)} / year billed annually
                        </p>
                      )}
                    </div>

                    <div className="mt-4 flex flex-wrap gap-2">
                      <span className="inline-flex items-center gap-1.5 rounded-lg border border-edge-soft bg-panel-2/50 px-2.5 py-1 text-[11px] text-ink-soft">
                        <Users className="w-3 h-3 text-brand-ink" />
                        {capacityLabel(plan.staff_limit, 'staff member', 'staff members')}
                      </span>
                      <span className="inline-flex items-center gap-1.5 rounded-lg border border-edge-soft bg-panel-2/50 px-2.5 py-1 text-[11px] text-ink-soft">
                        <MapPin className="w-3 h-3 text-brand-ink" />
                        {capacityLabel(plan.branches_limit, 'location', 'locations')}
                      </span>
                    </div>

                    <ul className="mt-5 flex flex-col gap-2.5 text-sm text-ink-soft flex-1">
                      {features.map((feature) => (
                        <li key={feature} className="flex items-start gap-2">
                          <Check className="w-4 h-4 text-ok flex-shrink-0 mt-0.5" />
                          <span>{feature}</span>
                        </li>
                      ))}
                    </ul>

                    {support && (
                      <p className="mt-4 flex items-center gap-1.5 text-xs text-ink-mute">
                        <Mail className="w-3.5 h-3.5 text-brand-ink" />
                        {support}
                      </p>
                    )}

                    <GlassButton
                      variant="primary"
                      size="md"
                      onClick={() => router.push('/register')}
                      className="mt-6 w-full shadow-lg shadow-brand/20"
                    >
                      Get Started
                      <ArrowRight className="w-4 h-4 ml-1.5" />
                    </GlassButton>
                  </GlassCard>
                </motion.div>
              );
            })}
          </div>
        )}

        {/* Honest post-signup note */}
        <p className="mt-12 text-center text-xs text-ink-mute max-w-2xl mx-auto">
          Prices are shown in UGX and confirmed at checkout. Need more capacity
          later? Additional staff seats and locations can be added from your
          workspace settings once you are signed in — capacity add-ons are
          one-time purchases, not recurring charges.
        </p>
      </main>

      <footer className="relative z-10 border-t border-edge-soft py-8 px-4 sm:px-6 lg:px-8">
        <div className="max-w-7xl mx-auto flex flex-col sm:flex-row items-center justify-between gap-4 text-center">
          <span className="text-[11px] text-ink-mute">
            &copy; {new Date().getFullYear()} TYBUEL by EOXY STUDIO — Yo.Experience. All rights reserved.
          </span>
          <div className="flex items-center gap-4 text-[11px] text-ink-soft">
            <button onClick={() => router.push('/')} className="hover:text-brand-ink transition-colors cursor-pointer">
              Home
            </button>
            <button onClick={() => router.push('/login')} className="hover:text-brand-ink transition-colors cursor-pointer">
              Sign In
            </button>
            <button onClick={() => router.push('/register')} className="hover:text-brand-ink transition-colors cursor-pointer">
              Launch Your Business
            </button>
          </div>
        </div>
      </footer>
    </div>
  );
}
