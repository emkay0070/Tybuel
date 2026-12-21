'use client';

import { useState, useEffect, useMemo, useRef } from 'react';
import { useRouter } from 'next/navigation';
import { motion, AnimatePresence, Variants } from 'framer-motion';
import {
  ArrowRight, ArrowLeft, Upload, CheckCircle, Sparkles, Check, FileText, Crown,
} from 'lucide-react';
import { useSpecialistAuth } from '@/contexts/SpecialistAuthContext';
import { apiClient } from '@/lib/api-client';
import { formatCurrency } from '@/lib/currency';
import TybuelLogo, { TybuelMark } from '@/components/ui/TybuelLogo';
import { ThemeToggleButton } from '@/components/ui/ThemeToggleButton';

// ─── Types ────────────────────────────────────────────────────────────────────

interface CraftTaxonomy {
  id: string;
  name: string;
  slug: string;
  parent_id: string | null;
  children?: CraftTaxonomy[];
}

interface Profession {
  id: string;
  name: string;
  slug: string;
  icon: string;
  craft_taxonomy: CraftTaxonomy[];
}

// ─── Animations ───────────────────────────────────────────────────────────────

const slideVariants: Variants = {
  initial: { opacity: 0, y: 18 },
  animate: { opacity: 1, y: 0, transition: { duration: 0.4, ease: [0.22, 1, 0.36, 1] } },
  exit:    { opacity: 0, y: -18, transition: { duration: 0.28, ease: [0.22, 1, 0.36, 1] } },
};

// ─── Capsule Component ────────────────────────────────────────────────────────

function Capsule({
  label,
  selected,
  onClick,
  size = 'md',
}: {
  label: string;
  selected: boolean;
  onClick: () => void;
  size?: 'sm' | 'md' | 'lg';
}) {
  const sizeClasses = {
    sm: 'px-3.5 py-1.5 text-sm',
    md: 'px-5 py-2.5 text-sm font-medium',
    lg: 'px-6 py-3 text-base font-semibold',
  };

  return (
    <motion.button
      layout
      type="button"
      onClick={onClick}
      whileTap={{ scale: 0.95 }}
      whileHover={{ scale: 1.03 }}
      className={`relative rounded-full border transition-all duration-200 cursor-pointer shadow-sm ${sizeClasses[size]} ${
        selected
          ? 'bg-brand-gradient border-brand text-on-brand shadow-lg shadow-brand/25'
          : 'bg-field border-field-border text-ink hover:border-brand hover:bg-panel-2'
      }`}
    >
      {selected && (
        <motion.span
          layoutId={`check-${label}`}
          className="absolute -top-1 -right-1 w-4 h-4 bg-on-brand rounded-full flex items-center justify-center shadow"
          initial={{ scale: 0 }}
          animate={{ scale: 1 }}
          exit={{ scale: 0 }}
        >
          <Check className="w-2.5 h-2.5 text-brand-ink" strokeWidth={3} />
        </motion.span>
      )}
      {label}
    </motion.button>
  );
}

// ─── Shared Field & Control Classes (Light + Noir Safe) ───────────────────────

const fieldInputClass =
  'w-full bg-field border border-field-border hover:border-field-border-hover rounded-xl px-4 py-3.5 text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-all shadow-sm';

const backButtonClass =
  'px-5 py-3.5 rounded-xl bg-panel border border-edge text-ink hover:bg-panel-2 hover:border-edge-strong transition-colors cursor-pointer shadow-sm flex items-center justify-center';

// ─── Main Page ────────────────────────────────────────────────────────────────

export default function SpecialistOnboardingPage() {
  const router = useRouter();
  const { logout } = useSpecialistAuth();
  const fileInputRef = useRef<HTMLInputElement>(null);

  const [currentStep, setCurrentStep] = useState<number>(0);
  const [isLoading, setIsLoading] = useState(true);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [error, setError] = useState('');

  // Database-driven professions
  const [professions, setProfessions] = useState<Profession[]>([]);

  // Step Data
  const [selectedProfessionIds, setSelectedProfessionIds] = useState<string[]>([]);
  const [selectedExpertiseIds, setSelectedExpertiseIds] = useState<string[]>([]);
  const [craftData, setCraftData] = useState({ bio: '', years_experience: 0 });
  const [identityData, setIdentityData] = useState({ name: '', handle: '', headline: '' });
  const [verificationFileName, setVerificationFileName] = useState<string | null>(null);
  const [plansData, setPlansData] = useState<{
    capabilities?: {
      subscription?: {
        is_trialing?: boolean;
        days_remaining?: number;
        trial_days?: number;
        trial_ends_at?: string | null;
      };
    };
    plans?: Array<{
      id: string;
      name: string;
      slug: string;
      description?: string | null;
      currency?: string;
      monthly_price: number | null;
      yearly_price: number | null;
      pricing_configured: boolean;
      features: string[];
    }>;
  } | null>(null);
  const [availabilityData, setAvailabilityData] = useState([
    { day: 'Monday',    active: true,  start: '09:00', end: '17:00' },
    { day: 'Tuesday',   active: true,  start: '09:00', end: '17:00' },
    { day: 'Wednesday', active: true,  start: '09:00', end: '17:00' },
    { day: 'Thursday',  active: true,  start: '09:00', end: '17:00' },
    { day: 'Friday',    active: true,  start: '09:00', end: '17:00' },
    { day: 'Saturday',  active: false, start: '10:00', end: '15:00' },
    { day: 'Sunday',    active: false, start: '10:00', end: '15:00' },
  ]);

  // ── On mount: check onboarding status + fetch professions ──
  useEffect(() => {
    Promise.all([
      apiClient.get('/v1/specialist-portal/onboarding/status'),
      apiClient.get('/v1/professions'),
      apiClient.getSpecialistPlans().catch(() => null),
    ])
      .then(([statusData, profData, specialistPlans]) => {
        if (specialistPlans) {
          setPlansData(specialistPlans);
        }
        if (statusData.completed) {
          router.push('/specialist-portal/workspace');
          return;
        }
        if (Array.isArray(profData)) {
          setProfessions(profData);
        }
        const steps = statusData.steps || {};
        // Advance sequentially only through completed steps so a default-true
        // `availability` flag (before an assignment exists) never jumps a new
        // Specialist straight to Step 4.
        let stepIdx = 0;
        if (steps.craft) {
          stepIdx = 3;
          if (steps.identity) {
            stepIdx = 4;
            if (steps.verification) {
              stepIdx = 5;
            }
          }
        }
        setCurrentStep(stepIdx);
      })
      .catch(console.error)
      .finally(() => setIsLoading(false));
  }, [router]);

  // ── Derive craft nodes available for selected professions ──
  const availableCrafts = useMemo(() => {
    if (selectedProfessionIds.length === 0) return [];
    const seen = new Set<string>();
    const crafts: CraftTaxonomy[] = [];
    professions
      .filter((p) => selectedProfessionIds.includes(p.id))
      .forEach((p) => {
        p.craft_taxonomy.forEach((craft) => {
          if (!seen.has(craft.id)) {
            seen.add(craft.id);
            crafts.push(craft);
          }
        });
      });
    return crafts;
  }, [selectedProfessionIds, professions]);

  // ── Compute the "identity headline" from selected professions ──
  const professionLabel = useMemo(() => {
    const names = professions
      .filter((p) => selectedProfessionIds.includes(p.id))
      .map((p) => p.name);
    if (names.length === 0) return 'Professional';
    if (names.length <= 2) return names.join(' & ');
    return `${names.slice(0, 2).join(', ')} & more`;
  }, [selectedProfessionIds, professions]);

  // ── Navigation ──
  const nextStep = () => { setError(''); setCurrentStep((s) => s + 1); };
  const prevStep = () => { setError(''); setCurrentStep((s) => Math.max(0, s - 1)); };

  // ── Profession toggle ──
  const toggleProfession = (id: string) => {
    setSelectedProfessionIds((prev) =>
      prev.includes(id) ? prev.filter((p) => p !== id) : [...prev, id]
    );
    setSelectedExpertiseIds([]);
  };

  // ── Expertise toggle ──
  const toggleExpertise = (id: string) => {
    setSelectedExpertiseIds((prev) =>
      prev.includes(id) ? prev.filter((e) => e !== id) : [...prev, id]
    );
  };

  // ── Submit Handlers ──
  const handleProfessionSubmit = () => {
    if (selectedProfessionIds.length === 0) {
      return setError('Please select at least one profession.');
    }
    nextStep();
  };

  const handleExpertiseSubmit = async () => {
    if (!craftData.bio) return setError('Please add your bio.');
    setIsSubmitting(true);
    try {
      await apiClient.put('/v1/specialist-portal/onboarding/craft', {
        bio: craftData.bio,
        years_experience: craftData.years_experience,
        profession_ids: selectedProfessionIds,
        expertise_ids: selectedExpertiseIds,
      });
      nextStep();
    } catch (e: unknown) {
      setError(e instanceof Error ? e.message : 'Failed to save craft details.');
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleIdentitySubmit = async () => {
    if (!identityData.name || !identityData.handle)
      return setError('Please fill in your display name and handle.');
    setIsSubmitting(true);
    try {
      await apiClient.put('/v1/specialist-portal/onboarding/identity', identityData);
      nextStep();
    } catch (e: unknown) {
      setError(e instanceof Error ? e.message : 'Failed to save identity details.');
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleVerificationSubmit = async () => {
    setIsSubmitting(true);
    try {
      await apiClient.post('/v1/specialist-portal/onboarding/verification', { verification_data: {} });
      nextStep();
    } catch (e: unknown) {
      setError(e instanceof Error ? e.message : 'Failed to submit verification.');
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleAvailabilitySubmit = async () => {
    setIsSubmitting(true);
    try {
      await apiClient.put('/v1/specialist-portal/onboarding/availability', { availability: availabilityData });
      nextStep();
    } catch (e: unknown) {
      setError(e instanceof Error ? e.message : 'Failed to save availability.');
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleComplete = async () => {
    setIsSubmitting(true);
    try {
      await apiClient.post('/v1/specialist-portal/onboarding/complete');
      router.push('/specialist-portal/workspace');
    } catch (e: unknown) {
      setError(e instanceof Error ? e.message : 'Failed to complete onboarding.');
      setIsSubmitting(false);
    }
  };

  const TOTAL_STEPS = 7; // 0-welcome, 1-professions, 2-expertise, 3-identity, 4-verification, 5-availability, 6-plans, 7-launch

  if (isLoading) {
    return (
      <div className="min-h-screen bg-canvas flex items-center justify-center">
        <div className="w-10 h-10 border-4 border-brand/25 border-t-brand rounded-full animate-spin" />
      </div>
    );
  }

  return (
    <div className="min-h-screen bg-canvas text-ink overflow-hidden relative">
      {/* Ambient glow */}
      <div className="fixed top-0 left-1/2 -translate-x-1/2 w-[600px] h-[400px] bg-brand-vivid/10 blur-[120px] rounded-full pointer-events-none" />
      <div className="fixed bottom-0 right-0 w-[400px] h-[400px] bg-brand-orchid/10 blur-[110px] rounded-full pointer-events-none" />

      {/* Header */}
      <header className="fixed top-0 w-full px-6 py-4 flex justify-between items-center z-20 bg-panel/80 backdrop-blur-xl border-b border-edge-soft">
        <TybuelLogo size="sm" animated />
        <div className="flex items-center gap-3">
          <ThemeToggleButton size="sm" />
          <button
            onClick={logout}
            className="text-sm font-medium text-ink-soft hover:text-ink px-3 py-1.5 rounded-lg hover:bg-panel-2 transition-colors cursor-pointer"
          >
            Save &amp; Exit
          </button>
        </div>
      </header>

      {/* Main */}
      <main className="max-w-2xl mx-auto pt-28 sm:pt-32 pb-24 px-6 min-h-screen flex flex-col justify-center relative z-10">
        {/* Progress bar — hidden on welcome and launch */}
        {currentStep > 0 && currentStep < TOTAL_STEPS && (
          <div className="mb-10">
            <div className="flex justify-between text-xs text-ink-soft mb-2 uppercase tracking-widest font-semibold font-mono">
              <span>Step {currentStep} of {TOTAL_STEPS - 1}</span>
              <span>{Math.round((currentStep / (TOTAL_STEPS - 1)) * 100)}%</span>
            </div>
            <div className="h-1.5 w-full bg-panel-2 border border-edge-soft rounded-full overflow-hidden">
              <motion.div
                className="h-full bg-brand-gradient"
                initial={{ width: 0 }}
                animate={{ width: `${(currentStep / (TOTAL_STEPS - 1)) * 100}%` }}
                transition={{ duration: 0.5, ease: [0.22, 1, 0.36, 1] }}
              />
            </div>
          </div>
        )}

        <AnimatePresence mode="wait">
          {/* ───────── STEP 0: WELCOME ───────── */}
          {currentStep === 0 && (
            <motion.div key="step-0" variants={slideVariants} initial="initial" animate="animate" exit="exit" className="space-y-8">
              <div className="inline-flex items-center gap-2 px-3.5 py-1.5 rounded-full bg-brand/12 border border-brand/30 text-xs font-semibold text-brand-ink tracking-wide uppercase">
                <Sparkles className="w-3.5 h-3.5" />
                Specialist Network
              </div>
              <div>
                <h1 className="font-display text-4xl md:text-5xl font-bold leading-[1.12] tracking-tight mb-5 text-ink">
                  The future of your<br className="hidden md:block" />{' '}
                  <span className="text-brand-gradient">beauty career</span> starts here.
                </h1>
                <p className="text-lg text-ink-soft leading-relaxed max-w-xl">
                  We&apos;re building an elite network of beauty professionals on TYBUEL. By joining, you commit to craft, punctuality, and client respect.
                </p>
              </div>
              <button
                onClick={nextStep}
                className="bg-brand-gradient text-on-brand hover:brightness-110 px-8 py-4 rounded-xl font-semibold flex items-center gap-3 transition-transform hover:scale-[1.02] active:scale-[0.98] shadow-lg shadow-brand/25 cursor-pointer"
              >
                Accept &amp; Begin
                <ArrowRight className="w-5 h-5" />
              </button>
            </motion.div>
          )}

          {/* ───────── STEP 1: PROFESSIONS ───────── */}
          {currentStep === 1 && (
            <motion.div key="step-1" variants={slideVariants} initial="initial" animate="animate" exit="exit" className="space-y-8">
              <div>
                <h2 className="font-display text-3xl font-bold mb-2.5 text-ink">What do you do?</h2>
                <p className="text-ink-soft text-base leading-relaxed">
                  Choose the professional roles that describe your work. Select everything that applies — you can be more than one.
                </p>
              </div>

              {error && <div className="p-4 rounded-xl bg-bad/10 text-bad border border-bad/25 text-sm">{error}</div>}

              {professions.length === 0 ? (
                <div className="flex items-center justify-center py-12">
                  <div className="w-8 h-8 border-4 border-brand/25 border-t-brand rounded-full animate-spin" />
                </div>
              ) : (
                <div className="flex flex-wrap gap-3 justify-center pt-2">
                  {professions.map((profession) => (
                    <Capsule
                      key={profession.id}
                      label={profession.name}
                      selected={selectedProfessionIds.includes(profession.id)}
                      onClick={() => toggleProfession(profession.id)}
                      size="lg"
                    />
                  ))}
                </div>
              )}

              {selectedProfessionIds.length > 0 && (
                <motion.p
                  initial={{ opacity: 0, y: 6 }}
                  animate={{ opacity: 1, y: 0 }}
                  className="text-center text-sm text-brand-ink font-semibold"
                >
                  {selectedProfessionIds.length} role{selectedProfessionIds.length > 1 ? 's' : ''} selected
                </motion.p>
              )}

              <div className="flex gap-4 pt-4">
                <button type="button" onClick={prevStep} className={backButtonClass} aria-label="Back">
                  <ArrowLeft className="w-4 h-4" />
                </button>
                <button
                  type="button"
                  onClick={handleProfessionSubmit}
                  className="flex-1 bg-brand-gradient hover:brightness-110 text-on-brand px-6 py-3.5 rounded-xl font-semibold transition-all hover:scale-[1.01] active:scale-[0.99] cursor-pointer shadow-lg shadow-brand/20"
                >
                  Continue
                </button>
              </div>
            </motion.div>
          )}

          {/* ───────── STEP 2: EXPERTISE + BIO ───────── */}
          {currentStep === 2 && (
            <motion.div key="step-2" variants={slideVariants} initial="initial" animate="animate" exit="exit" className="space-y-8">
              <div>
                <h2 className="font-display text-3xl font-bold mb-2.5 text-ink">What are you known for?</h2>
                <p className="text-ink-soft text-base leading-relaxed">
                  Choose the crafts that define your work as a <span className="text-ink font-semibold">{professionLabel}</span>.
                </p>
              </div>

              {error && <div className="p-4 rounded-xl bg-bad/10 text-bad border border-bad/25 text-sm">{error}</div>}

              {availableCrafts.length > 0 ? (
                <div className="space-y-4">
                  <div className="flex flex-wrap gap-2.5 justify-center">
                    {availableCrafts.map((craft) => (
                      <Capsule
                        key={craft.id}
                        label={craft.name}
                        selected={selectedExpertiseIds.includes(craft.id)}
                        onClick={() => toggleExpertise(craft.id)}
                        size="md"
                      />
                    ))}
                  </div>
                  {selectedExpertiseIds.length > 0 && (
                    <motion.p
                      initial={{ opacity: 0, y: 6 }}
                      animate={{ opacity: 1, y: 0 }}
                      className="text-center text-sm text-brand-ink font-semibold"
                    >
                      {selectedExpertiseIds.length} craft area{selectedExpertiseIds.length > 1 ? 's' : ''} selected
                    </motion.p>
                  )}
                </div>
              ) : (
                <p className="text-center text-ink-soft text-sm py-4">
                  No expertise areas found for your selected professions. You can add them later.
                </p>
              )}

              {/* Years of experience */}
              <div className="space-y-2">
                <label className="block text-sm font-semibold text-ink">Years of Experience</label>
                <input
                  type="number"
                  min="0"
                  max="50"
                  value={craftData.years_experience}
                  onChange={(e) => setCraftData({ ...craftData, years_experience: parseInt(e.target.value) || 0 })}
                  className={fieldInputClass}
                />
              </div>

              {/* Bio */}
              <div className="space-y-2">
                <label className="block text-sm font-semibold text-ink">Your Story</label>
                <textarea
                  value={craftData.bio}
                  onChange={(e) => setCraftData({ ...craftData, bio: e.target.value })}
                  placeholder="What makes your approach unique? What drives your craft?"
                  rows={4}
                  className={`${fieldInputClass} resize-none`}
                />
              </div>

              <div className="flex gap-4 pt-2">
                <button type="button" onClick={prevStep} className={backButtonClass} aria-label="Back">
                  <ArrowLeft className="w-4 h-4" />
                </button>
                <button
                  type="button"
                  onClick={handleExpertiseSubmit}
                  disabled={isSubmitting}
                  className="flex-1 bg-brand-gradient hover:brightness-110 text-on-brand px-6 py-3.5 rounded-xl font-semibold transition-all disabled:opacity-50 hover:scale-[1.01] active:scale-[0.99] cursor-pointer shadow-lg shadow-brand/20"
                >
                  {isSubmitting ? 'Saving...' : 'Continue'}
                </button>
              </div>
            </motion.div>
          )}

          {/* ───────── STEP 3: IDENTITY ───────── */}
          {currentStep === 3 && (
            <motion.div key="step-3" variants={slideVariants} initial="initial" animate="animate" exit="exit" className="space-y-8">
              <div>
                <h2 className="font-display text-3xl font-bold mb-2.5 text-ink">
                  Build your {professionLabel} profile.
                </h2>
                <p className="text-ink-soft text-base">How clients will find and know you on TYBUEL.</p>
              </div>

              {error && <div className="p-4 rounded-xl bg-bad/10 text-bad border border-bad/25 text-sm">{error}</div>}

              <div className="space-y-5">
                <div className="space-y-2">
                  <label className="block text-sm font-semibold text-ink">Display Name</label>
                  <input
                    type="text"
                    value={identityData.name}
                    onChange={(e) => setIdentityData({ ...identityData, name: e.target.value })}
                    placeholder="Jane Doe"
                    className={fieldInputClass}
                  />
                </div>

                <div className="space-y-2">
                  <label className="block text-sm font-semibold text-ink">Unique Handle</label>
                  <div className="relative">
                    <span className="absolute left-4 top-1/2 -translate-y-1/2 text-ink-soft font-medium select-none">@</span>
                    <input
                      type="text"
                      value={identityData.handle}
                      onChange={(e) =>
                        setIdentityData({ ...identityData, handle: e.target.value.toLowerCase().replace(/[^a-z0-9_]/g, '') })
                      }
                      placeholder="janestyles"
                      className={`${fieldInputClass} pl-9`}
                    />
                  </div>
                  <p className="text-xs text-ink-soft">
                    Your booking link: <span className="font-medium text-brand-ink">tybuel.com/@{identityData.handle || 'yourhandle'}</span>
                  </p>
                </div>

                <div className="space-y-2">
                  <label className="block text-sm font-semibold text-ink">Professional Headline</label>
                  <input
                    type="text"
                    value={identityData.headline}
                    onChange={(e) => setIdentityData({ ...identityData, headline: e.target.value })}
                    placeholder={`e.g. ${professionLabel} · 8 Years`}
                    className={fieldInputClass}
                  />
                  <p className="text-xs text-ink-soft">A short professional statement clients see on your profile card.</p>
                </div>
              </div>

              <div className="flex gap-4 pt-2">
                <button type="button" onClick={prevStep} className={backButtonClass} aria-label="Back">
                  <ArrowLeft className="w-4 h-4" />
                </button>
                <button
                  type="button"
                  onClick={handleIdentitySubmit}
                  disabled={isSubmitting}
                  className="flex-1 bg-brand-gradient hover:brightness-110 text-on-brand px-6 py-3.5 rounded-xl font-semibold transition-all disabled:opacity-50 cursor-pointer shadow-lg shadow-brand/20"
                >
                  {isSubmitting ? 'Saving...' : 'Continue'}
                </button>
              </div>
            </motion.div>
          )}

          {/* ───────── STEP 4: VERIFICATION ───────── */}
          {currentStep === 4 && (
            <motion.div key="step-4" variants={slideVariants} initial="initial" animate="animate" exit="exit" className="space-y-8">
              <div>
                <h2 className="font-display text-3xl font-bold mb-2.5 text-ink">Trust &amp; Verification</h2>
                <p className="text-ink-soft">To protect our community, we verify all specialists.</p>
              </div>

              {error && <div className="p-4 rounded-xl bg-bad/10 text-bad border border-bad/25 text-sm">{error}</div>}

              <div
                onClick={() => fileInputRef.current?.click()}
                role="button"
                tabIndex={0}
                onKeyDown={(e) => {
                  if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    fileInputRef.current?.click();
                  }
                }}
                className="p-8 border-2 border-dashed border-field-border rounded-2xl bg-panel text-center hover:bg-panel-2 hover:border-brand transition-all cursor-pointer group shadow-sm"
              >
                <input
                  ref={fileInputRef}
                  type="file"
                  accept="image/*,.pdf"
                  className="sr-only"
                  onChange={(e) => {
                    const f = e.target.files?.[0];
                    if (f) setVerificationFileName(f.name);
                  }}
                />
                <div className="w-16 h-16 bg-panel-2 border border-edge rounded-full flex items-center justify-center mx-auto mb-4 group-hover:scale-110 transition-transform">
                  {verificationFileName ? (
                    <FileText className="w-6 h-6 text-brand-ink" />
                  ) : (
                    <Upload className="w-6 h-6 text-brand-ink" />
                  )}
                </div>
                <h3 className="font-semibold text-lg mb-1 text-ink">
                  {verificationFileName || 'Upload ID or License'}
                </h3>
                <p className="text-sm text-ink-soft mb-4">
                  {verificationFileName ? 'Selected — click to replace file' : 'PNG, JPG, or PDF up to 5MB'}
                </p>
                <span className="inline-block text-sm font-semibold text-brand-ink bg-brand/12 border border-brand/25 px-4 py-2 rounded-lg">
                  {verificationFileName ? 'Change File' : 'Browse Files'}
                </span>
              </div>

              <div className="bg-brand/10 border border-brand/25 rounded-xl p-4 flex gap-3">
                <CheckCircle className="w-5 h-5 text-brand-ink shrink-0 mt-0.5" />
                <p className="text-sm text-ink-soft">
                  You can skip this step for now, but your profile won&apos;t be visible in the marketplace until our moderation team verifies you.
                </p>
              </div>

              <div className="flex gap-4">
                <button type="button" onClick={prevStep} className={backButtonClass} aria-label="Back">
                  <ArrowLeft className="w-4 h-4" />
                </button>
                <button
                  type="button"
                  onClick={handleVerificationSubmit}
                  disabled={isSubmitting}
                  className="flex-1 bg-brand-gradient hover:brightness-110 text-on-brand px-6 py-3.5 rounded-xl font-semibold transition-all disabled:opacity-50 cursor-pointer shadow-lg shadow-brand/20"
                >
                  {isSubmitting ? 'Submitting...' : 'Submit Verification'}
                </button>
              </div>
            </motion.div>
          )}

          {/* ───────── STEP 5: AVAILABILITY ───────── */}
          {currentStep === 5 && (
            <motion.div key="step-5" variants={slideVariants} initial="initial" animate="animate" exit="exit" className="space-y-8">
              <div>
                <h2 className="font-display text-3xl font-bold mb-2.5 text-ink">Set your standard hours</h2>
                <p className="text-ink-soft">You can adjust this anytime in your calendar settings.</p>
              </div>

              {error && <div className="p-4 rounded-xl bg-bad/10 text-bad border border-bad/25 text-sm">{error}</div>}

              <div className="bg-panel border border-edge rounded-2xl divide-y divide-edge-soft overflow-hidden shadow-sm">
                {availabilityData.map((dayObj, i) => (
                  <div key={dayObj.day} className="flex items-center gap-4 px-5 py-4">
                    <label className="w-28 flex items-center gap-3 cursor-pointer select-none">
                      <input
                        type="checkbox"
                        checked={dayObj.active}
                        onChange={(e) => {
                          const arr = [...availabilityData];
                          arr[i] = { ...arr[i], active: e.target.checked };
                          setAvailabilityData(arr);
                        }}
                        className="w-4 h-4 accent-brand-vivid rounded cursor-pointer"
                      />
                      <span className={`text-sm font-semibold ${dayObj.active ? 'text-ink' : 'text-ink-mute'}`}>
                        {dayObj.day}
                      </span>
                    </label>

                    {dayObj.active ? (
                      <div className="flex items-center gap-2 flex-1 text-sm">
                        <input
                          type="time"
                          value={dayObj.start}
                          onChange={(e) => {
                            const arr = [...availabilityData];
                            arr[i] = { ...arr[i], start: e.target.value };
                            setAvailabilityData(arr);
                          }}
                          className="bg-field border border-field-border hover:border-field-border-hover rounded-lg px-3 py-1.5 text-ink focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 text-sm shadow-sm"
                        />
                        <span className="text-ink-soft">–</span>
                        <input
                          type="time"
                          value={dayObj.end}
                          onChange={(e) => {
                            const arr = [...availabilityData];
                            arr[i] = { ...arr[i], end: e.target.value };
                            setAvailabilityData(arr);
                          }}
                          className="bg-field border border-field-border hover:border-field-border-hover rounded-lg px-3 py-1.5 text-ink focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 text-sm shadow-sm"
                        />
                      </div>
                    ) : (
                      <span className="text-sm text-ink-mute flex-1">Closed</span>
                    )}
                  </div>
                ))}
              </div>

              <div className="flex gap-4">
                <button type="button" onClick={prevStep} className={backButtonClass} aria-label="Back">
                  <ArrowLeft className="w-4 h-4" />
                </button>
                <button
                  type="button"
                  onClick={handleAvailabilitySubmit}
                  disabled={isSubmitting}
                  className="flex-1 bg-brand-gradient hover:brightness-110 text-on-brand px-6 py-3.5 rounded-xl font-semibold transition-all disabled:opacity-50 cursor-pointer shadow-lg shadow-brand/20"
                >
                  {isSubmitting ? 'Saving...' : 'Continue'}
                </button>
              </div>
            </motion.div>
          )}

          {/* ───────── STEP 6: PLANS & 30-DAY FREE TRIAL ───────── */}
          {currentStep === 6 && (
            <motion.div key="step-6" variants={slideVariants} initial="initial" animate="animate" exit="exit" className="space-y-6">
              <div>
                <div className="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-brand/15 text-brand-ink text-xs font-semibold mb-3">
                  <Crown className="w-3.5 h-3.5" />
                  <span>
                    {plansData?.capabilities?.subscription?.is_trialing
                      ? `${plansData.capabilities.subscription.trial_days ?? 30}-Day Free Trial Active · No Card Required`
                      : 'Specialist Packages'}
                  </span>
                </div>
                <h2 className="font-display text-3xl font-bold mb-2 text-ink">Your Specialist Plan</h2>
                <p className="text-ink-soft text-sm">
                  You start with full Pro access for 30 days with no card required. After your trial, choose Starter or Pro to continue.
                </p>
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                {(plansData?.plans ?? []).map((plan) => {
                  const isProPlan = plan.slug === 'specialist-pro';
                  return (
                    <div
                      key={plan.id}
                      className={`rounded-2xl border p-5 space-y-4 ${
                        isProPlan
                          ? 'border-brand/40 bg-brand/10'
                          : 'border-edge bg-panel'
                      }`}
                    >
                      <div className="flex items-start justify-between gap-2">
                        <div>
                          <h3 className="text-lg font-bold text-ink">{plan.name}</h3>
                          {plan.description && (
                            <p className="text-xs text-ink-soft mt-0.5">{plan.description}</p>
                          )}
                        </div>
                        {isProPlan && (
                          <span className="px-2 py-0.5 rounded-full text-[10px] font-bold uppercase tracking-wider bg-brand text-on-brand shrink-0">
                            Trial Active
                          </span>
                        )}
                      </div>

                      <div>
                        {plan.pricing_configured && plan.monthly_price !== null ? (
                          <div>
                            <span className="text-2xl font-bold text-ink">
                              {formatCurrency(plan.monthly_price, plan.currency)}
                            </span>
                            <span className="text-xs text-ink-soft"> /month</span>
                            {plan.yearly_price !== null && (
                              <p className="text-[11px] text-ink-soft mt-0.5">
                                or {formatCurrency(plan.yearly_price, plan.currency)}/year
                              </p>
                            )}
                          </div>
                        ) : (
                          <p className="text-xs text-ink-soft">Pricing configured in Plans</p>
                        )}
                      </div>

                      {plan.features.length > 0 && (
                        <ul className="space-y-1.5 text-xs text-ink-soft">
                          {plan.features.slice(0, 5).map((feat) => (
                            <li key={feat} className="flex items-start gap-2">
                              <Check className="w-3.5 h-3.5 text-brand-ink shrink-0 mt-0.5" />
                              <span>{feat}</span>
                            </li>
                          ))}
                        </ul>
                      )}
                    </div>
                  );
                })}
              </div>

              <div className="flex gap-4 pt-2">
                <button type="button" onClick={prevStep} className={backButtonClass} aria-label="Back">
                  <ArrowLeft className="w-4 h-4" />
                </button>
                <button
                  type="button"
                  onClick={nextStep}
                  className="flex-1 bg-brand-gradient hover:brightness-110 text-on-brand px-6 py-3.5 rounded-xl font-semibold transition-all cursor-pointer shadow-lg shadow-brand/20"
                >
                  Continue with 30-Day Pro Trial
                </button>
              </div>
            </motion.div>
          )}

          {/* ───────── STEP 7: LAUNCH ───────── */}
          {currentStep === 7 && (
            <motion.div
              key="step-7"
              variants={slideVariants}
              initial="initial"
              animate="animate"
              exit="exit"
              className="text-center space-y-8 flex flex-col items-center justify-center py-16"
            >
              <div className="relative">
                <motion.div
                  initial={{ scale: 0, rotate: -16 }}
                  animate={{ scale: 1, rotate: 0 }}
                  transition={{ type: 'spring', stiffness: 220, damping: 20, delay: 0.1 }}
                  className="w-24 h-24 rounded-3xl bg-panel border border-brand/35 flex items-center justify-center shadow-2xl shadow-brand/30 z-10 relative"
                >
                  <TybuelMark size={56} animated />
                </motion.div>
                <motion.div
                  className="absolute inset-0 rounded-3xl bg-brand/30 blur-xl"
                  animate={{ scale: [1, 1.4, 1], opacity: [0.55, 0.15, 0.55] }}
                  transition={{ duration: 2.5, repeat: Infinity, ease: 'easeInOut' }}
                />
              </div>

              <div className="space-y-4">
                <h1 className="font-display text-5xl font-bold text-brand-gradient">
                  You&apos;re in.
                </h1>
                <p className="text-xl text-ink-soft max-w-sm mx-auto leading-relaxed">
                  Your {professionLabel} profile is ready on TYBUEL. It&apos;s time to make art.
                </p>
              </div>

              <button
                onClick={handleComplete}
                disabled={isSubmitting}
                className="w-full max-w-xs bg-brand-gradient text-on-brand hover:brightness-110 px-8 py-4 rounded-xl font-bold flex items-center justify-center gap-3 transition-transform hover:scale-[1.02] active:scale-[0.98] shadow-xl shadow-brand/25 cursor-pointer"
              >
                {isSubmitting ? 'Launching...' : 'Enter Workspace'}
                <ArrowRight className="w-5 h-5" />
              </button>
            </motion.div>
          )}
        </AnimatePresence>
      </main>
    </div>
  );
}
