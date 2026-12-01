'use client';

import { useOnboarding } from '@/contexts/OnboardingContext';
import { useCategory } from '@/contexts/CategoryContext';
import { motion } from 'framer-motion';
import { Check, Eye } from 'lucide-react';
import SceneLayout from './SceneLayout';
import { TybuelMark } from '@/components/ui/TybuelLogo';

export default function LaunchPreviewScene() {
  const { providerData, setShowMobilePreview } = useOnboarding();
  const { terminology, category } = useCategory();

  const benefits = [
    `Discover your ${terminology.business.toLowerCase()} online`,
    'View your services & prices',
    'Book appointments 24/7',
    'Join your community',
  ];

  return (
    <SceneLayout nextDisabled={false} hint="This is a preview of your public presence.">
      <div className="text-center mb-10 flex flex-col items-center">
        <div className="w-18 h-18 rounded-2xl bg-panel border border-brand/30 flex items-center justify-center mb-6 shadow-xl shadow-brand/15 p-3">
          <TybuelMark size={40} animated />
        </div>
        <h2 className="font-display text-3xl md:text-4xl font-bold text-ink mb-3">
          Your {terminology.business.toLowerCase()} is ready ✨
        </h2>
        <p className="text-ink-soft text-base max-w-sm mx-auto">
          {providerData.name || `Your ${terminology.business}`} has been beautifully digitized.
          {category &&
            ` A premium ${category.name?.toLowerCase() || category.short_name?.toLowerCase() || terminology.business.toLowerCase()} experience.`}
        </p>
      </div>

      <div className="max-w-sm mx-auto w-full space-y-8">
        <div className="p-6 rounded-2xl bg-panel border border-edge shadow-lg">
          <h3 className="text-ink font-semibold mb-4 text-center">Your customers can now:</h3>
          <ul className="space-y-4">
            {benefits.map((text, i) => (
              <motion.li
                key={i}
                initial={{ opacity: 0, y: 10 }}
                animate={{ opacity: 1, y: 0 }}
                transition={{ delay: 0.1 * i + 0.2 }}
                className="flex items-center gap-3 text-ink-soft text-sm"
              >
                <div className="w-5 h-5 rounded-full bg-brand/15 border border-brand/25 flex items-center justify-center shrink-0">
                  <Check className="w-3 h-3 text-brand" />
                </div>
                {text}
              </motion.li>
            ))}
          </ul>
        </div>

        {/* On mobile, we show a preview hint */}
        <div className="lg:hidden text-center flex flex-col items-center gap-3">
          <p className="text-xs text-ink-soft">Tap the preview button below to see your site</p>
          <button
            type="button"
            onClick={() => setShowMobilePreview(true)}
            aria-label="Preview your site"
            className="w-12 h-12 rounded-full border border-edge bg-panel flex items-center justify-center animate-bounce cursor-pointer hover:bg-panel-2 active:scale-95 transition-all shadow-md"
          >
            <Eye className="w-5 h-5 text-brand" />
          </button>
        </div>
      </div>
    </SceneLayout>
  );
}
