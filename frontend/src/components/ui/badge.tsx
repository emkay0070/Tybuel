import { cn } from '@/lib/utils';

type BadgeVariant = 'default' | 'brand' | 'success' | 'warning' | 'danger' | 'outline';

const VARIANTS: Record<BadgeVariant, string> = {
  default: 'bg-panel-2 text-ink-soft border border-edge-soft',
  brand: 'bg-brand/15 text-brand-ink border border-brand/30',
  success: 'bg-ok/15 text-ok border border-ok/30',
  warning: 'bg-warn/15 text-warn border border-warn/30',
  danger: 'bg-bad/15 text-bad border border-bad/30',
  outline: 'bg-transparent text-ink-soft border border-edge',
};

export interface BadgeProps {
  variant?: BadgeVariant;
  className?: string;
  children: React.ReactNode;
}

/** Small status / metadata pill. Fully theme-aware. */
export function Badge({ variant = 'default', className, children }: BadgeProps) {
  return (
    <span
      className={cn(
        'inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-xs font-semibold',
        VARIANTS[variant],
        className,
      )}
    >
      {children}
    </span>
  );
}
