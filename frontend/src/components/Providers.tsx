'use client';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { ThemeProvider as CustomThemeProvider, useTheme } from '@/contexts/ThemeContext';
import { FlowSessionProvider } from '@/components/flow/FlowSessionProvider';
import { apiClient } from '@/lib/api-client';

function PersonalPreferenceBootstrap() {
  const { setTheme } = useTheme();
  useEffect(() => {
    let active = true;
    let media: MediaQueryList | null = null;
    let themeListener: (() => void) | null = null;
    const apply = (mode: string, reduceMotion: boolean, atmosphere: string, workspaceMaterial: string) => {
      setTheme(mode === 'system' ? (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'noir' : 'light') : mode === 'light' ? 'light' : 'noir');
      document.documentElement.dataset.reducedMotion = reduceMotion ? 'true' : 'false';
      document.documentElement.dataset.workspaceAtmosphere = atmosphere === 'quiet' ? 'quiet' : 'expressive';
      document.documentElement.dataset.workspaceMaterial = workspaceMaterial || 'adaptive';
    };
    apiClient.getPersonalPreferences().then((result) => {
      if (!active) return;
      const prefs = result?.preferences ?? {};
      apply(prefs.theme_mode ?? 'dark', !!prefs.reduced_motion, prefs.atmosphere ?? 'expressive', prefs.workspace_material ?? 'adaptive');
      if (prefs.theme_mode === 'system') {
        media = window.matchMedia('(prefers-color-scheme: dark)');
        themeListener = () => apply('system', !!prefs.reduced_motion, prefs.atmosphere ?? 'expressive', prefs.workspace_material ?? 'adaptive');
        media.addEventListener('change', themeListener);
      }
    }).catch(() => undefined);
    return () => { active = false; if (media && themeListener) media.removeEventListener('change', themeListener); };
  }, [setTheme]);
  return null;
}

export default function Providers({ children }: { children: React.ReactNode }) {
  const [queryClient] = useState(() => new QueryClient({
    defaultOptions: {
      queries: {
        staleTime: 1000 * 60 * 5, // 5 minutes
        refetchOnWindowFocus: false,
      },
    },
  }));

  return (
    <QueryClientProvider client={queryClient}>
      <CustomThemeProvider>
        <PersonalPreferenceBootstrap />
        <FlowSessionProvider>{children}</FlowSessionProvider>
      </CustomThemeProvider>
    </QueryClientProvider>
  );
}
