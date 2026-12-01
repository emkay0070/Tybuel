'use client';

import { motion } from 'framer-motion';
import { Crown, Sparkles, ArrowRight, X } from 'lucide-react';
import Link from 'next/link';

interface UpgradeBannerProps {
  featureName: string;
  description?: string;
  onDismiss?: () => void;
  compact?: boolean;
}

export default function UpgradeBanner({ 
  featureName, 
  description = `Unlock ${featureName} and other advanced features with Pro`,
  onDismiss,
  compact = false 
}: UpgradeBannerProps) {
  if (compact) {
    return (
      <motion.div
        initial={{ opacity: 0, y: -10 }}
        animate={{ opacity: 1, y: 0 }}
        className="bg-gradient-to-r from-brand/20 to-brand-2/10 border border-brand/30 rounded-xl p-4 flex items-center gap-4"
      >
        <div className="w-10 h-10 rounded-full bg-brand/25 flex items-center justify-center shrink-0">
          <Crown className="w-5 h-5 text-brand" />
        </div>
        <div className="flex-1 min-w-0">
          <p className="font-semibold text-ink text-sm">
            {featureName} is a Pro feature
          </p>
          <p className="text-xs text-ink-soft truncate">
            Upgrade to unlock advanced features
          </p>
        </div>
        <Link
          href="/specialist-portal/plans"
          className="px-4 py-2 bg-brand text-on-brand rounded-lg text-sm font-semibold hover:brightness-110 transition-all flex items-center gap-2 shrink-0"
        >
          Upgrade
          <ArrowRight className="w-4 h-4" />
        </Link>
        {onDismiss && (
          <button
            onClick={onDismiss}
            className="p-1 rounded-lg hover:bg-panel-2 text-ink-soft shrink-0 cursor-pointer"
          >
            <X className="w-4 h-4" />
          </button>
        )}
      </motion.div>
    );
  }

  return (
    <motion.div
      initial={{ opacity: 0, y: 20 }}
      animate={{ opacity: 1, y: 0 }}
      className="bg-gradient-to-br from-brand/20 to-brand-2/10 border-2 border-brand/30 rounded-2xl p-6 space-y-4"
    >
      <div className="flex items-start justify-between">
        <div className="flex items-center gap-4">
          <div className="w-14 h-14 rounded-full bg-brand/25 flex items-center justify-center shrink-0">
            <Sparkles className="w-7 h-7 text-brand" />
          </div>
          <div>
            <h3 className="text-xl font-bold text-ink">
              Unlock {featureName}
            </h3>
            <p className="text-ink-soft">
              {description}
            </p>
          </div>
        </div>
        {onDismiss && (
          <button
            onClick={onDismiss}
            className="p-2 rounded-lg hover:bg-panel-2 text-ink-soft cursor-pointer"
          >
            <X className="w-5 h-5" />
          </button>
        )}
      </div>

      <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
        <div className="bg-panel-2/60 rounded-xl p-3 text-center">
          <Crown className="w-5 h-5 text-accent-gold mx-auto mb-1" />
          <p className="text-xs font-medium text-ink">Career</p>
        </div>
        <div className="bg-panel-2/60 rounded-xl p-3 text-center">
          <Crown className="w-5 h-5 text-accent-gold mx-auto mb-1" />
          <p className="text-xs font-medium text-ink">Intelligence</p>
        </div>
        <div className="bg-panel-2/60 rounded-xl p-3 text-center">
          <Crown className="w-5 h-5 text-accent-gold mx-auto mb-1" />
          <p className="text-xs font-medium text-ink">Finance</p>
        </div>
        <div className="bg-panel-2/60 rounded-xl p-3 text-center">
          <Crown className="w-5 h-5 text-accent-gold mx-auto mb-1" />
          <p className="text-xs font-medium text-ink">Journey</p>
        </div>
      </div>

      <div className="flex items-center gap-3">
        <Link
          href="/specialist-portal/plans"
          className="flex-1 py-3 bg-gradient-to-r from-brand to-brand-2 text-on-brand rounded-xl font-semibold hover:opacity-90 transition-opacity flex items-center justify-center gap-2"
        >
          Upgrade to Pro
          <ArrowRight className="w-4 h-4" />
        </Link>
        <Link
          href="/specialist-portal/plans"
          className="px-4 py-3 border border-edge-soft rounded-xl font-semibold text-ink hover:bg-panel-2 transition-colors"
        >
          View Plans
        </Link>
      </div>
    </motion.div>
  );
}
