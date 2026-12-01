'use client';

import React from 'react';

export type TybuelMarkVariant = 'color' | 'badge' | 'mono';
export type TybuelLogoTone = 'auto' | 'light' | 'dark';

interface TybuelLogoProps {
  className?: string;
  size?: 'xs' | 'sm' | 'md' | 'lg' | 'xl';
  iconOnly?: boolean;
  showTagline?: boolean;
  showTrademark?: boolean;
  animated?: boolean;
  variant?: TybuelMarkVariant;
  layout?: 'horizontal' | 'stacked';
  tone?: TybuelLogoTone;
}

const sizeMap = {
  xs: { icon: 20, text: 'text-sm', tag: 'text-[8px]', gap: 'gap-2', tm: 'text-[8px]' },
  sm: { icon: 28, text: 'text-base', tag: 'text-[9px]', gap: 'gap-2', tm: 'text-[9px]' },
  md: { icon: 36, text: 'text-xl', tag: 'text-[10px]', gap: 'gap-2.5', tm: 'text-[10px]' },
  lg: { icon: 46, text: 'text-2xl', tag: 'text-[11px]', gap: 'gap-3', tm: 'text-xs' },
  xl: { icon: 60, text: 'text-3xl', tag: 'text-xs', gap: 'gap-3.5', tm: 'text-xs' },
};

const toneMap: Record<TybuelLogoTone, { wordmark: string; tagline: string }> = {
  auto: { wordmark: 'text-ink', tagline: 'text-ink-soft' },
  light: { wordmark: 'text-[#F9F6FF]', tagline: 'text-[#CDB7F6]' },
  dark: { wordmark: 'text-[#12062B]', tagline: 'text-[#46336E]' },
};

/**
 * Official TYBUEL Brand Mark
 * --------------------------
 * Renders the approved 3D glossy purple Mobius ribbon emblem (/images/tybuel-mark.png),
 * the dark obsidian-violet app icon badge (/images/tybuel-app-icon.png), or a crisp
 * monochrome vector silhouette matching the TYBUEL Brand Board.
 */
export function TybuelMark({
  size = 36,
  className = '',
  animated = false,
  variant = 'color',
}: {
  size?: number;
  className?: string;
  animated?: boolean;
  variant?: TybuelMarkVariant;
}) {
  const animClass = animated
    ? 'transition-transform duration-500 ease-out hover:scale-105'
    : '';

  if (variant === 'mono') {
    return (
      <svg
        width={size}
        height={size}
        viewBox="0 0 100 100"
        fill="none"
        xmlns="http://www.w3.org/2000/svg"
        className={`shrink-0 select-none ${animClass} ${className}`}
        aria-label="TYBUEL Emblem"
      >
        <path
          d="M31 60 C38 48, 54 41, 67 45 C75 48, 80 55, 79 62 C78 69, 71 74, 62 72 C53 70, 44 62, 35 58 Z"
          fill="currentColor"
          fillOpacity="0.45"
        />
        <path
          d="M49 18 C60 18, 69 27, 76 42 L64 46 C59 35, 54 30, 49 30 C42 30, 32 45, 28 57 C26 63, 28 68, 34 69 C43 70, 54 60, 61 54 C67 49, 75 49, 79 55 C84 63, 78 76, 65 78 C54 79, 43 71, 34 75 C23 79, 15 70, 18 57 C20 43, 36 18, 49 18 Z"
          fill="currentColor"
        />
      </svg>
    );
  }

  const src =
    variant === 'badge'
      ? '/images/tybuel-app-icon.png'
      : '/images/tybuel-mark.png';

  return (
    <img
      src={src}
      alt="TYBUEL"
      width={size}
      height={size}
      draggable={false}
      className={`shrink-0 select-none object-contain ${
        variant === 'badge' ? 'rounded-[22%] shadow-lg shadow-[#3A0299]/25' : 'drop-shadow-[0_4px_12px_rgba(124,28,240,0.28)]'
      } ${animClass} ${className}`}
      style={{ width: size, height: size }}
    />
  );
}

export default function TybuelLogo({
  className = '',
  size = 'md',
  iconOnly = false,
  showTagline = false,
  showTrademark = false,
  animated = false,
  variant = 'color',
  layout = 'horizontal',
  tone = 'auto',
}: TybuelLogoProps) {
  const currentSize = sizeMap[size];
  const palette = toneMap[tone];

  if (iconOnly) {
    return (
      <TybuelMark
        size={currentSize.icon}
        className={className}
        animated={animated}
        variant={variant}
      />
    );
  }

  const isStacked = layout === 'stacked';

  return (
    <div
      className={`inline-flex ${
        isStacked ? 'flex-col items-center text-center' : 'items-center'
      } ${currentSize.gap} ${className}`}
    >
      <TybuelMark size={currentSize.icon} animated={animated} variant={variant} />
      <div className={`flex flex-col leading-none ${isStacked ? 'items-center' : ''}`}>
        <div className="inline-flex items-start gap-0.5">
          <span
            className={`font-display font-bold tracking-[0.22em] transition-colors duration-200 ${palette.wordmark} ${currentSize.text}`}
          >
            TYBUEL
          </span>
          {showTrademark && (
            <span className={`font-display font-medium ${palette.tagline} opacity-75 ${currentSize.tm} -mt-0.5`}>
              ™
            </span>
          )}
        </div>
        {showTagline && (
          <span
            className={`font-sans tracking-[0.22em] uppercase ${palette.tagline} opacity-85 mt-1.5 ${currentSize.tag}`}
          >
            The Beauty &amp; Wellness Ecosystem.
          </span>
        )}
      </div>
    </div>
  );
}
