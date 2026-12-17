import React from 'react';
import { cn } from '@/lib/utils';

interface PageHeaderProps {
  title: string;
  subtitle?: string;
  eyebrow?: string;
  actions?: React.ReactNode;
  className?: string;
}

/**
 * Shared responsive page header for Business Workspace and Organization Console.
 * Stacks cleanly at 320px-430px and aligns horizontally from sm+.
 */
export function PageHeader({
  title,
  subtitle,
  eyebrow,
  actions,
  className,
}: PageHeaderProps) {
  return (
    <header
      className={cn(
        'flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between',
        className
      )}
    >
      <div className="min-w-0">
        {eyebrow && (
          <p className="text-[11px] font-mono uppercase tracking-wider text-ink-mute mb-1">
            {eyebrow}
          </p>
        )}
        <h1 className="font-display text-xl sm:text-2xl font-bold text-ink tracking-tight truncate">
          {title}
        </h1>
        {subtitle && (
          <p className="text-ink-soft text-xs sm:text-sm mt-0.5 line-clamp-2">
            {subtitle}
          </p>
        )}
      </div>
      {actions && (
        <div className="flex flex-wrap items-center gap-2 shrink-0">
          {actions}
        </div>
      )}
    </header>
  );
}
