'use client';

import React from 'react';
import { cn } from '@/lib/utils';

export interface GlassSwitchProps {
  checked: boolean;
  onCheckedChange: (checked: boolean) => void;
  disabled?: boolean;
  id?: string;
  className?: string;
  'aria-label'?: string;
  'aria-labelledby'?: string;
}

/**
 * Tactile optical glass switch (material variant E).
 * Polished movable control surface, recessed when off, TYBUEL violet when on.
 * Keyboard, focus, disabled and reduced-motion behaviour are native.
 */
export const GlassSwitch = React.forwardRef<HTMLButtonElement, GlassSwitchProps>(
  (
    { checked, onCheckedChange, disabled = false, id, className = '', ...aria },
    ref,
  ) => (
    <button
      ref={ref}
      type="button"
      role="switch"
      id={id}
      aria-checked={checked}
      disabled={disabled}
      onClick={() => onCheckedChange(!checked)}
      className={cn('optical-tactile fluid-press', className)}
      {...aria}
    >
      <span className="optical-tactile-knob" aria-hidden="true" />
    </button>
  ),
);

GlassSwitch.displayName = 'GlassSwitch';
