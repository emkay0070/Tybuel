import { cn } from '@/lib/utils';

export interface SkeletonProps {
  className?: string;
}

/** Theme-aware shimmering skeleton block. */
export function Skeleton({ className }: SkeletonProps) {
  return (
    <div
      aria-hidden
      className={cn('animate-pulse rounded-md bg-panel-2', className)}
    />
  );
}

/** Skeleton shaped like a card with an image, title and meta lines. */
export function CardSkeleton({ className }: { className?: string }) {
  return (
    <div className={cn('rounded-xl border border-edge-soft bg-panel p-4', className)}>
      <Skeleton className="mb-3 h-24 w-full rounded-xl" />
      <Skeleton className="mb-2 h-4 w-2/3" />
      <Skeleton className="h-3 w-1/3" />
    </div>
  );
}

/** Skeleton for a grid of cards. */
export function GridSkeleton({ count = 8, className }: { count?: number; className?: string }) {
  return (
    <div className={cn('grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4', className)}>
      {Array.from({ length: count }).map((_, i) => (
        <CardSkeleton key={i} />
      ))}
    </div>
  );
}
