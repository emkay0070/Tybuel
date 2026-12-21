'use client';

import { useOnboarding } from '@/contexts/OnboardingContext';
import { useCategory } from '@/contexts/CategoryContext';
import { motion } from 'framer-motion';
import { MapPin, Users, Check } from 'lucide-react';
import SceneLayout from './SceneLayout';

// Canonical option values persisted on the draft (reused fields — this scene
// introduces no new draft keys, so existing drafts stay compatible).
export const BRANCH_OPTIONS = [
  { value: 'one',        label: 'One location' },
  { value: 'two',        label: 'Two locations' },
  { value: 'three-five', label: '3–5 locations' },
  { value: 'six-plus',   label: '6 or more' },
] as const;

export const TEAM_OPTIONS = [
  { value: 'just_me',  label: 'Just me' },
  { value: 'two-five', label: '2–5 people' },
  { value: 'six-ten',  label: '6–10 people' },
  { value: 'ten-plus', label: '10+ people' },
] as const;

// Numeric hints used for the advisory plan recommendation (MembershipScene).
// Upper bound of each range so the recommendation comfortably fits the
// stated intent.
export const BRANCHES_HINT: Record<string, number> = {
  one: 1,
  two: 2,
  'three-five': 5,
  'six-plus': 6,
};

export const TEAM_SIZE_HINT: Record<string, number> = {
  just_me: 1,
  'two-five': 5,
  'six-ten': 10,
  'ten-plus': 10,
};

function OptionGrid({
  options,
  value,
  onChange,
}: {
  options: ReadonlyArray<{ value: string; label: string }>;
  value: string;
  onChange: (value: string) => void;
}) {
  return (
    <div className="grid grid-cols-2 gap-3">
      {options.map((option) => {
        const isSelected = value === option.value;
        return (
          <motion.button
            key={option.value}
            type="button"
            whileTap={{ scale: 0.97 }}
            onClick={() => onChange(option.value)}
            className={`relative flex items-center justify-center px-4 py-4 rounded-2xl border-2 text-sm font-semibold transition-all duration-200 cursor-pointer ${
              isSelected
                ? 'border-brand bg-brand/10 text-ink shadow-lg shadow-brand/10'
                : 'border-edge bg-panel text-ink-soft hover:border-brand/45 hover:bg-panel-2'
            }`}
          >
            {option.label}
            {isSelected && (
              <span className="absolute top-2 right-2 w-5 h-5 rounded-full bg-brand flex items-center justify-center">
                <Check className="w-3 h-3 text-on-brand" />
              </span>
            )}
          </motion.button>
        );
      })}
    </div>
  );
}

export default function BusinessProfileScene() {
  const { providerData, setProviderData } = useOnboarding();
  const { terminology } = useCategory();

  const isValid = !!providerData.branches && !!providerData.teamSize;

  return (
    <SceneLayout nextDisabled={!isValid} hint="Takes about 30 seconds">
      <div className="text-center mb-10">
        <p className="text-brand-ink text-xs font-semibold tracking-widest uppercase mb-3 font-mono">
          Your {terminology.business}
        </p>
        <h2 className="font-display text-3xl md:text-4xl font-bold text-ink mb-3">
          Tell us about your business
        </h2>
        <p className="text-ink-soft text-base">
          We&apos;ll use this to recommend the right plan — you can change it later.
        </p>
      </div>

      <div className="space-y-8">
        {/* Locations */}
        <div>
          <div className="flex items-center gap-2.5 mb-1.5">
            <MapPin className="w-4 h-4 text-brand-ink" />
            <label className="block text-xs font-semibold text-ink-soft tracking-widest uppercase font-mono">
              How many locations do you operate?
            </label>
          </div>
          <p className="text-ink-mute text-xs mb-3">
            Your primary location is set up now. Extra locations stay pending until you add their
            address — you can do that any time from your console.
          </p>
          <OptionGrid
            options={BRANCH_OPTIONS}
            value={providerData.branches}
            onChange={(value) => setProviderData({ ...providerData, branches: value })}
          />
        </div>

        {/* Team size */}
        <div>
          <div className="flex items-center gap-2.5 mb-1.5">
            <Users className="w-4 h-4 text-brand-ink" />
            <label className="block text-xs font-semibold text-ink-soft tracking-widest uppercase font-mono">
              How many people work in your business?
            </label>
          </div>
          <p className="text-ink-mute text-xs mb-3">
            This helps us recommend a plan with enough staff seats. Invitations are optional —
            you can add team members later.
          </p>
          <OptionGrid
            options={TEAM_OPTIONS}
            value={providerData.teamSize}
            onChange={(value) => setProviderData({ ...providerData, teamSize: value })}
          />
        </div>
      </div>
    </SceneLayout>
  );
}
