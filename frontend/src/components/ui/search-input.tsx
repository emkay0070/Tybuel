'use client';

import React from 'react';
import { Search, X } from 'lucide-react';
import { cn } from '@/lib/utils';

export interface SearchInputProps extends Omit<React.InputHTMLAttributes<HTMLInputElement>, 'onChange'> {
  value: string;
  onValueChange: (value: string) => void;
  className?: string;
}

/** Theme-aware search field with leading icon and clear affordance. */
export const SearchInput = React.forwardRef<HTMLInputElement, SearchInputProps>(
  ({ value, onValueChange, className, placeholder = 'Search…', ...props }, ref) => {
    return (
      <div className={cn('relative w-full', className)}>
        <Search
          className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-ink-mute"
          aria-hidden
        />
        <input
          ref={ref}
          type="search"
          value={value}
          onChange={(e) => onValueChange(e.target.value)}
          placeholder={placeholder}
          className={cn(
            'h-11 w-full rounded-xl border border-field-border bg-field pl-9 pr-9 text-sm text-ink shadow-sm',
            'placeholder:text-ink-mute transition-colors outline-none hover:border-field-border-hover',
            'focus:border-[var(--focus)] focus:ring-2 focus:ring-[var(--focus)]/20',
            '[&::-webkit-search-cancel-button]:hidden',
          )}
          {...props}
        />
        {value && (
          <button
            type="button"
            onClick={() => onValueChange('')}
            aria-label="Clear search"
            className="absolute right-2.5 top-1/2 -translate-y-1/2 rounded-full p-1 text-ink-soft transition-colors hover:bg-panel-2 hover:text-ink focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--focus)]"
          >
            <X className="h-3.5 w-3.5" />
          </button>
        )}
      </div>
    );
  },
);
SearchInput.displayName = 'SearchInput';
