'use client';

export function LoadingSkeleton({ className }: { className?: string }) {
  return (
    <div className={`motion-safe:animate-pulse bg-panel-2 rounded ${className}`} />
  );
}

export function CardSkeleton() {
  return (
    <div className="bg-panel border border-edge-soft p-6 rounded-xl">
      <div className="flex items-start justify-between mb-4">
        <div className="flex items-center gap-4">
          <LoadingSkeleton className="w-12 h-12 rounded-xl" />
          <div className="space-y-2">
            <LoadingSkeleton className="h-4 w-32" />
            <LoadingSkeleton className="h-3 w-24" />
          </div>
        </div>
        <LoadingSkeleton className="h-6 w-16 rounded-full" />
      </div>
      <div className="flex items-center gap-6">
        <LoadingSkeleton className="h-4 w-20" />
        <LoadingSkeleton className="h-4 w-16" />
        <LoadingSkeleton className="h-4 w-12" />
      </div>
    </div>
  );
}

export function ServiceCardSkeleton() {
  return (
    <div className="bg-panel border border-edge-soft p-4 rounded-xl">
      <LoadingSkeleton className="w-full h-24 rounded-xl mb-3" />
      <LoadingSkeleton className="h-4 w-24 mb-1" />
      <LoadingSkeleton className="h-3 w-16" />
    </div>
  );
}

export function QuickActionSkeleton() {
  return (
    <div className="bg-panel border border-edge-soft p-4 rounded-xl">
      <LoadingSkeleton className="w-12 h-12 rounded-xl mb-3" />
      <LoadingSkeleton className="h-4 w-20" />
    </div>
  );
}

export function StatCardSkeleton() {
  return (
    <div className="bg-panel border border-edge-soft p-4 rounded-xl">
      <LoadingSkeleton className="h-4 w-16 mb-2" />
      <LoadingSkeleton className="h-8 w-20" />
    </div>
  );
}

export function WorkspaceSkeleton({ variant = 'workspace' }: { variant?: 'workspace' | 'directory' | 'profile' }) {
  const profile = variant === 'profile';
  return (
    <div role="status" aria-busy="true" className={variant === 'workspace' ? 'mx-auto max-w-[1600px] p-4 sm:p-8' : ''}>
      <span className="sr-only">Loading {variant}…</span>
      {variant === 'workspace' && (
        <div className="mb-6 flex items-center justify-between gap-4">
          <LoadingSkeleton className="h-7 w-36" />
          <LoadingSkeleton className="h-11 w-28 rounded-xl" />
        </div>
      )}
      <div aria-hidden="true" className="divide-y divide-edge rounded-xl bg-panel">
        {Array.from({ length: profile ? 4 : 6 }, (_, index) => (
          <div key={index} className="flex items-center gap-3 px-4 py-4">
            {!profile && <LoadingSkeleton className="size-10 shrink-0 rounded-full" />}
            <div className="flex-1 space-y-2">
              <LoadingSkeleton className={index % 2 ? 'h-3 w-2/5 max-w-48' : 'h-3 w-3/5 max-w-60'} />
              {!profile && <LoadingSkeleton className="h-3 w-1/3 max-w-32" />}
            </div>
            <LoadingSkeleton className="h-3 w-16 sm:w-24" />
          </div>
        ))}
      </div>
    </div>
  );
}
