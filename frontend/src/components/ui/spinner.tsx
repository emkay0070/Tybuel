import { cn } from '@/lib/utils';

type SpinnerSize = 'xs' | 'sm' | 'md' | 'lg';

const SIZE: Record<SpinnerSize, string> = {
  xs: 'w-3.5 h-3.5 border-2',
  sm: 'w-4 h-4 border-2',
  md: 'w-6 h-6 border-2',
  lg: 'w-10 h-10 border-[3px]',
};

export interface SpinnerProps {
  size?: SpinnerSize;
  className?: string;
  /** Accessible label; defaults to a generic "Loading" */
  label?: string;
}

/** Theme-aware indeterminate loading spinner. */
export function Spinner({ size = 'md', className, label = 'Loading' }: SpinnerProps) {
  return (
    <span
      role="status"
      aria-label={label}
      className={cn(
        'inline-block animate-spin rounded-full border-current border-t-transparent',
        'text-brand-ink',
        SIZE[size],
        className,
      )}
    />
  );
}

/** Centered spinner with optional message. */
export function LoadingState({
  message = 'Loading…',
  className,
}: {
  message?: string;
  className?: string;
}) {
  return (
    <div
      className={cn('flex flex-col items-center justify-center gap-3 py-10 text-ink-soft', className)}
      role="status"
    >
      <Spinner size="lg" />
      <p className="text-sm">{message}</p>
    </div>
  );
}
