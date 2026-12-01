'use client';

import { ReactNode } from 'react';
import { motion } from 'framer-motion';
import { ArrowLeft, ArrowRight, Loader2 } from 'lucide-react';
import { useOnboarding } from '@/contexts/OnboardingContext';

interface SceneLayoutProps {
  children: ReactNode;
  onNext?: () => void;
  onBack?: () => void;
  nextLabel?: string;
  nextDisabled?: boolean;
  hideBack?: boolean;
  loading?: boolean;
  hint?: string;
}

export default function SceneLayout({
  children,
  onNext,
  onBack,
  nextLabel = 'Continue',
  nextDisabled = false,
  hideBack = false,
  loading = false,
  hint,
}: SceneLayoutProps) {
  const { goNext, goPrev } = useOnboarding();

  const handleNext = onNext ?? goNext;
  const handleBack = onBack ?? goPrev;

  return (
    <div className="flex-1 flex flex-col items-center px-4 py-8 lg:py-12 min-h-full">
      <div className="w-full max-w-xl my-auto flex flex-col">
        <motion.div
          initial={{ opacity: 0, y: 16 }}
          animate={{ opacity: 1, y: 0 }}
          transition={{ duration: 0.4, ease: [0.16, 1, 0.3, 1] }}
        >
          {children}
        </motion.div>

        <motion.div
          initial={{ opacity: 0 }}
          animate={{ opacity: 1 }}
          transition={{ delay: 0.2, duration: 0.4 }}
          className="flex items-center justify-between mt-10 gap-3"
        >
          {!hideBack ? (
            <button
              type="button"
              onClick={handleBack}
              className="flex items-center gap-2 px-4 py-2.5 rounded-xl bg-panel border border-edge text-ink-soft hover:text-ink hover:bg-panel-2 transition-all duration-200 text-sm cursor-pointer shadow-sm"
            >
              <ArrowLeft className="w-4 h-4" />
              Back
            </button>
          ) : (
            <div />
          )}

          {hint && (
            <p className="text-ink-mute text-xs text-center flex-1 mx-2">{hint}</p>
          )}

          <button
            type="button"
            onClick={handleNext}
            disabled={nextDisabled || loading}
            className="flex items-center gap-2 px-6 py-3 rounded-2xl bg-brand-gradient text-on-brand font-semibold text-sm hover:brightness-110 active:scale-[0.97] transition-all duration-200 shadow-xl shadow-brand/25 disabled:opacity-40 disabled:cursor-not-allowed disabled:shadow-none cursor-pointer"
          >
            {loading ? (
              <>
                <Loader2 className="w-4 h-4 animate-spin" />
                Working…
              </>
            ) : (
              <>
                {nextLabel}
                <ArrowRight className="w-4 h-4" />
              </>
            )}
          </button>
        </motion.div>
      </div>
    </div>
  );
}
