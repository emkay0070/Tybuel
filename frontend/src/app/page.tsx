'use client';

import { useEffect, useState } from 'react';
import { useRouter } from 'next/navigation';
import { apiClient } from '@/lib/api-client';
import { resolveLandingRoute } from '@/lib/organization';
import WelcomePage from './welcome/page';
import { TybuelMark } from '@/components/ui/TybuelLogo';

/**
 * Root page — TYBUEL platform home.
 *
 * Visitors with no session see the landing page.
 * Authenticated users are redirected to wherever the backend tells them to go
 * (dashboard, onboarding, portal, etc.) via the `next_route` field on the
 * /auth/me response.
 */
export default function RootPage() {
  const router = useRouter();
  const [isCheckingAuth, setIsCheckingAuth] = useState(true);

  useEffect(() => {
    async function resolveRoute() {
      if (typeof window === 'undefined') return;
      const token = localStorage.getItem('auth_token');

      // No token — unauthenticated visitor, stay here (landing page)
      if (!token) {
        setIsCheckingAuth(false);
        return;
      }

      try {
        // Backend is the single source of truth — it tells us where to go,
        // except that Organization owners/admins land in the Console.
        const data = await apiClient.getCurrentUser();
        router.replace(resolveLandingRoute(data));
      } catch {
        // Token is invalid / expired — clear it and show landing page
        localStorage.removeItem('auth_token');
        setIsCheckingAuth(false);
      }
    }

    resolveRoute();
  }, [router]);

  // Show a brief spinner while we check the backend for an active session
  if (isCheckingAuth) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-canvas">
        <div className="flex flex-col items-center gap-4">
          <div className="relative flex items-center justify-center">
            <div className="w-14 h-14 border-2 border-brand/20 border-t-brand rounded-full animate-spin" />
            <div className="absolute inset-0 flex items-center justify-center">
              <TybuelMark size={24} />
            </div>
          </div>
          <p className="text-ink-soft text-sm font-sans tracking-wide">Connecting to TYBUEL…</p>
        </div>
      </div>
    );
  }

  // Unauthenticated users get the premium landing experience!
  return <WelcomePage />;
}
