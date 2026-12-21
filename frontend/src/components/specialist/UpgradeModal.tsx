'use client';

import { motion, AnimatePresence } from 'framer-motion';
import {
  Sparkles,
  Check,
  X,
  ArrowRight,
  LayoutDashboard,
  Calendar,
  CalendarClock,
  User,
  Scissors,
  Users,
  Briefcase,
  DollarSign,
  Settings,
  Shield,
  Clock,
} from 'lucide-react';
import Link from 'next/link';

interface UpgradeModalProps {
  isOpen: boolean;
  onClose: () => void;
  featureName?: string;
}

// Pro-only capabilities — mirrors the specialist-pro entitlements
// (SPECIALIST_CAREER / SPECIALIST_FINANCE / SPECIALIST_JOURNEY).
const proFeatures = [
  { icon: Briefcase, name: 'Career', description: 'Career tracking & milestones' },
  // CE-1: Intelligence hidden until its backend ships (foundation preserved).
  { icon: DollarSign, name: 'Finance', description: 'Revenue tracking & reports' },
  { icon: Clock, name: 'Journey', description: 'Growth goals & achievements' },
];

// Everything the Starter package already includes — mirrors the
// specialist-starter entitlements (SPECIALIST_WORKSPACE … SPECIALIST_VERIFICATION).
const starterFeatures = [
  { icon: LayoutDashboard, name: 'Workspace', description: 'Professional dashboard' },
  { icon: Calendar, name: 'Calendar', description: 'Schedule management' },
  { icon: CalendarClock, name: 'Appointments', description: 'Booking management' },
  { icon: User, name: 'Profile', description: 'Public profile' },
  { icon: Scissors, name: 'Craft', description: 'Services & expertise' },
  { icon: Users, name: 'Clients', description: 'Customer management' },
  { icon: Settings, name: 'Settings', description: 'Account settings' },
  { icon: Shield, name: 'Verification', description: 'Professional verification' },
];

/**
 * CE-5 — honest specialist upgrade prompt.
 *
 * Prices, billing cycles and checkout live exclusively on the plans page,
 * which renders the live catalogue (the same data checkout charges). This
 * modal no longer advertises an unreleased price, a retired Free tier, or a
 * simulated checkout: it states what Pro unlocks and routes to the
 * authoritative plans page.
 */
export default function UpgradeModal({ isOpen, onClose, featureName }: UpgradeModalProps) {
  if (!isOpen) return null;

  return (
    <AnimatePresence>
      {isOpen && (
        <>
          {/* Backdrop */}
          <motion.div
            initial={{ opacity: 0 }}
            animate={{ opacity: 1 }}
            exit={{ opacity: 0 }}
            onClick={onClose}
            className="fixed inset-0 bg-[var(--overlay)] backdrop-blur-sm z-50"
          />

          {/* Modal */}
          <motion.div
            initial={{ opacity: 0, scale: 0.95, y: 20 }}
            animate={{ opacity: 1, scale: 1, y: 0 }}
            exit={{ opacity: 0, scale: 0.95, y: 20 }}
            className="fixed inset-0 z-50 flex items-center justify-center p-4"
          >
            <div className="bg-panel border border-edge-soft rounded-2xl max-w-2xl w-full max-h-[90vh] overflow-y-auto">
              <div className="p-6 space-y-6">
                {/* Header */}
                <div className="flex items-start justify-between">
                  <div className="flex items-center gap-4">
                    <div className="w-14 h-14 rounded-full bg-brand/25 flex items-center justify-center">
                      <Sparkles className="w-7 h-7 text-brand-ink" />
                    </div>
                    <div>
                      <h2 className="text-2xl font-bold text-ink">Upgrade to Pro</h2>
                      <p className="text-ink-soft">
                        {featureName
                          ? `Unlock ${featureName} and the other Pro capabilities`
                          : 'Unlock all Pro capabilities'}
                      </p>
                    </div>
                  </div>
                  <button
                    onClick={onClose}
                    className="p-2 rounded-lg hover:bg-panel-2 text-ink-soft cursor-pointer"
                    aria-label="Close"
                  >
                    <X className="w-5 h-5" />
                  </button>
                </div>

                {/* Live catalogue pointer — never a hardcoded price */}
                <div className="bg-gradient-to-br from-brand/20 to-brand-2/10 border-2 border-brand/30 rounded-2xl p-5 flex flex-wrap items-center justify-between gap-3">
                  <p className="text-sm text-ink-soft">
                    Current monthly and annual pricing is shown on the plans page —
                    the same catalogue checkout charges.
                  </p>
                  <Link
                    href="/specialist-portal/plans"
                    onClick={onClose}
                    className="px-4 py-2 bg-gradient-to-r from-brand to-brand-2 text-on-brand rounded-xl text-sm font-semibold hover:opacity-90 transition-opacity flex items-center gap-2"
                  >
                    View Plans &amp; Pricing
                    <ArrowRight className="w-4 h-4" />
                  </Link>
                </div>

                {/* Pro Features */}
                <div className="space-y-3">
                  <h3 className="font-semibold text-ink">Included with Pro</h3>
                  <div className="grid grid-cols-2 gap-3">
                    {proFeatures.map((feature) => {
                      const Icon = feature.icon;
                      return (
                        <div key={feature.name} className="flex items-start gap-3 p-3 bg-panel-2 rounded-xl">
                          <div className="w-8 h-8 rounded-lg bg-brand/20 flex items-center justify-center shrink-0">
                            <Icon className="w-4 h-4 text-brand-ink" />
                          </div>
                          <div>
                            <p className="font-medium text-ink text-sm">{feature.name}</p>
                            <p className="text-xs text-ink-soft">{feature.description}</p>
                          </div>
                        </div>
                      );
                    })}
                  </div>
                </div>

                {/* Starter Features */}
                <div className="space-y-3">
                  <h3 className="font-semibold text-ink">Everything in Starter, plus:</h3>
                  <div className="grid grid-cols-2 gap-2">
                    {starterFeatures.map((feature) => (
                      <div key={feature.name} className="flex items-center gap-2 text-sm">
                        <Check className="w-4 h-4 text-brand-ink shrink-0" />
                        <span className="text-ink-soft">{feature.name}</span>
                      </div>
                    ))}
                  </div>
                </div>

                {/* Actions */}
                <div className="flex items-center gap-3">
                  <button
                    onClick={onClose}
                    className="flex-1 py-3 border border-edge-soft rounded-xl font-semibold text-ink hover:bg-panel-2 transition-colors cursor-pointer"
                  >
                    Maybe Later
                  </button>
                  <Link
                    href="/specialist-portal/plans"
                    onClick={onClose}
                    className="flex-1 py-3 bg-gradient-to-r from-brand to-brand-2 text-on-brand rounded-xl font-semibold hover:opacity-90 transition-opacity flex items-center justify-center gap-2"
                  >
                    View Plans &amp; Pricing
                    <ArrowRight className="w-4 h-4" />
                  </Link>
                </div>
              </div>
            </div>
          </motion.div>
        </>
      )}
    </AnimatePresence>
  );
}
