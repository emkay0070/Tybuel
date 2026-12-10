'use client';

import { useEffect, useState } from 'react';
import { useRouter } from 'next/navigation';
import { apiClient } from '@/lib/api-client';
import { resolveLandingRoute } from '@/lib/organization';
import { OnboardingProvider } from '@/contexts/OnboardingContext';
import OnboardingFlow from '@/components/onboarding/OnboardingFlow';
import { TybuelMark } from '@/components/ui/TybuelLogo';

// The backend route that means "this user still needs onboarding".
const ONBOARDING_ROUTE = '/onboarding';

export default function OnboardingPage() {
  const router = useRouter();
  const [gateState, setGateState] = useState<'checking' | 'ready' | 'error'>('checking');
  const [retryCount, setRetryCount] = useState(0);

  useEffect(() => {
    let cancelled = false;

    async function guard() {
      // No session at all — onboarding is an authenticated area.
      if (!localStorage.getItem('auth_token')) {
        router.replace('/login');
        return;
      }

      try {
        // This endpoint exposes the exact completed flag guarded by draft writes.
        const session = await apiClient.getOnboardingSession();

        if (session?.completed) {
          const user = await apiClient.getCurrentUser();
          // Organization owners/admins land in the Console; everyone else keeps
          // the backend-provided route. Never bounce back into onboarding.
          const landing = resolveLandingRoute(user);
          router.replace(landing === ONBOARDING_ROUTE ? '/dashboard' : landing);
          return;
        }
      } catch {
        // Fail closed: mounting the flow without confirming status can trigger
        // draft writes that the backend correctly rejects for completed users.
        if (!cancelled) setGateState('error');
        return;
      }

      if (!cancelled) setGateState('ready');
    }

    void guard();
    return () => {
      cancelled = true;
    };
  }, [retryCount, router]);

  if (gateState === 'checking') {
    return (
      <div className="min-h-screen flex items-center justify-center bg-canvas">
        <div className="relative flex items-center justify-center">
          <div className="w-14 h-14 border-2 border-brand/20 border-t-brand rounded-full animate-spin" />
          <div className="absolute inset-0 flex items-center justify-center">
            <TybuelMark size={24} />
          </div>
        </div>
      </div>
    );
  }

  if (gateState === 'error') {
    return (
      <div className="min-h-screen flex flex-col items-center justify-center gap-4 bg-canvas px-6 text-center">
        <p className="text-ink-soft">We could not verify your onboarding status.</p>
        <button
          type="button"
          onClick={() => {
            setGateState('checking');
            setRetryCount((count) => count + 1);
          }}
          className="rounded-xl bg-brand px-5 py-3 font-semibold text-on-brand"
        >
          Try again
        </button>
      </div>
    );
  }

  return (
    <OnboardingProvider>
      <OnboardingFlow />
    </OnboardingProvider>
  );
}
