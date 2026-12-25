'use client';

import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

/**
 * TYBUEL expressive materials + geometric expressions.
 *
 * Reusable design primitives (see `app/expressive-materials.css`). These are
 * NOT application themes — they are surfaces meant to be used sparingly on a
 * handful of meaningful elements. The CSS classes are the source of truth; this
 * component only maps the vocabulary onto them and guarantees the decorative
 * layer is clipped, non-interactive and hidden from assistive technology.
 */
export type ExpressiveMaterial =
  | 'soft-atmosphere'
  | 'luminous-iris'
  | 'ocean-silk'
  | 'frosted-light'
  | 'titanium'
  | 'satin-bloom'
  | 'solid-indigo'
  | 'solid-teal';

export type ExpressivePattern = 'rings' | 'orbits' | 'curves' | 'contours' | 'none';

const MATERIAL: Record<ExpressiveMaterial, string> = {
  'soft-atmosphere': 'x-soft-atmosphere',
  'luminous-iris': 'x-luminous-iris',
  'ocean-silk': 'x-ocean-silk',
  'frosted-light': 'x-frosted-light',
  titanium: 'x-titanium',
  'satin-bloom': 'x-satin-bloom',
  'solid-indigo': 'x-solid-indigo',
  'solid-teal': 'x-solid-teal',
};

const PATTERN: Record<ExpressivePattern, string> = {
  rings: 'x-pattern-rings',
  orbits: 'x-pattern-orbits',
  curves: 'x-pattern-curves',
  contours: 'x-pattern-contours',
  none: 'x-pattern-none',
};

/** Decorative, clipped, accessibility-hidden pattern layer. */
export function ExpressivePatternLayer({ pattern }: { pattern: ExpressivePattern }) {
  if (pattern === 'none') return null;
  return <span aria-hidden="true" className={cn('x-pattern', PATTERN[pattern])} />;
}

export interface ExpressiveSurfaceProps {
  material: ExpressiveMaterial;
  pattern?: ExpressivePattern;
  className?: string;
  contentClassName?: string;
  children?: ReactNode;
}

/**
 * A surface carrying one expressive material, with an optional geometric
 * expression behind its content. Content is raised above the decorative layer.
 */
export function ExpressiveSurface({
  material,
  pattern = 'none',
  className,
  contentClassName,
  children,
}: ExpressiveSurfaceProps) {
  return (
    <div className={cn('x-material', MATERIAL[material], className)}>
      <ExpressivePatternLayer pattern={pattern} />
      <div className={cn('relative z-[1]', contentClassName)}>{children}</div>
    </div>
  );
}
