'use client';

import { useSyncExternalStore } from 'react';
import { Moon, Sun } from 'lucide-react';
import { useTheme } from 'next-themes';

interface ThemeToggleButtonProps {
  className?: string;
  size?: 'sm' | 'md';
  tone?: 'auto' | 'light';
}

const subscribeNoop = () => () => {};

/**
 * Compact light/noir theme toggle aligned with TYBUEL Daylight Violet & Noir presets.
 */
export function ThemeToggleButton({
  className = '',
  size = 'md',
  tone = 'auto',
}: ThemeToggleButtonProps) {
  const { theme, setTheme } = useTheme();
  const mounted = useSyncExternalStore(subscribeNoop, () => true, () => false);

  if (!mounted) {
    return (
      <div
        className={`${
          size === 'sm' ? 'w-9 h-9' : 'w-10 h-10'
        } rounded-xl border border-edge bg-panel ${className}`}
        aria-hidden
      />
    );
  }

  const isLight = theme === 'light';
  const dimClass = size === 'sm' ? 'w-9 h-9' : 'w-10 h-10';
  const surfaceClass =
    tone === 'light'
      ? 'bg-white/10 border-white/20 text-[#F9F6FF] hover:bg-white/20'
      : 'bg-panel border-edge text-ink-soft hover:text-ink hover:border-edge-strong shadow-sm';

  return (
    <button
      type="button"
      onClick={() => setTheme(isLight ? 'noir' : 'light')}
      title={isLight ? 'Switch to TYBUEL Noir' : 'Switch to TYBUEL Light'}
      aria-label={isLight ? 'Switch to dark mode' : 'Switch to light mode'}
      className={`${dimClass} flex items-center justify-center rounded-xl border transition-colors cursor-pointer ${surfaceClass} ${className}`}
    >
      {isLight ? <Moon className="w-4 h-4" /> : <Sun className="w-4 h-4" />}
    </button>
  );
}
