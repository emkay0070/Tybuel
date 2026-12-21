'use client';

import { useOnboarding } from '@/contexts/OnboardingContext';
import SceneLayout from './SceneLayout';

export default function ProviderStoryScene() {
  const { providerData, setProviderData } = useOnboarding();

  const handleChange = (field: keyof typeof providerData, value: string) => {
    setProviderData({ ...providerData, [field]: value });
  };

  return (
    <SceneLayout nextDisabled={false} hint="This field is optional. You can skip for now.">
      <div className="text-center mb-10">
        <p className="text-brand-ink text-xs font-semibold tracking-widest uppercase mb-3 font-mono">Your Story</p>
        <h2 className="font-display text-3xl md:text-4xl font-bold text-ink mb-3">
          Tell us about your business
        </h2>
        <p className="text-ink-soft text-base">
          This helps clients discover you and understand what makes your space unique.
        </p>
      </div>

      <div className="space-y-8 pb-10">
        <div className="space-y-5">
          <h3 className="text-lg font-medium text-ink">Public Profile</h3>

          <div>
            <label className="block text-xs font-semibold text-ink-soft tracking-widest uppercase mb-2 font-mono">
              Description
            </label>
            <textarea
              value={providerData.description}
              onChange={(e) => handleChange('description', e.target.value)}
              placeholder="Tell your story..."
              className="w-full px-5 py-4 rounded-2xl bg-field border border-field-border hover:border-field-border-hover text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-all duration-200 resize-none h-32 shadow-sm"
            />
          </div>
        </div>
      </div>
    </SceneLayout>
  );
}
