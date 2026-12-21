'use client';

import { useState } from 'react';
import { useRouter } from 'next/navigation';
import { useOnboarding } from '@/contexts/OnboardingContext';
import { useCategory } from '@/contexts/CategoryContext';
import { resolveLandingRoute } from '@/lib/organization';
import { apiClient } from '@/lib/api-client';
import { motion, AnimatePresence } from 'framer-motion';
import { Crown, CheckCircle2, ArrowRight, Loader2, Copy, Check } from 'lucide-react';
import BringingProviderToLife from '../BringingProviderToLife';
import { TybuelMark } from '@/components/ui/TybuelLogo';

export default function CelebrationScene() {
  const router = useRouter();
  const { providerData, staff, services, resetOnboarding, completeOnboarding, loading } = useOnboarding();
  const { terminology } = useCategory();
  const [isBringingToLife, setIsBringingToLife] = useState(false);
  const [error, setError] = useState('');
  const [copied, setCopied] = useState(false);
  // Authoritative workspace slug, taken from the completion RESPONSE (the
  // server generates it). Never derived from client draft state (PR-2 D2).
  const [completedSlug, setCompletedSlug] = useState<string | null>(null);

  // Resolve the domain dynamically based on current window location
  const getSalonLink = () => {
    const slug = completedSlug || providerData.draftSlug || 'your-space';
    if (typeof window !== 'undefined') {
      const origin = window.location.origin; // e.g. http://localhost:3000
      // Strip protocol to match the display aesthetic
      const cleanDomain = origin.replace(/https?:\/\//, '');
      return `${cleanDomain}/${slug}`;
    }
    return `tybuel.com/${slug}`;
  };

  const providerLink = getSalonLink();

  // Optional things they might have skipped
  const finishLater = [
    { id: 'logo', label: 'Add your logo', done: !!providerData.logo },
    { id: 'desc', label: `Add a ${terminology.business.toLowerCase()} description`, done: !!providerData.description },
    { id: 'staff-photos', label: 'Add team photos', done: staff.every(s => s.photo) && staff.length > 0 },
    { id: 'more-services', label: 'Add more services', done: services.length > 2 },
  ].filter(item => !item.done);

  const handleCopy = () => {
    navigator.clipboard.writeText(providerLink);
    setCopied(true);
    setTimeout(() => setCopied(false), 2000);
  };

  const handleLaunch = async () => {
    setError('');
    setIsBringingToLife(true);
    try {
      // Completion is idempotent server-side: a repeated or interrupted click
      // replays the existing workspace instead of creating a duplicate (D4).
      const result = await completeOnboarding();
      const slug: string =
        (typeof result?.slug === 'string' && result.slug) ||
        (typeof result?.salon?.slug === 'string' && result.salon.slug) ||
        '';
      setCompletedSlug(slug || null);

      // Route through the canonical landing resolver — the same decision used
      // by login/home — with the server-returned slug as the workspace
      // fallback. Never build a route from client draft state (PR-2 D2).
      let destination = slug ? `/${slug}/dashboard` : '/dashboard';
      try {
        const payload = await apiClient.getCurrentUser();
        const landing = resolveLandingRoute(payload);
        if (landing && landing !== '/dashboard' && landing !== '/onboarding' && landing !== '/') {
          destination = landing;
        }
      } catch {
        // Keep the slug-based workspace route; a failed payload fetch must
        // never strand the user on the celebration screen.
      }

      // The delay is a visual flourish only — navigation uses replace() so the
      // completed wizard never sits in history, and if the navigation is
      // interrupted the onboarding gate routes a completed session correctly.
      setTimeout(() => {
        resetOnboarding();
        router.replace(destination);
      }, 4000);
    } catch (err) {
      // Surface the server's actual contract message (e.g. the 422 for a
      // missing primary-location address) instead of a generic string.
      const data = (err as {
        response?: { data?: { errors?: Record<string, string[]>; message?: string } };
      })?.response?.data;
      const validationMessages = data?.errors
        ? Object.values(data.errors).flat().join(' ')
        : '';
      setError(
        validationMessages ||
        data?.message ||
        'Something went wrong. Please try again.'
      );
      setIsBringingToLife(false);
    }
  };

  return (
    <>
      <AnimatePresence>
        {isBringingToLife && <BringingProviderToLife onComplete={() => {}} />}
      </AnimatePresence>

      {!isBringingToLife && (
        <div className="min-h-screen flex items-center justify-center p-6 relative overflow-hidden bg-canvas">
          {/* Atmospheric TYBUEL glow background */}
          <div className="absolute inset-0 bg-gradient-to-br from-brand/15 via-brand-2/8 to-transparent" />
          <div className="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2 w-[600px] h-[600px] rounded-full bg-brand/[0.06] blur-3xl pointer-events-none" />

          <motion.div
            initial={{ opacity: 0, scale: 0.96 }}
            animate={{ opacity: 1, scale: 1 }}
            transition={{ duration: 0.6, ease: [0.16, 1, 0.3, 1] }}
            className="relative z-10 w-full max-w-lg text-center flex flex-col items-center"
          >
            {/* Brand Emblem */}
            <motion.div
              initial={{ opacity: 0, y: -20, scale: 0.8 }}
              animate={{ opacity: 1, y: 0, scale: 1 }}
              transition={{ delay: 0.2, duration: 0.5, ease: [0.16, 1, 0.3, 1] }}
              className="flex justify-center mb-8"
            >
              <div className="w-20 h-20 rounded-3xl bg-panel border border-brand/30 flex items-center justify-center shadow-2xl shadow-brand/25">
                <TybuelMark size={48} animated />
              </div>
            </motion.div>

            {/* Headline */}
            <motion.div
              initial={{ opacity: 0, y: 20 }}
              animate={{ opacity: 1, y: 0 }}
              transition={{ delay: 0.3, duration: 0.5 }}
            >
              <h1 className="font-display text-4xl md:text-5xl font-bold text-ink mb-4 leading-tight">
                Your {terminology.business.toLowerCase()} is live 🎉
              </h1>
              <p className="text-ink-soft text-lg mb-8 max-w-sm mx-auto">
                <span className="font-semibold text-ink">{providerData.name || `Your ${terminology.business}`}</span> is now connected on TYBUEL.
              </p>
            </motion.div>

            {/* Link Sharing */}
            <motion.div
              initial={{ opacity: 0, y: 16 }}
              animate={{ opacity: 1, y: 0 }}
              transition={{ delay: 0.45, duration: 0.5 }}
              className="w-full bg-panel border border-edge-soft rounded-2xl p-6 mb-8 text-left"
            >
              <p className="text-xs text-ink-mute tracking-widest uppercase font-semibold mb-3">Share your {terminology.business.toLowerCase()}</p>
              <div className="flex items-center gap-3">
                <div className="flex-1 bg-panel-2 border border-edge rounded-xl px-4 py-3 font-mono text-sm text-brand-ink overflow-hidden text-ellipsis">
                  {providerLink}
                </div>
                <button
                  onClick={handleCopy}
                  className="w-12 h-12 flex-shrink-0 flex items-center justify-center bg-panel-2 hover:bg-panel border border-edge rounded-xl transition cursor-pointer"
                >
                  {copied ? <Check className="w-5 h-5 text-ok" /> : <Copy className="w-5 h-5 text-ink-soft" />}
                </button>
              </div>
            </motion.div>

            {/* Finish Later Checklist */}
            {finishLater.length > 0 && (
              <motion.div
                initial={{ opacity: 0, y: 16 }}
                animate={{ opacity: 1, y: 0 }}
                transition={{ delay: 0.55, duration: 0.5 }}
                className="w-full mb-10 text-left"
              >
                <p className="text-xs text-ink-mute tracking-widest uppercase font-semibold mb-3">Finish these later</p>
                <div className="space-y-3">
                  {finishLater.map(item => (
                    <div key={item.id} className="flex items-center gap-3 text-ink-soft text-sm">
                      <div className="w-4 h-4 rounded-full border border-edge-strong" />
                      {item.label}
                    </div>
                  ))}
                </div>
              </motion.div>
            )}

            {/* Error */}
            {error && (
              <p className="text-bad text-sm mb-4">{error}</p>
            )}

            {/* CTA */}
            <motion.button
              initial={{ opacity: 0, y: 16 }}
              animate={{ opacity: 1, y: 0 }}
              transition={{ delay: 0.7, duration: 0.5 }}
              onClick={handleLaunch}
              disabled={loading}
              className="w-full sm:w-auto inline-flex items-center justify-center gap-3 px-10 py-4 bg-gradient-to-r from-brand to-brand-2 text-on-brand rounded-2xl font-semibold text-lg hover:brightness-110 active:scale-[0.97] transition-all duration-300 shadow-2xl shadow-brand/25 disabled:opacity-60 disabled:cursor-not-allowed cursor-pointer"
            >
              {loading ? (
                <>
                  <Loader2 className="w-5 h-5 animate-spin" />
                  Creating Dashboard…
                </>
              ) : (
                <>
                  Go to Dashboard
                  <ArrowRight className="w-5 h-5" />
                </>
              )}
            </motion.button>
          </motion.div>
        </div>
      )}
    </>
  );
}
