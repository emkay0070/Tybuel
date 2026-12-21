'use client';

import { useOnboarding, SCENES, SCENE_META } from '@/contexts/OnboardingContext';
import { CategoryProvider, useCategory } from '@/contexts/CategoryContext';
import { apiClient } from '@/lib/api-client';
import type { ComponentType } from 'react';
import { useEffect, useRef } from 'react';
import { motion, AnimatePresence } from 'framer-motion';
import { Cloud, Smartphone } from 'lucide-react';
import TybuelLogo from '@/components/ui/TybuelLogo';
import { ThemeToggleButton } from '@/components/ui/ThemeToggleButton';

// Scene components
import WelcomeScene from './scenes/WelcomeScene';
import ProviderIdentityScene from './scenes/ProviderIdentityScene';
import ProviderStoryScene from './scenes/ProviderStoryScene';
import BusinessProfileScene from './scenes/BusinessProfileScene';
import ProviderContactScene from './scenes/ProviderContactScene';
import TeamScene from './scenes/TeamScene';
import ServicesScene from './scenes/ServicesScene';
import WorkspaceScene from './scenes/WorkspaceScene';
import LaunchPreviewScene from './scenes/LaunchPreviewScene';
import MembershipScene from './scenes/MembershipScene';
import CelebrationScene from './scenes/CelebrationScene';
import ProviderProfileRenderer from '../provider/ProviderProfileRenderer';
import { TybuelMark } from '@/components/ui/TybuelLogo';

const sceneComponents: Record<string, ComponentType> = {
  'welcome':           WelcomeScene,
  'provider-identity': ProviderIdentityScene,
  'provider-story':    ProviderStoryScene,
  'business-profile':  BusinessProfileScene,
  'provider-contact':  ProviderContactScene,
  'team':              TeamScene,
  'services':          ServicesScene,
  'workspace':         WorkspaceScene,
  'launch-preview':    LaunchPreviewScene,
  'membership':        MembershipScene,
  'celebration':       CelebrationScene,
};

export default function OnboardingFlow() {
  return (
    <CategoryProvider>
      <OnboardingScenes />
    </CategoryProvider>
  );
}

function OnboardingScenes() {
  const { scene, progress, isSaving, hydrated, providerData, setProviderData, services, staff, workspaceData, showMobilePreview, setShowMobilePreview } = useOnboarding();
  const { category, setCategorySlug } = useCategory();
  const seededCategory = useRef(false);

  // The business type is chosen before the account is created (register screen)
  // and carried in as `?category=<slug>`. Onboarding no longer asks for it a
  // second time, so resolve it here and seed the provider type — the plan step
  // and the category terminology both depend on it. When the query param is
  // absent (reload/resume) fall back to the business category saved on the draft.
  //
  // Waits for `hydrated` so it never races the draft rehydration (a category
  // restored from the draft must not be clobbered by a stale query param, and
  // vice versa).
  useEffect(() => {
    if (!hydrated || seededCategory.current || providerData.category) return;
    if (typeof window === 'undefined') return;
    seededCategory.current = true;

    const resolve = async () => {
      const slug = new URLSearchParams(window.location.search).get('category');
      if (!slug) return;

      try {
        const res = await apiClient.getBusinessCategories({ launch: true });
        const match = (res?.data ?? []).find((c: { slug: string }) => c.slug === slug);
        if (match) {
          setProviderData({
            ...providerData,
            category: match.slug,
            providerType: match.provider_type ?? '',
          });
        }
      } catch {
        // Leave the selection empty; the plan step surfaces an actionable error.
      }
    };

    void resolve();
    // Runs once hydration completes; setProviderData is intentionally not a
    // dependency.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [hydrated]);

  // Render nothing but a quiet loader until the saved draft has been applied:
  // prevents a flash of the welcome scene (and of scene 1) when resuming a
  // draft deeper in the wizard (PR-2 D1). Placed after every hook so the
  // hook order stays unconditional.

  // Keep the terminology context in sync with the chosen business category.
  useEffect(() => {
    if (providerData.category) setCategorySlug(providerData.category);
  }, [providerData.category, setCategorySlug]);

  if (!hydrated) {
    return (
      <div className="h-screen w-full bg-canvas text-ink flex items-center justify-center">
        <div className="relative flex items-center justify-center">
          <div className="w-14 h-14 border-2 border-brand/20 border-t-brand rounded-full animate-spin" />
          <div className="absolute inset-0 flex items-center justify-center">
            <TybuelMark size={24} />
          </div>
        </div>
      </div>
    );
  }

  const CurrentScene = sceneComponents[scene];
  const meta = SCENE_META[scene];

  const showHeader = !['welcome', 'celebration', 'launch-preview'].includes(scene);
  const showPreviewPane = !['welcome', 'celebration', 'launch-preview'].includes(scene);
  const isFullScreenScene = ['welcome', 'celebration', 'launch-preview'].includes(scene);

  // The preview reflects the same data the public profile will show: resolve the
  // readable category label (never the raw slug) and the opening hours captured
  // in the workspace step.
  const previewProviderData = {
    ...providerData,
    category: category?.short_name || category?.name || providerData.category,
  };
  const previewHours = workspaceData.workingDays
    .map((day) => ({ day, ...(workspaceData.openingHours[day] ?? { open: '', close: '' }) }))
    .filter((h) => h.open && h.close);

  const remainingScenes = SCENES.filter((s) => !['welcome', 'celebration', 'launch-preview'].includes(s));
  const currentIndex = remainingScenes.indexOf(scene as (typeof remainingScenes)[number]);
  const minutesLeft = Math.max(1, Math.ceil(((remainingScenes.length - currentIndex - 1) * 45) / 60));

  return (
    <div className="h-screen w-full bg-canvas text-ink flex flex-col relative overflow-hidden">
        {/* === Ambient background === */}
        <div className="pointer-events-none absolute inset-0 z-0">
          <div className="absolute -top-48 -left-48 w-[600px] h-[600px] rounded-full bg-brand-vivid/10 blur-3xl" />
          <div className="absolute -bottom-48 -right-48 w-[700px] h-[700px] rounded-full bg-brand-orchid/10 blur-3xl" />
          <div
            className="absolute inset-0 opacity-[0.025]"
            style={{
              backgroundImage:
                'linear-gradient(to right, var(--brand) 1px, transparent 1px), linear-gradient(to bottom, var(--brand) 1px, transparent 1px)',
              backgroundSize: '64px 64px',
            }}
          />
          <motion.div
            className="absolute w-72 h-72 rounded-full bg-brand-vivid/[0.06] blur-3xl"
            animate={{ x: [0, 40, 0], y: [0, -30, 0] }}
            transition={{ duration: 18, repeat: Infinity, ease: 'easeInOut' }}
            style={{ top: '20%', left: '60%' }}
          />
          <motion.div
            className="absolute w-56 h-56 rounded-full bg-brand-orchid/[0.07] blur-2xl"
            animate={{ x: [0, -30, 0], y: [0, 40, 0] }}
            transition={{ duration: 22, repeat: Infinity, ease: 'easeInOut', delay: 4 }}
            style={{ top: '55%', left: '15%' }}
          />
        </div>

        {/* === Persistent header === */}
        <AnimatePresence>
          {showHeader && (
            <motion.header
              key="onboarding-header"
              initial={{ opacity: 0, y: -16 }}
              animate={{ opacity: 1, y: 0 }}
              exit={{ opacity: 0, y: -16 }}
              transition={{ duration: 0.4, ease: [0.16, 1, 0.3, 1] }}
              className="relative z-20 flex flex-col gap-3 px-6 pt-4 pb-4 border-b border-edge-soft bg-panel/75 backdrop-blur-xl"
            >
              <div className="flex items-center justify-between max-w-2xl mx-auto w-full">
                <TybuelLogo size="sm" animated />

                <div className="flex items-center gap-3">
                  <AnimatePresence>
                    {isSaving && (
                      <motion.div
                        initial={{ opacity: 0 }}
                        animate={{ opacity: 1 }}
                        exit={{ opacity: 0 }}
                        className="flex items-center gap-1.5 text-ink-soft text-xs"
                      >
                        <Cloud className="w-3 h-3 animate-pulse text-brand-ink" />
                        Saving…
                      </motion.div>
                    )}
                  </AnimatePresence>
                  <span className="text-ink-mute text-xs font-mono">
                    About {minutesLeft} min left
                  </span>
                  <ThemeToggleButton size="sm" />
                </div>
              </div>

              <div className="max-w-2xl mx-auto w-full">
                <div className="flex items-center justify-between mb-1.5">
                  <span className="text-ink-soft text-xs font-semibold">{meta.group}</span>
                  <span className="text-ink-mute text-xs font-mono">{progress}%</span>
                </div>
                <div className="h-1.5 bg-panel-2 border border-edge-soft rounded-full overflow-hidden">
                  <motion.div
                    className="h-full bg-brand-gradient rounded-full"
                    initial={false}
                    animate={{ width: `${progress}%` }}
                    transition={{ duration: 0.6, ease: [0.16, 1, 0.3, 1] }}
                  />
                </div>
              </div>
            </motion.header>
          )}
        </AnimatePresence>

        {/* === Scene area === */}
        <div className="relative z-10 flex-1 flex flex-col lg:flex-row w-full h-full overflow-hidden">
          {isFullScreenScene ? (
            <AnimatePresence mode="wait" initial={false}>
              <motion.div
                key={scene}
                initial={{ opacity: 0 }}
                animate={{ opacity: 1 }}
                exit={{ opacity: 0 }}
                transition={{ duration: 0.45 }}
                className="flex-1 w-full h-full overflow-y-auto"
              >
                {CurrentScene && <CurrentScene />}
              </motion.div>
            </AnimatePresence>
          ) : (
            <>
              {/* Left pane: Forms */}
              <div className="flex-1 flex flex-col h-full relative z-10 overflow-y-auto overflow-x-hidden scroll-smooth lg:items-center">
                <AnimatePresence mode="wait" initial={false}>
                  <motion.div
                    key={scene}
                    initial={{ opacity: 0, x: 32, filter: 'blur(4px)' }}
                    animate={{ opacity: 1, x: 0, filter: 'blur(0px)' }}
                    exit={{ opacity: 0, x: -32, filter: 'blur(4px)' }}
                    transition={{ duration: 0.38, ease: [0.16, 1, 0.3, 1] }}
                    className="flex-1 flex flex-col min-h-full w-full lg:max-w-2xl"
                  >
                    {CurrentScene && <CurrentScene />}
                  </motion.div>
                </AnimatePresence>
              </div>

              {/* Right pane: Desktop Preview */}
              <AnimatePresence>
                {showPreviewPane && (
                  <motion.div
                    initial={{ opacity: 0, x: 20 }}
                    animate={{ opacity: 1, x: 0 }}
                    exit={{ opacity: 0, x: 20 }}
                    transition={{ duration: 0.5, delay: 0.1 }}
                    className="hidden lg:flex w-[400px] xl:w-[500px] h-full border-l border-edge-soft bg-panel/60 z-20 flex-col shadow-2xl relative"
                  >
                    <div className="flex-1 w-full h-full p-6 xl:p-12 flex items-center justify-center backdrop-blur-2xl">
                      <div className="w-[375px] h-[812px] bg-canvas rounded-[3rem] border-[8px] border-[#1A073D] overflow-hidden shadow-2xl relative flex flex-col ring-1 ring-brand/25 shrink-0 transform scale-90 xl:scale-100 origin-center transition-transform">
                        <div className="absolute top-0 inset-x-0 h-7 flex justify-center z-50">
                          <div className="w-32 h-6 bg-[#1A073D] rounded-b-3xl" />
                        </div>

                        <ProviderProfileRenderer
                          mode="preview"
                          providerData={previewProviderData}
                          hours={previewHours}
                          services={services}
                          team={staff}
                        />
                      </div>
                    </div>
                  </motion.div>
                )}
              </AnimatePresence>
            </>
          )}
        </div>

        {/* Mobile Preview Bottom Sheet Toggle */}
        {showPreviewPane && (
          <div className="lg:hidden absolute bottom-6 right-6 z-50">
            <button
              onClick={() => setShowMobilePreview(true)}
              aria-label="Open mobile site preview"
              className="w-14 h-14 rounded-full bg-brand-gradient text-on-brand shadow-xl shadow-brand/35 flex items-center justify-center hover:scale-105 active:scale-95 transition-transform cursor-pointer"
            >
              <Smartphone className="w-6 h-6" />
            </button>
          </div>
        )}

        {/* Mobile Preview Bottom Sheet */}
        <AnimatePresence>
          {showMobilePreview && (
            <>
              <motion.div
                initial={{ opacity: 0 }}
                animate={{ opacity: 1 }}
                exit={{ opacity: 0 }}
                onClick={() => setShowMobilePreview(false)}
                className="fixed inset-0 bg-[var(--overlay)] backdrop-blur-sm z-[100] lg:hidden"
              />
              <motion.div
                initial={{ y: '100%' }}
                animate={{ y: 0 }}
                exit={{ y: '100%' }}
                transition={{ type: 'spring', damping: 25, stiffness: 200 }}
                className="fixed inset-x-0 bottom-0 h-[85vh] bg-panel rounded-t-3xl border-t border-edge z-[101] overflow-hidden flex flex-col lg:hidden"
              >
                <div className="w-full flex justify-center pt-3 pb-2">
                  <div className="w-12 h-1.5 rounded-full bg-edge-strong" />
                </div>
                <div className="flex-1 overflow-hidden relative">
                  <ProviderProfileRenderer
                    mode="preview"
                    providerData={previewProviderData}
                    hours={previewHours}
                    services={services}
                    team={staff}
                  />
                </div>
              </motion.div>
            </>
          )}
        </AnimatePresence>
      </div>
  );
}
