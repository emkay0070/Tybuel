'use client';

import { createContext, useCallback, useContext, useEffect, useMemo, useSyncExternalStore, ReactNode } from 'react';

export type ThemePreset = 'noir' | 'apple-store' | 'vision-pro' | 'modern-glass' | 'light';

interface ThemePresetConfig {
  name: string;
  description: string;
  colors: {
    background: string;
    surface: string;
    card: string;
    border: string;
    text: string;
    textSecondary: string;
    accent: string;
  };
  effects: {
    blur: string;
    shadow: string;
    glass: boolean;
  };
}

const THEME_PRESETS: Record<ThemePreset, ThemePresetConfig> = {
  noir: {
    name: 'TYBUEL Noir',
    description: 'Neutral near-black, violet accent, crisp text',
    colors: {
      background: '#0E0D12',
      surface: '#16151D',
      card: '#1E1C27',
      border: 'rgba(255, 255, 255, 0.12)',
      text: '#ECEAF3',
      textSecondary: '#A5A1B8',
      accent: '#7C1CF0',
    },
    effects: {
      blur: 'blur(24px)',
      shadow: '0 8px 32px rgba(4, 2, 16, 0.6)',
      glass: true,
    },
  },
  'apple-store': {
    name: 'Apple Store',
    description: 'Clean, minimalist, bright',
    colors: {
      background: '#F5F5F7',
      surface: '#FFFFFF',
      card: '#FFFFFF',
      border: 'rgba(0,0,0,0.08)',
      text: '#1D1D1F',
      textSecondary: 'rgba(0,0,0,0.6)',
      accent: '#0071E3',
    },
    effects: {
      blur: 'blur(20px)',
      shadow: '0 4px 24px rgba(0,0,0,0.06)',
      glass: false,
    },
  },
  'vision-pro': {
    name: 'Vision Pro',
    description: 'Spatial, ethereal, depth',
    colors: {
      background: '#000000',
      surface: 'rgba(255,255,255,0.05)',
      card: 'rgba(255,255,255,0.08)',
      border: 'rgba(255,255,255,0.15)',
      text: '#FFFFFF',
      textSecondary: 'rgba(255,255,255,0.5)',
      accent: '#0A84FF',
    },
    effects: {
      blur: 'blur(40px)',
      shadow: '0 0 60px rgba(0,0,0,0.3)',
      glass: true,
    },
  },
  'modern-glass': {
    name: 'Modern Glass',
    description: 'Contemporary, translucent, sleek',
    colors: {
      background: '#0F172A',
      surface: 'rgba(30,41,59,0.8)',
      card: 'rgba(51,65,85,0.6)',
      border: 'rgba(148,163,184,0.1)',
      text: '#F1F5F9',
      textSecondary: 'rgba(148,163,184,0.7)',
      accent: '#38BDF8',
    },
    effects: {
      blur: 'blur(16px)',
      shadow: '0 8px 32px rgba(0,0,0,0.2)',
      glass: true,
    },
  },
  light: {
    name: 'TYBUEL Light',
    description: 'Luminous daylight violet & soft lilac',
    colors: {
      background: '#FAF8FF',
      surface: '#F2EBFD',
      card: '#FFFFFF',
      border: 'rgba(18, 6, 43, 0.14)',
      text: '#12062B',
      textSecondary: '#46336E',
      accent: '#7C1CF0',
    },
    effects: {
      blur: 'blur(12px)',
      shadow: '0 4px 16px rgba(58, 2, 153, 0.08)',
      glass: false,
    },
  },
};

interface ThemeContextType {
  theme: ThemePreset;
  setTheme: (theme: ThemePreset) => void;
  themeConfig: ThemePresetConfig;
  allPresets: typeof THEME_PRESETS;
}

const ThemeContext = createContext<ThemeContextType | undefined>(undefined);

let currentTheme: ThemePreset = 'noir';
const themeListeners = new Set<() => void>();
const subscribeToTheme = (listener: () => void) => {
  themeListeners.add(listener);
  return () => themeListeners.delete(listener);
};
const readTheme = () => currentTheme;
const readServerTheme = (): ThemePreset => 'noir';

function applyTheme(theme: ThemePreset, persist = true) {
  currentTheme = theme;
  if (typeof document !== 'undefined') {
    document.documentElement.setAttribute('data-theme', theme);
    document.documentElement.style.colorScheme = theme === 'light' || theme === 'apple-store' ? 'light' : 'dark';
  }
  if (persist && typeof localStorage !== 'undefined') {
    try { localStorage.setItem('theme', theme); } catch { /* Storage may be disabled. */ }
  }
  themeListeners.forEach((listener) => listener());
}

export function ThemeProvider({ children }: { children: ReactNode }) {
  const theme = useSyncExternalStore(subscribeToTheme, readTheme, readServerTheme);
  const setTheme = useCallback((next: ThemePreset) => applyTheme(next), []);
  useEffect(() => {
    let stored: string | null = null;
    try { stored = localStorage.getItem('theme'); } catch { /* Storage may be disabled. */ }
    if (stored && Object.hasOwn(THEME_PRESETS, stored)) applyTheme(stored as ThemePreset, false);
    else applyTheme('noir', false);
  }, []);
  const value = useMemo(() => ({ theme, setTheme, themeConfig: THEME_PRESETS[theme], allPresets: THEME_PRESETS }), [theme, setTheme]);
  return <ThemeContext.Provider value={value}>{children}</ThemeContext.Provider>;
}

export function useTheme() {
  const context = useContext(ThemeContext);
  if (context === undefined) {
    throw new Error('useTheme must be used within a ThemeProvider');
  }
  return context;
}
