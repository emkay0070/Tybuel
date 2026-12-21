'use client';

import { useState } from 'react';
import Link from 'next/link';
import { apiClient } from '@/lib/api-client';
import { useRouter } from 'next/navigation';
import { Eye, EyeOff, Building2, UserCircle, Briefcase, Check, ArrowRight } from 'lucide-react';
import { motion, AnimatePresence } from 'framer-motion';
import TybuelLogo from '@/components/ui/TybuelLogo';
import { ThemeToggleButton } from '@/components/ui/ThemeToggleButton';

type Journey = 'customer' | 'professional' | 'business';
type BackendJourney = 'customer' | 'specialist' | 'business' | 'salon';

interface LaunchBusinessType {
  slug: string;
  label: string;
  description?: string;
}

const journeyConfig = {
  customer: {
    icon: UserCircle,
    label: 'Customer',
    subtitle: 'Discover & book',
    selectedTitle: 'Create your account.',
    selectedSubtitle: "Let's get started.",
    backendValue: 'customer' as BackendJourney,
  },
  professional: {
    icon: Briefcase,
    label: 'Professional',
    subtitle: 'Offer my expertise',
    selectedTitle: 'Create your account.',
    selectedSubtitle: "Let's get started.",
    backendValue: 'specialist' as BackendJourney,
  },
  business: {
    icon: Building2,
    label: 'Business',
    subtitle: 'Build my space',
    selectedTitle: 'Create your account.',
    selectedSubtitle: "Let's get started.",
    // Provider-type-neutral: the concrete business type is chosen next, never
    // implied here.
    backendValue: 'business' as BackendJourney,
  },
};

export default function RegisterPage() {
  const router = useRouter();
  const [journey, setJourney] = useState<Journey | null>(null);
  const [showForm, setShowForm] = useState(false);
  const [name, setName] = useState('');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [confirmPassword, setConfirmPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [showConfirmPassword, setShowConfirmPassword] = useState(false);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);
  // Business entry is provider-type-neutral: after choosing Business the user
  // picks a launch-enabled business type before the account form is shown.
  const [businessTypes, setBusinessTypes] = useState<LaunchBusinessType[]>([]);
  const [businessType, setBusinessType] = useState<string | null>(null);
  const [loadingBusinessTypes, setLoadingBusinessTypes] = useState(false);

  const loadBusinessTypes = async () => {
    setLoadingBusinessTypes(true);
    try {
      const response = await apiClient.getBusinessCategories({ launch: true });
      const options: LaunchBusinessType[] = (response?.data ?? []).map(
        (category: { slug: string; launch_label?: string; short_name?: string; name: string; description?: string }) => ({
          slug: category.slug,
          label: category.launch_label || category.short_name || category.name,
          description: category.description,
        }),
      );
      setBusinessTypes(options);
    } catch (err) {
      console.error('Failed to load business types:', err);
    } finally {
      setLoadingBusinessTypes(false);
    }
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError('');

    if (password !== confirmPassword) {
      setError('Passwords do not match');
      return;
    }

    if (password.length < 8) {
      setError('Password must be at least 8 characters');
      return;
    }

    setLoading(true);

    try {
      const backendJourney = journey ? journeyConfig[journey].backendValue : undefined;
      const response = await apiClient.register({ email, password, name, journey: backendJourney });
      let nextRoute = response.next_route || '/onboarding';
      if (journey === 'business' && businessType) {
        // Carry the chosen business type into onboarding so the correct
        // provider-type journey is entered and preselected (no Salon default).
        const separator = nextRoute.includes('?') ? '&' : '?';
        nextRoute = `${nextRoute}${separator}category=${encodeURIComponent(businessType)}`;
      }
      router.push(nextRoute);
    } catch (err: unknown) {
      console.error('Registration error:', err);
      const apiErr = err as {
        response?: { data?: { errors?: Record<string, string[]>; message?: string; error?: string } };
        message?: string;
      };
      const validationErrors = apiErr.response?.data?.errors;
      const firstValidationError = validationErrors
        ? Object.values(validationErrors).flat()[0]
        : null;
      const errorMessage =
        firstValidationError ||
        apiErr.response?.data?.message ||
        apiErr.response?.data?.error ||
        apiErr.message ||
        'Registration failed';
      setError(errorMessage);
    } finally {
      setLoading(false);
    }
  };

  const handleJourneySelect = (selectedJourney: Journey) => {
    setJourney(selectedJourney);
    if (selectedJourney === 'business') {
      // Reset any prior choice and load the launch-enabled business types.
      setBusinessType(null);
      void loadBusinessTypes();
    }
    setTimeout(() => setShowForm(true), 250);
  };

  const fieldClass =
    'w-full px-4 py-3 rounded-xl bg-field border border-field-border hover:border-field-border-hover text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-all duration-200 shadow-sm';

  return (
    <div className="min-h-screen flex flex-col bg-canvas text-ink relative overflow-hidden">
      {/* Subtle brand aura */}
      <div className="pointer-events-none absolute inset-0 overflow-hidden">
        <div className="absolute -top-48 left-1/2 -translate-x-1/2 w-[560px] h-[340px] rounded-full bg-brand-vivid/10 blur-[130px]" />
        <div className="absolute -bottom-48 right-0 w-[440px] h-[360px] rounded-full bg-brand-orchid/10 blur-[130px]" />
      </div>

      {/* Header */}
      <div className="relative z-10 flex items-center justify-between p-6 sm:p-8 md:px-12">
        <motion.div
          initial={{ opacity: 0, y: -10 }}
          animate={{ opacity: 1, y: 0 }}
          transition={{ duration: 0.5 }}
        >
          <Link href="/" className="inline-flex">
            <TybuelLogo size="md" animated />
          </Link>
        </motion.div>

        <div className="flex items-center gap-3">
          <ThemeToggleButton size="sm" />
          <motion.div
            initial={{ opacity: 0 }}
            animate={{ opacity: 1 }}
            transition={{ duration: 0.5, delay: 0.15 }}
          >
            <Link
              href="/login"
              className="text-ink-soft text-sm font-medium hover:text-brand-ink transition-colors duration-200"
            >
              Sign in →
            </Link>
          </motion.div>
        </div>
      </div>

      {/* Main content */}
      <div className="relative z-10 flex-1 flex items-center justify-center px-6 sm:px-8 md:px-12 pb-12">
        <AnimatePresence mode="wait">
          {!showForm ? (
            // Journey Selection Screen
            <motion.div
              key="journey-selection"
              className="w-full max-w-4xl"
              initial={{ opacity: 0, y: 20 }}
              animate={{ opacity: 1, y: 0 }}
              exit={{ opacity: 0, y: -20 }}
              transition={{ duration: 0.45 }}
            >
              <div className="text-center mb-12">
                <motion.h1
                  initial={{ opacity: 0, y: -10 }}
                  animate={{ opacity: 1, y: 0 }}
                  transition={{ duration: 0.5, delay: 0.08 }}
                  className="font-display text-3xl md:text-4xl font-bold text-ink mb-3 tracking-tight"
                >
                  What brings you to <span className="text-brand-gradient">TYBUEL</span>?
                </motion.h1>
                <motion.p
                  initial={{ opacity: 0, y: -10 }}
                  animate={{ opacity: 1, y: 0 }}
                  transition={{ duration: 0.5, delay: 0.15 }}
                  className="text-ink-soft text-sm sm:text-base"
                >
                  Choose your path in the beauty &amp; wellness ecosystem.
                </motion.p>
              </div>

              <div className="grid grid-cols-1 md:grid-cols-3 gap-5">
                {(Object.keys(journeyConfig) as Journey[]).map((key, index) => {
                  const config = journeyConfig[key];
                  const Icon = config.icon;
                  return (
                    <motion.button
                      key={key}
                      type="button"
                      onClick={() => handleJourneySelect(key)}
                      className="p-7 rounded-2xl bg-panel border border-edge hover:border-brand hover:bg-panel-2 shadow-sm hover:shadow-lg transition-all duration-200 text-center group cursor-pointer"
                      initial={{ opacity: 0, y: 20 }}
                      animate={{ opacity: 1, y: 0 }}
                      transition={{ duration: 0.45, delay: 0.2 + index * 0.08 }}
                      whileHover={{ y: -3 }}
                      whileTap={{ scale: 0.985 }}
                    >
                      <div className="flex flex-col items-center text-center gap-4">
                        <div className="w-14 h-14 rounded-2xl bg-panel-2 border border-edge group-hover:bg-brand/15 group-hover:border-brand/40 flex items-center justify-center transition-colors">
                          <Icon className="w-7 h-7 text-ink-soft group-hover:text-brand-ink transition-colors duration-200" />
                        </div>
                        <div className="flex-1">
                          <p className="text-ink font-semibold text-lg mb-1 font-display">{config.label}</p>
                          <p className="text-ink-soft text-sm">{config.subtitle}</p>
                        </div>
                      </div>
                    </motion.button>
                  );
                })}
              </div>
            </motion.div>
          ) : (
            // Form Screen
            <motion.div
              key="form"
              className="w-full max-w-[420px]"
              initial={{ opacity: 0, y: 20 }}
              animate={{ opacity: 1, y: 0 }}
              exit={{ opacity: 0, y: -20 }}
              transition={{ duration: 0.45 }}
            >
              {journey && (
                journey === 'business' && !businessType ? (
                  <>
                    {/* Business entry is provider-type-neutral: the launch-enabled
                        business type is chosen before account details. */}
                    <div className="mb-8">
                      <motion.div
                        initial={{ opacity: 0, y: -10 }}
                        animate={{ opacity: 1, y: 0 }}
                        className="flex items-center gap-3 mb-5"
                      >
                        <div className="flex items-center gap-2 px-3 py-1.5 rounded-full bg-brand/12 border border-brand/30">
                          <Check className="w-4 h-4 text-brand-ink" />
                          <span className="text-brand-ink text-sm font-semibold">Business</span>
                        </div>
                        <div className="flex-1 h-px bg-edge-soft" />
                      </motion.div>

                      <motion.h1
                        initial={{ opacity: 0, y: 10 }}
                        animate={{ opacity: 1, y: 0 }}
                        transition={{ delay: 0.08 }}
                        className="font-display text-2xl sm:text-3xl font-bold text-ink mb-2 tracking-tight"
                      >
                        What kind of business?
                      </motion.h1>
                      <motion.p
                        initial={{ opacity: 0, y: 10 }}
                        animate={{ opacity: 1, y: 0 }}
                        transition={{ delay: 0.14 }}
                        className="text-ink-soft text-sm"
                      >
                        Pick the type that fits you best.
                      </motion.p>
                    </div>

                    {loadingBusinessTypes ? (
                      <div className="flex items-center justify-center py-10">
                        <div className="w-6 h-6 border-2 border-brand/30 border-t-brand rounded-full animate-spin" />
                      </div>
                    ) : businessTypes.length === 0 ? (
                      <p className="text-ink-soft text-sm py-6">
                        Business types are unavailable right now. Please try again shortly.
                      </p>
                    ) : (
                      <div className="space-y-3">
                        {businessTypes.map((type, index) => (
                          <motion.button
                            key={type.slug}
                            type="button"
                            onClick={() => setBusinessType(type.slug)}
                            initial={{ opacity: 0, y: 12 }}
                            animate={{ opacity: 1, y: 0 }}
                            transition={{ duration: 0.3, delay: index * 0.06 }}
                            className="w-full p-5 rounded-2xl bg-panel border border-edge hover:border-brand hover:bg-panel-2 shadow-sm hover:shadow-lg transition-all duration-200 text-left cursor-pointer flex items-center justify-between gap-4"
                          >
                            <div>
                              <p className="text-ink font-semibold font-display">{type.label}</p>
                              {type.description && (
                                <p className="text-ink-soft text-xs mt-0.5">{type.description}</p>
                              )}
                            </div>
                            <ArrowRight className="w-5 h-5 text-ink-mute shrink-0" />
                          </motion.button>
                        ))}
                      </div>
                    )}

                    <div className="mt-8 pt-6 border-t border-edge-soft">
                      <button
                        type="button"
                        onClick={() => {
                          setShowForm(false);
                          setJourney(null);
                          setBusinessType(null);
                        }}
                        className="text-ink-soft text-sm font-medium hover:text-brand-ink transition-colors duration-200 cursor-pointer"
                      >
                        ← Back to journey selection
                      </button>
                    </div>
                  </>
                ) : (
                <>
                  <div className="mb-8">
                    <motion.div
                      initial={{ opacity: 0, y: -10 }}
                      animate={{ opacity: 1, y: 0 }}
                      className="flex items-center gap-3 mb-5"
                    >
                      <div className="flex items-center gap-2 px-3 py-1.5 rounded-full bg-brand/12 border border-brand/30">
                        <Check className="w-4 h-4 text-brand-ink" />
                        <span className="text-brand-ink text-sm font-semibold">{journeyConfig[journey].label}</span>
                      </div>
                      <div className="flex-1 h-px bg-edge-soft" />
                    </motion.div>

                    <motion.h1
                      initial={{ opacity: 0, y: 10 }}
                      animate={{ opacity: 1, y: 0 }}
                      transition={{ delay: 0.08 }}
                      className="font-display text-2xl sm:text-3xl font-bold text-ink mb-2 tracking-tight"
                    >
                      {journeyConfig[journey].selectedTitle}
                    </motion.h1>
                    <motion.p
                      initial={{ opacity: 0, y: 10 }}
                      animate={{ opacity: 1, y: 0 }}
                      transition={{ delay: 0.14 }}
                      className="text-ink-soft text-sm"
                    >
                      {journeyConfig[journey].selectedSubtitle}
                    </motion.p>
                  </div>

                  {error && (
                    <motion.div
                      initial={{ opacity: 0, y: -10 }}
                      animate={{ opacity: 1, y: 0 }}
                      className="bg-bad/10 border border-bad/25 rounded-xl p-3.5 mb-6"
                    >
                      <p className="text-bad text-xs font-medium">{error}</p>
                    </motion.div>
                  )}

                  <form onSubmit={handleSubmit} className="space-y-4">
                    <div>
                      <label className="block mb-2 text-xs tracking-widest uppercase text-ink-soft font-semibold font-mono">
                        Full name
                      </label>
                      <input
                        type="text"
                        value={name}
                        onChange={(e) => setName(e.target.value)}
                        className={fieldClass}
                        placeholder="Jane Doe"
                        required
                      />
                    </div>

                    <div>
                      <label className="block mb-2 text-xs tracking-widest uppercase text-ink-soft font-semibold font-mono">
                        Email
                      </label>
                      <input
                        type="email"
                        value={email}
                        onChange={(e) => setEmail(e.target.value)}
                        className={fieldClass}
                        placeholder="you@example.com"
                        required
                      />
                    </div>

                    <div>
                      <label className="block mb-2 text-xs tracking-widest uppercase text-ink-soft font-semibold font-mono">
                        Password
                      </label>
                      <div className="relative">
                        <input
                          type={showPassword ? 'text' : 'password'}
                          value={password}
                          onChange={(e) => setPassword(e.target.value)}
                          className={`${fieldClass} pr-11`}
                          placeholder="••••••••"
                          required
                        />
                        <button
                          type="button"
                          onClick={() => setShowPassword(!showPassword)}
                          aria-label={showPassword ? 'Hide password' : 'Show password'}
                          className="absolute right-3.5 top-1/2 -translate-y-1/2 text-ink-mute hover:text-brand-ink transition-colors duration-200 cursor-pointer"
                        >
                          {showPassword ? <EyeOff size={16} /> : <Eye size={16} />}
                        </button>
                      </div>
                    </div>

                    <div>
                      <label className="block mb-2 text-xs tracking-widest uppercase text-ink-soft font-semibold font-mono">
                        Confirm password
                      </label>
                      <div className="relative">
                        <input
                          type={showConfirmPassword ? 'text' : 'password'}
                          value={confirmPassword}
                          onChange={(e) => setConfirmPassword(e.target.value)}
                          className={`${fieldClass} pr-11`}
                          placeholder="••••••••"
                          required
                        />
                        <button
                          type="button"
                          onClick={() => setShowConfirmPassword(!showConfirmPassword)}
                          aria-label={showConfirmPassword ? 'Hide confirm password' : 'Show confirm password'}
                          className="absolute right-3.5 top-1/2 -translate-y-1/2 text-ink-mute hover:text-brand-ink transition-colors duration-200 cursor-pointer"
                        >
                          {showConfirmPassword ? <EyeOff size={16} /> : <Eye size={16} />}
                        </button>
                      </div>
                    </div>

                    <div className="pt-2">
                      <motion.button
                        type="submit"
                        disabled={loading}
                        className="w-full py-3.5 rounded-xl font-semibold text-on-brand transition-all duration-300 bg-brand-gradient shadow-lg shadow-brand/25 hover:brightness-110 cursor-pointer disabled:opacity-50"
                        whileHover={{ scale: 1.015 }}
                        whileTap={{ scale: 0.985 }}
                      >
                        {loading ? 'Creating...' : 'Begin →'}
                      </motion.button>
                    </div>
                  </form>

                  <div className="mt-8 pt-6 border-t border-edge-soft">
                    <button
                      type="button"
                      onClick={() => {
                        setShowForm(false);
                        setJourney(null);
                      }}
                      className="text-ink-soft text-sm font-medium hover:text-brand-ink transition-colors duration-200 cursor-pointer"
                    >
                      ← Back to journey selection
                    </button>
                  </div>
                </>
                )
              )}
            </motion.div>
          )}
        </AnimatePresence>
      </div>
    </div>
  );
}
